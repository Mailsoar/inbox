<?php

namespace Tests\Feature;

use App\Jobs\SendSpamAlertJob;
use App\Models\Test;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Une seule définition du dépassement et un seul écrivain du statut `timeout` (T-017).
 */
class TestTimeoutTest extends TestCase
{
    use RefreshDatabase;

    private function overdue(string $uid, string $status): Test
    {
        return Test::create([
            'unique_id' => $uid, 'visitor_email' => 'alice@example.com', 'visitor_ip' => '203.0.113.1',
            'status' => $status, 'timeout_at' => now()->subMinute(), 'expires_at' => now()->addDays(7),
        ]);
    }

    public function test_an_in_progress_test_past_its_deadline_is_timed_out_everywhere(): void
    {
        $test = $this->overdue('MS-TMO001', 'in_progress');

        $this->assertTrue($test->isTimedOut());
        $this->assertTrue($test->isFinished());
        $this->assertSame(1, Test::timedOut()->count());
    }

    public function test_the_sweep_times_out_open_tests_only_and_raises_the_alert(): void
    {
        Queue::fake();
        $open = $this->overdue('MS-TMO002', 'in_progress');
        $cancelled = $this->overdue('MS-TMO003', 'cancelled');

        $marked = Test::markOverdueAsTimedOut();

        $this->assertSame(['MS-TMO002'], $marked->pluck('unique_id')->all());
        $this->assertSame('timeout', $open->fresh()->status);
        $this->assertSame('cancelled', $cancelled->fresh()->status);
        Queue::assertPushed(SendSpamAlertJob::class, 1);
    }

    public function test_a_test_completed_meanwhile_is_not_overwritten(): void
    {
        $test = $this->overdue('MS-TMO004', 'in_progress');
        Test::whereKey($test->id)->update(['status' => 'completed']);

        $this->assertFalse($test->markTimedOut());
        $this->assertSame('completed', $test->fresh()->status);
    }

    public function test_the_repair_command_leaves_a_cancelled_test_alone(): void
    {
        $cancelled = Test::create([
            'unique_id' => 'MS-FIX001', 'visitor_email' => 'alice@example.com', 'visitor_ip' => '203.0.113.1',
            'status' => 'cancelled', 'expected_emails' => 3,
            'timeout_at' => now()->subHour(), 'expires_at' => now()->addDays(7),
        ]);
        $open = Test::create([
            'unique_id' => 'MS-FIX002', 'visitor_email' => 'bob@example.com', 'visitor_ip' => '203.0.113.1',
            'status' => 'pending', 'expected_emails' => 3,
            'timeout_at' => now()->subHour(), 'expires_at' => now()->addDays(7),
        ]);

        $this->artisan('test:fix-status', ['--test-id' => 'MS-FIX001'])->assertSuccessful();
        $this->artisan('test:fix-status', ['--test-id' => 'MS-FIX002'])->assertSuccessful();

        $this->assertSame('cancelled', $cancelled->fresh()->status);
        $this->assertSame('timeout', $open->fresh()->status);
    }
}
