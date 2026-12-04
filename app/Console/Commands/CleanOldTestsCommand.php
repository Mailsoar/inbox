<?php

namespace App\Console\Commands;

use App\Jobs\WithdrawMarketingConsentJob;
use App\Models\EmailVerification;
use App\Models\MarketingConsent;
use App\Models\Test;
use App\Models\TestResult;
use App\Models\TrustedDevice;
use App\Models\UserPreference;
use App\Models\VerificationRateLimit;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class CleanOldTestsCommand extends Command
{
    protected $signature = 'tests:clean 
                            {--force : Force deletion without confirmation}
                            {--dry-run : Show what would be deleted without actually deleting}';

    protected $description = 'Clean old tests based on TEST_RETENTION_DAYS setting';

    public function handle()
    {
        $dryRun = $this->option('dry-run');
        $force = $this->option('force');

        // Récupérer la configuration de rétention
        $testRetentionDays = config('mailsoar.test_retention_days', 7);
        $cutoffDate = Carbon::now()->subDays($testRetentionDays);

        // Archiver les métriques du jour avant de supprimer
        if (! $dryRun) {
            $this->info('📊 Archivage des métriques avant suppression...');
            $this->call('metrics:archive', ['--date' => Carbon::today()->format('Y-m-d'), '--force' => true]);
            $this->info('');
        }

        $this->info('===========================================');
        $this->info('🧹 Nettoyage des tests anciens');
        $this->info('===========================================');
        $this->info('Configuration:');
        $this->info("- Rétention des tests: {$testRetentionDays} jours");
        $this->info("- Date limite: {$cutoffDate->format('Y-m-d H:i:s')}");
        $this->info('');

        // Une seule confirmation pour tout : répondre « non » ne purge rien (revue de f9c3644)
        if (! $dryRun && ! $force && ! $this->confirm('⚠️  Supprimer les tests expirés et purger les données personnelles expirées ?')) {
            $this->info('Annulé.');

            return 0;
        }

        $status = $this->cleanTests($cutoffDate, $testRetentionDays, $dryRun);

        // Les tables de données personnelles qui ne suivent pas les tests sont purgées à chaque
        // passage, même sans test à supprimer (T-032).
        $this->purgePersonalData($cutoffDate, $dryRun);

        return $status;
    }

    private function cleanTests(Carbon $cutoffDate, int $testRetentionDays, bool $dryRun): int
    {
        // Compter les tests à supprimer (basé sur created_at)
        $oldTests = Test::where('created_at', '<', $cutoffDate)->count();

        if ($oldTests === 0) {
            $this->info('✅ Aucun test à nettoyer.');

            return 0;
        }

        $this->warn("Tests à supprimer: {$oldTests}");

        if ($dryRun) {
            $this->line('');
            $this->warn('🔍 MODE DRY-RUN - Aucune suppression effectuée');

            return 0;
        }

        $this->info('🗑️  Suppression en cours...');

        try {
            // Par lots, chacun dans sa transaction : pas de transaction géante ni de liste d'ids
            // entière en mémoire (T-050). Les résultats et le pivot partent en cascade (T-031).
            $deletedTests = 0;
            $deletedEmails = 0;
            Test::where('created_at', '<', $cutoffDate)
                ->select('id')
                ->chunkById(500, function ($tests) use (&$deletedTests, &$deletedEmails) {
                    DB::transaction(function () use ($tests, &$deletedTests, &$deletedEmails) {
                        $ids = $tests->pluck('id');
                        $deletedEmails += TestResult::whereIn('test_id', $ids)->delete();
                        $deletedTests += Test::whereIn('id', $ids)->delete();
                    });
                });

            $this->info("✅ Tests supprimés: {$deletedTests} ; emails supprimés: {$deletedEmails}");

            \Log::info('Test cleanup completed', [
                'deleted_tests' => $deletedTests,
                'deleted_emails' => $deletedEmails,
                'retention_days' => $testRetentionDays,
                'cutoff_date' => $cutoffDate->format('Y-m-d H:i:s'),
            ]);
        } catch (\Exception $e) {
            $this->error('❌ Erreur lors du nettoyage: '.$e->getMessage());
            \Log::error('Test cleanup failed', ['error' => $e->getMessage()]);

            return 1;
        }

        return 0;
    }

    /**
     * Codes de vérification, appareils de confiance, compteurs de limite et préférences de langue
     * gardent une adresse ou une IP : chacun a sa durée, aucun ne survit à son usage (T-032).
     */
    private function purgePersonalData(Carbon $cutoffDate, bool $dryRun): void
    {
        $queries = [
            // Un code sert une heure ; la session qu'il ouvre, 12 h
            'email_verifications' => EmailVerification::where('created_at', '<', now()->subDay()),
            'trusted_devices' => TrustedDevice::where('expires_at', '<', now()),
            // Fenêtres de limite terminées (journalières ou glissantes de 24 h)
            'verification_rate_limits' => VerificationRateLimit::where('reset_at', '<', now()->subDay()),
            // Langue préférée d'une adresse qui n'a plus ni test ni appareil de confiance
            'user_preferences' => UserPreference::where('updated_at', '<', $cutoffDate)
                ->whereNotExists(fn ($q) => $q->from('tests')->whereRaw('LOWER(tests.visitor_email) = LOWER(user_preferences.email)'))
                ->whereNotExists(fn ($q) => $q->from('trusted_devices')->whereRaw('LOWER(trusted_devices.email) = LOWER(user_preferences.email)')),
        ];

        foreach ($queries as $table => $query) {
            $count = $dryRun ? $query->count() : $query->delete();
            $this->line(($dryRun ? '   - à purger, ' : '   - purgé, ')."{$table}: {$count}");
        }

        $this->purgeExpiredConsents($dryRun);
    }

    /**
     * Consentements marketing sans activité depuis 3 ans, retirés compris (décision du 2026-12-04).
     * Un consentement encore actif est aussi retiré dans HubSpot : plus de prospection sur un
     * consentement qui n'existe plus ici.
     */
    private function purgeExpiredConsents(bool $dryRun): void
    {
        $expired = MarketingConsent::where('updated_at', '<', now()->subYears(MarketingConsent::RETENTION_YEARS));
        if ($dryRun) {
            $this->line('   - à purger, marketing_consents: '.$expired->count());

            return;
        }

        // Chaque lot relu sous verrou avec la condition de date : un consentement renouvelé entre la
        // lecture et la suppression reste ; suppression et job de retrait (file en base) partent
        // dans la même transaction (revue r41)
        $cutoff = now()->subYears(MarketingConsent::RETENTION_YEARS);
        $count = 0;
        $expired->select('id')->chunkById(500, function ($ids) use (&$count, $cutoff) {
            DB::transaction(function () use ($ids, &$count, $cutoff) {
                $consents = MarketingConsent::whereIn('id', $ids->pluck('id'))
                    ->where('updated_at', '<', $cutoff)->lockForUpdate()->get(['id', 'email', 'withdrawn_at']);
                $count += MarketingConsent::whereIn('id', $consents->pluck('id'))->delete();
                foreach ($consents->whereNull('withdrawn_at') as $consent) {
                    WithdrawMarketingConsentJob::dispatch($consent->email);
                }
            });
        });
        $this->line("   - purgé, marketing_consents: {$count}");
    }
}
