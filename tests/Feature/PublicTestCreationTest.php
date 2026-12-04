<?php

namespace Tests\Feature;

use App\Models\EmailAccount;
use App\Models\Test;
use App\Models\VerificationRateLimit;
use App\Services\TestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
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
}
