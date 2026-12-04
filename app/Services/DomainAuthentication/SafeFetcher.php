<?php

namespace App\Services\DomainAuthentication;

use Closure;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Récupère une URL fournie par un tiers (les URL BIMI l= et a= viennent d'un DNS que le testeur
 * contrôle) sans en faire une sonde vers le réseau interne (T-011) :
 * - https sur le port 443 uniquement, sans identifiants, sans IP littérale ;
 * - chaque adresse du nom doit être publique (ni privée, ni réservée, ni loopback, ni link-local) ;
 * - la connexion est épinglée sur l'adresse vérifiée (CURLOPT_RESOLVE) : pas de seconde
 *   résolution qu'un DNS malveillant pourrait faire pointer ailleurs ;
 * - aucune redirection suivie ;
 * - un corps qui dépasse le plafond interrompt le transfert (pas de téléchargement sans fin).
 * Pas d'option `stream` : elle fait passer Guzzle par son gestionnaire de flux, qui ignore
 * CURLOPT_RESOLVE, et la connexion n'était plus épinglée (revue de 088c479).
 */
class SafeFetcher
{
    private const TIMEOUT = 5;

    /** Marge au-delà du plafond avant d'interrompre : le corps est ensuite coupé au plafond. */
    private const SLACK = 8192;

    /** Plages que FILTER_FLAG_NO_PRIV/RES_RANGE laissent passer (revue de 088c479). */
    private const EXTRA_BLOCKED = ['100.64.0.0/10', '198.18.0.0/15', '2001:db8::/32', '64:ff9b::/96'];

    /** @var Closure(string): array<int, string> */
    private Closure $resolver;

    public function __construct(?Closure $resolver = null)
    {
        $this->resolver = $resolver ?? static function (string $host): array {
            $ips = [];
            foreach ([DNS_A, DNS_AAAA] as $type) {
                foreach (@dns_get_record($host, $type) ?: [] as $record) {
                    $ips[] = $record['ip'] ?? $record['ipv6'] ?? null;
                }
            }

            return array_values(array_filter($ips));
        };
    }

    public function fetch(string $url, int $maxBytes, ?string &$contentType = null): ?string
    {
        $contentType = null;
        $ip = $this->publicTarget($url);
        if ($ip === null) {
            return null;
        }

        $host = parse_url($url, PHP_URL_HOST);

        try {
            $response = Http::timeout(self::TIMEOUT)
                ->connectTimeout(self::TIMEOUT)
                ->withOptions([
                    'allow_redirects' => false,
                    'curl' => [
                        CURLOPT_RESOLVE => ["{$host}:443:{$ip}"],
                        // Interrompt curl dès que le plafond est dépassé, annoncé ou reçu. Lever une
                        // exception dans l'option progress de Guzzle n'arrête pas le transfert
                        // (revue de 23482a9, mesuré : 400 Mo reçus avant l'erreur)
                        CURLOPT_NOPROGRESS => false,
                        CURLOPT_XFERINFOFUNCTION => function ($ch, $total, $received) use ($maxBytes) {
                            return ($total > $maxBytes + self::SLACK || $received > $maxBytes + self::SLACK) ? 1 : 0;
                        },
                    ],
                ])
                ->get($url);

            if ($response->status() !== 200) {
                return null;
            }

            $contentType = $response->header('Content-Type') ?: null;

            return substr($response->body(), 0, $maxBytes);
        } catch (\Throwable $e) {
            Log::debug('[SafeFetcher] fetch failed', ['host' => $host, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /** L'adresse publique sur laquelle épingler la connexion, ou null si l'URL est refusée. */
    private function publicTarget(string $url): ?string
    {
        $parts = parse_url($url);
        if ($parts === false
            || strtolower($parts['scheme'] ?? '') !== 'https'
            || isset($parts['user']) || isset($parts['pass'])
            || (isset($parts['port']) && (int) $parts['port'] !== 443)
            || empty($parts['host'])) {
            return null;
        }

        $host = trim($parts['host'], '[]');
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return null;
        }

        $ips = ($this->resolver)($host);
        if ($ips === []) {
            return null;
        }

        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)
                || IpUtils::checkIp($ip, self::EXTRA_BLOCKED)) {
                return null;
            }
        }

        // IPv4 d'abord : CURLOPT_RESOLVE attend une IPv6 entre crochets
        $v4 = array_values(array_filter($ips, fn ($ip) => filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)));

        return $v4[0] ?? '['.$ips[0].']';
    }
}
