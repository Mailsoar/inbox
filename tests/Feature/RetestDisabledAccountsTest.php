<?php

namespace Tests\Feature;

use App\Models\EmailAccount;
use App\Models\EmailProvider;
use App\Services\EmailServiceFactory;
use App\Services\EmailServices\EmailServiceInterface;
use App\Services\MailboxConnectionGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Retest quotidien des boîtes désactivées par la vérification des connexions : réactivées si elles
 * répondent, abandonnées après 7 jours ; les boîtes désactivées à la main ne sont pas touchées.
 */
class RetestDisabledAccountsTest extends TestCase
{
    use RefreshDatabase;

    private int $connections = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.slack_feedback.bot_token' => 'xoxb-test', 'services.slack_feedback.alerts_channel_id' => 'C123']);
        Http::fake(['slack.com/*' => Http::response(['ok' => true])]);
        EmailProvider::create([
            'name' => 'yahoo', 'display_name' => 'Yahoo', 'type' => 'b2c', 'is_valid' => true, 'detection_priority' => 10,
            'max_connections_per_hour' => 3, 'connection_backoff_minutes' => 45,
        ]);
    }

    protected function tearDown(): void
    {
        EmailServiceFactory::resolveUsing(null);
        parent::tearDown();
    }

    private function connection(array $result): void
    {
        $service = \Mockery::mock(EmailServiceInterface::class);
        $service->shouldReceive('testConnection')->andReturnUsing(function () use ($result) {
            $this->connections++;

            return $result;
        });
        EmailServiceFactory::resolveUsing(fn () => $service);
    }

    private function disabledAccount(array $attributes = []): EmailAccount
    {
        return EmailAccount::create($attributes + [
            'email' => 'box@yahoo.example', 'provider' => 'yahoo', 'auth_type' => 'password', 'is_active' => false,
            'connection_status' => 'failed', 'disabled_at' => now()->subDay(),
            'disabled_reason' => 'Connection check failed: NO [UNAVAILABLE] LOGIN Server error - Please try again later',
        ]);
    }

    private function slackTexts(): array
    {
        return Http::recorded()->map(fn ($pair) => $pair[0]['text'] ?? '')->all();
    }

    public function test_a_box_that_connects_again_is_reactivated_and_announced(): void
    {
        $account = $this->disabledAccount();
        Cache::forever("connection-failures:{$account->id}", 3);
        $this->connection(['status' => true]);

        $this->artisan('email:retest-disabled')->assertSuccessful();

        $account->refresh();
        $this->assertTrue((bool) $account->is_active);
        $this->assertSame('success', $account->connection_status);
        $this->assertNull($account->disabled_reason);
        $this->assertNull($account->disabled_at);
        // Pas redésactivée au premier raté suivant
        $this->assertNull(Cache::get("connection-failures:{$account->id}"));
        $this->assertStringContainsString('reactivated', implode(' ', $this->slackTexts()));
    }

    public function test_a_box_still_failing_stays_disabled_with_the_new_reason(): void
    {
        $account = $this->disabledAccount();
        $this->connection(['success' => false, 'message' => 'Erreur de connexion: AUTHENTICATIONFAILED']);

        $this->artisan('email:retest-disabled')->assertSuccessful();

        $account->refresh();
        $this->assertFalse((bool) $account->is_active);
        $this->assertSame('Connection check failed: Erreur de connexion: AUTHENTICATIONFAILED', $account->disabled_reason);
        $this->assertSame([], $this->slackTexts());
    }

    public function test_seven_failed_retests_in_a_row_stop_the_retest_once(): void
    {
        $account = $this->disabledAccount();
        $this->connection(['success' => false, 'message' => 'AUTHENTICATIONFAILED']);

        foreach (range(1, 9) as $day) {
            $this->artisan('email:retest-disabled')->assertSuccessful();
            $this->travel(1)->days();
        }

        // L'abandon suit un vrai test, le 7e ; plus aucun test ensuite
        $this->assertSame(7, $this->connections);
        $this->assertFalse((bool) $account->fresh()->is_active);
        $this->assertSame('Retest stopped: AUTHENTICATIONFAILED', $account->fresh()->disabled_reason);
        $this->assertCount(1, $this->slackTexts());
    }

    public function test_a_box_disabled_long_before_the_retest_existed_is_still_retested(): void
    {
        $account = $this->disabledAccount(['disabled_at' => now()->subDays(30)]);
        $this->connection(['status' => true]);

        $this->artisan('email:retest-disabled')->assertSuccessful();

        $this->assertSame(1, $this->connections);
        $this->assertTrue((bool) $account->fresh()->is_active);
    }

    public function test_a_box_disabled_by_hand_after_an_admin_reactivation_is_not_retested(): void
    {
        // Le motif automatique ne survit pas à la réactivation par l'admin (revue r29)
        $account = $this->disabledAccount();
        $account->update(['is_active' => true]);
        $account->update(['is_active' => false]);
        $this->connection(['status' => true]);

        $this->artisan('email:retest-disabled')->assertSuccessful();

        $this->assertSame(0, $this->connections);
        $this->assertFalse((bool) $account->fresh()->is_active);
    }

    private function cutByTheCheck(EmailAccount $account): void
    {
        $account->fresh()->forceFill(['is_active' => false, 'disabled_at' => now(),
            'disabled_reason' => 'Connection check failed: reset'])->save();
    }

    public function test_an_unstable_box_is_given_up_at_its_third_reactivation(): void
    {
        // Réactivée le matin, recoupée dans la journée : pas de boucle d'alertes (revue r29)
        $account = $this->disabledAccount();
        $this->connection(['status' => true]);

        foreach (range(1, 3) as $day) {
            $this->artisan('email:retest-disabled');
            if ($account->fresh()->is_active) {
                $this->cutByTheCheck($account);
            }
            $this->travel(1)->days();
        }

        $this->assertFalse((bool) $account->fresh()->is_active);
        $this->assertStringStartsWith('Retest stopped: unstable', $account->fresh()->disabled_reason);
        $this->assertSame(3, $this->connections);
    }

    public function test_a_box_that_stayed_up_a_week_is_retested_afresh_when_cut_again(): void
    {
        // Une boîte restée saine n'est pas abandonnée sans test à sa coupure suivante (revue r30)
        $account = $this->disabledAccount();
        $this->connection(['status' => true]);
        $this->artisan('email:retest-disabled');
        $this->cutByTheCheck($account);
        $this->travel(1)->days();
        $this->artisan('email:retest-disabled');

        $this->travel(8)->days();
        $this->cutByTheCheck($account);
        $this->artisan('email:retest-disabled');

        $this->assertTrue((bool) $account->fresh()->is_active);
        $this->assertSame(3, $this->connections);
    }

    public function test_an_admin_reactivation_resets_the_failed_retest_count(): void
    {
        $account = $this->disabledAccount();
        Cache::forever($account->retestFailuresKey(), 6);
        $account->update(['is_active' => true]);
        $this->cutByTheCheck($account);
        $this->connection(['success' => false, 'message' => 'AUTHENTICATIONFAILED']);

        $this->artisan('email:retest-disabled')->assertSuccessful();

        $this->assertStringStartsWith('Connection check failed', $account->fresh()->disabled_reason);
    }

    public function test_boxes_disabled_by_hand_or_never_activated_are_left_alone(): void
    {
        $this->disabledAccount(['email' => 'manual@yahoo.example', 'disabled_reason' => 'Désactivée par un admin']);
        $this->disabledAccount(['email' => 'new@yahoo.example', 'disabled_at' => null, 'disabled_reason' => null]);
        $this->connection(['status' => true]);

        $this->artisan('email:retest-disabled')->assertSuccessful();

        $this->assertSame(0, $this->connections);
        $this->assertSame(0, EmailAccount::where('is_active', true)->count());
    }

    public function test_a_box_paused_by_the_provider_is_not_retested(): void
    {
        $account = $this->disabledAccount();
        $account->forceFill(['backoff_until' => now()->addMinutes(30)])->save();
        $this->connection(['status' => true]);

        $this->artisan('email:retest-disabled')->assertSuccessful();

        $this->assertSame(0, $this->connections);
    }

    public function test_try_again_later_is_a_passing_provider_error(): void
    {
        // Une telle erreur ne désactive plus une boîte : elle la met en pause
        $this->assertTrue(MailboxConnectionGate::isThrottle('NO [UNAVAILABLE] LOGIN Server error - Please try again later'));
        $this->assertTrue(MailboxConnectionGate::isThrottle('Temporary failure, try again later'));
        $this->assertFalse(MailboxConnectionGate::isThrottle('AUTHENTICATIONFAILED Invalid credentials'));
    }
}
