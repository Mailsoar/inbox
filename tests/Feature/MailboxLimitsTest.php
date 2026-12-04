<?php

namespace Tests\Feature;

use App\Jobs\ProcessEmailAddressJob;
use App\Models\EmailAccount;
use App\Models\EmailProvider;
use App\Models\Test;
use App\Services\EmailServiceFactory;
use App\Services\EmailServices\EmailServiceInterface;
use App\Services\EmailServices\MailboxUnavailableException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Limites de connexion appliquées aux relevés (T-019) ; compte à mot de passe désactivé après
 * plusieurs échecs, alerte émise avant (T-020).
 */
class MailboxLimitsTest extends TestCase
{
    use RefreshDatabase;

    private EmailAccount $account;

    private int $searches = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        EmailProvider::create([
            'name' => 'yahoo', 'display_name' => 'Yahoo', 'type' => 'b2c', 'is_valid' => true, 'detection_priority' => 10,
            'max_connections_per_hour' => 3, 'connection_backoff_minutes' => 45,
        ]);
        $this->account = EmailAccount::create([
            'email' => 'box@example.com', 'provider' => 'yahoo', 'auth_type' => 'password', 'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        EmailServiceFactory::resolveUsing(null);
        parent::tearDown();
    }

    private function pendingTest(): Test
    {
        $test = Test::create([
            'unique_id' => 'MS-LIM001', 'visitor_email' => 'alice@example.com', 'visitor_ip' => '203.0.113.1',
            'status' => 'in_progress', 'expected_emails' => 1,
            'timeout_at' => now()->addMinutes(30), 'expires_at' => now()->addDays(7),
        ]);
        $test->emailAccounts()->attach($this->account->id, ['email_received' => false]);

        return $test;
    }

    private function service(?\Throwable $failure = null, array $connection = ['status' => true]): void
    {
        $service = \Mockery::mock(EmailServiceInterface::class);
        $service->shouldReceive('searchForTests')->andReturnUsing(function () use ($failure) {
            $this->searches++;
            if ($failure) {
                throw $failure;
            }

            return [];
        });
        $service->shouldReceive('testConnection')->andReturn($connection);
        EmailServiceFactory::resolveUsing(fn () => $service);
    }

    private function runJob(): void
    {
        (new ProcessEmailAddressJob($this->account->fresh()))->handle();
    }

    public function test_a_box_in_backoff_is_not_checked(): void
    {
        $this->pendingTest();
        $this->account->forceFill(['backoff_until' => now()->addMinutes(10)])->save();
        $this->service();

        $this->runJob();

        $this->assertSame(0, $this->searches);
    }

    public function test_the_hourly_connection_limit_of_the_provider_is_applied(): void
    {
        $this->pendingTest();
        $this->service();

        for ($i = 0; $i < 5; $i++) {
            DB::table('test_email_accounts')->update(['last_checked_at' => null]);
            $this->runJob();
        }

        $this->assertSame(3, $this->searches);
        $this->assertSame(3, (int) DB::table('email_connection_tracking')->sum('connections_count'));
    }

    public function test_a_provider_throttle_pauses_the_box(): void
    {
        $this->pendingTest();
        $this->service(new MailboxUnavailableException('Boîte injoignable : [LIMIT] too many connections'));

        $this->runJob();

        $this->assertEqualsWithDelta(45, now()->diffInMinutes($this->account->fresh()->backoff_until), 1);
    }

    public function test_a_password_box_is_disabled_only_after_repeated_failures_and_alerted_before(): void
    {
        Mail::fake();
        config(['services.slack_feedback.bot_token' => 'xoxb-test', 'services.slack_feedback.alerts_channel_id' => 'C1']);
        Http::fake(['slack.com/*' => Http::response(['ok' => true])]);
        $this->service(connection: ['status' => false, 'error' => 'AUTHENTICATE failed']);

        $this->artisan('email:check-connections');
        $this->assertTrue($this->account->fresh()->is_active);

        $this->artisan('email:check-connections');
        $this->assertTrue($this->account->fresh()->is_active);
        Http::assertSent(fn ($request) => str_contains((string) $request['text'], 'Mailbox disconnected'));

        $this->artisan('email:check-connections');
        $this->assertFalse($this->account->fresh()->is_active);
    }
}
