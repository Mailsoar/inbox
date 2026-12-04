<?php

namespace App\Console\Commands;

use App\Console\Concerns\PostsMailboxAlerts;
use App\Models\EmailAccount;
use App\Services\EmailServiceFactory;
use App\Services\EmailServices\MailboxUnavailableException;
use App\Services\LoggerService;
use App\Services\MailboxConnectionGate;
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
 * - Boîte instable : la MAX_REACTIVATIONS-ième réactivation sans STABLE_DAYS jours de stabilité
 *   entre deux devient un abandon, au lieu d'une boucle quotidienne d'alertes.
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

            $connected ? $this->connectedAgain($account) : $this->stillFailing($account, $gate, $error);
        }

        return self::SUCCESS;
    }

    private function connectedAgain(EmailAccount $account): void
    {
        $reactivations = (int) Cache::get($account->retestReactivationsKey(), 0) + 1;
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
        // Après l'enregistrement, qui efface l'état du retest : la boîte doit rester saine
        // STABLE_DAYS jours pour que ce compte retombe à zéro
        Cache::put($account->retestReactivationsKey(), $reactivations, now()->addDays(self::STABLE_DAYS));
        // Le compteur d'échecs de la vérification repart de zéro : pas redésactivée au premier raté
        Cache::forget("connection-failures:{$account->id}");
        Cache::forget("connection-alert:down:{$account->id}");

        $this->info("Reactivated: {$account->email}");
        $this->logger->info('Mailbox reactivated after retest', ['account_id' => $account->id]);
        $this->notifySlack(":white_check_mark: Mailbox reactivated after a successful retest: {$account->email} (".$this->providerName($account).')');
    }

    private function stillFailing(EmailAccount $account, MailboxConnectionGate $gate, string $error): void
    {
        if (MailboxConnectionGate::isThrottle($error)) {
            $gate->backOffAfterFailure($account, new MailboxUnavailableException($error));
        }
        $account->forceFill([
            'connection_error' => substr($error, 0, 500),
            'last_connection_check' => now(),
            'disabled_reason' => self::REASON_PREFIX.': '.substr($error, 0, 200),
        ])->save();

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
        Cache::forget($account->retestFailuresKey());
        Cache::forget($account->retestReactivationsKey());

        $this->warn("Retest stopped: {$account->email}");
        $this->logger->info('Mailbox retest stopped', ['account_id' => $account->id]);
        $this->notifySlack(":no_entry: Mailbox left disabled, daily retests stopped: {$account->email} (".$this->providerName($account).")\n"
            .'Reason: '.$this->escapeSlack(substr($why, 0, 300))."\n"
            .'<'.route('admin.email-accounts.edit', $account).'|Fix it in the admin>');
    }
}
