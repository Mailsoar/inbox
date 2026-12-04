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
 * pause (`backoff_until`) après une limitation du fournisseur ou un refus d'authentification,
 * cadence tirée du plafond `max_connections_per_hour` du fournisseur (un relevé au plus toutes les
 * 3600/plafond secondes, réparti sur l'heure au lieu d'un arrêt net une fois le plafond consommé en
 * quelques minutes, revue r12), suivi dans `email_connection_tracking`.
 */
class MailboxConnectionGate
{
    private const DEFAULT_BACKOFF_MINUTES = 30;

    /** Motifs d'une limitation imposée par le fournisseur (IMAP, Microsoft, Google, quotas Gmail). */
    /** Identifiants refusés : jamais une limitation, même avec « too many » dans la réponse. */
    private const AUTH_MARKERS = ['authenticationfailed', 'authentication failed', 'login fail', 'invalid credentials', 'logindisabled'];

    private const THROTTLE_PATTERNS = ['rate limit', 'ratelimit', '[limit]', 'too many', 'http 429', 'throttl', '[unavailable]', 'limitexceeded', 'quota', 'try again later'];

    /**
     * Tolérance sur l'intervalle : les passages du démon ne tombent jamais pile. Décision (T-065) :
     * elle permet plafond + 1 connexions sur une heure glissante, jamais sur l'heure d'horloge que
     * compte `cap` ; sans elle, un passage arrivé 1 s trop tôt attendrait une minute de plus, et la
     * cadence réelle tomberait sous le plafond configuré.
     */
    private const INTERVAL_SLACK_SECONDS = 5;

    /** La boîte peut-elle être relevée maintenant ? */
    public function allows(EmailAccount $account): bool
    {
        return $this->deferral($account) === null;
    }

    /**
     * Pourquoi le relevé attend, ou null s'il peut avoir lieu : `backoff` (pause après limitation ou
     * refus), `cap` (plafond horaire consommé), `interval` (cadence du plafond, simple attente).
     */
    public function deferral(EmailAccount $account): ?string
    {
        if ($account->backoff_until && Carbon::parse($account->backoff_until)->isFuture()) {
            return 'backoff';
        }

        $limit = (int) $this->provider($account)?->max_connections_per_hour;
        if ($limit <= 0) {
            return null;
        }

        $last = DB::table('email_connection_tracking')->where('email_account_id', $account->id)
            ->orderByDesc('hour_started_at')->first(['hour_started_at', 'connections_count', 'last_connection_at']);
        if (! $last) {
            return null;
        }
        if (Carbon::parse($last->hour_started_at)->equalTo(now()->startOfHour()) && $last->connections_count >= $limit) {
            return 'cap';
        }
        $interval = intdiv(3600, $limit) - self::INTERVAL_SLACK_SECONDS;
        if ($last->last_connection_at && Carbon::parse($last->last_connection_at)->gt(now()->subSeconds($interval))) {
            return 'interval';
        }

        return null;
    }

    /**
     * Au-delà de cette durée sans lecture, une boîte reportée est tenue pour injoignable : deux fois
     * l'intervalle de sa cadence, cinq minutes au moins (revue r14). En deçà, elle vient d'être lue
     * et le report n'est qu'une attente.
     */
    public function staleAfterSeconds(EmailAccount $account): int
    {
        $limit = (int) $this->provider($account)?->max_connections_per_hour;

        return max(300, $limit > 0 ? 2 * intdiv(3600, $limit) : 0);
    }

    /**
     * Quand la boîte pourra de nouveau être relevée : fin de la pause, ou heure suivante pour le
     * plafond. Un test qui finit avant ne la reverra pas : il est signalé quoi qu'il en soit (revue r15).
     */
    public function resumesAt(EmailAccount $account, string $deferral): Carbon
    {
        return $deferral === 'backoff' && $account->backoff_until
            ? Carbon::parse($account->backoff_until)
            : now()->startOfHour()->addHour();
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
            // Nouvelle heure : les lignes de plus d'un jour ne servent plus (revue r12)
            DB::table('email_connection_tracking')->where('email_account_id', $account->id)
                ->where('hour_started_at', '<', now()->subDay())->delete();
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
    public function backOffAfterFailure(EmailAccount $account, MailboxUnavailableException $e): bool
    {
        if (! $e->authFailure && ! self::isThrottle($e->getMessage())) {
            return false;
        }

        $minutes = $this->provider($account)?->connection_backoff_minutes ?: self::DEFAULT_BACKOFF_MINUTES;
        $account->forceFill(['backoff_until' => now()->addMinutes($minutes)])->save();

        Log::warning('[MailboxConnectionGate] Boîte limitée ou refusée par le fournisseur, pause', [
            'account_id' => $account->id,
            'auth_failure' => $e->authFailure,
            'minutes' => $minutes,
        ]);

        return true;
    }

    /**
     * Le message d'erreur dit-il que le fournisseur limite la boîte (passager, pas une panne) ?
     * Une réponse qui parle aussi d'identifiants refusés (« AUTHENTICATIONFAILED Too many login
     * failures ») n'en est pas une : la boîte serait mise en pause et retentée sans fin au lieu
     * d'être désactivée. « Temporary authentication failure » (Dovecot, annuaire indisponible) reste
     * passager. Une seule règle pour la vérification, le retest et les relevés (revues r32, r33).
     */
    public static function isThrottle(string $message): bool
    {
        $message = strtolower($message);
        if (! str_contains($message, 'temporary authentication failure')) {
            foreach (self::AUTH_MARKERS as $marker) {
                if (str_contains($message, $marker)) {
                    return false;
                }
            }
        }
        foreach (self::THROTTLE_PATTERNS as $pattern) {
            if (str_contains($message, $pattern)) {
                return true;
            }
        }

        return false;
    }

    /** @var array<int, EmailProvider|null> fournisseur par boîte, le temps d'un relevé (revue r15) */
    private array $providers = [];

    private function provider(EmailAccount $account): ?EmailProvider
    {
        if (array_key_exists($account->id, $this->providers)) {
            return $this->providers[$account->id];
        }

        return $this->providers[$account->id] = $account->email_provider_id
            ? EmailProvider::find($account->email_provider_id)
            : EmailProvider::where('name', $account->provider)->first();
    }
}
