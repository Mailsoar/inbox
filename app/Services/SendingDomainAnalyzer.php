<?php

namespace App\Services;

use App\Models\Test;
use App\Services\DomainAuthentication\BimiAnalyzer;
use App\Services\DomainAuthentication\DkimAnalyzer;
use App\Services\DomainAuthentication\DmarcAnalyzer;
use App\Services\DomainAuthentication\DnsResolver;
use App\Services\DomainAuthentication\Finding;
use App\Services\DomainAuthentication\SpfAnalyzer;

/**
 * Diagnostic complet de l'authentification du domaine d'envoi d'un test.
 *
 * Le domaine et les sélecteurs DKIM se lisent dans les en-têtes du message
 * effectivement reçu : c'est la seule source fiable, aucune énumération n'étant
 * possible depuis le DNS.
 *
 * Chaque protocole est lu sur le domaine qu'il authentifie (T-037) : DMARC et BIMI sur le
 * domaine du From (celui que voit le destinataire), SPF sur le domaine du Return-Path (l'enveloppe),
 * DKIM sur les signatures présentes. Le domaine de signature d'un ESP (d=sendgrid.net) n'est
 * jamais pris pour le domaine de l'expéditeur.
 */
class SendingDomainAnalyzer
{
    /**
     * Résolveur partagé par les analyseurs d'UNE analyse. Le conteneur en construit un neuf à chaque
     * résolution de la classe (un par job) ; les tests passent le leur. Sans résolveur, un neuf par
     * analyse.
     */
    public function __construct(private ?DnsResolver $resolver = null) {}

    public function analyze(Test $test): array
    {
        // Certaines boîtes ne remontent qu'un extrait des en-têtes : on
        // privilégie un message signé, puis les en-têtes les plus complets.
        $result = $test->results
            ->sortByDesc(fn ($r) => [
                preg_match('/^DKIM-Signature:/mi', (string) $r->raw_headers),
                strlen((string) $r->raw_headers),
            ])
            ->first();

        if (! $result) {
            return ['domain' => null, 'analyzed_at' => now()->toIso8601String()];
        }

        $headers = (string) ($result->raw_headers ?? '');
        $signatures = $this->dkimSignatures($headers);

        $fromDomain = $this->domainOf($this->headerValue($headers, 'From') ?? $result->from_email)
            ?? $this->domainOf($result->from_email);
        // Sans From lisible, le domaine signataire reste la meilleure indication
        $domain = $fromDomain ?? $signatures[0]['d'] ?? null;

        if (! $domain) {
            return ['domain' => null, 'analyzed_at' => now()->toIso8601String()];
        }

        // SPF porte sur l'expéditeur d'enveloppe : Return-Path, sinon ce qu'en disent les verdicts du
        // récepteur (smtp.mailfrom, envelope-from) ; le From n'est qu'un dernier recours, signalé
        // (extrait d'en-têtes ou Return-Path <>, revue r12)
        $envelopeDomain = $this->domainOf($this->headerValue($headers, 'Return-Path'))
            ?? (preg_match('/smtp\.mailfrom=(?:[^\s;@]*@)?([A-Za-z0-9.-]+)/i', $headers, $m) ? strtolower(rtrim($m[1], '.')) : null)
            ?? $this->domainOf(preg_match('/envelope-from=["<]?([^\s;">]+)/i', $headers, $m) ? $m[1] : null);
        $spfDomain = $envelopeDomain ?? $domain;

        // Un résolveur partagé : les mêmes hôtes reviennent d'un analyseur à l'autre.
        $dns = $this->resolver ?? new DnsResolver;

        $spf = (new SpfAnalyzer($dns))->analyze($spfDomain) + ['domain' => $spfDomain];
        $dkim = (new DkimAnalyzer($dns))->analyze($domain, $signatures);
        $dmarc = (new DmarcAnalyzer($dns))->analyze($domain);
        $bimi = (new BimiAnalyzer($dns))->analyze($domain, $this->bimiSelector($headers), $dmarc);

        // Une requête DNS en échec n'établit pas l'absence d'un enregistrement
        if ($dns->failedLookups() !== []) {
            $spf = $this->unavailableIfFailed($spf, 'spf_missing', [$spfDomain], $dns);
            $dmarc = $this->unavailableIfFailed($dmarc, 'dmarc_missing',
                ['_dmarc.'.$domain, '_dmarc.'.DmarcAnalyzer::organizationalDomain($domain)], $dns);
            // Clé DKIM introuvable parce que la requête a échoué : pas une clé absente (revue r12)
            $keyHosts = collect($dkim['findings'] ?? [])->where('code', 'dkim_key_missing')
                ->map(fn ($f) => ($f['params']['selector'] ?? '').'._domainkey.'.($f['params']['domain'] ?? ''))->all();
            $dkim = $this->unavailableIfFailed($dkim, 'dkim_key_missing', $keyHosts, $dns);
        }

        return [
            'domain' => $domain,
            'from_domain' => $fromDomain,
            'spf_domain' => $spfDomain,
            'spf_domain_guessed' => $envelopeDomain === null,
            'dns_failures' => $dns->failedLookups(),
            'spf' => $spf,
            'dkim' => $dkim,
            'dmarc' => $dmarc,
            'bimi' => $bimi,
            'analyzed_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Toutes les signatures DKIM du message, dans l'ordre des en-têtes.
     *
     * @return array<int, array{d:?string, s:?string, a:?string}>
     */
    private function dkimSignatures(string $headers): array
    {
        if (! preg_match_all('/^DKIM-Signature:(.*?)(?=\r?\n[A-Za-z-]+:|\z)/ims', $headers, $matches)) {
            return [];
        }

        $signatures = [];

        foreach ($matches[1] as $raw) {
            $flat = trim(preg_replace('/\s+/', ' ', $raw));

            $signatures[] = [
                'd' => $this->capture($flat, '/\bd=([^;\s]+)/'),
                's' => $this->capture($flat, '/\bs=([^;\s]+)/'),
                'a' => $this->capture($flat, '/\ba=([^;\s]+)/'),
            ];
        }

        return $signatures;
    }

    /** Remplace « enregistrement absent » par « DNS injoignable » quand la requête a échoué. */
    private function unavailableIfFailed(array $mechanism, string $missingCode, array $hosts, DnsResolver $dns): array
    {
        $hosts = array_map(fn ($host) => rtrim(strtolower((string) $host), '.'), $hosts);
        if (array_intersect($hosts, $dns->failedLookups()) === []) {
            return $mechanism;
        }

        $mechanism['findings'] = array_map(function (array $finding) use ($missingCode) {
            return ($finding['code'] ?? null) === $missingCode
                ? Finding::warning('dns_unavailable', $finding['params'] ?? [])->toArray()
                : $finding;
        }, $mechanism['findings'] ?? []);
        $mechanism['dns_unavailable'] = true;

        return $mechanism;
    }

    /** Valeur du premier en-tête de ce nom (lignes de continuation repliées), ou null. */
    private function headerValue(string $headers, string $name): ?string
    {
        if (! preg_match('/^'.preg_quote($name, '/').':(.*(?:\r?\n[ \t].*)*)/mi', $headers, $m)) {
            return null;
        }

        return trim(preg_replace('/\s+/', ' ', $m[1]));
    }

    /** Sélecteur BIMI annoncé par le message, sinon « default ». */
    private function bimiSelector(string $headers): ?string
    {
        if (! preg_match('/^BIMI-Selector:(.*?)$/im', $headers, $m)) {
            return null;
        }

        return $this->capture(trim($m[1]), '/\bs=([^;\s]+)/');
    }

    private function capture(string $subject, string $pattern): ?string
    {
        return preg_match($pattern, $subject, $m) ? strtolower(trim($m[1])) : null;
    }

    private function domainOf(?string $email): ?string
    {
        // L'expéditeur peut arriver sous la forme « Nom <adresse> »
        if (! $email || ! preg_match('/@([A-Za-z0-9.-]+)/', (string) strrchr($email, '@'), $m)) {
            return null;
        }

        return strtolower(rtrim($m[1], '.'));
    }
}
