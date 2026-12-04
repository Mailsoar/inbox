<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

/**
 * Les tâches qui se connectent aux boîtes du panel ne tournent qu'en production : le dev relie les
 * mêmes boîtes et doublerait les connexions.
 */
class ScheduleEnvironmentTest extends TestCase
{
    private const MAILBOX_TASKS = ['oauth:refresh-tokens', 'email:check-connections', 'microsoft:repair-accounts', 'email:retest-disabled'];

    /** @return array<int, string> commandes planifiées qui tournent dans cet environnement */
    private function commandsRunningIn(string $env): array
    {
        return collect(app(Schedule::class)->events())
            ->filter(fn (Event $event) => $event->runsInEnvironment($env))
            ->map(fn (Event $event) => $event->command)
            ->all();
    }

    public function test_mailbox_tasks_do_not_run_on_dev(): void
    {
        $dev = implode(' ', $this->commandsRunningIn('local'));

        foreach (self::MAILBOX_TASKS as $task) {
            $this->assertStringNotContainsString($task, $dev);
        }
        $this->assertStringContainsString('emails:process-optimized', $dev);
    }

    public function test_mailbox_tasks_still_run_in_production(): void
    {
        $prod = implode(' ', $this->commandsRunningIn('production'));

        foreach (self::MAILBOX_TASKS as $task) {
            $this->assertStringContainsString($task, $prod);
        }
    }

    public function test_production_ids_are_defaults_in_production_only(): void
    {
        // Sans clé dans le .env, le dev n'écrit plus dans le canal Slack ni le portail HubSpot de la
        // production, et son callback Gmail suit APP_URL (T-059)
        $services = function (string $env): array {
            // Le .env de ce checkout définit GMAIL_REDIRECT_URI : masqué, comme en production
            $keys = ['APP_ENV' => $env, 'GMAIL_REDIRECT_URI' => null];
            $saved = [$_SERVER, $_ENV, getenv('GMAIL_REDIRECT_URI')];
            foreach ($keys as $key => $value) {
                unset($_SERVER[$key], $_ENV[$key]);
                if ($value !== null) {
                    $_SERVER[$key] = $_ENV[$key] = $value;
                }
            }
            putenv('GMAIL_REDIRECT_URI');
            try {
                return require config_path('services.php');
            } finally {
                [$_SERVER, $_ENV] = $saved;
                if ($saved[2] !== false) {
                    putenv('GMAIL_REDIRECT_URI='.$saved[2]);
                }
            }
        };

        $local = $services('local');
        $this->assertNull($local['slack_feedback']['alerts_channel_id']);
        $this->assertNull($local['hubspot']['portal_id']);
        $this->assertNull($local['hubspot']['lead_owners']['fr']['id']);
        $this->assertStringEndsWith('/oauth/gmail/callback', $local['gmail']['redirect']);
        $this->assertStringNotContainsString('inbox.mailsoar.com', $local['gmail']['redirect']);

        // La production n'a pas ces clés dans son .env : elle garde ses valeurs
        $production = $services('production');
        $this->assertSame('C0A3W5GAECE', $production['slack_feedback']['alerts_channel_id']);
        $this->assertSame('https://inbox.mailsoar.com/oauth/gmail/callback', $production['gmail']['redirect']);
    }

    public function test_failed_jobs_are_pruned_everywhere(): void
    {
        // failed_jobs garde l'adresse des retraits de consentement : purgé après 7 jours (T-062)
        $this->assertStringContainsString('queue:prune-failed --hours=168', implode(' ', $this->commandsRunningIn('local')));
        $this->assertStringContainsString('queue:prune-failed --hours=168', implode(' ', $this->commandsRunningIn('production')));
    }
}
