<?php

namespace App\Jobs;

use App\Models\MarketingConsent;
use App\Services\HubSpotLeadService;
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
    use Dispatchable, InteractsWithQueue, Queueable;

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
}
