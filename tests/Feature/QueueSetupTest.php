<?php

namespace Tests\Feature;

use App\Console\Commands\WatchEmailsCommand;
use App\Jobs\AnalyzeSendingDomainJob;
use App\Jobs\ProcessEmailAddressJob;
use App\Models\EmailAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * File de jobs : réservation plus longue que les jobs, doublons écartés, mêmes files pour le démon
 * et le planificateur de secours (T-050, T-021).
 */
class QueueSetupTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_running_job_is_not_handed_to_a_second_worker(): void
    {
        $account = EmailAccount::create(['email' => 'box@example.com', 'provider' => 'gmail', 'is_active' => true]);

        $this->assertGreaterThan((new ProcessEmailAddressJob($account))->timeout, config('queue.connections.database.retry_after'));
        $this->assertGreaterThan((new AnalyzeSendingDomainJob(1))->timeout, config('queue.connections.database.retry_after'));
    }

    public function test_the_domain_analysis_of_a_test_is_queued_once(): void
    {
        Queue::fake();

        foreach (range(1, 4) as $box) {
            AnalyzeSendingDomainJob::dispatch(42);
        }

        Queue::assertPushed(AnalyzeSendingDomainJob::class, 1);
    }

    public function test_the_scheduler_fallback_drains_the_daemon_queues(): void
    {
        $source = file_get_contents(app_path('Console/Commands/ProcessEmailAddresses.php'));

        $this->assertSame(['email-addresses', 'domain-analysis', 'alerts'], WatchEmailsCommand::QUEUES);
        $this->assertStringNotContainsString("->where('queue', 'email-addresses')", $source);
    }
}
