<?php

namespace App\Console\Commands;

use App\Console\Concerns\PostsMailboxAlerts;
use App\Models\EmailAccount;
use App\Services\EmailServiceFactory;
use App\Services\EmailServices\MailboxUnavailableException;
use App\Services\LoggerService;
use App\Services\MailboxConnectionGate;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Retest quotidien des boîtes désactivées par `email:check-connections` : rien d'autre ne les
 * reteste, une panne passagère les laissait hors service jusqu'à une intervention manuelle.
 * Seules les boîtes dont le motif commence par REASON_PREFIX sont visées : une boîte désactivée à
 * la main, ou jamais activée, n'est pas touchée.
 *
 * - Succès : boîte réactivée, annoncée sur Slack.
 * - Échec : motif mis à jour ; après MAX_FAILED_RETESTS retests ratés d'affilée (un par jour),
 *   abandon annoncé une fois (le motif ne commence plus par REASON_PREFIX).
 * - Boîte instable : après MAX_REACTIVATIONS - 1 réactivations dont chacune a été suivie d'une
 *   nouvelle coupure en moins de STABLE_DAYS jours, le succès suivant devient un abandon au lieu
 *   d'une boucle d'alertes. Une coupure qui arrive STABLE_DAYS jours ou plus après la réactivation
 *   remet ce compte à zéro.
 * - Limitation du fournisseur : pause, le motif de la coupure n'est pas réécrit et le retest raté
 *   n'est pas compté (revue r31) ; après MAX_THROTTLED_RETESTS limitations d'affilée, abandon
 *   annoncé. Une réponse qui parle aussi d'authentification (« Too many login failures ») est un
 *   échec ordinaire, pas une limitation (revue r32).
 * L'abandon suit toujours un vrai test. L'état du retest est dans le cache (clés du modèle) ; toute
 * réactivation l'efface (EmailAccount::booted), sauf le compte de réactivations, que le retest
 * réécrit après la sienne (revues r29, r30).
 */
class RetestDisabledAccountsCommand extends Command
{
    use PostsMailboxAlerts;

    /** Motif écrit par email:check-connections quand il désactive une boîte. */
    public const REASON_PREFIX = 'Connection check failed';

    private const MAX_FAILED_RETESTS = 7;

    private const MAX_REACTIVATIONS = 3;

    private const STABLE_DAYS = 7;

    private const MAX_THROTTLED_RETESTS = 30;

    /** Une limitation qui parle d'authentification vient d'identifiants refusés (revue r32). */
    private const AUTH_MARKERS = ['authenticat', 'login fail', 'invalid credentials', 'password', 'logindisabled'];

    protected $signature = 'email:retest-disabled';

    protected $description = 'Retest mailboxes disabled by the connection check and reactivate those that connect again';

    private LoggerService $logger;

    public function handle(MailboxConnectionGate $gate): int
    {
        $this->logger = new LoggerService('email-retest-disabled');

        $accounts = EmailAccount::where('is_active', false)
            ->whereNotNull('disabled_at')
            ->where('disabled_reason', 'like', self::REASON_PREFIX.'%')
            ->get();

        foreach ($accounts as $account) {
            // Pause après limitation, plafond horaire : la boîte sera retestée demain
            if ($deferral = $gate->deferral($account)) {
                $this->info("Skipping ({$deferral}): {$account->email}");

                continue;
            }

            $gate->record($account);
            try {
                $result = EmailServiceFactory::make($account)->testConnection();
                $connected = (bool) ($result['success'] ?? $result['status'] ?? false);
                $error = (string) ($result['error'] ?? $result['message'] ?? 'Unknown connection error');
            } catch (\Throwable $e) {
                $connected = false;
                $error = $e->getMessage();
            }

            if ($connected) {
                $this->connectedAgain($account);
            } elseif (MailboxConnectionGate::isThrottle($error) && ! self::mentionsAuthentication($error)) {
                $this->throttled($account, $gate, $error);
            } else {
                $this->stillFailing($account, $error);
            }
        }

        return self::SUCCESS;
    }

    private function connectedAgain(EmailAccount $account): void
    {
        // [nombre, date de la dernière réactivation] ; la coupure qui a suivi (disabled_at) dit si la
        // boîte est restée saine STABLE_DAYS jours (revue r31)
        [$count, $lastAt] = Cache::get($account->retestReactivationsKey(), [0, null]);
        if ($lastAt && $account->disabled_at
            && Carbon::parse($account->disabled_at)->gte(Carbon::parse($lastAt)->addDays(self::STABLE_DAYS))) {
            $count = 0;
        }
        $reactivations = $count + 1;
        if ($reactivations >= self::MAX_REACTIVATIONS) {
            $this->giveUp($account, "unstable, reactivated {$reactivations} times without ".self::STABLE_DAYS.' stable days');

            return;
        }

        $account->forceFill([
            'is_active' => true,
            'connection_status' => 'success',
            'connection_error' => null,
            'last_connection_check' => now(),
        ])->save();
        // Après l'enregistrement, qui efface l'état du retest
        Cache::forever($account->retestReactivationsKey(), [$reactivations, now()->toIso8601String()]);
        // Le compteur d'échecs de la vérification repart de zéro : pas redésactivée au premier raté
        Cache::forget("connection-failures:{$account->id}");
        Cache::forget("connection-alert:down:{$account->id}");

        $this->info("Reactivated: {$account->email}");
        $this->logger->info('Mailbox reactivated after retest', ['account_id' => $account->id]);
        $this->notifySlack(":white_check_mark: Mailbox reactivated after a successful retest: {$account->email} (".$this->providerName($account).')');
    }

    private static function mentionsAuthentication(string $error): bool
    {
        $error = strtolower($error);
        foreach (self::AUTH_MARKERS as $marker) {
            if (str_contains($error, $marker)) {
                return true;
            }
        }

        return false;
    }

    private function throttled(EmailAccount $account, MailboxConnectionGate $gate, string $error): void
    {
        $gate->backOffAfterFailure($account, new MailboxUnavailableException($error));
        // L'admin voit la dernière réponse ; le motif de la coupure reste le vrai
        $account->forceFill(['connection_error' => substr($error, 0, 500), 'last_connection_check' => now()])->save();

        $throttled = (int) Cache::get($account->retestThrottledKey(), 0) + 1;
        if ($throttled >= self::MAX_THROTTLED_RETESTS) {
            $this->giveUp($account, "throttled by the provider on {$throttled} retests in a row: ".$error);

            return;
        }
        Cache::forever($account->retestThrottledKey(), $throttled);
        $this->info("Throttled ({$throttled}/".self::MAX_THROTTLED_RETESTS."), retried tomorrow: {$account->email}");
    }

    private function stillFailing(EmailAccount $account, string $error): void
    {
        $account->forceFill([
            'connection_error' => substr($error, 0, 500),
            'last_connection_check' => now(),
            'disabled_reason' => self::REASON_PREFIX.': '.substr($error, 0, 200),
        ])->save();

        Cache::forget($account->retestThrottledKey());
        $failures = (int) Cache::get($account->retestFailuresKey(), 0) + 1;
        if ($failures >= self::MAX_FAILED_RETESTS) {
            $this->giveUp($account, $error);

            return;
        }
        Cache::forever($account->retestFailuresKey(), $failures);

        $this->warn("Still failing ({$failures}/".self::MAX_FAILED_RETESTS."): {$account->email}");
        $this->logger->info('Mailbox still failing on retest', ['account_id' => $account->id, 'failed_retests' => $failures]);
    }

    private function giveUp(EmailAccount $account, string $why): void
    {
        $account->forceFill(['disabled_reason' => 'Retest stopped: '.substr($why, 0, 200)])->save();
        $account->forgetRetestState();

        $this->warn("Retest stopped: {$account->email}");
        $this->logger->info('Mailbox retest stopped', ['account_id' => $account->id]);
        $this->notifySlack(":no_entry: Mailbox left disabled, daily retests stopped: {$account->email} (".$this->providerName($account).")\n"
            .'Reason: '.$this->escapeSlack(substr($why, 0, 300))."\n"
            .'<'.route('admin.email-accounts.edit', $account).'|Fix it in the admin>');
    }
}
