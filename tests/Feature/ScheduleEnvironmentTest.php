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
    private const MAILBOX_TASKS = ['oauth:refresh-tokens', 'email:check-connections', 'microsoft:repair-accounts'];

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
}
