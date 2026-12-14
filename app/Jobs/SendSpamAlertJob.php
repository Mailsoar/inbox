<?php

namespace App\Jobs;

use App\Models\Test;
use App\Services\SpamAlertService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Alerte Slack de fin de test, hors du chemin de traitement des emails :
 * une panne de Slack ne doit jamais ralentir ni faire échouer le relevé.
 */
class SendSpamAlertJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    // Verrou HubSpot du domaine ou de l'adresse (attente de 3 s), jusqu'à six appels HubSpot de 10 s (404
    // sur la fiche du domaine puis 409 à la création) et Slack (SpamAlertService::SLACK_TIMEOUT_SECONDS,
    // 10 s) : 73 s au pire. Fixé à l'envoi dans la file : le démon emails:watch, qui envoie ce job pour
    // les tests qu'il passe en timeout ou termine, est à redémarrer si cette valeur change, sinon il
    // garde l'ancienne jusqu'à son recyclage horaire (.claude/workflows.md)
    public int $timeout = 90;

    public array $backoff = [60, 300];

    public function __construct(public int $testId)
    {
        $this->onQueue('alerts');
    }

    public function handle(SpamAlertService $alerts): void
    {
        $test = Test::find($this->testId);

        if (! $test) {
            return;
        }

        // Dernier essai : un verrou HubSpot encore occupé ne retient plus l'alerte (T-067)
        $outcome = $alerts->handle($test, false, $this->attempts() >= $this->tries);

        Log::info('[SpamAlert] Test évalué', ['test_id' => $test->unique_id, 'outcome' => $outcome]);
    }
}
