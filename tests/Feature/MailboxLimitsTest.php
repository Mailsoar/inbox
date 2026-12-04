<?php

namespace Tests\Feature;

use App\Jobs\ProcessEmailAddressJob;
use App\Models\EmailAccount;
use App\Models\EmailProvider;
use App\Models\Test;
use App\Services\EmailServiceFactory;
use App\Services\EmailServices\EmailServiceInterface;
use App\Services\EmailServices\MailboxUnavailableException;
use App\Services\MailboxConnectionGate;
use Carbon\Carbon;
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

    public function test_the_hourly_cap_spreads_the_checks_over_the_hour(): void
    {
        $this->travelTo(now()->startOfHour()->addMinute());
        $this->pendingTest();
        $this->service();

        // Plafond de 3 par heure : un relevé toutes les 20 minutes au plus, pas trois d'affilée
        foreach ([0, 1, 21, 22] as $minute) {
            $this->travelTo(now()->startOfHour()->addMinutes($minute + 1));
            DB::table('test_email_accounts')->update(['last_checked_at' => null]);
            $this->runJob();
        }

        $this->assertSame(2, $this->searches);
        $this->assertNull(DB::table('test_email_accounts')->value('check_error'));
    }

    public function test_a_spent_hourly_cap_is_recorded_on_the_test(): void
    {
        $this->travelTo(now()->startOfHour()->addMinutes(50));
        $this->pendingTest();
        $this->service();
        DB::table('email_connection_tracking')->insert([
            'email_account_id' => $this->account->id, 'hour_started_at' => now()->startOfHour(),
            'connections_count' => 3, 'last_connection_at' => now()->subMinutes(30), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->runJob();

        $this->assertSame(0, $this->searches);
        $this->assertStringContainsString('plafond horaire', (string) DB::table('test_email_accounts')->value('check_error'));
    }

    public function test_a_box_already_read_is_not_marked_unreachable_by_the_cap(): void
    {
        $this->travelTo(now()->startOfHour()->addMinutes(50));
        $this->pendingTest();
        DB::table('test_email_accounts')->update(['last_checked_at' => now()->subMinutes(30)]);
        $this->service();
        DB::table('email_connection_tracking')->insert([
            'email_account_id' => $this->account->id, 'hour_started_at' => now()->startOfHour(),
            'connections_count' => 3, 'last_connection_at' => now()->subMinutes(30), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->runJob();

        $this->assertSame(0, $this->searches);
        $this->assertNull(DB::table('test_email_accounts')->value('check_error'));
    }

    public function test_a_box_read_once_then_paused_for_long_is_marked_unreachable(): void
    {
        $this->pendingTest();
        // Lue il y a 45 minutes, en pause depuis : au-delà de deux intervalles de sa cadence (plafond 3/h : 40 min)
        DB::table('test_email_accounts')->update(['last_checked_at' => now()->subMinutes(45)]);
        $this->account->forceFill(['backoff_until' => now()->addMinutes(20)])->save();
        $this->service();

        $this->runJob();

        $this->assertStringContainsString('pause', (string) DB::table('test_email_accounts')->value('check_error'));
    }

    public function test_a_box_read_just_now_but_paused_past_the_test_end_is_marked_unreachable(): void
    {
        $this->pendingTest();
        // Lue il y a 2 minutes, mais en pause jusqu'après la fin du test : elle ne sera plus relue (revue r15)
        DB::table('test_email_accounts')->update(['last_checked_at' => now()->subMinutes(2)]);
        $this->account->forceFill(['backoff_until' => now()->addMinutes(45)])->save();
        $this->service();

        $this->runJob();

        $this->assertStringContainsString('pause', (string) DB::table('test_email_accounts')->value('check_error'));
    }

    public function test_a_box_read_just_now_with_a_short_pause_keeps_counting(): void
    {
        $this->pendingTest();
        // Pause finie bien avant la fin du test : relue d'ici là, pas d'erreur (revue r16)
        DB::table('test_email_accounts')->update(['last_checked_at' => now()->subMinutes(2)]);
        $this->account->forceFill(['backoff_until' => now()->addMinutes(5)])->save();
        $this->service();

        $this->runJob();

        $this->assertNull(DB::table('test_email_accounts')->value('check_error'));
    }

    public function test_a_capped_box_resumes_at_the_next_hour(): void
    {
        $gate = app(MailboxConnectionGate::class);
        $this->travelTo(now()->startOfHour()->addMinutes(50));

        $this->assertTrue($gate->resumesAt($this->account, 'cap')->equalTo(now()->startOfHour()->addHour()));
        $this->account->backoff_until = now()->addMinutes(20);
        $this->assertTrue($gate->resumesAt($this->account, 'backoff')->equalTo(now()->addMinutes(20)->startOfSecond()));
    }

    public function test_a_gmail_daily_quota_pauses_the_box(): void
    {
        $this->pendingTest();
        $this->service(new MailboxUnavailableException('API Gmail : HTTP 403 (dailylimitexceeded)'));

        $this->runJob();

        $this->assertNotNull($this->account->fresh()->backoff_until);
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

        // Un contrôle toutes les 20 minutes, comme le planificateur : la cadence (3 par heure) est respectée
        $this->travelTo(now()->startOfHour()->addMinute());
        $this->artisan('email:check-connections');
        $this->assertTrue($this->account->fresh()->is_active);

        $this->travel(21)->minutes();
        $this->artisan('email:check-connections');
        $this->assertTrue($this->account->fresh()->is_active);
        Http::assertSent(fn ($request) => str_contains((string) $request['text'], 'Mailbox disconnected'));

        $this->travel(21)->minutes();
        $this->artisan('email:check-connections');
        $this->assertFalse($this->account->fresh()->is_active);
    }

    public function test_the_connection_check_leaves_a_paused_box_alone_and_a_throttle_never_disables(): void
    {
        Mail::fake();
        Http::fake(['slack.com/*' => Http::response(['ok' => true])]);
        $this->service(connection: ['status' => false, 'error' => '[LIMIT] too many connections']);

        $this->account->forceFill(['backoff_until' => now()->addMinutes(30)])->save();
        $before = $this->account->fresh()->connection_status;
        $this->artisan('email:check-connections');
        $this->assertSame($before, $this->account->fresh()->connection_status);

        $this->account->forceFill(['backoff_until' => null])->save();
        foreach (range(1, 4) as $run) {
            $this->artisan('email:check-connections');
        }
        $this->assertTrue($this->account->fresh()->is_active);
    }

    public function test_the_connection_check_is_counted_by_the_gate_and_respects_the_cap(): void
    {
        // Le contrôle de connexion se connectait hors de la porte : cadence et plafond sous-comptés (T-065)
        Mail::fake();
        $this->travelTo(now()->startOfHour()->addMinute());
        $this->service();

        $this->artisan('email:check-connections');
        $this->assertSame(1, (int) DB::table('email_connection_tracking')->value('connections_count'));

        // Plafond de l'heure consommé : pas de connexion de plus
        DB::table('email_connection_tracking')->update(['connections_count' => 3]);
        $checkedAt = $this->account->fresh()->last_connection_check;
        $this->travel(5)->minutes();
        $this->artisan('email:check-connections');
        $this->assertSame(3, (int) DB::table('email_connection_tracking')->value('connections_count'));
        $this->assertEquals($checkedAt, $this->account->fresh()->last_connection_check);
    }

    public function test_a_throttled_connection_check_pauses_the_box(): void
    {
        Mail::fake();
        Http::fake(['slack.com/*' => Http::response(['ok' => true])]);
        $this->service(connection: ['status' => false, 'error' => '[LIMIT] too many connections']);

        $this->artisan('email:check-connections');

        $this->assertTrue(Carbon::parse($this->account->fresh()->backoff_until)->isFuture());
    }

    public function test_a_box_read_just_now_is_not_checked_again(): void
    {
        // Le relevé vient de passer : un contrôle prendrait sur le budget horaire et retarderait le
        // relevé suivant des résultats (revue r20)
        Mail::fake();
        $this->account->forceFill(['connection_status' => 'success'])->save();
        $this->service();
        app(MailboxConnectionGate::class)->record($this->account);

        $this->artisan('email:check-connections');

        $this->assertSame(1, (int) DB::table('email_connection_tracking')->value('connections_count'));
    }

    public function test_a_throttle_reported_under_message_pauses_the_box(): void
    {
        // Gmail et Outlook rendent le motif sous 'message' : il était perdu (revue r21)
        Mail::fake();
        Http::fake(['slack.com/*' => Http::response(['ok' => true])]);
        $this->service(connection: ['success' => false, 'message' => 'Erreur de connexion: [LIMIT] too many connections']);

        $this->artisan('email:check-connections');

        $this->assertTrue(Carbon::parse($this->account->fresh()->backoff_until)->isFuture());
    }

    public function test_a_failing_box_read_just_now_is_still_checked(): void
    {
        // Une boîte en échec n'est pas laissée sur la cadence : son échec doit être compté (revue r21)
        Mail::fake();
        $this->account->forceFill(['connection_status' => 'error'])->save();
        $this->service(connection: ['status' => false, 'error' => 'Connection reset']);
        app(MailboxConnectionGate::class)->record($this->account);

        $this->artisan('email:check-connections');

        $this->assertSame(2, (int) DB::table('email_connection_tracking')->value('connections_count'));
    }

    public function test_a_login_lockout_is_not_paused_as_a_throttle_by_the_connection_check(): void
    {
        // « Too many login failures » : identifiants refusés, la boîte à mot de passe finit
        // désactivée au lieu d'être retentée toutes les 30 minutes (revue r33)
        Mail::fake();
        Http::fake(['slack.com/*' => Http::response(['ok' => true])]);
        $this->service(connection: ['success' => false, 'message' => 'AUTHENTICATIONFAILED Too many login failures']);

        foreach (range(1, 3) as $run) {
            $this->artisan('email:check-connections');
            $this->travel(21)->minutes();
        }

        $this->assertFalse((bool) $this->account->fresh()->is_active);
    }

    public function test_a_login_refusal_on_a_fetch_pauses_the_box(): void
    {
        // webklex rend le refus IMAP sans authFailure : reconnu au texte, la boîte se met en pause
        // au lieu de renvoyer un LOGIN refusé à chaque relevé (revue r34)
        $test = $this->pendingTest();
        $this->service(new MailboxUnavailableException('Boîte injoignable : NO [AUTHENTICATIONFAILED] Too many login failures'));

        (new ProcessEmailAddressJob($this->account->fresh()))->handle();

        $this->assertTrue(Carbon::parse($this->account->fresh()->backoff_until)->isFuture());
    }

    public function test_a_box_paused_by_a_refused_fetch_is_still_disabled_by_the_check(): void
    {
        // La pause du relevé n'empêche pas la vérification de compter le refus (revue r35)
        Mail::fake();
        Http::fake(['slack.com/*' => Http::response(['ok' => true])]);
        $this->pendingTest();
        // Comme FindsTestMessages : l'exception webklex passe par from()
        $this->service(MailboxUnavailableException::from(new \Exception('NO [AUTHENTICATIONFAILED] Authentication failed.')),
            ['success' => false, 'message' => 'NO [AUTHENTICATIONFAILED] Authentication failed.']);
        $this->runJob();
        $this->assertSame('failed', $this->account->fresh()->connection_status);

        foreach (range(1, 3) as $run) {
            $this->artisan('email:check-connections');
            $this->travel(21)->minutes();
        }

        $this->assertFalse((bool) $this->account->fresh()->is_active);
    }
}
