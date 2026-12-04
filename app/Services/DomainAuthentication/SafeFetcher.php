<?php

namespace App\Services\DomainAuthentication;

use Closure;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Récupère une URL fournie par un tiers (les URL BIMI l= et a= viennent d'un DNS que le testeur
 * contrôle) sans en faire une sonde vers le réseau interne (T-011) :
 * - https sur le port 443 uniquement, sans identifiants, sans IP littérale ;
 * - chaque adresse du nom doit être publique (ni privée, ni réservée, ni loopback, ni link-local) ;
 * - la connexion est épinglée sur l'adresse vérifiée (CURLOPT_RESOLVE) : pas de seconde
 *   résolution qu'un DNS malveillant pourrait faire pointer ailleurs ;
 * - aucune redirection suivie ;
 * - le corps est lu en flux et coupé au plafond, jamais téléchargé en entier.
 */
class SafeFetcher
{
    private const TIMEOUT = 5;

    private const CHUNK = 8192;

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
                    'stream' => true,
                    'curl' => [CURLOPT_RESOLVE => ["{$host}:443:{$ip}"]],
                ])
                ->get($url);

            if ($response->status() !== 200) {
                return null;
            }

            $contentType = $response->header('Content-Type') ?: null;
            $stream = $response->toPsrResponse()->getBody();
            $body = '';
            while (! $stream->eof() && strlen($body) < $maxBytes) {
                $body .= $stream->read(min(self::CHUNK, $maxBytes - strlen($body)));
            }
            $stream->close();

            return $body;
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
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return null;
            }
        }

        // IPv4 d'abord : CURLOPT_RESOLVE attend une IPv6 entre crochets
        $v4 = array_values(array_filter($ips, fn ($ip) => filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)));

        return $v4[0] ?? '['.$ips[0].']';
    }
}
