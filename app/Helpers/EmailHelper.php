<?php

namespace App\Helpers;

use App\Models\EmailProvider;
use App\Models\FilterRule;
use App\Services\DomainAuthentication\DmarcAnalyzer;
use Illuminate\Support\Facades\Cache;

class EmailHelper
{
    /**
     * Normalise un email en utilisant les règles dynamiques
     */
    public static function normalize(string $email): string
    {
        $email = strtolower(trim($email));

        // Séparer l'email en parties
        $parts = explode('@', $email);
        if (count($parts) !== 2) {
            return $email;
        }

        [$localPart, $domain] = $parts;

        // Récupérer les options de normalisation depuis la base de données
        $options = FilterRule::getNormalizationOptions();

        // Gérer les alias avec + si activé
        if ($options['normalize_plus_aliases'] ?? true) {
            if (($plusPos = strpos($localPart, '+')) !== false) {
                $localPart = substr($localPart, 0, $plusPos);
            }
        }

        // Gérer les domaines Gmail
        $gmailDomains = $options['gmail_domains'] ?? ['gmail.com', 'googlemail.com'];
        if (in_array($domain, $gmailDomains)) {
            // Supprimer les points si activé
            if ($options['normalize_gmail_dots'] ?? true) {
                $localPart = str_replace('.', '', $localPart);
            }
        }

        return $localPart.'@'.$domain;
    }

    /**
     * Domaine d'une adresse, en minuscules, sans point final ; '' sans @. Seule extraction du
     * domaine d'une adresse visiteur : blocage, validation du formulaire (MxDetectionService),
     * détection du fournisseur, exclusion des alertes, outil de test des règles, journaux (T-067).
     * Lue aussi pour les boîtes du panel, à travers MxDetectionService (recommandation du type de
     * compte et des antispams à la création d'une boîte, EmailAccountController) : un changement fait
     * pour les visiteurs les touche aussi. Les admins et les en-têtes From ont leurs propres lectures.
     */
    public static function domainOf(string $email): string
    {
        // Domaine après le DERNIER @ : une partie locale entre guillemets peut contenir un @
        // (« "a@b"@yopmail.com »), revue r13
        return rtrim(strtolower(trim(substr((string) strrchr($email, '@'), 1))), '.');
    }

    /**
     * Domaine professionnel d'une adresse, unité du quota par domaine et du regroupement HubSpot
     * (T-067) : le domaine enregistrable (DmarcAnalyzer::organizationalDomain, Public Suffix List),
     * donc a@acme.com et b@mail.acme.com donnent acme.com. Null pour une adresse illisible, ou si le
     * domaine brut ou enregistrable est un webmail ou un tenant partagé (webmailDomains). Un domaine
     * qui est lui-même un suffixe public (co.uk) compte pour lui-même : jamais d'échec silencieux.
     * Aucune résolution DNS : appelé avant les quotas, avant toute recherche MX.
     */
    public static function businessDomain(string $email): ?string
    {
        $domain = self::domainOf($email);
        if (! str_contains($domain, '.')) {
            return null;
        }

        $registrable = DmarcAnalyzer::organizationalDomain($domain) ?: $domain;
        $webmails = self::webmailDomains();

        return isset($webmails[$domain]) || isset($webmails[$registrable]) ? null : $registrable;
    }

    /**
     * Webmails et tenants partagés, en clés : les domaines des lignes b2c d'email_providers (quel que
     * soit leur état : le type décide, pas l'activation), gardés sous la version du cache des
     * fournisseurs (une modification dans l'admin se voit aussitôt), plus mailsoar.free_email_domains
     * et la variable FREE_EMAIL_DOMAINS (mailsoar.free_email_domains_extra).
     *
     * @return array<string, true>
     */
    public static function webmailDomains(): array
    {
        $providers = Cache::remember('webmail_domains:'.EmailProvider::cacheVersion(), 6 * 3600,
            fn () => EmailProvider::where('provider_type', 'b2c')->get(['domains'])
                // Le cast donne un tableau ; une chaîne n'arrive que d'une valeur encodée deux fois
                ->flatMap(fn (EmailProvider $provider) => is_string($provider->domains)
                    ? (json_decode($provider->domains, true) ?: []) : ($provider->domains ?? []))
                ->values()->all());

        $domains = array_merge($providers, (array) config('mailsoar.free_email_domains', []),
            explode(',', (string) config('mailsoar.free_email_domains_extra', '')));

        return array_fill_keys(array_filter(array_map(fn ($domain) => rtrim(strtolower(trim((string) $domain)), '.'), $domains)), true);
    }

    /**
     * Vérifie si un email est bloqué
     */
    public static function isBlocked(string $email): bool
    {
        $domain = self::domainOf($email);

        return FilterRule::isDomainBlocked($domain) || FilterRule::isMxBlocked($domain);
    }

    /**
     * Vérifie si une IP est bloquée
     */
    public static function isIpBlocked(string $ip): bool
    {
        return FilterRule::isIpBlocked($ip);
    }

    /**
     * Vérifie si deux emails sont équivalents (même email normalisé)
     */
    public static function areEquivalent(string $email1, string $email2): bool
    {
        return self::normalize($email1) === self::normalize($email2);
    }

    /**
     * Détecte le fournisseur d'email basé sur le domaine et les MX records
     */
    public static function detectProviderFromEmail(string $email): ?string
    {
        $domain = self::domainOf($email);
        if (! $domain) {
            return null;
        }

        // Appelé pour chaque boîte à chaque poll de la page publique : le résultat par domaine est
        // gardé 6 h (une résolution MX par domaine), invalidé quand un fournisseur change (T-048).
        // '' marque « aucun fournisseur » : gardé 10 min seulement, une panne DNS passagère ne
        // fige pas un mauvais libellé pour 6 h (revue r14).
        $key = 'provider_detect:'.EmailProvider::cacheVersion().':'.md5($domain);
        // Pas de mémo statique : dans le démon il survivrait aux durées du cache (revue r14)
        $detected = Cache::get($key) ?? tap(self::detectProvider($domain) ?? '',
            fn (string $found) => Cache::put($key, $found, $found === '' ? 600 : 6 * 3600));

        return $detected === '' ? null : $detected;
    }

    private static function detectProvider(string $domain): ?string
    {
        // Chercher d'abord par domaine exact dans la base
        $providers = EmailProvider::where('is_active', true)
            ->orderBy('detection_priority', 'asc')
            ->get();

        foreach ($providers as $provider) {
            if ($provider->domains) {
                $domains = is_string($provider->domains) ? json_decode($provider->domains, true) : $provider->domains;
                if (is_array($domains) && in_array($domain, $domains)) {
                    return $provider->display_name;
                }
            }
        }

        // Si pas trouvé par domaine, chercher par MX records
        $mxHosts = self::getMXRecords($domain);
        if (! empty($mxHosts)) {
            foreach ($providers as $provider) {
                if ($provider->mx_patterns) {
                    $patterns = is_string($provider->mx_patterns) ? json_decode($provider->mx_patterns, true) : $provider->mx_patterns;
                    if (is_array($patterns)) {
                        foreach ($patterns as $pattern) {
                            foreach ($mxHosts as $mxHost) {
                                // Vérifier si le pattern matche le MX host
                                if (stripos($mxHost, $pattern) !== false) {
                                    return $provider->display_name;
                                }
                            }
                        }
                    }
                }
            }
        }

        return null;
    }

    /**
     * Récupère les enregistrements MX d'un domaine
     */
    public static function getMXRecords(string $domain): array
    {
        $mxHosts = [];

        try {
            // Utiliser getmxrr pour récupérer les MX records
            $mxRecords = [];
            $weights = [];

            if (getmxrr($domain, $mxRecords, $weights)) {
                // Combiner et trier par priorité
                $combined = array_combine($mxRecords, $weights);
                asort($combined);
                $mxHosts = array_keys($combined);
            }
        } catch (\Exception $e) {
            // En cas d'erreur, essayer avec dns_get_record
            try {
                $records = dns_get_record($domain, DNS_MX);
                if ($records) {
                    // Trier par priorité
                    usort($records, function ($a, $b) {
                        return ($a['pri'] ?? 0) <=> ($b['pri'] ?? 0);
                    });

                    foreach ($records as $record) {
                        if (isset($record['target'])) {
                            $mxHosts[] = $record['target'];
                        }
                    }
                }
            } catch (\Exception $e2) {
                // Ignorer les erreurs DNS
            }
        }

        return $mxHosts;
    }
}
