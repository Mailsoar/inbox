<?php

namespace App\Jobs;

use App\Models\Test;
use App\Services\SendingDomainAnalyzer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Analyse l'authentification du domaine d'envoi, une fois le premier email reçu.
 *
 * Hors du chemin de traitement des emails : les requêtes DNS et les deux
 * récupérations HTTP (logo BIMI, certificat) ne doivent pas rallonger le
 * relevé des boîtes, qui est le chemin critique du démon.
 */
class AnalyzeSendingDomainJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    // Sous QUEUE_RETRY_AFTER (180 s) : marge pour les requêtes DNS réessayées une fois (revue r12)
    public int $timeout = 85;

    /** Une analyse par test à la fois : chaque boîte qui reçoit l'email la demandait (T-050). */
    public function uniqueId(): string
    {
        return 'analyze-domain-'.$this->testId;
    }

    public int $uniqueFor = 600;

    public function __construct(public int $testId)
    {
        $this->onQueue('domain-analysis');
    }

    public function handle(SendingDomainAnalyzer $analyzer): void
    {
        $test = Test::with('results')->find($this->testId);

        if (! $test) {
            return;
        }

        // Un seul passage par test, même si plusieurs emails arrivent de front.
        if ($test->domain_analyzed_at !== null) {
            return;
        }

        if ($test->results->isEmpty()) {
            return;
        }

        try {
            $analysis = $analyzer->analyze($test);
        } catch (\Throwable $e) {
            // Un diagnostic raté ne doit pas priver le visiteur de ses résultats.
            Log::warning('[AnalyzeSendingDomain] Analyse en échec', [
                'test_id' => $test->unique_id,
                'attempt' => $this->attempts(),
                'error' => $e->getMessage(),
            ]);

            // Unique, ce job écarte les demandes des autres boîtes : il se réessaie lui-même une fois,
            // sans quoi l'analyse resterait « en cours » sur la page (revue r14). release() garde le verrou.
            if ($this->attempts() < $this->tries) {
                $this->release(60);

                return;
            }

            $this->closeWithoutAnalysis();

            return;
        }

        $test->forceFill([
            'sending_domain' => isset($analysis['domain']) ? strtolower($analysis['domain']) : null,
            'domain_analysis' => $analysis,
            'domain_analyzed_at' => now(),
        ])->save();

        Log::info('[AnalyzeSendingDomain] Analyse enregistrée', [
            'test_id' => $test->unique_id,
            'domain' => $analysis['domain'] ?? null,
        ]);
    }

    /**
     * Job tué ou délai dépassé au dernier essai : l'analyse est close aussi (revue r16).
     */
    public function failed(?\Throwable $e): void
    {
        $this->closeWithoutAnalysis();
    }

    /**
     * Analyse close sans données : la page affiche les résultats sans le détail DNS au lieu de
     * « analyse en cours » à chaque poll (revue r15). Une re-vérification admin la relance.
     */
    private function closeWithoutAnalysis(): void
    {
        Test::whereKey($this->testId)->whereNull('domain_analyzed_at')
            ->update(['domain_analysis' => null, 'domain_analyzed_at' => now()]);
    }
}
