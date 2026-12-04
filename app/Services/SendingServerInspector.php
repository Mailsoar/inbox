<?php

namespace App\Services;

/**
 * Serveur d'envoi d'un email reçu, lu dans ses en-têtes : IP publique, nom d'hôte, et DNS inverse
 * confirmé (le PTR de l'IP pointe vers un nom qui résout vers cette même IP). Seul l'orchestrateur
 * supprimé remplissait ces colonnes ; le relevé vivant les écrit désormais (T-054).
 */
class SendingServerInspector
{
    /**
     * Résolveur DNS des tests (sans réseau) : fn (string $host, int $type): array|false, false =
     * requête en échec.
     */
    public static ?\Closure $resolver = null;

    /** @return array{sending_ip: ?string, sending_hostname: ?string, reverse_dns_valid: ?bool} */
    public static function inspect(string $headers): array
    {
        $parser = new EmailAuthenticationParser;
        $ip = $headers !== '' ? $parser->extractSendingIP($headers) : null;

        return [
            'sending_ip' => $ip,
            'sending_hostname' => $headers !== '' ? $parser->extractHostname($headers) : null,
            'reverse_dns_valid' => $ip ? self::forwardConfirmed($ip) : null,
        ];
    }

    /**
     * true : DNS inverse confirmé ; false : pas de PTR, ou aucun nom du PTR ne revient vers l'IP ;
     * null : non vérifiable (IPv6, requête en échec), le contrôle n'entre alors pas dans la note.
     */
    public static function forwardConfirmed(string $ip): ?bool
    {
        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return null;
        }

        $ptr = self::lookup(implode('.', array_reverse(explode('.', $ip))).'.in-addr.arpa', DNS_PTR);
        if ($ptr === false) {
            return null;
        }
        $names = array_values(array_filter(array_map(fn ($record) => $record['target'] ?? null, $ptr)));
        if ($names === []) {
            return false;
        }

        foreach (array_slice($names, 0, 3) as $name) {
            $addresses = self::lookup($name, DNS_A);
            if ($addresses === false) {
                return null;
            }
            if (collect($addresses)->contains(fn ($record) => ($record['ip'] ?? null) === $ip)) {
                return true;
            }
        }

        return false;
    }

    private static function lookup(string $host, int $type): array|false
    {
        if (self::$resolver) {
            return (self::$resolver)($host, $type);
        }

        try {
            return @dns_get_record($host, $type);
        } catch (\Throwable) {
            return false;
        }
    }
}
