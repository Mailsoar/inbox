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
 * la main, ou jamais activée, n'est pas touchée. Succès : réactivée, annoncée sur Slack. Échec :
 * motif mis à jour. Au-delà de GIVE_UP_AFTER_DAYS depuis le premier retest, le retest s'arrête et le
 * dit une fois sur Slack (le motif ne commence plus par REASON_PREFIX). Le délai part du premier
 * retest, pas de la désactivation : une boîte désactivée avant la mise en place de ce retest est
 * retestée elle aussi ; une réactivation par le retest ne le remet pas à zéro, une réactivation par
 * l'admin si (EmailAccount::booted).
 */
class RetestDisabledAccountsCommand extends Command
{
    use PostsMailboxAlerts;

    /** Motif écrit par email:check-connections quand il désactive une boîte. */
    public const REASON_PREFIX = 'Connection check failed';

    private const GIVE_UP_AFTER_DAYS = 7;

    /**
     * Durée de vie du début des retests : plus longue que la fenêtre, pour que l'abandon tombe, et
     * bornée, pour qu'une boîte restée saine reparte d'une fenêtre neuve à sa prochaine coupure.
     */
    private const STARTED_TTL_DAYS = 10;

    /** Vrai pendant une réactivation par le retest : la fenêtre n'est pas refermée (revue r29). */
    public static bool $reactivating = false;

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
            // Une réactivation par le retest ne remet pas la fenêtre à zéro : une boîte instable
            // (réactivée le matin, redésactivée dans la journée) est abandonnée au bout de 7 jours
            // au lieu de boucler, avec deux messages Slack par jour (revue r29)
            Cache::add(self::startedKey($account), now()->toIso8601String(), now()->addDays(self::STARTED_TTL_DAYS));
            if (Carbon::parse(Cache::get(self::startedKey($account)))->lt(now()->subDays(self::GIVE_UP_AFTER_DAYS))) {
                $this->giveUp($account);

                continue;
            }

            // Pause après limitation, plafond horaire : la boîte sera retestée demain
            if ($deferral = $gate->deferral($account)) {
                $this->info("Skipping ({$deferral}): {$account->email}");

                continue;
            }

            $gate->record($account);
            try {
                $result = EmailServiceFactory::make($account)->testConnection();
                $connected = (bool) ($result['success'] ?? $result['status'] ?? false);
                $error = $result['error'] ?? $result['message'] ?? 'Unknown connection error';
            } catch (\Throwable $e) {
                $connected = false;
                $error = $e->getMessage();
            }

            $connected ? $this->reactivate($account) : $this->stillFailing($account, $gate, (string) $error);
        }

        return self::SUCCESS;
    }

    /** Début des retests de la boîte, gardé STARTED_TTL_DAYS jours. */
    public static function startedKey(EmailAccount $account): string
    {
        return "retest-disabled:started:{$account->id}";
    }

    private function reactivate(EmailAccount $account): void
    {
        self::$reactivating = true;
        try {
            $account->forceFill([
                'is_active' => true,
                'connection_status' => 'success',
                'connection_error' => null,
                'last_connection_check' => now(),
            ])->save();
        } finally {
            self::$reactivating = false;
        }
        // Le compteur d'échecs repart de zéro : la boîte n'est pas redésactivée au premier raté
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

        $this->warn("Still failing: {$account->email}");
        $this->logger->info('Mailbox still failing on retest', ['account_id' => $account->id]);
    }

    private function giveUp(EmailAccount $account): void
    {
        $last = trim(substr((string) $account->disabled_reason, strlen(self::REASON_PREFIX)), ': ');
        $account->forceFill([
            'disabled_reason' => 'Retest stopped after '.self::GIVE_UP_AFTER_DAYS.' days: '.substr($last, 0, 180),
        ])->save();
        Cache::forget(self::startedKey($account));

        $this->warn("Retest stopped: {$account->email}");
        $this->logger->info('Mailbox retest stopped', ['account_id' => $account->id]);
        $this->notifySlack(':no_entry: Mailbox still failing after '.self::GIVE_UP_AFTER_DAYS." days of daily retests, left disabled: {$account->email} (".$this->providerName($account).")\n"
            .'Last reason: '.$this->escapeSlack(substr($last, 0, 300))."\n"
            .'<'.route('admin.email-accounts.edit', $account).'|Fix it in the admin>');
    }
}
