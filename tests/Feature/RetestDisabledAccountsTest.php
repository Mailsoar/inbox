<?php

namespace Tests\Feature;

use App\Models\EmailAccount;
use App\Models\EmailProvider;
use App\Services\EmailServiceFactory;
use App\Services\EmailServices\EmailServiceInterface;
use App\Services\EmailServices\MailboxUnavailableException;
use App\Services\MailboxConnectionGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
use Webklex\PHPIMAP\Exceptions\ImapServerErrorException;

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
        // Identifiants refusés malgré « too many » ; panne passagère de l'annuaire Dovecot (revue r33)
        $this->assertFalse(MailboxConnectionGate::isThrottle('AUTHENTICATIONFAILED Too many login failures'));
        $this->assertTrue(MailboxConnectionGate::isThrottle('NO [UNAVAILABLE] Temporary authentication failure.'));
    }

    public function test_throttled_retests_are_not_counted_and_keep_the_real_reason(): void
    {
        // Une limitation du fournisseur ne mène pas à l'abandon d'une boîte jamais testée (revue r31)
        $account = $this->disabledAccount(['disabled_reason' => 'Connection check failed: AUTHENTICATIONFAILED']);
        $this->connection(['success' => false, 'message' => 'NO [UNAVAILABLE] Please try again later']);

        foreach (range(1, 9) as $day) {
            $this->artisan('email:retest-disabled')->assertSuccessful();
            $this->travel(1)->days();
        }

        $this->assertSame('Connection check failed: AUTHENTICATIONFAILED', $account->fresh()->disabled_reason);
        $this->assertNull(Cache::get($account->retestFailuresKey()));
        $this->assertSame([], $this->slackTexts());
    }

    public function test_a_box_cut_soon_after_each_reactivation_is_given_up_even_with_failed_days_between(): void
    {
        // Réactivée, recoupée le jour même, 6 retests ratés, puis de nouveau réactivée : les jours
        // passés coupée ne comptent pas comme stables (revue r31)
        $account = $this->disabledAccount();
        $results = [];
        foreach (range(1, 2) as $cycle) {
            $results = array_merge($results, [['status' => true]], array_fill(0, 6, ['success' => false, 'message' => 'AUTHENTICATIONFAILED']));
        }
        $results[] = ['status' => true];
        $service = \Mockery::mock(EmailServiceInterface::class);
        $service->shouldReceive('testConnection')->andReturnUsing(function () use (&$results) {
            $this->connections++;

            return array_shift($results);
        });
        EmailServiceFactory::resolveUsing(fn () => $service);

        while ($results !== []) {
            $this->artisan('email:retest-disabled');
            if ($account->fresh()->is_active) {
                $this->cutByTheCheck($account);
            }
            $this->travel(1)->days();
        }

        $this->assertFalse((bool) $account->fresh()->is_active);
        $this->assertStringStartsWith('Retest stopped: unstable', $account->fresh()->disabled_reason);
    }

    public function test_deleting_a_box_forgets_its_retest_state(): void
    {
        $account = $this->disabledAccount();
        Cache::forever($account->retestFailuresKey(), 5);
        Cache::forever($account->retestReactivationsKey(), [1, now()->toIso8601String()]);

        $account->delete();

        $this->assertNull(Cache::get($account->retestFailuresKey()));
        $this->assertNull(Cache::get($account->retestReactivationsKey()));
    }

    public function test_a_login_lockout_is_an_ordinary_failure_not_a_throttle(): void
    {
        // « Too many login failures » vient d'identifiants refusés : compté, abandon au 7e (revue r32)
        $account = $this->disabledAccount();
        $this->connection(['success' => false, 'message' => 'AUTHENTICATIONFAILED Too many login failures']);

        foreach (range(1, 8) as $day) {
            $this->artisan('email:retest-disabled');
            $this->travel(1)->days();
        }

        $this->assertStringStartsWith('Retest stopped: AUTHENTICATIONFAILED', $account->fresh()->disabled_reason);
    }

    public function test_a_box_throttled_for_thirty_days_is_given_up_with_the_last_answer_shown(): void
    {
        $account = $this->disabledAccount();
        $this->connection(['success' => false, 'message' => 'NO [UNAVAILABLE] Please try again later']);

        $this->artisan('email:retest-disabled');
        $this->assertSame('NO [UNAVAILABLE] Please try again later', $account->fresh()->connection_error);
        foreach (range(2, 30) as $day) {
            $this->travel(1)->days();
            $this->artisan('email:retest-disabled');
        }

        $this->assertSame(30, $this->connections);
        $this->assertStringStartsWith('Retest stopped: throttled by the provider on 30 retests', $account->fresh()->disabled_reason);
        $this->assertCount(1, $this->slackTexts());
    }

    public function test_the_throttle_count_is_reset_by_an_ordinary_failure_and_leaves_the_failure_count_alone(): void
    {
        $account = $this->disabledAccount();
        Cache::forever($account->retestFailuresKey(), 3);
        $results = [['success' => false, 'message' => 'NO [UNAVAILABLE] try again later'], ['success' => false, 'message' => 'AUTHENTICATIONFAILED']];
        $service = \Mockery::mock(EmailServiceInterface::class);
        $service->shouldReceive('testConnection')->andReturnUsing(function () use (&$results) {
            return array_shift($results);
        });
        EmailServiceFactory::resolveUsing(fn () => $service);

        $this->artisan('email:retest-disabled');
        $this->assertSame(1, Cache::get($account->retestThrottledKey()));
        $this->assertSame(3, Cache::get($account->retestFailuresKey()));

        $this->travel(1)->days();
        $this->artisan('email:retest-disabled');
        $this->assertNull(Cache::get($account->retestThrottledKey()));
        $this->assertSame(4, Cache::get($account->retestFailuresKey()));
    }

    public function test_a_success_or_a_deletion_forgets_the_throttle_count(): void
    {
        $account = $this->disabledAccount();
        Cache::forever($account->retestThrottledKey(), 12);
        $this->connection(['status' => true]);
        $this->artisan('email:retest-disabled');
        $this->assertNull(Cache::get($account->retestThrottledKey()));

        Cache::forever($account->retestThrottledKey(), 5);
        $account->fresh()->delete();
        $this->assertNull(Cache::get($account->retestThrottledKey()));
    }

    public function test_plaintext_refused_is_an_encryption_setting_not_an_auth_failure(): void
    {
        // Réglage de chiffrement, pas des identifiants refusés : la réponse NO du serveur arrive telle
        // quelle (ImapServerErrorException, non enveloppée par webklex) (revues r36, r37)
        $encryption = MailboxUnavailableException::from(new ImapServerErrorException(
            'TAG2 NO [PRIVACYREQUIRED] Plaintext authentication disallowed on non-secure (SSL/TLS) connections.'));
        $this->assertFalse($encryption->authFailure);
        $this->assertStringStartsWith('Boîte injoignable', $encryption->getMessage());
        $refusal = MailboxUnavailableException::from(new ImapServerErrorException(
            'TAG2 NO [AUTHENTICATIONFAILED] Authentication failed.'));
        $this->assertTrue($refusal->authFailure);
    }
}
