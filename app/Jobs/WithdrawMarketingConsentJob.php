<?php

namespace App\Jobs;

use App\Console\Concerns\PostsMailboxAlerts;
use App\Helpers\EmailHelper;
use App\Models\MarketingConsent;
use App\Services\HubSpotLeadService;
use App\Services\LoggerService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Retrait du consentement marketing dans HubSpot, en file avec réessais : une panne de l'API ne
 * doit pas perdre une désinscription (revue de f9c3644).
 */
class WithdrawMarketingConsentJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, PostsMailboxAlerts, Queueable;

    private LoggerService $logger;

    public int $tries = 5;

    public int $timeout = 30;

    public array $backoff = [60, 300, 1800, 7200];

    public function __construct(public string $email)
    {
        $this->onQueue('alerts');
    }

    public function handle(HubSpotLeadService $hubspot): void
    {
        // Consentement redonné entre-temps : ne pas l'écraser
        if (MarketingConsent::isActiveFor($this->email)) {
            return;
        }

        $hubspot->withdrawMarketingConsent($this->email);
    }

    /**
     * Les 5 essais ont échoué : HubSpot montre encore la personne comme consentante. Alerte dans le
     * canal technique (domaine seulement, pas l'adresse), pour relancer le job depuis la page « File
     * d'attente » de l'admin avant sa purge à 7 jours (queue:prune-failed) (revue r40). Seule la
     * classe de l'erreur part : son message peut contenir l'URL HubSpot, donc l'adresse (revue r41).
     */
    public function failed(?\Throwable $e): void
    {
        $this->logger = new LoggerService('marketing-consent');
        $domain = EmailHelper::domainOf($this->email) ?: 'unknown';
        $this->logger->error('HubSpot consent withdrawal failed after all retries', ['domain' => $domain]);
        $this->notifySlack(":rotating_light: A marketing consent withdrawal could not reach HubSpot after {$this->tries} tries (address @{$domain}). "
            ."Retry the failed job from the admin « File d'attente » page within 7 days, or withdraw the consent by hand in HubSpot."
            .($e ? ' Error: '.class_basename($e) : ''));
    }
}
