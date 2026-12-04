<?php

namespace App\Models;

use App\Services\MxDetectionService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\IpUtils;

class FilterRule extends Model
{
    protected $fillable = [
        'type',
        'value',
        'action',
        'is_active',
        'description',
        'options',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'options' => 'array',
    ];

    /**
     * Types de règles disponibles
     */
    const TYPE_IP = 'ip';

    const TYPE_DOMAIN = 'domain';

    const TYPE_MX = 'mx';

    const TYPE_EMAIL_PATTERN = 'email_pattern';

    /**
     * Actions disponibles
     */
    const ACTION_BLOCK = 'block';

    const ACTION_ALLOW = 'allow';

    /** @var (\Closure(string): array<int, string>)|null résolveur MX des tests, sans réseau */
    public static ?\Closure $mxResolver = null;

    /**
     * Scope pour les règles actives
     */
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /**
     * Scope par type
     */
    public function scopeOfType($query, $type)
    {
        return $query->where('type', $type);
    }

    /**
     * Une IP est bloquée si une règle block la couvre et qu'aucune règle allow ne la couvre.
     * Formes acceptées : adresse exacte, jokers (`10.*.*.*`), CIDR IPv4/IPv6 (T-039).
     */
    public static function isIpBlocked($ip)
    {
        $ip = trim((string) $ip);

        return self::decide(self::TYPE_IP, fn (string $value) => self::ipMatches($ip, $value));
    }

    /**
     * Un domaine est bloqué si une règle block le couvre et qu'aucune règle allow ne le couvre.
     * `x.com` couvre x.com et ses sous-domaines, jamais `mail.com` pour gmail.com (frontière de
     * point) ; `*.x.com` couvre aussi l'apex ; casse ignorée (T-039).
     */
    public static function isDomainBlocked($domain)
    {
        $domain = rtrim(strtolower(trim((string) $domain)), '.');

        return self::decide(self::TYPE_DOMAIN, fn (string $value) => self::domainMatches($domain, $value));
    }

    /**
     * Un domaine est bloqué par ses serveurs MX (jetables hébergés sous un domaine neuf) si une
     * règle MX block couvre l'un d'eux et qu'aucune règle MX allow ne le couvre. La résolution n'a
     * lieu que s'il existe une règle MX active ; un échec DNS ne bloque pas (T-064). Une règle allow
     * ne lève qu'un blocage de son propre type : un domaine autorisé reste bloqué par son MX.
     */
    public static function isMxBlocked(string $domain): bool
    {
        if (self::activeRules(self::TYPE_MX) === []) {
            return false;
        }
        $resolve = self::$mxResolver ?? fn (string $d) => MxDetectionService::hosts($d);
        $hosts = array_map(fn ($h) => rtrim(strtolower((string) $h), '.'), $resolve($domain));
        if ($hosts === []) {
            return false;
        }

        return self::decide(self::TYPE_MX, fn (string $value) => collect($hosts)->contains(fn ($host) => self::domainMatches($host, $value)));
    }

    private static function decide(string $type, \Closure $matches): bool
    {
        $rules = self::activeRules($type);
        $hit = fn (string $action) => collect($rules)->contains(fn ($rule) => $rule['action'] === $action && $matches($rule['value']));

        return $hit(self::ACTION_BLOCK) && ! $hit(self::ACTION_ALLOW);
    }

    /** @return array<int, array{value: string, action: string}> */
    private static function activeRules(string $type): array
    {
        return Cache::remember("filter_rules_{$type}", 300, fn () => self::active()->ofType($type)
            ->get(['value', 'action'])
            ->map(fn ($rule) => ['value' => (string) $rule->value, 'action' => (string) $rule->action])
            ->all());
    }

    public static function domainMatches(string $domain, string $rule): bool
    {
        $base = rtrim(strtolower(trim($rule)), '.');
        if (str_starts_with($base, '*.')) {
            $base = substr($base, 2);
        }

        return $base !== '' && ($domain === $base || str_ends_with($domain, '.'.$base));
    }

    public static function ipMatches(string $ip, string $rule): bool
    {
        $rule = trim($rule);
        if (! filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }
        if (str_contains($rule, '/')) {
            return IpUtils::checkIp($ip, $rule);
        }
        if (str_contains($rule, '*')) {
            $pattern = '/^'.str_replace('\*', '[0-9a-f]+', preg_quote($rule, '/')).'$/i';

            return (bool) preg_match($pattern, $ip);
        }

        // Comparaison binaire : une adresse IPv6 écrite sous une autre forme reste la même (revue r13)
        return filter_var($rule, FILTER_VALIDATE_IP) ? IpUtils::checkIp($ip, $rule) : false;
    }

    /**
     * Obtenir les options de normalisation
     */
    public static function getNormalizationOptions()
    {
        return Cache::remember('filter_normalization_options', 3600, function () {
            $rule = self::active()
                ->ofType(self::TYPE_EMAIL_PATTERN)
                ->where('value', 'normalization_settings')
                ->first();

            return $rule ? $rule->options : [
                'normalize_gmail_dots' => true,
                'normalize_plus_aliases' => true,
                'gmail_domains' => ['gmail.com', 'googlemail.com'],
                'outlook_domains' => ['outlook.com', 'hotmail.com', 'live.com', 'msn.com'],
            ];
        });
    }

    /**
     * Clear cache when model is saved
     */
    protected static function booted()
    {
        // Seuls les caches des règles : vider tout le cache effaçait aussi les autres (T-049)
        $forget = function () {
            foreach ([self::TYPE_IP, self::TYPE_DOMAIN, self::TYPE_MX, self::TYPE_EMAIL_PATTERN] as $type) {
                Cache::forget("filter_rules_{$type}");
            }
            Cache::forget('filter_normalization_options');
        };

        static::saved($forget);
        static::deleted($forget);
    }
}
