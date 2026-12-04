<?php

namespace App\Services;

use App\Models\EmailAccount;
use App\Models\EmailProvider;
use App\Services\EmailServices\MailboxUnavailableException;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Limites de connexion d'une boîte du panel, appliquées sur le chemin réel des relevés (T-019) :
 * pause (`backoff_until`) après une limitation du fournisseur, plafond horaire
 * `max_connections_per_hour` du fournisseur, suivi dans `email_connection_tracking`. Elles ne
 * vivaient auparavant que dans un chemin mort d'`OptimizedEmailCheckService`.
 */
class MailboxConnectionGate
{
    private const DEFAULT_BACKOFF_MINUTES = 30;

    /** Motifs d'une limitation imposée par le fournisseur (IMAP, Microsoft, Google). */
    private const THROTTLE_PATTERNS = ['rate limit', 'ratelimit', '[limit]', 'too many', 'http 429', 'throttl', '[unavailable]'];

    /** La boîte peut-elle être relevée maintenant ? */
    public function allows(EmailAccount $account): bool
    {
        if ($account->backoff_until && Carbon::parse($account->backoff_until)->isFuture()) {
            return false;
        }

        $limit = $this->provider($account)?->max_connections_per_hour;

        return ! $limit || $this->connectionsThisHour($account) < $limit;
    }

    /** Compte une connexion de l'heure en cours. */
    public function record(EmailAccount $account): void
    {
        $hour = now()->startOfHour();
        $updated = DB::table('email_connection_tracking')
            ->where('email_account_id', $account->id)
            ->where('hour_started_at', $hour)
            ->update([
                'connections_count' => DB::raw('connections_count + 1'),
                'last_connection_at' => now(),
                'updated_at' => now(),
            ]);

        if ($updated === 0) {
            DB::table('email_connection_tracking')->insert([
                'email_account_id' => $account->id,
                'hour_started_at' => $hour,
                'connections_count' => 1,
                'last_connection_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /**
     * Met la boîte en pause si le fournisseur l'a limitée, ou si l'authentification est refusée
     * (insister chaque minute ne la rétablit pas et peut verrouiller le compte) ; true si c'est le cas.
     */
    public function backOffIfThrottled(EmailAccount $account, MailboxUnavailableException $e): bool
    {
        $message = strtolower($e->getMessage());
        $throttled = $e->authFailure;
        foreach (self::THROTTLE_PATTERNS as $pattern) {
            if (str_contains($message, $pattern)) {
                $throttled = true;
                break;
            }
        }
        if (! $throttled) {
            return false;
        }

        $minutes = $this->provider($account)?->connection_backoff_minutes ?: self::DEFAULT_BACKOFF_MINUTES;
        $account->forceFill(['backoff_until' => now()->addMinutes($minutes)])->save();

        Log::warning('[MailboxConnectionGate] Boîte limitée par le fournisseur, pause', [
            'account_id' => $account->id,
            'minutes' => $minutes,
        ]);

        return true;
    }

    private function connectionsThisHour(EmailAccount $account): int
    {
        return (int) DB::table('email_connection_tracking')
            ->where('email_account_id', $account->id)
            ->where('hour_started_at', now()->startOfHour())
            ->sum('connections_count');
    }

    private function provider(EmailAccount $account): ?EmailProvider
    {
        return $account->email_provider_id
            ? EmailProvider::find($account->email_provider_id)
            : EmailProvider::where('name', $account->provider)->first();
    }
}
