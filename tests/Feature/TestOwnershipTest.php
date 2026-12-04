<?php

namespace Tests\Feature;

use App\Models\EmailVerification;
use App\Models\Test;
use App\Models\TrustedDevice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Propriété d'un test public : annulation (T-027, T-028), adresse sur la page publique (T-027),
 * session « mes tests » (T-026), point SSE supprimé (T-029).
 */
class TestOwnershipTest extends TestCase
{
    use RefreshDatabase;

    private function makeTest(string $status = 'in_progress'): Test
    {
        return Test::create([
            'unique_id' => 'MS-ABC123',
            'visitor_email' => 'alice@example.com',
            'visitor_ip' => '203.0.113.7',
            'status' => $status,
            'timeout_at' => now()->addMinutes(30),
            'expires_at' => now()->addDays(7),
        ]);
    }

    private function cancel(Test $test, array $session = [])
    {
        return $this->withSession($session)
            ->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
            ->post("/test/{$test->unique_id}/cancel", ['visitor_email' => 'alice@example.com']);
    }

    public function test_knowing_the_address_and_sharing_the_ip_does_not_allow_cancelling(): void
    {
        $test = $this->makeTest();

        $this->cancel($test)->assertForbidden();

        $this->assertSame('in_progress', $test->fresh()->status);
    }

    public function test_the_session_that_created_the_test_can_cancel_it(): void
    {
        $test = $this->makeTest();

        $this->cancel($test, ['owned_tests' => ['MS-ABC123']])->assertOk();

        $this->assertSame('cancelled', $test->fresh()->status);
    }

    public function test_a_finished_test_cannot_be_cancelled(): void
    {
        $test = $this->makeTest('completed');

        $this->cancel($test, ['owned_tests' => ['MS-ABC123']])->assertStatus(409);

        $this->assertSame('completed', $test->fresh()->status);
    }

    public function test_the_public_page_does_not_show_the_testers_address(): void
    {
        $this->makeTest();

        // L'adresse ne sert qu'au pré-remplissage Calendly, rendu seulement avec des résultats :
        // c'est la donnée passée à la vue qui est vérifiée.
        $this->get('/MS-ABC123')->assertOk()
            ->assertDontSee('alice@example.com')
            ->assertViewHas('visitorEmail', null);
    }

    public function test_the_creator_still_gets_the_address_on_the_public_page(): void
    {
        $this->makeTest();

        $this->withSession(['owned_tests' => ['MS-ABC123']])
            ->get('/MS-ABC123')->assertOk()->assertViewHas('visitorEmail', 'alice@example.com');
    }

    private function verifiedSession(\DateTimeInterface $at): array
    {
        $verification = EmailVerification::create([
            'email' => 'alice@example.com', 'code' => '123456', 'ip_address' => '203.0.113.7',
            'expires_at' => now()->addHour(),
        ]);
        $verification->markAsVerified();

        return [
            'verified_email' => 'alice@example.com',
            'verified_token' => $verification->fresh()->session_token,
            'verified_at' => Carbon::instance($at),
            'verified_user_agent' => 'Symfony',
        ];
    }

    public function test_the_my_tests_session_expires_after_twelve_hours(): void
    {
        $this->withSession($this->verifiedSession(now()->subHours(11)))
            ->get(route('test.my-tests-authenticated'))->assertOk();

        $this->travel(2)->hours();

        $this->get(route('test.my-tests-authenticated'))->assertRedirect(route('test.request-access'));
    }

    public function test_a_revoked_device_loses_access(): void
    {
        $device = TrustedDevice::create([
            'email' => 'alice@example.com', 'token' => str_repeat('a', 64), 'ip_address' => '203.0.113.7',
            'expires_at' => now()->addDays(30), 'last_used_at' => now(), 'session_started_at' => now(),
        ]);

        $session = [
            'verified_email' => 'alice@example.com',
            'verified_token' => 'trusted_device_'.$device->token,
            'verified_at' => now(),
            'verified_user_agent' => 'Symfony',
        ];
        $device->delete();

        $this->withSession($session)
            ->get(route('test.my-tests-authenticated'))
            ->assertRedirect(route('test.request-access'));
    }

    public function test_the_unused_sse_endpoint_is_gone(): void
    {
        $this->assertFalse(Route::has('test.stream'));
    }

    public function test_old_result_urls_redirect_to_the_tracking_page(): void
    {
        $this->makeTest();

        $this->get('/test/MS-ABC123/results')->assertRedirect('/MS-ABC123')->assertStatus(301);
        $this->get('/test/MS-ABC123')->assertRedirect('/MS-ABC123')->assertStatus(301);
    }

    public function test_revoking_the_device_ends_the_session_opened_by_the_code(): void
    {
        EmailVerification::create([
            'email' => 'alice@example.com', 'code' => '424242', 'ip_address' => '203.0.113.7',
            'expires_at' => now()->addHour(),
        ]);
        $this->post('/my-tests/verify', ['email' => 'alice@example.com', 'code' => '424242'])
            ->assertRedirect(route('test.my-tests-authenticated'));

        TrustedDevice::where('email', 'alice@example.com')->delete();

        $this->get(route('test.my-tests-authenticated'))->assertRedirect(route('test.request-access'));
    }

    public function test_my_tests_lists_a_test_whatever_the_case_of_its_address(): void
    {
        $test = $this->makeTest();
        $test->update(['visitor_email' => 'Alice@Example.com']);

        $this->withSession($this->verifiedSession(now()->subHour()))
            ->get(route('test.my-tests-authenticated'))
            ->assertOk()
            ->assertSee('MS-ABC123');
    }

    public function test_an_email_array_in_the_query_is_not_a_server_error(): void
    {
        $this->get('/my-tests?email[]=alice@example.com')->assertOk();
    }

    public function test_an_email_array_on_the_code_page_is_not_a_server_error(): void
    {
        $this->get('/my-tests/verify?email[]=alice@example.com')->assertRedirect(route('test.request-access'));
        $this->post('/my-tests/verify', ['email' => ['alice@example.com'], 'code' => '123456'])
            ->assertRedirect(route('test.request-access'));
    }

    public function test_my_tests_announces_and_applies_the_real_retention(): void
    {
        config(['mailsoar.test_retention_days' => 7]);
        $old = $this->makeTest();
        $old->forceFill(['created_at' => now()->subDays(10)])->save();

        $this->withSession($this->verifiedSession(now()->subHour()))
            ->get(route('test.my-tests-authenticated'))
            ->assertOk()
            ->assertDontSee('MS-ABC123')
            ->assertSee(__('messages.my_tests.no_tests_found', ['days' => 7]))
            ->assertDontSee('30 derniers jours')->assertDontSee('last 30 days');
    }
}
