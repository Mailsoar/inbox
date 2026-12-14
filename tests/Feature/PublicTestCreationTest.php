<?php

namespace Tests\Feature;

use App\Models\EmailAccount;
use App\Models\EmailProvider;
use App\Models\EmailVerification;
use App\Models\FilterRule;
use App\Models\Test;
use App\Models\TrustedDevice;
use App\Models\VerificationRateLimit;
use App\Services\TestService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Création publique d'un test (POST /test) : reCAPTCHA (T-009), quota par adresse (T-035).
 */
class PublicTestCreationTest extends TestCase
{
    use RefreshDatabase;

    private function createTest(array $data = [])
    {
        return $this->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.20'])
            ->post('/test', array_merge([
                'visitor_email' => 'alice@example.com',
                'audience_type' => 'b2c',
            ], $data));
    }

    public function test_recaptcha_is_required_when_configured(): void
    {
        config(['services.recaptcha.secret' => 'secret', 'services.recaptcha.site_key' => 'site']);
        Http::fake();

        $this->createTest()->assertJson(['success' => false, 'error_code' => 'RECAPTCHA_FAILED']);

        Http::assertNothingSent();
        $this->assertSame(0, Test::count());
    }

    public function test_a_valid_recaptcha_token_passes_the_check(): void
    {
        config(['services.recaptcha.secret' => 'secret', 'services.recaptcha.site_key' => 'site']);
        Http::fake(['www.google.com/*' => Http::response(['success' => true, 'score' => 0.9])]);

        $response = $this->createTest(['g-recaptcha-response' => 'token']);

        $this->assertNotSame('RECAPTCHA_FAILED', $response->json('error_code'));
        // Le jeton a bien été vérifié auprès de Google avec la clé secrète (T-062)
        Http::assertSent(fn ($request) => str_contains($request->url(), 'recaptcha/api/siteverify')
            && $request['response'] === 'token' && $request['secret'] === 'secret');
    }

    public function test_a_refused_recaptcha_answers_in_the_language_sent_by_the_form(): void
    {
        // Message traduit, plus d'anglais en dur (T-062). La langue vient de la requête : l'iframe
        // n'a pas de session utilisable, et le processus de test ne doit pas la fixer à sa place (T-067)
        config(['services.recaptcha.secret' => 'secret', 'services.recaptcha.site_key' => 'site']);
        Http::fake(['www.google.com/*' => Http::response(['success' => false])]);

        $response = $this->createTest(['g-recaptcha-response' => 'token', 'lang' => 'fr']);

        $this->assertSame('RECAPTCHA_FAILED', $response->json('error_code'));
        $this->assertSame(__('messages.verification.recaptcha_failed', [], 'fr'), $response->json('message'));
    }

    public function test_without_a_language_field_the_session_then_the_browser_decides(): void
    {
        config(['services.recaptcha.secret' => 'secret', 'services.recaptcha.site_key' => 'site']);
        Http::fake(['www.google.com/*' => Http::response(['success' => false])]);
        $french = __('messages.verification.recaptcha_failed', [], 'fr');

        $this->withSession(['language' => 'fr']);
        $this->assertSame($french, $this->createTest(['g-recaptcha-response' => 'token'])->json('message'));

        $this->flushSession();
        $this->withHeader('Accept-Language', 'fr-FR,fr;q=0.9');
        $this->assertSame($french, $this->createTest(['g-recaptcha-response' => 'token'])->json('message'));

        $this->withHeader('Accept-Language', 'en-US');
        $this->assertSame(__('messages.verification.recaptcha_failed', [], 'en'),
            $this->createTest(['g-recaptcha-response' => 'token', 'lang' => 'de'])->json('message'));
    }

    public function test_a_session_language_outside_fr_and_en_is_ignored(): void
    {
        // Les écrivains de la session comparaient en mode lâche : un JSON {"lang": true} y laissait
        // true, que store() passait tel quel à setLocale (revue de 9db698a)
        config(['services.recaptcha.secret' => 'secret', 'services.recaptcha.site_key' => 'site']);
        Http::fake(['www.google.com/*' => Http::response(['success' => false])]);

        $this->withSession(['language' => true])->withHeader('Accept-Language', 'fr-FR');

        $this->assertSame(__('messages.verification.recaptcha_failed', [], 'fr'),
            $this->createTest(['g-recaptcha-response' => 'token'])->json('message'));
    }

    public function test_the_page_language_becomes_the_test_language(): void
    {
        // Le vrai TestService enregistre app()->getLocale() : la langue du test, donc le propriétaire
        // HubSpot du lead et la langue du consentement, suit la page ; avant 9db698a tout était « en »
        // (T-081 : à annoncer aux commerciaux)
        config(['mailsoar.default_test_size' => 1]);
        EmailAccount::create(['email' => 'seed@example.com', 'provider' => 'gmail', 'account_type' => 'b2c', 'is_active' => true]);

        $this->get('/?lang=fr')->assertOk();
        $this->createTest(['lang' => 'fr'])->assertJson(['success' => true]);
        $this->get('/?lang=en')->assertOk();
        $this->createTest(['visitor_email' => 'bob@example.com', 'lang' => 'en'])->assertJson(['success' => true]);

        $this->assertSame(['fr', 'en'], Test::orderBy('id')->pluck('language')->all());
    }

    public function test_an_unreadable_quota_counter_refuses_and_is_logged(): void
    {
        // Un compteur illisible refuse (T-035), mais plus en silence (revue de 9db698a)
        Log::spy();
        $this->assertSame(0, VerificationRateLimit::getRemaining('unknown', 'acme.com'));
        Log::shouldHaveReceived('error')->withArgs(fn ($message, $context) => str_contains($message, 'quota')
            && $context['type'] === 'unknown' && ! str_contains(json_encode($context), 'acme.com'))->once();
    }

    public function test_the_check_limits_endpoint_is_gone(): void
    {
        // Public, sans throttle et sans appelant : il révélait le quota restant de n'importe quelle
        // adresse, donc si une personne nommée avait testé aujourd'hui (revue du plan T-067)
        $this->assertFalse(Route::has('test.check-limits'));
        // 405 : seule une route GET (/test/{unique_id}) correspond encore à ce chemin, aucune en POST
        $this->post('/test/check-limits', ['email' => 'alice@example.com'])->assertMethodNotAllowed();
    }

    public function test_an_unknown_quota_type_has_no_limit(): void
    {
        // Un type ajouté sans sa limite héritait en silence de celle de l'IP (revue du plan T-067)
        $limitFor = new \ReflectionMethod(VerificationRateLimit::class, 'limitFor');

        $this->expectException(\InvalidArgumentException::class);
        $limitFor->invoke(null, 'unknown');
    }

    /** Une boîte active et un TestService simulé : la création réussit sans toucher aux boîtes. */
    private function successfulCreation(?\Throwable $error = null): void
    {
        EmailAccount::create(['email' => 'seed@example.com', 'provider' => 'imap', 'is_active' => true]);

        $this->mock(TestService::class, function ($mock) use ($error) {
            $expectation = $mock->shouldReceive('createTest');
            if ($error) {
                $expectation->andThrow($error);

                return;
            }
            $expectation->andReturnUsing(fn (array $data) => Test::create([
                'unique_id' => 'MS-'.strtoupper(substr(md5((string) microtime(true)), 0, 6)),
                'visitor_email' => $data['visitor_email'],
                'visitor_ip' => $data['visitor_ip'],
                'timeout_at' => now()->addMinutes(30),
                'expires_at' => now()->addDays(7),
            ]));
        });
    }

    public function test_aliases_of_one_address_share_one_daily_quota(): void
    {
        $this->successfulCreation();

        $this->createTest(['visitor_email' => 'alice+1@example.com'])->assertJson(['success' => true]);
        $this->createTest(['visitor_email' => 'Alice+2@example.com'])->assertJson(['success' => true]);

        $this->assertSame(2, (int) VerificationRateLimit::where('type', 'test_email')
            ->where('identifier', 'alice@example.com')->value('attempts'));
        $this->assertSame(1, VerificationRateLimit::where('type', 'test_email')->count());
    }

    public function test_the_daily_limit_applies_to_aliases_of_the_same_address(): void
    {
        $this->successfulCreation();
        VerificationRateLimit::create([
            'type' => 'test_email',
            'identifier' => 'alice@example.com',
            'attempts' => config('mailsoar.rate_limit_per_email'),
            'reset_at' => now()->endOfDay(),
        ]);

        $this->createTest(['visitor_email' => 'Alice+promo@example.com'])
            ->assertJson(['success' => false, 'error_code' => 'RATE_LIMIT_EXCEEDED']);
    }

    public function test_a_failed_creation_does_not_consume_the_quota(): void
    {
        $this->successfulCreation(new \RuntimeException('boom'));

        $this->createTest()->assertJson(['success' => false]);

        $this->assertSame(0, (int) VerificationRateLimit::sum('attempts'));
    }

    public function test_an_internal_error_is_not_shown_to_the_visitor(): void
    {
        $this->successfulCreation(new \RuntimeException('SQLSTATE[23505] secret detail'));

        $content = $this->createTest()->assertJson(['success' => false])->getContent();

        $this->assertStringNotContainsString('SQLSTATE', $content);
    }

    public function test_the_quota_still_counts_on_the_following_days(): void
    {
        $this->successfulCreation();
        $this->createTest()->assertJson(['success' => true]);

        $this->travel(1)->days();
        $this->createTest()->assertJson(['success' => true]);
        $this->createTest()->assertJson(['success' => true]);

        $this->assertSame(config('mailsoar.rate_limit_per_email') - 2,
            VerificationRateLimit::getRemaining('email', 'alice@example.com'));
    }

    public function test_code_requests_and_test_creations_have_separate_counters(): void
    {
        $this->successfulCreation();
        // Ligne du limiteur des codes « mes tests », épuisée
        VerificationRateLimit::create([
            'type' => 'email', 'identifier' => 'alice@example.com', 'attempts' => 999, 'reset_at' => now()->addDay(),
        ]);

        $this->createTest()->assertJson(['success' => true]);

        $this->assertSame(999, (int) VerificationRateLimit::where('type', 'email')->value('attempts'));
        $this->assertSame(1, (int) VerificationRateLimit::where('type', 'test_email')->value('attempts'));
    }

    private function capturedOwnerFlag(array $session): ?bool
    {
        EmailAccount::create(['email' => 'seed@example.com', 'provider' => 'imap', 'is_active' => true]);
        $flag = null;
        $this->mock(TestService::class, function ($mock) use (&$flag) {
            $mock->shouldReceive('createTest')->andReturnUsing(function (array $data) use (&$flag) {
                $flag = $data['verified_owner'] ?? null;

                return Test::create(['unique_id' => 'MS-OWN001', 'visitor_email' => $data['visitor_email'],
                    'visitor_ip' => $data['visitor_ip'], 'timeout_at' => now(), 'expires_at' => now()->addDay()]);
            });
        });
        $this->withSession($session)->createTest(['marketing_consent' => '1']);

        return $flag;
    }

    public function test_a_verified_my_tests_session_makes_the_creator_the_verified_owner(): void
    {
        $verification = EmailVerification::create(['email' => 'alice@example.com', 'code' => '123456',
            'ip_address' => '203.0.113.20', 'expires_at' => now()->addHour()]);
        $verification->markAsVerified();

        $this->assertTrue($this->capturedOwnerFlag([
            'verified_email' => 'Alice@example.com', 'verified_token' => $verification->fresh()->session_token,
            'verified_at' => now()->subHour(), 'verified_user_agent' => 'Symfony',
        ]));
    }

    public function test_an_address_in_session_without_a_valid_verification_is_not_the_owner(): void
    {
        // Session de plus de 12 h : plus propriétaire vérifié
        $this->assertFalse($this->capturedOwnerFlag([
            'verified_email' => 'alice@example.com', 'verified_token' => 'x',
            'verified_at' => now()->subHours(13), 'verified_user_agent' => 'Symfony',
        ]));
    }

    public function test_a_trusted_device_makes_the_creator_the_owner_without_touching_the_session(): void
    {
        $device = TrustedDevice::create([
            'email' => 'Alice@example.com', 'token' => str_repeat('b', 64), 'ip_address' => '203.0.113.20',
            'expires_at' => now()->addDays(30), 'last_used_at' => now(), 'session_started_at' => now(),
        ]);
        $this->withCookie('trusted_device', $device->token);

        // Jeton CSRF inchangé : la page garde le sien pour un « réessayer » (revue de be309b8)
        $this->assertTrue($this->capturedOwnerFlag(['_token' => 'csrf-before']));
        $this->assertSame('csrf-before', session('_token'));
        $this->assertFalse(session()->has('verified_email'));
    }

    public function test_the_failure_log_does_not_carry_the_visitor_address(): void
    {
        Log::spy();
        $this->successfulCreation(new \RuntimeException('SQLSTATE[23505] Key (visitor_email)=(alice@example.com) already exists'));

        $this->createTest()->assertJson(['success' => false]);

        Log::shouldHaveReceived('error')->withArgs(fn ($message, $context = []) => $message === '[TEST_CREATE] Test creation failed'
            && ! str_contains(json_encode($context), 'alice@example.com'));
    }

    public function test_a_failed_insert_does_not_log_the_visitor_ip(): void
    {
        Log::spy();
        $pdo = new \PDOException('SQLSTATE[23502]: Not null violation');
        $pdo->errorInfo = ['22003', 7, "ERROR:  value \"198.51.100.7\" is out of range for column \"visitor_ip\"\nDETAIL:  Failing row contains (1, MS-ABC123, 198.51.100.7)."];
        $this->successfulCreation(new QueryException('pgsql', 'insert into tests values (?, ?)', ['MS-ABC123', '198.51.100.7'], $pdo));

        $this->createTest()->assertJson(['success' => false]);

        Log::shouldHaveReceived('error')->withArgs(fn ($message, $context = []) => $message === '[TEST_CREATE] Test creation failed'
            && ! str_contains(json_encode($context), '198.51.100.7') && str_contains($context['error'], 'column "visitor_ip"'));
    }

    public function test_an_invalid_ip_value_is_masked_in_the_failure_log(): void
    {
        Log::spy();
        $pdo = new \PDOException('SQLSTATE[22P02]: Invalid text representation');
        $pdo->errorInfo = ['22P02', 7, 'ERROR:  invalid input syntax for type inet: "198.51.100.7x"'];
        $this->successfulCreation(new QueryException('pgsql', 'insert into tests values (?)', ['198.51.100.7x'], $pdo));

        $this->createTest()->assertJson(['success' => false]);

        Log::shouldHaveReceived('error')->withArgs(fn ($message, $context = []) => $message === '[TEST_CREATE] Test creation failed'
            && ! str_contains(json_encode($context), '198.51.100.7') && str_contains($context['error'], 'type inet'));
    }

    public function test_the_test_watches_exactly_the_boxes_shown_on_the_page(): void
    {
        // Plus de boîtes actives que test_size : la page en montrait toutes, le test en rattachait
        // une partie au hasard (T-063)
        config(['mailsoar.default_test_size' => 2]);
        foreach (['gmail', 'outlook', 'yahoo', 'gmail', 'outlook'] as $i => $provider) {
            EmailAccount::create(['email' => "seed{$i}@example.com", 'provider' => $provider,
                'account_type' => $i % 2 ? 'b2b' : 'b2c', 'is_active' => true]);
        }

        $shown = collect($this->get('/?lang=fr')->assertOk()->viewData('seedList'))->pluck('email')->sort()->values()->all();
        $this->assertCount(2, $shown);
        // Une seconde visite garde la même liste : le visiteur a pu envoyer entre-temps
        $this->assertSame($shown, collect($this->get('/?lang=fr')->viewData('seedList'))->pluck('email')->sort()->values()->all());

        $this->createTest(['audience_type' => 'mixed'])->assertJson(['success' => true]);

        $this->assertSame($shown, Test::first()->emailAccounts->pluck('email')->sort()->values()->all());
    }

    public function test_a_business_domain_has_its_own_daily_quota(): void
    {
        // Rotation d'adresses : 71 adresses d'un même domaine en trois jours (T-067)
        $this->successfulCreation();
        config(['mailsoar.rate_limit_per_domain' => 2, 'mailsoar.rate_limit_per_ip' => 100]);

        $this->createTest(['visitor_email' => 'a@example.com'])->assertJson(['success' => true]);
        $this->createTest(['visitor_email' => 'b@mail.example.com'])->assertJson(['success' => true]);

        $french = $this->createTest(['visitor_email' => 'c@example.com', 'lang' => 'fr'])
            ->assertJson(['success' => false, 'error_code' => 'RATE_LIMIT_EXCEEDED']);
        $english = $this->createTest(['visitor_email' => 'd@example.com', 'lang' => 'en'])
            ->assertJson(['success' => false, 'error_code' => 'RATE_LIMIT_EXCEEDED']);

        $this->assertSame(__('messages.verification.test_limit_domain', [], 'fr'), $french->json('message'));
        $this->assertSame(__('messages.verification.test_limit_domain', [], 'en'), $english->json('message'));
        $this->assertNotSame($french->json('message'), $english->json('message'));
        $this->assertStringNotContainsString('messages.', $english->json('message'));
        // Ne pas inviter à changer d'adresse : c'est exactement le contournement à décourager
        $this->assertStringNotContainsStringIgnoringCase('different', $english->json('message'));
        $this->assertStringNotContainsStringIgnoringCase('autre', $french->json('message'));

        // Un autre domaine n'est pas touché
        $this->createTest(['visitor_email' => 'e@example.org'])->assertJson(['success' => true]);
    }

    public function test_an_ip_address_literal_is_refused(): void
    {
        // x@[1.2.3.4] passait filter_var et n'avait aucun domaine : hors du quota par domaine (revue de 9e22197)
        $this->successfulCreation();

        foreach (['x@[1.2.3.4]', 'y@[IPv6:::1]'] as $email) {
            $this->createTest(['visitor_email' => $email])->assertJson(['success' => false]);
        }

        $this->assertSame(0, Test::count());
    }

    public function test_webmail_addresses_are_not_limited_by_domain(): void
    {
        $this->successfulCreation();
        EmailProvider::create(['name' => 'gmail', 'display_name' => 'Gmail', 'provider_type' => 'b2c',
            'is_valid' => true, 'is_active' => true, 'detection_priority' => 10, 'domains' => ['gmail.com']]);
        config(['mailsoar.rate_limit_per_domain' => 2, 'mailsoar.rate_limit_per_ip' => 100]);

        foreach (['one', 'two', 'three'] as $name) {
            $this->createTest(['visitor_email' => "{$name}@gmail.com"])->assertJson(['success' => true]);
        }

        $this->assertSame(0, VerificationRateLimit::where('type', 'test_domain')->count());
    }

    public function test_a_failed_creation_does_not_consume_the_domain_quota(): void
    {
        $this->successfulCreation(new \RuntimeException('boom'));

        $this->createTest(['visitor_email' => 'a@example.com'])->assertJson(['error_code' => 'TEST_CREATION_ERROR']);

        $this->assertSame(0, VerificationRateLimit::where('type', 'test_domain')->count());
    }

    public function test_the_domain_refusal_logs_the_domain_not_the_address(): void
    {
        Log::spy();
        config(['mailsoar.rate_limit_per_domain' => 1]);
        VerificationRateLimit::record('domain', 'example.com');

        $this->createTest(['visitor_email' => 'secret.person@example.com'])->assertJson(['error_code' => 'RATE_LIMIT_EXCEEDED']);

        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context = []) => str_contains($message, 'quota')
            && ($context['quota'] ?? null) === 'domain' && ($context['domain'] ?? null) === 'example.com'
            && ! str_contains(json_encode($context), 'secret.person'))->once();
    }

    public function test_no_mx_lookup_happens_before_the_domain_quota_check(): void
    {
        $lookups = 0;
        FilterRule::$mxResolver = function () use (&$lookups) {
            $lookups++;

            return [];
        };
        config(['mailsoar.rate_limit_per_domain' => 1]);
        VerificationRateLimit::record('domain', 'slow-dns.example');

        $this->createTest(['visitor_email' => 'a@mail.slow-dns.example'])->assertJson(['error_code' => 'RATE_LIMIT_EXCEEDED']);

        $this->assertSame(0, $lookups);
    }

    public function test_my_tests_shows_the_smallest_remaining_quota(): void
    {
        config(['mailsoar.rate_limit_per_email' => 10, 'mailsoar.rate_limit_per_domain' => 3]);
        foreach (range(1, 3) as $test) {
            VerificationRateLimit::record('domain', 'example.com');
        }
        $verification = EmailVerification::create([
            'email' => 'alice@example.com', 'code' => '123456', 'ip_address' => '203.0.113.7',
            'expires_at' => now()->addHour(),
        ]);
        $verification->markAsVerified();

        $this->withSession([
            'verified_email' => 'alice@example.com', 'verified_token' => $verification->fresh()->session_token,
            'verified_at' => now(), 'verified_user_agent' => 'Symfony',
        ])->get(route('test.my-tests-authenticated'))
            ->assertOk()->assertViewHas('quotaRemaining', 0)->assertViewHas('quotaLimit', 3)
            // Le quota partagé par le domaine est nommé : « 0 / 3 » seul ne dit pas pourquoi (revue de 9e22197)
            ->assertSee(__('messages.my_tests.quota_scope_domain'));
    }

    public function test_no_mx_lookup_happens_before_the_quota_check(): void
    {
        // Domaine choisi par le visiteur : résolu seulement après quotas et validation (revue r19)
        FilterRule::create(['type' => 'mx', 'value' => 'mx.blocked.example', 'action' => 'block', 'is_active' => true]);
        $lookups = 0;
        FilterRule::$mxResolver = function () use (&$lookups) {
            $lookups++;

            return [];
        };
        config(['mailsoar.rate_limit_per_ip' => 1]);
        VerificationRateLimit::record('ip', '203.0.113.20');

        $this->createTest(['visitor_email' => 'a@slow-dns.example'])->assertJson(['error_code' => 'RATE_LIMIT_EXCEEDED']);

        $this->assertSame(0, $lookups);
    }

    public function test_a_deactivated_box_does_not_reshuffle_the_shown_list(): void
    {
        // Le visiteur a écrit aux boîtes montrées : une boîte désactivée est remplacée, les autres restent (revue r20)
        config(['mailsoar.default_test_size' => 3]);
        foreach (range(0, 5) as $i) {
            EmailAccount::create(['email' => "seed{$i}@example.com", 'provider' => 'gmail',
                'account_type' => $i % 2 ? 'b2b' : 'b2c', 'is_active' => true]);
        }
        $shown = collect($this->get('/?lang=fr')->viewData('seedList'))->pluck('email');
        EmailAccount::where('email', $shown->first())->update(['is_active' => false]);

        $again = collect($this->get('/?lang=fr')->viewData('seedList'))->pluck('email');

        $this->assertCount(3, $again);
        $this->assertSame($shown->slice(1)->sort()->values()->all(), $again->intersect($shown)->sort()->values()->all());
    }

    public function test_a_lowered_test_size_shortens_the_reservation(): void
    {
        config(['mailsoar.default_test_size' => 4]);
        foreach (range(0, 5) as $i) {
            EmailAccount::create(['email' => "seed{$i}@example.com", 'provider' => 'gmail', 'is_active' => true]);
        }
        $this->get('/?lang=fr');
        config(['mailsoar.default_test_size' => 2]);

        $this->assertCount(2, $this->get('/?lang=fr')->viewData('seedList'));
    }
}
