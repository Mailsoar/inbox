<?php

namespace App\Console\Commands;

use App\Helpers\EmailHelper;
use App\Models\EmailVerification;
use App\Models\MarketingConsent;
use App\Models\Test;
use App\Models\TrustedDevice;
use App\Models\UserPreference;
use App\Models\VerificationRateLimit;
use App\Services\HubSpotLeadService;
use App\Services\SpamAlertService;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Droit à l'effacement (T-032) : efface, sous l'adresse exacte (en minuscules ; ses alias,
 * +étiquette ou points Gmail, ne sont effacés que dans les quotas, T-106), les tests de l'adresse
 * (résultats et pivot en cascade), ses vérifications, appareils de confiance, préférences,
 * consentement et quotas d'adresse. L'adresse reste ailleurs (T-104) : dans la charge des jobs en
 * file ou en échec (failed_jobs purgé après 7 à 8 jours), dans les sessions (fichiers jusqu'à leur
 * ramassage avec `SESSION_DRIVER=file` du dev, stockage de production à vérifier :
 * `verified_email`, `verified_ip`, et `_previous.url` qui garde /my-tests/verify?email=… ou
 * /unsubscribe?email=…), dans les journaux de Laravel et dans le journal d'erreurs de nginx
 * (constaté sur le dev, production à vérifier : le journal d'accès du site est coupé ; la ligne
 * d'une requête en erreur sur ces URL, ou qui les a pour Referer, la porte ; 14 rotations d'un
 * fichier non vide, sans borne en jours ; ces URL portent l'adresse encodée, @ en %40 et + en %2B,
 * dans les sessions comme dans ce journal : une recherche de l'adresse brute les manque), chez le
 * fournisseur qui envoie les codes de vérification, dans les résultats (en-têtes, objet, aperçu)
 * des tests d'autres visiteurs qui la contiennent (expéditeur, Reply-To, corps…), et les messages
 * reçus restent sans échéance dans les boîtes du panel (T-105). La fiche HubSpot n'est pas
 * supprimée ici : c'est la base commerciale, partagée avec l'équipe ; la commande donne son lien
 * pour un effacement à la main dans HubSpot. Les alertes Slack déjà postées sont à effacer dans
 * Slack : la commande donne à y chercher les identifiants MS-… des tests et l'adresse masquée
 * qu'elles montrent, qui retrouve aussi les alertes de tests déjà purgés et celles d'autres
 * testeurs de même initiale. Une alerte est à effacer si son test est listé, ou relevé dans
 * l'historique de mailsoar_test_report_url de la fiche à effacer (ses alertes synchronisées sur sa
 * propre fiche), ou si son bouton HubSpot mène à cette fiche sans la note « added to the existing
 * contact for », qui marque un collègue du domaine rattaché à elle ; le domaine d'envoi n'est qu'un
 * indice. Les autres restent dans Slack (décision du 2026-12-14, docs/HUBSPOT.md). Une alerte en
 * cours d'envoi peut arriver jusqu'à SpamAlertService::SLACK_TIMEOUT_SECONDS après la fin de la
 * commande. Un comptage ou détachement des tests de collègues en échec est affiché « inconnu ».
 *
 * Fiche de domaine (tests.hubspot_domain_contact_id, T-067) : celle d'un autre testeur du même
 * domaine professionnel, où l'alerte de cette adresse n'a écrit que les chiffres du test (taux,
 * score, domaine d'envoi, date, compteur), sans son adresse. Elle est listée à part, avec la consigne
 * de ne pas la supprimer, jamais comme une fiche à effacer ; HubSpot garde l'historique de ces
 * propriétés, que vider une valeur n'efface pas (docs/HUBSPOT.md).
 *
 * Fiche propre de l'adresse : les tests des collègues qui y sont rattachés en sont détachés, dans la
 * transaction de l'effacement pour les fiches connues de ses tests, après la recherche par adresse
 * pour une fiche que seul HubSpot connaît (à relancer si HubSpot était injoignable).
 *
 * Toute la commande (hors --dry-run) tient le verrou HubSpot des alertes (SpamAlertService::hubspotLockScope :
 * le domaine regroupé, sinon l'adresse) : ni l'alerte d'un collègue ni celle de l'adresse elle-même ne
 * synchronisent pendant l'effacement, et une alerte qui le suit retrouve son test effacé et s'arrête.
 * Une erreur de base de données est rapportée par son seul code SQLSTATE : le message d'une
 * QueryException porte l'adresse.
 */
class GdprEraseCommand extends Command
{
    protected $signature = 'gdpr:erase {email : Adresse à effacer}
                            {--dry-run : Compter sans rien effacer}';

    protected $description = 'Efface les tests, vérifications, appareils de confiance, préférences,'
        .' consentements et quotas d\'une adresse, et liste ce qui reste à traiter à la main'
        .' dans HubSpot et Slack (droit à l\'effacement)';

    public function handle(HubSpotLeadService $hubspot): int
    {
        $email = mb_strtolower(trim($this->argument('email')));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('Adresse invalide.');

            return self::FAILURE;
        }
        $dryRun = (bool) $this->option('dry-run');

        // Le verrou HubSpot des alertes, tenu toute la commande : un job d'alerte en vol a pu lire la fiche
        // du domaine, et la rattacherait à un collègue juste après le détachement (revue de 523c0cd) ; une
        // alerte de l'adresse elle-même la recréerait (revue de b46015f). Portée : le domaine regroupé,
        // sinon l'adresse
        $lock = $dryRun ? null : SpamAlertService::hubspotLock(SpamAlertService::hubspotLockScope($email));
        try {
            $lock?->block(SpamAlertService::HUBSPOT_LOCK_WAIT);
        } catch (LockTimeoutException) {
            // Jusqu'à 90 s : la durée du verrou, si le worker d'une alerte est mort en le tenant
            $this->error('Une alerte de cette adresse ou de son domaine écrit en ce moment dans HubSpot : rien'
                .' n\'a été effacé, relancer la commande dans deux minutes.');

            return self::FAILURE;
        }

        try {
            return $this->erase($email, $dryRun, $hubspot);
        } catch (QueryException $e) {
            // Le message d'une QueryException porte les valeurs liées, donc l'adresse, et la console le
            // journaliserait : le code SQLSTATE seul (revue de b46015f)
            // Avant la validation de l'effacement : après elle, le seul accès à la base (le second
            // détachement) a son propre catch, dans erase()
            Log::error('[gdpr:erase] Erreur de base de données', ['sqlstate' => $e->getCode()]);
            $this->error('Erreur de base de données (SQLSTATE '.$e->getCode().') : rien n\'a été effacé'
                .' (transaction annulée) ; relancer la commande.');

            return self::FAILURE;
        } finally {
            $lock?->release();
        }
    }

    /** L'effacement lui-même, sous le verrou HubSpot des alertes de l'adresse ou de son domaine. */
    private function erase(string $email, bool $dryRun, HubSpotLeadService $hubspot): int
    {
        $normalized = EmailHelper::normalize($email);

        $tests = Test::whereRaw('LOWER(visitor_email) = ?', [$email]);
        $hubspotIds = (clone $tests)->whereNotNull('hubspot_contact_id')->distinct()->pluck('hubspot_contact_id');
        $domainContactIds = (clone $tests)->whereNull('hubspot_contact_id')->whereNotNull('hubspot_domain_contact_id')
            ->distinct()->pluck('hubspot_domain_contact_id');
        // Les alertes Slack montrent l'adresse masquée (a***@gmail.com, partagée par d'autres testeurs), le
        // domaine d'envoi et l'identifiant du test, qui partent avec lui : les relever avant l'effacement
        // (revues de b569fbe et e65a871)
        $testIds = (clone $tests)->orderBy('id')->pluck('unique_id');
        // Sans caractères de contrôle (C0, C1) ni de mise en forme (bidi) : escape() les laisse
        // passer jusqu'au terminal (revues de 5f193e2 et 91f7473, T-101)
        $sendingDomains = (clone $tests)->whereNotNull('sending_domain')->distinct()->orderBy('sending_domain')
            ->pluck('sending_domain')
            ->map(fn (string $domain) => preg_replace('/[\p{Cc}\p{Cf}]/u', '', $domain) ?? '?');

        $queries = [
            // Les résultats et le pivot partent en cascade avec chaque test
            'tests' => $tests,
            'email_verifications' => EmailVerification::whereRaw('LOWER(email) = ?', [$email]),
            'trusted_devices' => TrustedDevice::whereRaw('LOWER(email) = ?', [$email]),
            'user_preferences' => UserPreference::whereRaw('LOWER(email) = ?', [$email]),
            // La preuve de consentement part aussi : l'adresse ne sera plus jamais contactée
            'marketing_consents' => MarketingConsent::where('email', $email),
            'verification_rate_limits' => VerificationRateLimit::whereIn('type', ['email', 'test_email'])
                ->whereIn('identifier', array_unique([$email, $normalized])),
        ];

        // Les collègues sont détachés de la fiche de l'adresse dans la même transaction que l'effacement :
        // ses tests partis, l'id de la fiche ne se retrouve plus que par HubSpot
        $detached = 0;
        DB::transaction(function () use ($queries, $dryRun, $hubspotIds, &$detached) {
            $detached = $this->detachColleagues($hubspotIds, $dryRun);
            foreach ($queries as $table => $query) {
                $count = $dryRun ? $query->count() : $query->delete();
                $this->line(($dryRun ? 'À effacer' : 'Effacé')." — {$table} : {$count}");
            }
        });

        // Les tests purgés emportent leur hubspot_contact_id : on cherche aussi la fiche par adresse.
        // concat() et non push() : push() modifie la collection sur place, $ownIds avec (revue de 523c0cd)
        $ownIds = $hubspotIds;
        try {
            $hubspotIds = $ownIds->concat([$hubspot->contactIdFor($email)])->filter()->unique()->values();
        } catch (\Throwable $e) {
            // La classe seule : le message d'un échec de connexion porte l'URL, donc l'adresse
            $this->warn('HubSpot injoignable : chercher la fiche à la main ('.$e::class.'), et relancer la'
                .' commande quand HubSpot répond (sans risque) : une fiche que seul HubSpot connaît n\'a pas'
                .' encore été détachée des tests des collègues.');
        }

        foreach ($hubspotIds as $contactId) {
            // mailsoar_test_report_url porte l'identifiant MS-… et n'est écrit que pour
            // l'adresse elle-même (comme _admin_url et _language) ; spam_rate, score,
            // sending_domain, alerted_at et alert_count reçoivent aussi les alertes des collègues
            // rattachés (revues de e65a871, 6122921 et 5f193e2)
            $this->warn('Fiche HubSpot à effacer à la main : '.($hubspot->contactUrl((string) $contactId) ?? "contact {$contactId}")
                .' — avant de l\'effacer, relever dans l\'historique de mailsoar_test_report_url les tests de'
                .' ses alertes synchronisées sur cette fiche, purgés compris, à chercher dans Slack.');
        }
        // Une fiche que seul HubSpot connaissait : ses collègues en sont détachés aussi. L'effacement est
        // déjà validé : un échec ici ne doit pas taire la fiche de domaine ci-dessous, que la relance ne
        // retrouverait plus (ses tests sont partis) ; la relance, elle, retrouve cette fiche par HubSpot
        $detachFailed = false;
        try {
            $detached += $this->detachColleagues($hubspotIds->diff($ownIds), $dryRun);
        } catch (QueryException $e) {
            $detachFailed = true;
            Log::error('[gdpr:erase] Détachement des collègues en échec', ['sqlstate' => $e->getCode()]);
            $this->error($dryRun
                ? 'Simulation : le comptage des tests de collègues de la fiche trouvée par HubSpot a échoué'
                    .' (SQLSTATE '.$e->getCode().') ; rien n\'a été effacé.'
                : 'Effacement validé, mais le détachement des tests de collègues de la fiche trouvée par'
                    .' HubSpot a échoué (SQLSTATE '.$e->getCode().') : relancer la commande (sans risque).');
        }
        if ($hubspotIds->isNotEmpty()) {
            // Après un échec, le nombre partiel serait faux (revue de b569fbe)
            $this->line(($dryRun ? 'Tests de collègues à détacher de cette fiche' : 'Tests de collègues détachés de cette fiche')
                .' : '.($detachFailed ? 'inconnu' : $detached));
        }
        // La fiche propre de l'adresse l'emporte : une fiche à effacer n'est jamais présentée comme à garder
        $domainContactIds = $domainContactIds->diff($hubspotIds)->values();
        foreach ($domainContactIds as $contactId) {
            $this->line('Fiche HubSpot d\'un autre testeur du domaine : '.($hubspot->contactUrl((string) $contactId) ?? "contact {$contactId}")
                .' — ne pas la supprimer. De cette adresse, elle porte les incréments de mailsoar_test_alert_count et,'
                .' dans l\'historique des propriétés mailsoar_test_spam_rate, _score, _sending_domain et _alerted_at,'
                .' les chiffres de ses alertes (valeur courante si la sienne est la plus récente) : vider une'
                .' propriété n\'efface pas son historique ; si le domaine d\'envoi désigne la personne, voir docs/HUBSPOT.md.');
        }
        // Les tests purgés par la rétention laissent leurs alertes : l'adresse masquée les
        // retrouve, mais aussi celles d'autres testeurs de même initiale ; un collègue rattaché à
        // la fiche à effacer a le même bouton HubSpot, et souvent le même domaine d'envoi (revues
        // de a2e449c, e65a871 et 6122921). Celles qu'on ne peut pas attribuer restent dans Slack :
        // décision de l'utilisateur du 2026-12-14. Ligne échappée : le domaine d'envoi peut
        // venir du d= d'une signature DKIM (revue de 6122921)
        $this->line(OutputFormatter::escape('Alertes Slack éventuelles : à effacer dans Slack (canal des'
            .' alertes spam). Y chercher'.($testIds->isEmpty() ? '' : ' chaque test ('.$testIds->implode(', ').') et')
            .' l\'adresse masquée '.SpamAlertService::mask($email).' (casse ignorée), qui retrouve aussi les'
            .' alertes de tests déjà purgés et celles d\'autres testeurs de même initiale. N\'effacer que les'
            .' alertes dont le test est listé ici ou relevé dans l\'historique d\'une fiche à effacer, et celles'
            .' dont le bouton « HubSpot contact » mène à une fiche à effacer listée ci-dessus sans la note'
            .' « '.SpamAlertService::DOMAIN_CONTACT_NOTE.' » (cette note marque un collègue du domaine rattaché'
            .' à la fiche). Les autres ne se départagent pas sûrement et restent dans Slack'
            .' (décision du 2026-12-14) : le domaine d\'envoi'
            .($sendingDomains->isEmpty() ? '' : ' ('.$sendingDomains->implode(', ').')')
            .' n\'est qu\'un indice, qui ne sépare que des organisations différentes. Une alerte en cours'
            .' d\'envoi peut arriver jusqu\'à '.SpamAlertService::SLACK_TIMEOUT_SECONDS.' s après cette ligne :'
            .' chercher de nouveau une minute plus tard.'));

        Log::info('GDPR erase', ['dry_run' => $dryRun, 'hubspot_contacts' => $hubspotIds->count(),
            'hubspot_domain_contacts' => $domainContactIds->count(), 'colleague_tests_detached' => $detached,
            'detach_failed' => $detachFailed]);

        return $detachFailed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Détache de ces fiches les tests des collègues qui y sont rattachés (hubspot_domain_contact_id) :
     * sinon le regroupement par domaine continuerait d'écrire sur la fiche d'une personne effacée, et
     * d'en recopier l'id, jusqu'à son effacement dans HubSpot (T-067). Compte seulement en --dry-run.
     */
    private function detachColleagues(Collection $contactIds, bool $dryRun): int
    {
        if ($contactIds->isEmpty()) {
            return 0;
        }
        $attached = Test::whereIn('hubspot_domain_contact_id', $contactIds->map(fn ($id) => (string) $id)->values()->all());

        return $dryRun ? $attached->count() : $attached->update(['hubspot_domain_contact_id' => null]);
    }
}
