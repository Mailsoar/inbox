<?php

namespace Tests\Feature;

use App\Models\EmailVerification;
use App\Models\VerificationRateLimit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Code de vérification de « mes tests » : essais limités, code hors des journaux (T-008, T-012).
 */
class VerificationCodeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Cache array : propre à chaque test, rien à effacer
    }

    private function pendingCode(string $code = '424242'): EmailVerification
    {
        return EmailVerification::create([
            'email' => 'alice@example.com',
            'code' => $code,
            'ip_address' => '203.0.113.5',
            'expires_at' => now()->addHour(),
        ]);
    }

    private function submit(string $code)
    {
        return $this->from('/my-tests/verify?email=alice@example.com')
            ->post('/my-tests/verify', ['email' => 'alice@example.com', 'code' => $code]);
    }

    public function test_the_right_code_still_opens_the_session(): void
    {
        $this->pendingCode();

        $this->submit('424242')->assertRedirect(route('test.my-tests-authenticated'));
    }

    public function test_after_five_wrong_codes_even_the_right_one_is_refused(): void
    {
        $verification = $this->pendingCode();

        foreach (['000001', '000002', '000003', '000004', '000005'] as $wrong) {
            $this->submit($wrong)->assertSessionHasErrors('code');
        }

        $this->submit('424242')->assertSessionHasErrors('code');
        $this->assertNull($verification->fresh()->verified_at);
    }

    public function test_verify_and_request_routes_are_throttled_by_ip(): void
    {
        foreach (['test.verify-code', 'test.request-access'] as $name) {
            $middleware = Route::getRoutes()->getByName($name)->gatherMiddleware();
            $this->assertNotEmpty(
                array_filter($middleware, fn ($m) => is_string($m) && str_starts_with($m, 'throttle:')),
                "$name sans throttle"
            );
        }
    }

    public function test_codes_are_never_logged(): void
    {
        $this->pendingCode('424242');
        $logged = [];
        Log::listen(function ($message) use (&$logged) {
            $logged[] = $message->message.' '.json_encode($message->context);
        });

        $this->submit('111111');
        $this->submit('424242');

        foreach ($logged as $line) {
            $this->assertStringNotContainsString('424242', $line);
            $this->assertStringNotContainsString('111111', $line);
        }
    }

    public function test_a_new_code_expires_the_previous_ones(): void
    {
        Mail::fake();
        config(['services.recaptcha.secret' => null, 'services.recaptcha.site_key' => null]);
        $old = $this->pendingCode('111111');

        $this->post('/my-tests', ['email' => 'alice@example.com'])->assertSessionHasNoErrors();

        $this->submit('111111')->assertSessionHasErrors('code');
        $this->assertNull($old->fresh()->verified_at);
    }

    public function test_half_configured_recaptcha_refuses_instead_of_switching_off(): void
    {
        Mail::fake();
        config(['services.recaptcha.secret' => 'secret', 'services.recaptcha.site_key' => null]);
        Http::fake(['*' => Http::response(['success' => false])]);

        $this->post('/my-tests', ['email' => 'alice@example.com'])->assertSessionHasErrors('recaptcha');
        $this->assertSame(0, EmailVerification::count());
    }

    public function test_a_new_code_lifts_the_lock_of_wrong_attempts(): void
    {
        Mail::fake();
        config(['services.recaptcha.secret' => null, 'services.recaptcha.site_key' => null]);
        $this->pendingCode();
        foreach (['000001', '000002', '000003', '000004', '000005'] as $wrong) {
            $this->submit($wrong);
        }

        $this->post('/my-tests', ['email' => 'alice@example.com'])->assertSessionHasNoErrors();
        $code = EmailVerification::where('email', 'alice@example.com')->whereNull('verified_at')->latest('id')->value('code');

        $this->submit($code)->assertRedirect(route('test.my-tests-authenticated'));
    }

    public function test_the_fourth_code_request_of_the_day_is_refused_with_a_translated_message(): void
    {
        app()->setLocale('fr');
        foreach (range(1, 3) as $request) {
            $this->assertNull(VerificationRateLimit::codeRequestRefusal('alice@example.com', '203.0.113.5'));
            VerificationRateLimit::recordCodeRequest('alice@example.com', '203.0.113.5');
        }

        $this->assertStringStartsWith('Trop de demandes pour cet email', (string) VerificationRateLimit::codeRequestRefusal('alice@example.com', '203.0.113.5'));
        // Date et fuseau : la fenêtre glissante de 24 h peut finir le lendemain (T-066)
        $this->assertStringContainsString('(heure de Paris)', (string) VerificationRateLimit::codeRequestRefusal('alice@example.com', '203.0.113.5'));
        $this->assertStringContainsString(now()->addDay()->setTimezone('Europe/Paris')->locale('fr')->isoFormat('D MMM'),
            (string) VerificationRateLimit::codeRequestRefusal('alice@example.com', '203.0.113.5'));
        // Le quota de création de tests n'est pas touché
        $this->assertSame((int) config('mailsoar.rate_limit_per_email'), VerificationRateLimit::getRemaining('email', 'alice@example.com'));

        $this->travel(25)->hours();
        $this->assertNull(VerificationRateLimit::codeRequestRefusal('alice@example.com', '203.0.113.5'));
    }

    public function test_wrong_codes_from_another_ip_do_not_lock_the_owner_out(): void
    {
        // Un tiers qui tape 5 codes faux ne tient plus la victime hors de « mes tests » (T-062)
        $this->pendingCode('424242');
        foreach (['000001', '000002', '000003', '000004', '000005', '000006'] as $wrong) {
            $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.66'])->from('/my-tests/verify?email=alice@example.com')
                ->post('/my-tests/verify', ['email' => 'alice@example.com', 'code' => $wrong]);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.5'])->from('/my-tests/verify?email=alice@example.com')
            ->post('/my-tests/verify', ['email' => 'alice@example.com', 'code' => '424242'])
            ->assertRedirect(route('test.my-tests-authenticated'));
    }

    public function test_twenty_wrong_codes_from_many_ips_cancel_the_pending_code(): void
    {
        // Des IP multiples ne permettent pas de deviner le code : plafond par adresse sur 24 h
        $pending = $this->pendingCode('424242');
        foreach (range(1, 21) as $i) {
            $response = $this->withServerVariables(['REMOTE_ADDR' => "198.51.100.{$i}"])->from('/my-tests/verify?email=alice@example.com')
                ->post('/my-tests/verify', ['email' => 'alice@example.com', 'code' => sprintf('%06d', $i)]);
        }

        $this->assertTrue($pending->fresh()->isExpired());
        // L'essai qui atteint le plafond ne révèle pas qu'un code était en attente (revue r25)
        $response->assertSessionHasErrors(['code' => __('messages.verification.invalid_code')]);
        // Le propriétaire lit « code expiré » avec son vrai code
        $this->submit('424242')->assertSessionHasErrors(['code' => __('messages.verification.expired_code')]);
    }

    public function test_the_owner_gets_in_with_a_new_code_after_the_address_cap(): void
    {
        // Le plafond par adresse annule le code visé sans bloquer le propriétaire (revue r21)
        Mail::fake();
        config(['services.recaptcha.secret' => null, 'services.recaptcha.site_key' => null]);
        $this->pendingCode('424242');
        foreach (range(1, 21) as $i) {
            $this->withServerVariables(['REMOTE_ADDR' => "198.51.100.{$i}"])->from('/my-tests/verify?email=alice@example.com')
                ->post('/my-tests/verify', ['email' => 'alice@example.com', 'code' => sprintf('%06d', $i)]);
        }

        $this->post('/my-tests', ['email' => 'alice@example.com'])->assertSessionHasNoErrors();
        $code = EmailVerification::where('email', 'alice@example.com')->whereNull('verified_at')->latest('id')->value('code');

        $this->submit($code)->assertRedirect(route('test.my-tests-authenticated'));
    }

    public function test_a_code_request_does_not_reset_the_address_counter(): void
    {
        // N'importe qui peut demander un code pour l'adresse : la demande ne rend pas 20 essais (revue r22)
        Mail::fake();
        config(['services.recaptcha.secret' => null, 'services.recaptcha.site_key' => null]);
        $this->pendingCode('424242');
        foreach (range(1, 15) as $i) {
            $this->withServerVariables(['REMOTE_ADDR' => "198.51.100.{$i}"])->from('/my-tests/verify?email=alice@example.com')
                ->post('/my-tests/verify', ['email' => 'alice@example.com', 'code' => sprintf('%06d', $i)]);
        }
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.99'])->post('/my-tests', ['email' => 'alice@example.com']);
        $fresh = EmailVerification::where('email', 'alice@example.com')->whereNull('verified_at')->latest('id')->first();
        foreach (range(16, 21) as $i) {
            $this->withServerVariables(['REMOTE_ADDR' => "198.51.100.{$i}"])->from('/my-tests/verify?email=alice@example.com')
                ->post('/my-tests/verify', ['email' => 'alice@example.com', 'code' => sprintf('%06d', $i)]);
        }

        $this->assertTrue($fresh->fresh()->isExpired());
    }

    public function test_guesses_made_while_no_code_is_pending_do_not_cancel_the_next_code(): void
    {
        // 20 essais lancés d'avance ne font pas annuler au propriétaire son propre code (revue r23)
        Mail::fake();
        config(['services.recaptcha.secret' => null, 'services.recaptcha.site_key' => null]);
        foreach (range(1, 20) as $i) {
            $this->withServerVariables(['REMOTE_ADDR' => "198.51.100.{$i}"])->from('/my-tests/verify?email=alice@example.com')
                ->post('/my-tests/verify', ['email' => 'alice@example.com', 'code' => sprintf('%06d', $i)]);
        }

        $this->post('/my-tests', ['email' => 'alice@example.com'])->assertSessionHasNoErrors();
        $code = EmailVerification::where('email', 'alice@example.com')->whereNull('verified_at')->latest('id')->value('code');

        $this->submit($code)->assertRedirect(route('test.my-tests-authenticated'));
    }

    public function test_the_attempt_reaching_the_address_cap_moves_the_ip_lock_like_any_wrong_code(): void
    {
        // L'IP qui en est à 4 échecs est verrouillée au 5e, que ce 5e annule un code ou non (revue r26)
        $this->pendingCode('424242');
        foreach (range(1, 16) as $i) {
            $this->withServerVariables(['REMOTE_ADDR' => "198.51.100.{$i}"])->from('/my-tests/verify?email=alice@example.com')
                ->post('/my-tests/verify', ['email' => 'alice@example.com', 'code' => sprintf('%06d', $i)]);
        }
        foreach (range(17, 21) as $i) {
            $response = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.200'])->from('/my-tests/verify?email=alice@example.com')
                ->post('/my-tests/verify', ['email' => 'alice@example.com', 'code' => sprintf('%06d', $i)]);
        }

        $response->assertSessionHasErrors(['code' => __('messages.verification.code_locked')]);
    }
}
