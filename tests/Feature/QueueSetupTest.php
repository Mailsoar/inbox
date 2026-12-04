<?php

namespace Tests\Feature;

use App\Console\Commands\WatchEmailsCommand;
use App\Jobs\AnalyzeSendingDomainJob;
use App\Jobs\ProcessEmailAddressJob;
use App\Models\AdminUser;
use App\Models\EmailAccount;
use App\Models\Test;
use App\Models\TestResult;
use App\Services\SendingDomainAnalyzer;
use Illuminate\Contracts\Queue\Job;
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
        $this->assertEqualsCanonicalizing(WatchEmailsCommand::QUEUES, WatchEmailsCommand::FALLBACK_QUEUES);
        $this->assertSame('alerts', WatchEmailsCommand::FALLBACK_QUEUES[0]);
        $this->assertStringContainsString('WatchEmailsCommand::FALLBACK_QUEUES)', $source);
        $this->assertStringNotContainsString("->where('queue', 'email-addresses')", $source);
    }

    public function test_a_failed_domain_analysis_retries_itself_once(): void
    {
        $test = Test::create(['unique_id' => 'MS-ANA001', 'visitor_email' => 'alice@example.com', 'visitor_ip' => '203.0.113.1',
            'timeout_at' => now()->addMinutes(30), 'expires_at' => now()->addDays(7)]);
        $account = EmailAccount::create(['email' => 'box@example.com', 'provider' => 'gmail', 'is_active' => true]);
        TestResult::create(['test_id' => $test->id, 'email_account_id' => $account->id, 'placement' => 'inbox',
            'from_email' => 'news@sender.example', 'subject' => 'MS-ANA001', 'folder_name' => 'INBOX', 'size_bytes' => 1,
            'raw_headers' => '', 'email_date' => now()]);
        $analyzer = $this->mock(SendingDomainAnalyzer::class);
        $analyzer->shouldReceive('analyze')->andThrow(new \RuntimeException('DNS'));

        $first = $this->jobOnAttempt($test->id, 1);
        $first->handle($analyzer);
        $last = $this->jobOnAttempt($test->id, 2);
        $last->handle($analyzer);

        $first->job->shouldHaveReceived('release')->with(60)->once();
        $last->job->shouldNotHaveReceived('release');
        $this->assertNotNull($test->fresh()->domain_analyzed_at);
    }

    private function jobOnAttempt(int $testId, int $attempt): AnalyzeSendingDomainJob
    {
        $job = new AnalyzeSendingDomainJob($testId);
        $queued = \Mockery::spy(Job::class);
        $queued->shouldReceive('attempts')->andReturn($attempt);
        $job->setJob($queued);

        return $job;
    }

    public function test_a_killed_last_attempt_closes_the_analysis_and_a_recheck_reopens_it(): void
    {
        Queue::fake();
        $test = Test::create(['unique_id' => 'MS-ANA002', 'visitor_email' => 'alice@example.com', 'visitor_ip' => '203.0.113.1',
            'timeout_at' => now()->addMinutes(30), 'expires_at' => now()->addDays(7), 'status' => 'completed']);

        (new AnalyzeSendingDomainJob($test->id))->failed(new \RuntimeException('timeout'));
        $this->assertNotNull($test->fresh()->domain_analyzed_at);

        $admin = AdminUser::create(['name' => 'S', 'email' => 's@example.com', 'role' => 'super_admin', 'is_active' => true]);
        $this->actingAs($admin, 'admin')->patch(route('admin.tests.force-recheck', $test));

        $this->assertNull($test->fresh()->domain_analyzed_at);
        Queue::assertPushed(AnalyzeSendingDomainJob::class);
    }
}
