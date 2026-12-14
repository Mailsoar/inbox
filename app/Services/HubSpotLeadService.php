<?php

namespace App\Services;

use App\Models\MarketingConsent;
use App\Models\Test;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * Crée ou met à jour dans HubSpot la fiche d'un visiteur dont le test a déclenché une alerte spam :
 * une fiche par domaine professionnel, une par adresse pour un webmail (T-067).
 *
 * - Le testeur a sa fiche : elle reçoit tout, propriétés du test et de la personne.
 * - Sinon, un collègue du domaine en a une (SpamAlertService passe son id) : elle ne reçoit que les
 *   chiffres du test (taux, score, domaine d'envoi, date, compteur d'alertes rattachées), jamais les
 *   liens, la langue, le consentement, la base légale, le cycle de vie, le propriétaire ni l'adresse
 *   du testeur. Aucune fiche n'est créée, donc aucun workflow HubSpot n'est relancé.
 * - Sinon, une fiche est créée pour le testeur.
 *
 * Les chiffres du groupe « MailSoar Inbox Test » reflètent le dernier test en alerte rattaché à la
 * fiche ; sur une fiche de domaine, ses liens (rapport, admin) et sa langue restent ceux du dernier
 * test en alerte de la personne de la fiche. Le reste de la fiche n'est rempli que s'il est vide, pour ne jamais
 * défaire ce que l'équipe commerciale a déjà qualifié. Détail et libellés : docs/HUBSPOT.md.
 */
class HubSpotLeadService
{
    private const BASE = 'https://api.hubapi.com/crm/v3/objects/contacts';

    private const CONSENT = 'Freely given consent from contact';

    private const LEGITIMATE_INTEREST = 'Legitimate interest – prospect/lead';

    private const READ = [
        'source', 'lead_source__drilldown_contact_level', 'hubspot_owner_id',
        'lifecyclestage', 'hs_lead_status', 'hs_legal_basis',
        'mailsoar_marketing_consent', 'mailsoar_marketing_consent_at',
        'mailsoar_test_alert_count', 'hs_language',
    ];

    public function isConfigured(): bool
    {
        return (bool) config('services.hubspot.access_token');
    }

    /**
     * @param  array{spam_rate:int, score:?int}  $stats
     * @param  ?string  $domainContactId  fiche du domaine professionnel déjà connue, essayée si le
     *                                    testeur n'a pas la sienne
     * @return array{id:string, owner:?string, created:bool, domain:bool} Fiche synchronisée, nom de son
     *                                                                    propriétaire quand c'est l'un de ceux qu'on attribue, et si c'est celle du domaine
     */
    public function syncSpamLead(Test $test, array $stats, ?string $domainContactId = null, bool $retried = false): array
    {
        $existing = $this->find($test->visitor_email);
        $current = $existing['properties'] ?? [];

        if ($existing) {
            $properties = $this->properties($test, $stats, $current);
            $this->client()->patch(self::BASE.'/'.$existing['id'], ['properties' => $properties])->throw();

            return ['id' => (string) $existing['id'], 'owner' => $this->ownerName($properties['hubspot_owner_id'] ?? $current['hubspot_owner_id'] ?? null),
                'created' => false, 'domain' => false];
        }

        if ($domainContactId !== null && ($domain = $this->updateDomainContact($domainContactId, $test, $stats)) !== null) {
            return ['id' => $domainContactId, 'owner' => $domain['owner'], 'created' => false, 'domain' => true];
        }

        $properties = $this->properties($test, $stats, []);
        $response = $this->client()->post(self::BASE, [
            'properties' => ['email' => $test->visitor_email] + $properties,
        ]);

        // Créé entre-temps par un autre processus : on met à jour la fiche.
        if ($response->status() === 409 && ! $retried) {
            return $this->syncSpamLead($test, $stats, null, true);
        }

        return ['id' => (string) $response->throw()->json('id'), 'owner' => $this->ownerName($properties['hubspot_owner_id'] ?? null),
            'created' => true, 'domain' => false];
    }

    /**
     * Chiffres du test sur la fiche d'un collègue du domaine ; null si elle n'existe plus (404), pour
     * qu'une fiche soit créée à la place. Toute autre erreur (429 compris) lève une exception.
     *
     * @return array{owner:?string}|null
     */
    private function updateDomainContact(string $contactId, Test $test, array $stats): ?array
    {
        $contact = $this->find($contactId, byEmail: false);
        if (! $contact) {
            return null;
        }

        $response = $this->client()->patch(self::BASE.'/'.rawurlencode($contactId), [
            'properties' => $this->testProperties($test, $stats, $contact['properties'] ?? []),
        ]);
        if ($response->status() === 404) {
            return null;
        }
        $response->throw();

        return ['owner' => $this->ownerName($contact['properties']['hubspot_owner_id'] ?? null)];
    }

    /** Propriétaire attribué selon la langue du test : français → Pierre, sinon Larry. */
    private function ownerFor(Test $test): array
    {
        $owners = config('services.hubspot.lead_owners');

        return $owners[$this->languageOf($test)] ?? $owners['en'];
    }

    private function ownerName(?string $ownerId): ?string
    {
        // Sans propriétaire (ids absents hors production), aucun nom : firstWhere(null) rendait le premier
        return $ownerId === null || $ownerId === '' ? null
            : collect(config('services.hubspot.lead_owners'))->firstWhere('id', $ownerId)['name'] ?? null;
    }

    private function languageOf(Test $test): string
    {
        return $test->language === 'fr' ? 'fr' : 'en';
    }

    /** Lien vers la fiche, ou null sans portail configuré (hors production sans clé, revue r20). */
    public function contactUrl(string $contactId): ?string
    {
        if (! config('services.hubspot.portal_id')) {
            return null;
        }

        return sprintf(
            'https://%s/contacts/%s/record/0-1/%s',
            config('services.hubspot.ui_domain'),
            config('services.hubspot.portal_id'),
            $contactId
        );
    }

    /**
     * Chiffres du dernier test en alerte, seules propriétés écrites sur la fiche d'un collègue du domaine ;
     * le compteur compte les alertes rattachées à la fiche, de toutes les adresses qui y sont rattachées.
     */
    private function testProperties(Test $test, array $stats, array $current): array
    {
        return [
            'mailsoar_test_spam_rate' => $stats['spam_rate'],
            'mailsoar_test_score' => $stats['score'] ?? '',
            'mailsoar_test_sending_domain' => $test->sending_domain ?? '',
            'mailsoar_test_alerted_at' => now()->getTimestampMs(),
            'mailsoar_test_alert_count' => (int) ($current['mailsoar_test_alert_count'] ?? 0) + 1,
        ];
    }

    /** Propriétés de la fiche du testeur lui-même : celles du test, puis celles de la personne. */
    private function properties(Test $test, array $stats, array $current): array
    {
        $properties = $this->testProperties($test, $stats, $current) + [
            'mailsoar_test_report_url' => route('test.results', ['unique_id' => $test->unique_id]),
            'mailsoar_test_admin_url' => route('admin.tests.show', $test),
            'mailsoar_test_language' => $this->languageOf($test),
        ];

        $fillIfEmpty = [
            'source' => 'Mailsoar Tool',
            'lead_source__drilldown_contact_level' => 'MailSoar Inbox Test',
            'hubspot_owner_id' => $this->ownerFor($test)['id'],
            'hs_lead_status' => 'NEW',
            'hs_language' => $this->languageOf($test),
        ];

        foreach ($fillIfEmpty as $name => $value) {
            if (empty($current[$name]) && $value) {
                $properties[$name] = $value;
            }
        }

        // L'étape de cycle de vie ne recule jamais : seul un simple abonné
        // (ou une fiche sans étape) devient lead.
        if (in_array($current['lifecyclestage'] ?? '', ['', 'subscriber'], true)) {
            $properties['lifecyclestage'] = 'lead';
        }

        // Deux statuts distincts : le suivi des résultats (intérêt légitime)
        // vaut pour tout testeur, le marketing seulement pour qui a coché.
        $properties['mailsoar_test_user'] = 'true';

        // Le consentement vient de marketing_consents : un « non » sur un nouveau test ne remplace
        // jamais un « oui », mais une désinscription, si (T-013).
        $consent = MarketingConsent::active()->where('email', mb_strtolower(trim($test->visitor_email)))->first();
        if ($consent) {
            $properties['mailsoar_marketing_consent'] = 'true';

            // Preuve du consentement : date, source et libellé exact, tels qu'enregistrés au moment
            // où la case a été cochée, pas relus au moment de la synchro (T-033).
            // Premier consentement, ou consentement redonné après un retrait
            if (empty($current['mailsoar_marketing_consent_at']) || ($current['mailsoar_marketing_consent'] ?? '') !== 'true') {
                $properties['mailsoar_marketing_consent_at'] = $consent->consented_at->getTimestampMs();
                $properties['mailsoar_marketing_consent_source'] = 'MailSoar Inbox Tester (inbox.mailsoar.com)';
                $properties['mailsoar_marketing_consent_text'] = $consent->consent_text;
            }

            if (in_array($current['hs_legal_basis'] ?? '', ['', self::LEGITIMATE_INTEREST], true)) {
                $properties['hs_legal_basis'] = self::CONSENT;
            }
        } else {
            if (($current['mailsoar_marketing_consent'] ?? '') === '') {
                $properties['mailsoar_marketing_consent'] = 'false';
            }

            if (empty($current['hs_legal_basis'])) {
                $properties['hs_legal_basis'] = self::LEGITIMATE_INTEREST;
            }
        }

        return $properties;
    }

    /** Retrait du consentement marketing sur la fiche existante ; rien si elle n'existe pas (T-013). */
    public function withdrawMarketingConsent(string $email): void
    {
        if (! $this->isConfigured()) {
            return;
        }

        $existing = $this->find($email);
        if (! $existing) {
            return;
        }

        $this->client()->patch(self::BASE.'/'.$existing['id'], ['properties' => [
            'mailsoar_marketing_consent' => 'false',
            'hs_legal_basis' => self::LEGITIMATE_INTEREST,
        ]])->throw();
    }

    /** Identifiant de la fiche de cette adresse, ou null (non configuré, absente) ; lève une exception si HubSpot répond en erreur. */
    public function contactIdFor(string $email): ?string
    {
        if (! $this->isConfigured()) {
            return null;
        }

        $contact = $this->find($email);

        return $contact ? (string) $contact['id'] : null;
    }

    /**
     * Lecture d'une fiche par adresse (ou par id), à jour immédiatement contrairement à l'API search.
     * Un échec de transport est relancé sans le message de cURL ni l'exception d'origine : ce message
     * finit par l'URL, donc par l'adresse, et le worker journalise le message d'un job en échec avec ses
     * exceptions chaînées (revue de 29fcf9a). Guzzle ne lève de ConnectException (donc Laravel de
     * ConnectionException) que pour 5 erreurs cURL (28, 6, 7, 35, 52) : les autres (56 connexion coupée,
     * 60 certificat…) arrivent en RequestException de Guzzle (revue de 595b172). Seul le numéro de
     * l'erreur cURL est gardé. Sans ->throw(), get() ne lève rien sur une réponse 4xx/5xx.
     */
    private function find(string $key, bool $byEmail = true): ?array
    {
        try {
            $response = $this->client()->get(self::BASE.'/'.rawurlencode($key), array_filter([
                'idProperty' => $byEmail ? 'email' : null,
                'properties' => implode(',', self::READ),
            ]));
        } catch (ConnectionException|TransferException $e) {
            $guzzle = $e instanceof TransferException ? $e : $e->getPrevious();
            $errno = $guzzle !== null && method_exists($guzzle, 'getHandlerContext') ? ($guzzle->getHandlerContext()['errno'] ?? null) : null;

            throw new ConnectionException('HubSpot unreachable while looking up a contact'.($errno ? " (cURL error {$errno})" : ''));
        }

        if ($response->status() === 404) {
            return null;
        }

        return $response->throw()->json();
    }

    private function client(): PendingRequest
    {
        return Http::withToken(config('services.hubspot.access_token'))
            ->acceptJson()
            ->timeout(10);
    }
}
