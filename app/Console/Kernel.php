<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        // La détection courante est assurée par le démon `emails:watch`, à
        // cadence rapprochée. Ces deux tâches ne servent plus que de filet de
        // sécurité si le démon est arrêté : espacées, elles ne consomment pas
        // le quota horaire de connexions des fournisseurs.
        $schedule->command('emails:process-optimized')
            ->everyFiveMinutes()
            ->withoutOverlapping(10)  // Timeout de 10 minutes pour éviter les chevauchements
            ->runInBackground()
            ->appendOutputTo(storage_path('logs/email-processing-optimized.log'));

        // Traiter la queue des jobs ProcessEmailAddressJob
        // Pas besoin de withoutOverlapping car les jobs sont ShouldBeUnique
        // timeout=50 : Ne prend plus de nouveaux jobs après 50 secondes
        // Les jobs en cours peuvent continuer jusqu'à leur propre timeout (120 sec)
        $schedule->command('emails:process-addresses --timeout=50')
            ->everyFiveMinutes()
            ->runInBackground()
            ->appendOutputTo(storage_path('logs/email-queue-processing.log'));

        // emails:process-addresses draine aussi alerts (en premier) et domain-analysis (FALLBACK_QUEUES) :
        // démon arrêté, alertes Slack et retraits de consentement HubSpot passent toutes les 5 min (T-021)

        // Les tâches suivantes qui se connectent aux boîtes du panel sont réservées à la production.
        // Le dev relie les mêmes boîtes (import du 2026-12-04) et doublerait les connexions
        // comptées par les fournisseurs ; un relevé de test y renouvelle le jeton à la demande.

        // Rafraîchir les tokens OAuth toutes les 30 minutes
        $schedule->command('oauth:refresh-tokens')
            ->environments(['production'])
            ->everyThirtyMinutes()
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/oauth-refresh.log'));

        // Vérifier les connexions email toutes les 20 minutes
        // Laravel n'a pas de méthode everyTwentyMinutes(), on utilise cron
        $schedule->command('email:check-connections')
            ->environments(['production'])
            ->cron('*/20 * * * *')  // Toutes les 20 minutes
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/email-connection-check.log'));

        // Réparer les comptes Microsoft défaillants toutes les heures
        $schedule->command('microsoft:repair-accounts')
            ->environments(['production'])
            ->hourly()
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/microsoft-repair.log'));

        // Retester chaque matin les boîtes désactivées par la vérification : réactivées si elles
        // répondent de nouveau ; abandonnées après 7 retests ratés d'affilée, ou au lieu d'une 3e
        // réactivation quand les 2 précédentes ont été suivies d'une coupure en moins de 7 jours
        $schedule->command('email:retest-disabled')
            ->environments(['production'])
            ->dailyAt('09:30')
            ->timezone('Europe/Paris')
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/email-retest-disabled.log'));

        // Jobs en échec (failed_jobs) gardés 7 jours : ils contiennent l'adresse des retraits de
        // consentement et d'autres données de job (T-062)
        $schedule->command('queue:prune-failed --hours=168')
            ->dailyAt('03:30')
            ->timezone('Europe/Paris')
            ->appendOutputTo(storage_path('logs/queue-prune.log'));

        // Nettoyer les métriques anciennes une fois par jour à 3h du matin
        $schedule->command('metrics:clean')
            ->dailyAt('03:00')
            ->timezone('Europe/Paris')
            ->appendOutputTo(storage_path('logs/metrics-cleanup.log'));

        // Archiver les métriques chaque jour à 23h55
        $schedule->command('metrics:archive')
            ->dailyAt('23:55')
            ->timezone('Europe/Paris')
            ->appendOutputTo(storage_path('logs/metrics-archive.log'));

        // Nettoyer les tests anciens une fois par jour à 2h du matin
        $schedule->command('tests:clean --force')
            ->dailyAt('02:00')
            ->timezone('Europe/Paris')
            ->appendOutputTo(storage_path('logs/tests-cleanup.log'));

        // Entrées expirées du cache fichier jamais relues (corps de messages IMAP), T-065
        $schedule->command('cache:prune-files')
            ->dailyAt('04:00')
            ->timezone('Europe/Paris')
            ->appendOutputTo(storage_path('logs/cache-prune.log'));
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
