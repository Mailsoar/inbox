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
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Droit à l'effacement : tout ce que l'application garde pour une adresse (T-032).
 * La fiche HubSpot n'est pas supprimée ici : c'est la base commerciale, partagée avec l'équipe ; la
 * commande donne son lien pour un effacement à la main dans HubSpot. Les alertes Slack déjà postées
 * sont à effacer dans Slack.
 *
 * Fiche de domaine (tests.hubspot_domain_contact_id, T-067) : celle d'un autre testeur du même
 * domaine professionnel, où l'alerte de cette adresse n'a écrit que les chiffres du test (taux,
 * score, domaine d'envoi, date, compteur), sans son adresse ni rien de nominatif. Elle est listée à
 * part, avec la consigne de ne pas la supprimer, jamais comme une fiche à effacer.
 */
class GdprEraseCommand extends Command
{
    protected $signature = 'gdpr:erase {email : Adresse dont toutes les données sont effacées}
                            {--dry-run : Compter sans rien effacer}';

    protected $description = 'Efface toutes les données gardées pour une adresse email (droit à l\'effacement)';

    public function handle(HubSpotLeadService $hubspot): int
    {
        $email = mb_strtolower(trim($this->argument('email')));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('Adresse invalide.');

            return self::FAILURE;
        }
        $dryRun = (bool) $this->option('dry-run');
        $normalized = EmailHelper::normalize($email);

        $tests = Test::whereRaw('LOWER(visitor_email) = ?', [$email]);
        $hubspotIds = (clone $tests)->whereNotNull('hubspot_contact_id')->distinct()->pluck('hubspot_contact_id');
        $domainContactIds = (clone $tests)->whereNull('hubspot_contact_id')->whereNotNull('hubspot_domain_contact_id')
            ->distinct()->pluck('hubspot_domain_contact_id');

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

        DB::transaction(function () use ($queries, $dryRun) {
            foreach ($queries as $table => $query) {
                $count = $dryRun ? $query->count() : $query->delete();
                $this->line(($dryRun ? 'À effacer' : 'Effacé')." — {$table} : {$count}");
            }
        });

        // Les tests purgés emportent leur hubspot_contact_id : on cherche aussi la fiche par adresse
        try {
            $hubspotIds = $hubspotIds->push($hubspot->contactIdFor($email))->filter()->unique()->values();
        } catch (\Throwable $e) {
            $this->warn('HubSpot injoignable : chercher la fiche à la main ('.$e->getMessage().').');
        }

        foreach ($hubspotIds as $contactId) {
            $this->warn('Fiche HubSpot à effacer à la main : '.($hubspot->contactUrl((string) $contactId) ?? "contact {$contactId}"));
        }
        // La fiche propre de l'adresse l'emporte : une fiche à effacer n'est jamais présentée comme à garder
        $domainContactIds = $domainContactIds->diff($hubspotIds)->values();
        foreach ($domainContactIds as $contactId) {
            $this->line('Fiche HubSpot d\'un autre testeur du domaine : '.($hubspot->contactUrl((string) $contactId) ?? "contact {$contactId}")
                .' — aucune donnée nominative de cette adresse (seuls les chiffres de ses tests en alerte), ne pas la supprimer.');
        }
        $this->line('Alertes Slack éventuelles : à effacer dans Slack (canal des alertes spam).');

        \Log::info('GDPR erase', ['dry_run' => $dryRun, 'hubspot_contacts' => $hubspotIds->count(),
            'hubspot_domain_contacts' => $domainContactIds->count()]);

        return self::SUCCESS;
    }
}
