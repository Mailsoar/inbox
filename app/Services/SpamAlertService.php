<?php

namespace App\Services;

use App\Exceptions\TestErasedException;
use App\Helpers\EmailHelper;
use App\Models\MarketingConsent;
use App\Models\Test;
use App\Services\DomainAuthentication\DmarcAnalyzer;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Signale dans Slack les tests dont une forte part des emails est arrivée en
 * spam, pour que l'équipe puisse recontacter le visiteur à la main.
 */
class SpamAlertService
{
    /**
     * Durée de vie du verrou HubSpot (hubspotLockScope). Invariant : au-delà de la synchro la plus longue,
     * six appels HubSpot de 10 s (404 sur la fiche du domaine, puis 409 à la création), soit 60 s ; posée
     * à la durée du job (SendSpamAlertJob::$timeout, 90 s), qu'un job tué ne retienne pas le verrou plus
     * longtemps que lui.
     */
    private const HUBSPOT_LOCK_SECONDS = 90;

    /** Attente du verrou avant de rendre la main au job, qui retentera (ou à l'opérateur de gdpr:erase). */
    public const HUBSPOT_LOCK_WAIT = 3;

    /**
     * Durée maximale de l'envoi d'un message Slack. gdpr:erase la donne comme délai après lequel une
     * alerte en cours d'envoi a pu arriver.
     */
    public const SLACK_TIMEOUT_SECONDS = 10;

    /**
     * Note d'une alerte rattachée à la fiche d'un collègue du domaine. gdpr:erase s'en sert pour ne
     * pas faire effacer l'alerte d'un collègue dont le bouton HubSpot mène à la fiche effacée :
     * libellé figé tant que Slack garde des alertes qui le portent ; un nouveau libellé doit garder
     * l'ancien dans la consigne de gdpr:erase.
     */
    public const DOMAIN_CONTACT_NOTE = 'added to the existing contact for';

    public function __construct(
        private ComplianceScoreService $compliance,
        private HubSpotLeadService $hubspot,
    ) {}

    /**
     * Envoie l'alerte si le test la justifie, et renvoie l'issue sous forme
     * de code court (journalisé, et affiché par la commande artisan).
     *
     * $force ignore les seuils, les exclusions et le dédoublonnage, sans rien
     * enregistrer sur le test : il sert à vérifier le rendu du message.
     * $lastAttempt : dernier essai du job ; le verrou HubSpot (domaine ou adresse) encore occupé n'y
     * fait plus attendre l'alerte, qui part avec la note de saisie manuelle.
     * « erased » : le test a été effacé (gdpr:erase) avant la réservation, ou depuis : aucun message
     * Slack, et rien d'écrit dans HubSpot après l'effacement (vérifié sous le verrou HubSpot, puis juste
     * avant le message Slack) ; une synchro faite avant lui est listée par gdpr:erase. Un effacement
     * validé après ce dernier contrôle laisse partir le message, jusqu'à SLACK_TIMEOUT_SECONDS après la
     * fin de gdpr:erase : son étape Slack, qui donne les identifiants des tests, le couvre.
     */
    public function handle(Test $test, bool $force = false, bool $lastAttempt = false): string
    {
        if (! $force && ! config('mailsoar.spam_alert.enabled')) {
            return 'disabled';
        }

        if (! config('services.slack_feedback.bot_token') || ! config('services.slack_feedback.channel_id')) {
            return 'not_configured';
        }

        if (! $force && $test->spam_alert_sent_at) {
            return 'already_sent';
        }

        if (! $force && $this->isExcluded($test)) {
            return 'excluded';
        }

        $test->load(['results', 'emailAccounts.emailProvider']);

        $counts = ComplianceScoreService::placementCounts($test->results, $test->emailAccounts->count(), ComplianceScoreService::unavailableCount($test));
        $received = $counts['received'];
        $spam = $counts['spam'];
        $rate = $counts['spam_rate'];

        if (! $force) {
            // Même dénominateur que la page publique (toutes les boîtes) ; sans aucun spam, pas
            // d'alerte même avec un seuil à 0 (T-040)
            if ($spam === 0 || $rate < (float) config('mailsoar.spam_alert.threshold')) {
                return 'below_threshold';
            }

            // Réservation atomique : deux workers ne peuvent pas alerter
            // pour le même test.
            $claimed = Test::whereKey($test->id)
                ->whereNull('spam_alert_sent_at')
                ->update(['spam_alert_sent_at' => now()]);

            if (! $claimed) {
                return Test::whereKey($test->id)->exists() ? 'already_sent' : 'erased';
            }
        }

        try {
            // Dans le try : une exception de l'analyse rend la réservation au lieu de perdre l'alerte
            $analysis = $this->compliance->analyze($test);
            $crm = $force ? null : $this->syncHubSpot($test, $rate, $analysis, $lastAttempt);
            $thread = $force ? null : $this->openThreadFor($test);
            // Dernier contrôle avant Slack : gdpr:erase a pu effacer le test sans que la synchro le voie
            // (verrou occupé au dernier essai, job repris, HubSpot non configuré, ou juste après la synchro)
            if (! $force && Test::whereKey($test->id)->doesntExist()) {
                throw new TestErasedException;
            }
            $ts = $this->post($this->message($test, $analysis, $spam, $received, $rate, (bool) $thread, $crm), $thread);
        } catch (TestErasedException) {
            return 'erased';
        } catch (Throwable $e) {
            // Rend la main pour que la nouvelle tentative du job puisse réessayer.
            if (! $force) {
                Test::whereKey($test->id)->update(['spam_alert_sent_at' => null]);
            }

            throw $e;
        }

        if (! $force) {
            // Les réponses gardent l'horodatage du message d'origine : c'est
            // lui que les tests suivants du domaine retrouvent.
            Test::whereKey($test->id)->update(['spam_alert_slack_ts' => $thread ?? $ts]);
        }

        Log::info('[SpamAlert] Alerte envoyée', [
            'test_id' => $test->unique_id,
            'spam' => $spam,
            'received' => $received,
            'threaded' => (bool) $thread,
            'forced' => $force,
        ]);

        return $thread ? 'sent_in_thread' : 'sent';
    }

    /**
     * Clé du verrou HubSpot d'une portée (hubspotLockScope) : ni le domaine ni l'adresse n'y paraissent en
     * clair. Préfixe inchangé depuis le verrou par domaine seul : la clé d'un domaine reste la même.
     */
    public static function hubspotLockKey(string $scope): string
    {
        return 'hubspot-domain:'.sha1($scope);
    }

    /**
     * Domaine sous lequel les alertes regroupent les fiches HubSpot, donc celui de leur verrou : le
     * domaine professionnel de l'adresse, s'il y a une Public Suffix List (sans elle, aucun regroupement).
     */
    public static function hubspotGroupingDomain(string $email): ?string
    {
        $domain = EmailHelper::businessDomain($email);

        return $domain !== null && DmarcAnalyzer::hasPublicSuffixList() ? $domain : null;
    }

    /**
     * Portée du verrou HubSpot d'une adresse : son domaine regroupé, sinon l'adresse elle-même (webmail,
     * ou pas de Public Suffix List). Les alertes et gdpr:erase la partagent : un effacement ne croise
     * jamais la synchro d'une alerte de l'adresse ni d'un collègue (revue de 4b25564).
     */
    public static function hubspotLockScope(string $email): string
    {
        return self::hubspotGroupingDomain($email) ?? 'address:'.mb_strtolower(trim($email));
    }

    /** Verrou HubSpot d'une portée (hubspotLockScope), partagé par les alertes et gdpr:erase. */
    public static function hubspotLock(string $scope): Lock
    {
        return Cache::lock(self::hubspotLockKey($scope), self::HUBSPOT_LOCK_SECONDS);
    }

    /**
     * Crée ou met à jour le lead HubSpot, une seule fois par test une fois son id écrit sur le test :
     * une fiche par domaine professionnel, une par adresse pour un webmail (T-067). Un échec dans la
     * synchro sous verrou (HubSpot ou la base) n'empêche pas l'alerte : il est signalé dans le message
     * pour une saisie manuelle, sans nouvel essai (HubSpot a pu appliquer une écriture dont la réponse
     * s'est perdue : un essai de plus compterait deux fois l'alerte dans mailsoar_test_alert_count).
     * La fiche écrite mais son lien local en échec : la fiche est annoncée (une saisie manuelle la
     * doublerait), l'échec journalisé. Dans ces deux cas, aucun id n'est enregistré : si l'envoi
     * Slack échoue ensuite avant le dernier essai, le nouvel essai du job resynchronise, et compte
     * l'alerte une seconde fois si HubSpot avait appliqué la première écriture (double panne,
     * T-097).
     *
     * Domaine professionnel : sous un verrou par domaine (deux collègues alertés ensemble ne créent
     * pas deux fiches), la fiche du testeur, sinon celle du domaine (Test::hubspotContactIdForDomain),
     * sinon une nouvelle ; la colonne du test est écrite avant de libérer le verrou. Webmail, ou sans
     * Public Suffix List : verrou par adresse, et aucun regroupement (le repli à libellés réunirait des
     * organisations sans rapport : tous les *.gouv.fr). Verrou occupé : exception, la réservation est
     * rendue et le job retente ; au dernier essai, échec signalé. Test effacé entre-temps (gdpr:erase,
     * qui tient le même verrou) : TestErasedException, rien n'est écrit dans HubSpot ; handle() la lève
     * aussi juste avant le message Slack, pour un effacement que la synchro n'a pas vu.
     *
     * Fiche synchronisée (domain : domaine de la fiche rattachée, null pour la fiche du testeur ;
     * à la reprise, le domaine enregistrable de l'adresse si ce n'est plus un domaine
     * professionnel, « its domain » sans Public Suffix List), false en cas d'échec, null si HubSpot
     * n'est pas configuré.
     *
     * @return array{id:string, owner:?string, created:?bool, domain:?string}|false|null
     */
    private function syncHubSpot(Test $test, float $rate, array $analysis, bool $lastAttempt = false): array|false|null
    {
        $businessDomain = EmailHelper::businessDomain($test->visitor_email);

        // Déjà synchronisé lors d'une tentative précédente du job.
        if ($test->hubspot_contact_id) {
            return ['id' => $test->hubspot_contact_id, 'owner' => null, 'created' => null, 'domain' => null];
        }
        if ($test->hubspot_domain_contact_id) {
            // La note de rattachement suit la colonne, pas le domaine recalculé : un domaine passé
            // en webmail entre deux essais la ferait perdre (revue de a896e9c). Le domaine de
            // rattachement n'est pas gardé : recalculé avec la liste seulement, le repli à libellés
            // nommerait gouv.fr pour dgfip.gouv.fr (revue de 0e598ef)
            $domain = EmailHelper::domainOf($test->visitor_email);
            $domain = DmarcAnalyzer::hasPublicSuffixList()
                ? ($businessDomain ?? (DmarcAnalyzer::organizationalDomain($domain) ?: $domain))
                : null;

            return ['id' => $test->hubspot_domain_contact_id, 'owner' => null, 'created' => null,
                'domain' => $domain ?: 'its domain'];
        }

        if (! $this->hubspot->isConfigured()) {
            return null;
        }

        $groupBy = self::hubspotGroupingDomain($test->visitor_email);
        $lock = self::hubspotLock(self::hubspotLockScope($test->visitor_email));

        // Hors du catch : un verrou occupé doit faire retenter le job, pas partir en saisie manuelle
        try {
            $lock->block(self::HUBSPOT_LOCK_WAIT);
        } catch (LockTimeoutException $e) {
            // Portée : le domaine, ou le seul mot « address » (jamais l'adresse elle-même)
            Log::warning('[SpamAlert] Verrou HubSpot occupé', [
                'test_id' => $test->unique_id, 'scope' => $groupBy ?? 'address', 'last_attempt' => $lastAttempt,
            ]);
            if ($lastAttempt) {
                return false;
            }

            throw $e;
        }

        try {
            // Sous le verrou : gdpr:erase a pu effacer le test depuis sa réservation, et le tenait pendant
            // ce temps ; ne rien recréer dans HubSpot pour une adresse effacée. Dans le try : le finally
            // rend le verrou même si cette requête échoue
            if (Test::whereKey($test->id)->doesntExist()) {
                throw new TestErasedException;
            }

            $contact = $this->hubspot->syncSpamLead($test, [
                'spam_rate' => (int) round($rate),
                'score' => $analysis['score'],
            ], $groupBy !== null ? Test::hubspotContactIdForDomain($groupBy) : null);

            $column = $contact['domain'] ? 'hubspot_domain_contact_id' : 'hubspot_contact_id';
            try {
                Test::whereKey($test->id)->update([$column => $contact['id']]);
                $test->{$column} = $contact['id'];
            } catch (QueryException $e) {
                // HubSpot est déjà écrit : la note de saisie manuelle ferait créer un doublon (revue de
                // 487d67c). Sans le lien, ni un collègue ni gdpr:erase ne retrouvent cette fiche par la base
                Log::error('[SpamAlert] Fiche HubSpot synchronisée, lien local non écrit', [
                    'test_id' => $test->unique_id, 'contact_id' => $contact['id'], 'column' => $column,
                    'sqlstate' => $e->getCode(),
                ]);
            }
        } catch (TestErasedException $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::error('[SpamAlert] Synchronisation HubSpot en échec', [
                'test_id' => $test->unique_id,
                // Classe et statut, jamais le message : celui d'un échec de connexion finit par l'URL
                // de la recherche, donc par l'adresse du testeur
                'error' => $e::class,
                'status' => $e instanceof RequestException ? $e->response->status() : null,
            ]);

            return false;
        } finally {
            $lock->release();
        }

        if ($contact['domain']) {
            // Le domaine et l'id de la fiche, jamais l'adresse du testeur ni celle du collègue
            Log::info('[SpamAlert] Alerte rattachée à la fiche HubSpot du domaine', [
                'test_id' => $test->unique_id, 'domain' => $groupBy, 'contact_id' => $contact['id'],
            ]);
        }

        return ['id' => $contact['id'], 'owner' => $contact['owner'], 'created' => $contact['created'],
            'domain' => $contact['domain'] ? $groupBy : null];
    }

    /**
     * a***@example.com : assez pour reconnaître un prospect, pas pour copier son adresse. Forme que
     * gdpr:erase donne à chercher dans Slack, y compris pour les alertes de tests déjà purgés.
     */
    public static function mask(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($local, 0, 1).'***@'.$domain;
    }

    /**
     * Domaine affiché dans le titre de l'alerte : celui d'envoi, à défaut celui du visiteur. Ce n'est
     * pas le domaine du regroupement HubSpot (EmailHelper::businessDomain du visiteur).
     */
    private function sendingDomainOf(Test $test): string
    {
        return strtolower($test->sending_domain ?: EmailHelper::domainOf($test->visitor_email));
    }

    private function isExcluded(Test $test): bool
    {
        $excluded = array_filter(array_map(
            fn ($d) => strtolower(trim($d)),
            explode(',', (string) config('mailsoar.spam_alert.excluded_domains'))
        ));

        $domains = [$this->sendingDomainOf($test), EmailHelper::domainOf($test->visitor_email)];

        foreach ($domains as $domain) {
            foreach ($excluded as $ex) {
                if ($domain === $ex || str_ends_with($domain, '.'.$ex)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Fil Slack d'une alerte récente pour le même domaine : un prospect qui
     * relance le test y voit l'évolution, sans nouveau message dans le canal.
     */
    private function openThreadFor(Test $test): ?string
    {
        // Seul le domaine d'envoi identifie un expéditeur : le domaine du visiteur (souvent
        // gmail.com) mélangeait des prospects sans rapport dans un même fil (T-040)
        $domain = strtolower((string) $test->sending_domain);
        if ($domain === '') {
            return null;
        }

        return Test::whereKeyNot($test->id)
            ->whereNotNull('spam_alert_slack_ts')
            ->where('spam_alert_sent_at', '>=', now()->subDays((int) config('mailsoar.spam_alert.thread_days')))
            // Égalité simple, servie par tests_sending_domain_index : le domaine est écrit en
            // minuscules (AnalyzeSendingDomainJob), aucune ligne en casse mixte en production (T-065)
            ->where('sending_domain', $domain)
            ->latest('spam_alert_sent_at')
            ->value('spam_alert_slack_ts');
    }

    /** Publie le message et renvoie son horodatage Slack. */
    private function post(array $message, ?string $threadTs): string
    {
        $response = Http::withToken(config('services.slack_feedback.bot_token'))
            ->timeout(self::SLACK_TIMEOUT_SECONDS)
            ->post('https://slack.com/api/chat.postMessage', array_filter([
                'channel' => config('services.slack_feedback.channel_id'),
                'thread_ts' => $threadTs,
                'unfurl_links' => false,
                ...$message,
            ], fn ($v) => $v !== null))
            ->throw();

        if (! $response->json('ok')) {
            throw new RuntimeException('Slack chat.postMessage: '.$response->json('error', 'unknown_error'));
        }

        return (string) $response->json('ts');
    }

    /**
     * Message Slack, en anglais : le canal est partagé avec l'équipe
     * commerciale anglophone.
     */
    private function message(Test $test, array $analysis, int $spam, int $received, float $rate, bool $isFollowUp, array|false|null $crm): array
    {
        $domain = $this->sendingDomainOf($test);
        $total = $test->emailAccounts->count();
        $counts = ComplianceScoreService::placementCounts($test->results, $total, ComplianceScoreService::unavailableCount($test));
        $total = $counts['total'];
        $inbox = $counts['inbox'];
        $other = $counts['other'];
        $missing = $counts['missing'];
        $pct = (int) round($rate);

        $title = $isFollowUp
            ? "New test: {$pct}% in spam"
            : "🚨 {$pct}% in spam — {$domain}";

        $placement = "*{$spam} spam* / {$total} inboxes ({$received} received)\n"
            ."{$inbox} inbox (incl. {$counts['tabs']} in tabs) · {$other} other folders · {$missing} never arrived"
            .($counts['unavailable'] ? " · {$counts['unavailable']} inboxes unreachable (not counted)" : '');

        $score = $analysis['score'] !== null
            ? "{$analysis['score']}/100 ({$analysis['grade']})"
            : '—';

        $icons = ['pass' => '✅', 'partial' => '⚠️', 'fail' => '❌', 'none' => '➖'];
        $auth = collect(['spf' => 'SPF', 'dkim' => 'DKIM', 'dmarc' => 'DMARC'])
            ->map(fn ($label, $key) => $label.' '.($icons[$analysis['checks'][$key]['status'] ?? 'none'] ?? '➖'))
            ->implode('  ');

        if (($test->domain_analysis['dmarc']['policy'] ?? null) === 'none') {
            $auth .= "\nDMARC policy is ".($test->domain_analysis['dmarc']['policy_tag'] ?? 'p').'=none';
        }

        $providers = collect($analysis['providers'])
            ->map(function ($p) {
                $label = ucfirst($p['provider']).' ('.strtoupper($p['audience']).')';
                $missing = $p['total'] - $p['received'];
                $parts = array_filter([
                    $p['spam'] ? "*{$p['spam']} spam*" : null,
                    $p['inbox'] ? "{$p['inbox']} inbox" : null,
                    $p['other'] ? "{$p['other']} other" : null,
                    $missing ? "{$missing} missing" : null,
                ]);

                return "• {$label}: ".implode(' · ', $parts)." / {$p['total']}";
            })
            ->take(20)
            ->implode("\n");

        $status = ['completed' => 'completed', 'timeout' => 'completed (timed out)', 'cancelled' => 'cancelled'][$test->status] ?? $test->status;
        $language = $test->language === 'fr' ? 'French' : 'English';

        $crmNote = match (true) {
            $crm === false => '⚠️ HubSpot sync failed: add the lead manually',
            ! is_array($crm) => null,
            // Fiche d'un collègue : son domaine, jamais son adresse
            ($crm['domain'] ?? null) !== null => 'HubSpot: '.self::DOMAIN_CONTACT_NOTE.' '.$this->escape($crm['domain'])
                .($crm['owner'] !== null ? ', owned by '.$this->escape($crm['owner']) : ''),
            // Reprise du job : la fiche a été synchronisée au premier essai, créée ou non
            $crm['created'] === null => 'HubSpot: contact already synced on a previous attempt',
            $crm['created'] === true => 'HubSpot: new lead assigned to '.$this->escape($crm['owner'] ?? 'its owner'),
            $crm['owner'] !== null => 'HubSpot: existing contact, owned by '.$this->escape($crm['owner']),
            default => 'HubSpot: existing contact updated',
        };

        $buttons = [
            ['type' => 'button', 'text' => ['type' => 'plain_text', 'text' => 'Open in admin'], 'url' => route('admin.tests.show', $test), 'style' => 'primary'],
            ['type' => 'button', 'text' => ['type' => 'plain_text', 'text' => 'Visitor report'], 'url' => route('test.results', ['unique_id' => $test->unique_id])],
        ];

        if (is_array($crm) && $this->hubspot->contactUrl($crm['id'])) {
            $buttons[] = ['type' => 'button', 'text' => ['type' => 'plain_text', 'text' => 'HubSpot contact'], 'url' => $this->hubspot->contactUrl($crm['id'])];
        }

        return [
            // Le texte de notification est du mrkdwn, et le domaine d'envoi peut venir du d= DKIM (revue de 595b172)
            'text' => "{$pct}% in spam for ".$this->escape($domain),
            'blocks' => [
                ['type' => 'header', 'text' => ['type' => 'plain_text', 'text' => mb_substr($title, 0, 150)]],
                ['type' => 'section', 'fields' => [
                    // Adresse masquée : la fiche HubSpot (bouton) porte l'adresse complète (T-033)
                    ['type' => 'mrkdwn', 'text' => "*Email*\n".$this->escape(self::mask($test->visitor_email))],
                    ['type' => 'mrkdwn', 'text' => "*Sending domain*\n".$this->escape($test->sending_domain ?: '—')],
                    ['type' => 'mrkdwn', 'text' => "*Placement*\n{$placement}"],
                    ['type' => 'mrkdwn', 'text' => "*Score*\n{$score}"],
                    ['type' => 'mrkdwn', 'text' => "*Authentication*\n{$auth}"],
                    ['type' => 'mrkdwn', 'text' => "*Marketing consent*\n".(MarketingConsent::isActiveFor($test->visitor_email) ? 'Yes' : 'No')],
                    ['type' => 'mrkdwn', 'text' => "*Language*\n{$language}"],
                ]],
                ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => "*By provider*\n".($providers ?: '—')]],
                ['type' => 'context', 'elements' => [
                    ['type' => 'mrkdwn', 'text' => "Test {$test->unique_id} · {$status} · started ".$test->created_at->locale('en')->diffForHumans()
                        .($crmNote ? " · {$crmNote}" : '')],
                ]],
                ['type' => 'actions', 'elements' => $buttons],
            ],
        ];
    }

    /** Échappement imposé par Slack pour le texte mrkdwn. */
    private function escape(string $text): string
    {
        return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $text);
    }
}
