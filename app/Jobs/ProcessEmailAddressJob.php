<?php

namespace App\Jobs;

use App\Models\EmailAccount;
use App\Models\Test;
use App\Models\TestResult;
use App\Services\EmailAuthenticationParser;
use App\Services\EmailServiceFactory;
use App\Services\EmailServices\MailboxUnavailableException;
use App\Services\HeaderAnalyzer;
use App\Services\MailboxConnectionGate;
use App\Services\SendingServerInspector;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ProcessEmailAddressJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected $emailAccount;

    public $emailAccountId; // Public property for easier search

    /**
     * Une tentative : le relevé suivant repasse de toute façon dans la minute, et une boîte en panne
     * n'est pas relancée trois fois d'affilée (les workers passent --tries=1, que $tries écrasait, T-050)
     */
    public $tries = 1;

    /**
     * The number of seconds the job can run before timing out
     */
    public $timeout = 120;

    /** Marge sur l'intervalle de relevé : le passage du planificateur n'est jamais pile à 60 s. */
    private const CHECK_SLACK_SECONDS = 15;

    /**
     * Create a new job instance
     */
    public function __construct(EmailAccount $emailAccount)
    {
        $this->emailAccount = $emailAccount;
        $this->emailAccountId = $emailAccount->id; // Store ID separately for searching

        // All email processing goes to the same queue for consistency
        $this->onQueue('email-addresses');
    }

    /**
     * The unique ID of the job
     */
    public function uniqueId(): string
    {
        return 'email-address-'.$this->emailAccount->id;
    }

    /**
     * The number of seconds after which the job's unique lock will be released
     */
    public function uniqueFor(): int
    {
        return 300; // 5 minutes
    }

    /**
     * Execute the job
     */
    public function handle()
    {
        Log::info('[ProcessEmailAddress] Starting email address processing', [
            'account' => $this->emailAccount->email,
            'provider' => $this->emailAccount->provider,
        ]);

        try {
            // 1. Get all pending tests for this email address
            $pendingTests = $this->getPendingTests();

            if ($pendingTests->isEmpty()) {
                Log::info('[ProcessEmailAddress] No pending tests for address', [
                    'account' => $this->emailAccount->email,
                ]);

                return; // Job naturally ends
            }

            Log::info('[ProcessEmailAddress] Found pending tests', [
                'account' => $this->emailAccount->email,
                'test_count' => $pendingTests->count(),
                'test_ids' => $pendingTests->pluck('unique_id')->toArray(),
            ]);

            // 2. Les tests dépassés sont exclus par getPendingTests et passés en timeout par le
            //    balayage du planificateur (Test::markOverdueAsTimedOut, T-017)

            // 3. Filter tests that need checking based on intervals
            $testsToCheck = $this->getTestsToCheck($pendingTests);

            if ($testsToCheck->isEmpty()) {
                Log::debug('[ProcessEmailAddress] No tests need checking right now', [
                    'account' => $this->emailAccount->email,
                ]);

                // Don't re-dispatch - let the cron handle it
                return;
            }

            Log::info('[ProcessEmailAddress] Tests eligible for checking', [
                'account' => $this->emailAccount->email,
                'check_count' => $testsToCheck->count(),
                'test_ids' => $testsToCheck->pluck('unique_id')->toArray(),
            ]);

            // 4. Search for all test IDs in one IMAP operation
            $foundEmails = $this->searchForAllTestIds($testsToCheck);

            // 5. Process found results
            $this->processFoundEmails($foundEmails, $testsToCheck);

            // Don't re-dispatch - let the cron handle the next run

        } catch (\Exception $e) {
            Log::error('[ProcessEmailAddress] Error processing address', [
                'account' => $this->emailAccount->email,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            // Don't re-dispatch on error - let the cron retry next time
            throw $e;
        }
    }

    /**
     * Get all pending tests for this email address
     */
    protected function getPendingTests()
    {
        // Only get active tests (not timed out)
        return Test::whereIn('status', ['pending', 'in_progress'])
            ->whereHas('emailAccounts', function ($query) {
                $query->where('email_account_id', $this->emailAccount->id)
                    ->where('email_received', false);
            })
            ->where('timeout_at', '>', now()) // Not yet timed out
            ->get();
    }

    /**
     * Get tests that need checking based on progressive intervals
     */
    protected function getTestsToCheck($tests)
    {
        $now = now();
        $testsToCheck = collect();

        foreach ($tests as $test) {
            if ($this->shouldCheckTest($test, $now)) {
                $testsToCheck->push($test);
            }
        }

        return $testsToCheck;
    }

    /**
     * Relevé toutes les minutes pendant 10 min, puis toutes les 2 min, puis toutes les 3 min.
     * Compté en secondes avec une marge : les passages (démon `emails:watch` toutes les 10 à 60 s,
     * planificateur en secours toutes les 5 min) ne tombent jamais pile, et un écart en minutes
     * entières arrondi vers le bas sautait un passage sur deux (T-045).
     */
    protected function shouldCheckTest($test, $now)
    {
        $lastCheck = DB::table('test_email_accounts')
            ->where('test_id', $test->id)
            ->where('email_account_id', $this->emailAccount->id)
            ->value('last_checked_at');

        if (! $lastCheck) {
            return true;
        }

        $ageMinutes = $test->created_at->diffInMinutes($now);
        $interval = match (true) {
            $ageMinutes < 10 => 60,
            $ageMinutes < 20 => 120,
            default => 180,
        };

        return Carbon::parse($lastCheck)->diffInSeconds($now) >= $interval - self::CHECK_SLACK_SECONDS;
    }

    /**
     * Cherche les emails de tous les tests en attente en une seule session (T-047). Une boîte
     * injoignable est enregistrée comme erreur sur le compte et sur chaque test, pas comme
     * « rien reçu » (T-044) ; le relevé suivant réessaie.
     */
    protected function searchForAllTestIds($tests)
    {
        $pivot = DB::table('test_email_accounts')
            ->whereIn('test_id', $tests->pluck('id'))
            ->where('email_account_id', $this->emailAccount->id);

        // Pause, plafond horaire ou cadence du fournisseur : on n'insiste pas (T-019)
        $gate = app(MailboxConnectionGate::class);
        if ($deferral = $gate->deferral($this->emailAccount)) {
            Log::debug('[ProcessEmailAddress] Relevé reporté', ['account_id' => $this->emailAccount->id, 'reason' => $deferral]);

            // Pause ou plafond : la boîte n'est pas relevée, ses tests le savent (revue r12) ; la
            // simple cadence n'est pas une erreur. Seulement pour un test dont la boîte n'a pas été
            // lue récemment : jamais (revue r13), ou depuis plus de deux intervalles de sa cadence
            // (revue r14 : lue une fois puis en pause jusqu'à la fin du test, elle est injoignable,
            // pas « non reçue »), ou dont le test finit avant la reprise du relevé (revue r15). Une
            // lecture réussie efface l'erreur.
            if ($deferral !== 'interval') {
                $staleBefore = now()->subSeconds($gate->staleAfterSeconds($this->emailAccount));
                $resumesAt = $gate->resumesAt($this->emailAccount, $deferral);
                $endingFirst = $tests->filter(fn ($test) => $test->timeout_at && $test->timeout_at->lte($resumesAt))->pluck('id');
                $pivot->whereNull('check_error')
                    ->where(fn ($q) => $q->whereNull('last_checked_at')->orWhere('last_checked_at', '<', $staleBefore)
                        ->orWhereIn('test_id', $endingFirst))
                    ->update(['check_error' => $deferral === 'backoff'
                    ? 'Relevé suspendu : boîte en pause après une limitation ou un refus du fournisseur'
                    : 'Relevé suspendu : plafond horaire de connexions du fournisseur atteint']);
            }

            return [];
        }

        try {
            $gate->record($this->emailAccount);
            $foundEmails = EmailServiceFactory::make($this->emailAccount)->searchForTests($tests);
        } catch (MailboxUnavailableException $e) {
            $error = mb_substr($e->getMessage(), 0, 255);
            $gate->backOffAfterFailure($this->emailAccount, $e);

            Log::warning('[ProcessEmailAddress] Boîte injoignable', [
                'account_id' => $this->emailAccount->id,
                'auth_failure' => $e->authFailure,
                'error' => $error,
            ]);

            $this->emailAccount->forceFill([
                'connection_status' => $e->authFailure ? 'failed' : 'error',
                'connection_error' => $error,
                'last_connection_check' => now(),
            ])->save();
            $pivot->update(['last_checked_at' => now(), 'check_error' => $error]);

            return [];
        }

        $pivot->update(['last_checked_at' => now(), 'check_error' => null]);

        if ($this->emailAccount->connection_status !== 'success') {
            $this->emailAccount->forceFill([
                'connection_status' => 'success',
                'connection_error' => null,
                'last_connection_check' => now(),
            ])->save();
        }

        return $foundEmails;
    }

    /**
     * Process found emails and update test results
     */
    protected function processFoundEmails($foundEmails, $tests)
    {
        foreach ($foundEmails as $testId => $emailData) {
            $test = $tests->firstWhere('unique_id', $testId);
            if (! $test) {
                continue;
            }

            try {
                $authData = $this->parseEmailAuthentication($emailData);
                $sizeBytes = $this->parseEmailSize($emailData);
                // Serveur d'envoi et filtres anti-spam vus dans les en-têtes, hors transaction : le DNS
                // inverse peut prendre quelques secondes (T-054)
                $headers = (string) ($emailData['headers'] ?? '');
                $enrichment = SendingServerInspector::inspect($headers) + [
                    'spam_filters_detected' => $headers !== ''
                        ? array_keys(HeaderAnalyzer::analyzeForAccount($this->emailAccount, SendingServerInspector::receiverBlock($headers))['detected'])
                        : [],
                ];

                // Résultat, pivot et compteur ensemble : un échec à mi-chemin ne laisse plus un
                // résultat sans pivot que l'index unique empêchait ensuite de recréer (T-045)
                $completed = DB::transaction(function () use ($test, $emailData, $authData, $sizeBytes, $enrichment) {
                    TestResult::updateOrCreate(
                        ['test_id' => $test->id, 'email_account_id' => $this->emailAccount->id],
                        [
                            'message_id' => $emailData['message_id'] ?? null,
                            'from_email' => $emailData['from'] ?? $test->visitor_email,
                            'subject' => $emailData['subject'] ?? 'Test Email',
                            'placement' => $emailData['placement'] ?? 'inbox',
                            'folder_name' => $emailData['folder'] ?? 'INBOX',
                            'email_date' => isset($emailData['date']) ? Carbon::parse($emailData['date']) : now(),
                            'size_bytes' => $sizeBytes,
                            'raw_headers' => $emailData['headers'] ?? null,
                            'spf_result' => $authData['spf'],
                            'dkim_result' => $authData['dkim'],
                            'dmarc_result' => $authData['dmarc'],
                        ] + $enrichment
                    );

                    DB::table('test_email_accounts')
                        ->where('test_id', $test->id)
                        ->where('email_account_id', $this->emailAccount->id)
                        ->update(['email_received' => true, 'received_at' => now(), 'check_error' => null]);

                    return $test->syncReceivedAndComplete();
                });

                // Premier email reçu : on diagnostique le domaine d'envoi, hors ligne.
                if ($test->domain_analyzed_at === null) {
                    AnalyzeSendingDomainJob::dispatch($test->id);
                }

                Log::info('[ProcessEmailAddress] Email enregistré', [
                    'test_id' => $test->unique_id,
                    'account_id' => $this->emailAccount->id,
                    'placement' => $emailData['placement'] ?? 'inbox',
                    'progress' => "{$test->received_emails}/{$test->expected_emails}",
                    'completed' => $completed,
                ]);
            } catch (\Exception $e) {
                Log::error('[ProcessEmailAddress] Error processing found email', [
                    'account_id' => $this->emailAccount->id,
                    'test_id' => $testId,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    // REMOVED: Re-dispatch logic has been removed
    // The cron job (emails:process-optimized) runs every minute and creates new jobs as needed
    // This prevents delays in email checking and ensures consistent processing intervals

    /**
     * Verdicts d'authentification du récepteur (T-038), lus par le parseur commun.
     */
    protected function parseEmailAuthentication($emailData): array
    {
        $from = (string) ($emailData['from'] ?? '');
        $fromDomain = str_contains($from, '@') ? strtolower(trim(substr(strrchr($from, '@'), 1), " >\t")) : null;

        return EmailAuthenticationParser::verdicts((string) ($emailData['headers'] ?? ''), $fromDomain ?: null);
    }

    /**
     * Parse email size from data
     */
    protected function parseEmailSize($emailData): int
    {
        if (isset($emailData['size']) && is_numeric($emailData['size'])) {
            return (int) $emailData['size'];
        }

        if (isset($emailData['size_bytes']) && is_numeric($emailData['size_bytes'])) {
            return (int) $emailData['size_bytes'];
        }

        $estimatedSize = 0;
        if (! empty($emailData['headers'])) {
            $estimatedSize += strlen($emailData['headers']);
        }
        if (! empty($emailData['body'])) {
            $estimatedSize += strlen($emailData['body']);
        }

        return $estimatedSize;
    }
}
