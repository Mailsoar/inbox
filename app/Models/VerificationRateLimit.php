<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Les deux limites de la table, chacune sur ses propres lignes (revue de 456bbc6), dans une seule
 * classe (T-016) :
 * - quota de création de tests, types `test_email`/`test_ip`/`test_domain` (adresse normalisée, IP,
 *   domaine professionnel de EmailHelper::businessDomain, T-067), remis à zéro à minuit, seuils
 *   `mailsoar.rate_limit_per_email`/`_per_ip`/`_per_domain` : testQuotaRefusal() avant la création,
 *   recordTest() après, testQuotaStatus() pour l'affichage, sur une seule liste (testQuotas) ;
 * - envoi des codes « mes tests », types `email`/`ip`, 3 et 5 sur 24 h glissantes
 *   (codeRequestRefusal, recordCodeRequest).
 */
class VerificationRateLimit extends Model
{
    use HasFactory;

    protected $fillable = [
        'identifier',
        'type',
        'attempts',
        'reset_at',
    ];

    protected $casts = [
        'reset_at' => 'datetime',
        'attempts' => 'integer',
    ];

    private const TYPES = ['email' => 'test_email', 'ip' => 'test_ip', 'domain' => 'test_domain'];

    private const CODE_LIMITS = ['email' => 3, 'ip' => 5];

    private const CODE_WINDOW_HOURS = 24;

    /** Seuil quotidien d'un type ; un type sans seuil lève au lieu d'hériter de celui de l'IP (T-067). */
    private static function limitFor(string $type): int
    {
        return match ($type) {
            'email' => (int) config('mailsoar.rate_limit_per_email', 50),
            'ip' => (int) config('mailsoar.rate_limit_per_ip', 100),
            // Sans second défaut : config/mailsoar.php porte le seul (T-073)
            'domain' => (int) config('mailsoar.rate_limit_per_domain'),
            default => throw new \InvalidArgumentException("No daily test limit for quota type [{$type}]"),
        };
    }

    /** La ligne de cette adresse ou IP ; une seule par (identifier, type), index unique oblige. */
    private static function row(string $type, string $identifier): ?self
    {
        return static::where('type', self::TYPES[$type])->where('identifier', $identifier)->first();
    }

    /**
     * Compte une création réussie. La ligne de la veille est remise à zéro au lieu d'en créer une
     * seconde : l'index unique (identifier, type) faisait échouer la création dès le deuxième jour,
     * en silence, et plus rien n'était compté (revue de 456bbc6). Le contrôle se fait avant, par
     * testQuotaRefusal(), qui s'appuie sur getRemaining() : 0 en cas d'erreur, donc refus (T-035).
     */
    public static function record(string $type, string $identifier): void
    {
        try {
            static::bump(self::TYPES[$type], $identifier, now()->endOfDay());
        } catch (\Throwable $e) {
            // Pas le message : une erreur SQL cite les valeurs liées, donc l'adresse ou l'IP comptée
            Log::warning('[QUOTA] Rate limit not recorded', ['type' => $type, 'exception' => get_class($e), 'code' => $e->getCode()]);
        }
    }

    /**
     * Tests encore permis aujourd'hui pour cette adresse (`email`) ou IP (`ip`) ; 0 si la lecture
     * échoue, le quota refuse alors au lieu de laisser passer (T-035).
     */
    public static function getRemaining(string $type, string $identifier): int
    {
        try {
            $record = static::row($type, $identifier);
            $used = $record && $record->reset_at->isFuture() ? $record->attempts : 0;

            return max(0, static::limitFor($type) - $used);
        } catch (\Throwable $e) {
            // Refus, mais visible : un type sans seuil ou une base injoignable refusait tout le monde
            // en silence. Ni message ni identifiant : une erreur SQL cite l'adresse liée (revue de 2c0b6c6)
            Log::error('[QUOTA] Test quota counter unreadable, refusing', ['type' => $type, 'exception' => get_class($e)]);

            return 0;
        }
    }

    /**
     * Les quotas qui s'appliquent à une création, dans l'ordre du contrôle : l'adresse normalisée, l'IP,
     * puis le domaine professionnel (null pour un webmail : pas de quota de domaine). Seule liste,
     * partagée par le contrôle, le comptage et l'affichage : un quota ajouté ici est contrôlé, compté
     * et affiché, jamais l'un sans l'autre.
     *
     * @return array<string, string>
     */
    private static function testQuotas(?string $normalizedEmail, string $ip, ?string $domain): array
    {
        return array_filter(['email' => $normalizedEmail, 'ip' => $ip, 'domain' => $domain],
            fn ($identifier) => (string) $identifier !== '');
    }

    /**
     * Refus du quota quotidien de création de tests, au format de la réponse JSON de POST /test, ou
     * null. `quota` dit lequel a refusé. Contrôlé avant la création et avant toute recherche MX ;
     * seule une création réussie consomme le quota (recordTest). Message dans la langue courante, sans
     * inviter à changer d'adresse (T-067).
     *
     * @return array{success:false, message:string, quota:string, rate_limit:array{allowed:false, remaining:0, limit:int}, error_code:string, is_rate_limited:true}|null
     */
    public static function testQuotaRefusal(?string $normalizedEmail, string $ip, ?string $domain = null): ?array
    {
        foreach (static::testQuotas($normalizedEmail, $ip, $domain) as $type => $identifier) {
            if (static::getRemaining($type, $identifier) === 0) {
                return [
                    'success' => false,
                    'message' => __("messages.verification.test_limit_{$type}"),
                    'quota' => $type,
                    'rate_limit' => ['allowed' => false, 'remaining' => 0, 'limit' => static::limitFor($type)],
                    'error_code' => 'RATE_LIMIT_EXCEEDED',
                    'is_rate_limited' => true,
                ];
            }
        }

        return null;
    }

    /** Compte un test créé sur chacun de ses quotas. */
    public static function recordTest(string $normalizedEmail, string $ip, ?string $domain = null): void
    {
        foreach (static::testQuotas($normalizedEmail, $ip, $domain) as $type => $identifier) {
            static::record($type, $identifier);
        }
    }

    /**
     * Le quota le plus serré pour la prochaine création (page « mes tests ») : le plus petit restant,
     * sa limite et sa remise à zéro (null tant que la fenêtre n'est pas ouverte). À égalité, le premier
     * de testQuotas.
     *
     * @return array{type:string, remaining:int, limit:int, resets_at:?Carbon}
     */
    public static function testQuotaStatus(?string $normalizedEmail, string $ip, ?string $domain = null): array
    {
        $status = null;
        foreach (static::testQuotas($normalizedEmail, $ip, $domain) as $type => $identifier) {
            $remaining = static::getRemaining($type, $identifier);
            if ($status === null || $remaining < $status['remaining']) {
                $status = ['type' => $type, 'identifier' => $identifier, 'remaining' => $remaining, 'limit' => static::limitFor($type)];
            }
        }

        // Remise à zéro lue pour le seul quota retenu (revue de dfec56b)
        if ($status !== null) {
            $status['resets_at'] = static::resetsAt($status['type'], $status['identifier']);
            unset($status['identifier']);
        }

        return $status ?? ['type' => 'ip', 'remaining' => static::limitFor('ip'), 'limit' => static::limitFor('ip'), 'resets_at' => null];
    }

    /** Fin de la fenêtre en cours, ou null s'il n'y en a pas. */
    public static function resetsAt(string $type, string $identifier): ?Carbon
    {
        $record = static::row($type, $identifier);

        return $record && $record->reset_at->isFuture() ? $record->reset_at : null;
    }

    /**
     * Message de refus si l'adresse ou l'IP a déjà demandé trop de codes « mes tests », sinon null.
     */
    public static function codeRequestRefusal(string $email, string $ip): ?string
    {
        foreach (['email' => $email, 'ip' => $ip] as $type => $identifier) {
            $record = static::where('type', $type)->where('identifier', $identifier)->first();
            if ($record && $record->reset_at->isFuture() && $record->attempts >= self::CODE_LIMITS[$type]) {
                return __("messages.verification.rate_limit_{$type}", [
                    // Fenêtre glissante de 24 h : date et fuseau, l'heure seule pouvait désigner le
                    // lendemain sans le dire (T-066)
                    'time' => $record->reset_at->copy()->setTimezone(config('app.timezone'))
                        ->locale(app()->getLocale())->isoFormat('D MMM, HH:mm')
                        .' ('.__('messages.verification.timezone_label').')',
                ]);
            }
        }

        return null;
    }

    /** Compte un code envoyé ; la fenêtre de 24 h part du premier code. */
    public static function recordCodeRequest(string $email, string $ip): void
    {
        foreach (['email' => $email, 'ip' => $ip] as $type => $identifier) {
            static::bump($type, $identifier, now()->addHours(self::CODE_WINDOW_HOURS));
        }
    }

    /**
     * +1 en une seule requête (INSERT … ON CONFLICT) : deux requêtes simultanées comptent deux, la
     * lecture puis l'écriture en perdaient une (T-062). Une fenêtre passée repart à 1. Décision : le
     * contrôle reste fait avant la création, des créations parallèles peuvent donc dépasser le quota
     * du nombre de requêtes simultanées, jamais l'effacer.
     */
    private static function bump(string $type, string $identifier, Carbon $resetAt): void
    {
        $now = now();
        DB::statement(
            'INSERT INTO verification_rate_limits (identifier, type, attempts, reset_at, created_at, updated_at)
             VALUES (?, ?, 1, ?, ?, ?)
             ON CONFLICT (identifier, type) DO UPDATE SET
               attempts = CASE WHEN verification_rate_limits.reset_at < ? THEN 1 ELSE verification_rate_limits.attempts + 1 END,
               reset_at = CASE WHEN verification_rate_limits.reset_at < ? THEN EXCLUDED.reset_at ELSE verification_rate_limits.reset_at END,
               updated_at = EXCLUDED.updated_at',
            [$identifier, $type, $resetAt, $now, $now, $now, $now]
        );
    }
}
