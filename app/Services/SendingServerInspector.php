<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

/**
 * Serveur d'envoi d'un email reçu, lu dans ses en-têtes : IP publique, nom d'hôte, et DNS inverse
 * confirmé (le PTR de l'IP pointe vers un nom qui résout vers cette même IP). Seul l'orchestrateur
 * supprimé remplissait ces colonnes ; le relevé vivant les écrit désormais (T-054).
 *
 * L'IP est celle que le récepteur a vue (revue r19) : champ qu'il ajoute lui-même, le plus haut
 * (`client-ip=` de Received-SPF, `sender IP is` de Microsoft, `smtp.remote-ip=`), IPv4 ou IPv6 ; à
 * défaut, le premier saut Received à IP publique. Le nom d'hôte est celui de ce même saut, ou le
 * PTR confirmé : jamais le poste qui a soumis le message, plus bas dans la chaîne.
 */
class SendingServerInspector
{
    /**
     * Résolveur DNS des tests (sans réseau) : fn (string $host, int $type): array|false, false =
     * requête en échec.
     */
    public static ?\Closure $resolver = null;

    private const IP = '([0-9]{1,3}(?:\.[0-9]{1,3}){3}|[0-9a-f]{0,4}(?::[0-9a-f]{0,4}){2,7})';

    /** @return array{sending_ip: ?string, sending_hostname: ?string, reverse_dns_valid: ?bool} */
    public static function inspect(string $headers): array
    {
        $unfolded = (string) preg_replace('/\r?\n[ \t]+/', ' ', $headers);
        $ip = self::senderIp($unfolded);
        [$valid, $ptrName] = $ip ? self::reverseDns($ip) : [null, null];

        return [
            'sending_ip' => $ip,
            'sending_hostname' => $ptrName ?? ($ip ? self::heloName($unfolded, $ip) : null),
            'reverse_dns_valid' => $valid,
        ];
    }

    /**
     * En-têtes ajoutés par le récepteur : tout ce qui précède le saut d'entrée (la ligne Received
     * qui porte l'IP d'envoi), ce saut compris. Les en-têtes de l'expéditeur, plus bas (ses propres
     * filtres sortants), ne sont pas attribués à la boîte de test (revue r19).
     */
    public static function receiverBlock(string $headers): string
    {
        $unfolded = (string) preg_replace('/\r?\n[ \t]+/', ' ', $headers);
        $ip = self::senderIp($unfolded);
        if ($ip && preg_match('/^Received:[^\n]*(?:[\[( ]|\[IPv6:)'.preg_quote($ip, '/').'[\]) ][^\n]*$/mi', $unfolded, $m, PREG_OFFSET_CAPTURE)) {
            return substr($unfolded, 0, $m[0][1] + strlen($m[0][0]));
        }

        return $unfolded;
    }

    private static function senderIp(string $unfolded): ?string
    {
        // Le plus haut d'abord : le récepteur ajoute ses champs au-dessus de ceux de l'expéditeur
        $fields = '/^(?:Received-SPF|Authentication-Results):[^\n]*?(?:client-ip=|sender IP is |smtp\.remote-ip=)'.self::IP.'/mi';
        if (preg_match_all($fields, $unfolded, $m, PREG_SET_ORDER)) {
            foreach ($m as $match) {
                if (self::isPublic($match[1])) {
                    return strtolower($match[1]);
                }
            }
        }

        if (preg_match_all('/^Received:\s*from\s[^\n]*?\[(?:IPv6:)?'.self::IP.'\]/mi', $unfolded, $m)) {
            foreach ($m[1] as $ip) {
                if (self::isPublic($ip)) {
                    return strtolower($ip);
                }
            }
        }

        return null;
    }

    private static function isPublic(string $ip): bool
    {
        return (bool) filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    }

    /** Nom annoncé (HELO) dans le saut Received qui porte l'IP. */
    private static function heloName(string $unfolded, string $ip): ?string
    {
        return preg_match('/^Received:\s*from\s+([A-Za-z0-9.-]+\.[A-Za-z]{2,})[^\n]*(?:[\[( ]|\[IPv6:)'.preg_quote($ip, '/').'[\]) ]/mi', $unfolded, $m)
            ? strtolower(rtrim($m[1], '.')) : null;
    }

    /**
     * true : DNS inverse confirmé ; false : pas de PTR, ou aucun nom du PTR ne revient vers l'IP ;
     * null : non vérifiable (requête en échec), le contrôle n'entre alors pas dans la note.
     */
    public static function forwardConfirmed(string $ip): ?bool
    {
        return self::reverseDns($ip)[0];
    }

    /**
     * Mémorisé une heure par IP : chaque boîte de test reçoit le même envoi (revue r19).
     *
     * @return array{0: ?bool, 1: ?string} verdict et nom PTR confirmé
     */
    private static function reverseDns(string $ip): array
    {
        // Un échec DNS (verdict null) n'est pas mémorisé : l'email suivant réessaie (revue r20)
        $cached = Cache::get('rdns:'.$ip);
        if (is_array($cached)) {
            return $cached;
        }
        $result = self::lookUpReverse($ip);
        if ($result[0] !== null) {
            Cache::put('rdns:'.$ip, $result, 3600);
        }

        return $result;
    }

    private static function lookUpReverse(string $ip): array
    {
        $v6 = (bool) filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6);
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return [null, null];
        }
        $arpa = $v6
            ? implode('.', array_reverse(str_split(bin2hex($packed)))).'.ip6.arpa'
            : implode('.', array_reverse(explode('.', $ip))).'.in-addr.arpa';

        $ptr = self::lookup($arpa, DNS_PTR);
        if ($ptr === false) {
            return [null, null];
        }
        $names = array_values(array_filter(array_map(fn ($record) => $record['target'] ?? null, $ptr)));
        if ($names === []) {
            return [false, null];
        }

        foreach (array_slice($names, 0, 3) as $name) {
            $addresses = self::lookup($name, $v6 ? DNS_AAAA : DNS_A);
            if ($addresses === false) {
                return [null, null];
            }
            $found = collect($addresses)->contains(fn ($record) => @inet_pton((string) ($record[$v6 ? 'ipv6' : 'ip'] ?? '')) === $packed);
            if ($found) {
                return [true, strtolower(rtrim($name, '.'))];
            }
        }

        return [false, null];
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
