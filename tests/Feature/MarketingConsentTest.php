<?php

namespace Tests\Feature;

use App\Jobs\WithdrawMarketingConsentJob;
use App\Models\AdminUser;
use App\Models\EmailAccount;
use App\Models\MarketingConsent;
use App\Models\Test;
use App\Services\HubSpotLeadService;
use App\Services\TestService;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\AssertionFailedError;
use Tests\TestCase;

/**
 * Consentement marketing : preuve durable et désinscription signée (T-013).
 */
class MarketingConsentTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_unsubscribe_link_needs_a_valid_signature(): void
    {
        MarketingConsent::record('alice@example.com', 'fr', '203.0.113.1');

        $this->get('/unsubscribe?email=alice@example.com')->assertForbidden();
        $this->post('/unsubscribe?email=alice@example.com')->assertForbidden();

        $this->assertTrue(MarketingConsent::isActiveFor('alice@example.com'));
    }

    public function test_opening_the_link_only_asks_for_confirmation(): void
    {
        MarketingConsent::record('alice@example.com', 'fr', '203.0.113.1');

        $this->get(MarketingConsent::unsubscribeUrl('alice@example.com'))->assertOk()->assertSee('alice@example.com');

        $this->assertTrue(MarketingConsent::isActiveFor('alice@example.com'));
    }

    public function test_confirming_withdraws_the_consent_here_and_in_hubspot(): void
    {
        MarketingConsent::record('Alice@Example.com', 'fr', '203.0.113.1');
        Queue::fake();

        $this->post(MarketingConsent::unsubscribeUrl('alice@example.com'))->assertOk();

        Queue::assertPushed(WithdrawMarketingConsentJob::class, fn ($job) => $job->email === 'alice@example.com');

        $this->assertFalse(MarketingConsent::isActiveFor('alice@example.com'));
        $this->assertNotNull(MarketingConsent::where('email', 'alice@example.com')->value('withdrawn_at'));
    }

    public function test_the_withdrawal_job_updates_hubspot_unless_consent_was_given_again(): void
    {
        $consent = MarketingConsent::record('alice@example.com', 'fr', '203.0.113.1');
        $consent->update(['withdrawn_at' => now()]);
        $this->mock(HubSpotLeadService::class)->shouldReceive('withdrawMarketingConsent')->once()->with('alice@example.com');
        app()->call([new WithdrawMarketingConsentJob('alice@example.com'), 'handle']);

        MarketingConsent::record('alice@example.com', 'fr', '203.0.113.1', verifiedOwner: true);
        $this->mock(HubSpotLeadService::class)->shouldNotReceive('withdrawMarketingConsent');
        app()->call([new WithdrawMarketingConsentJob('alice@example.com'), 'handle']);
    }

    public function test_a_new_consent_after_withdrawal_reactivates_with_new_proof(): void
    {
        $first = MarketingConsent::record('alice@example.com', 'fr', '203.0.113.1');
        $first->update(['withdrawn_at' => now()]);

        $this->travel(1)->days();
        $again = MarketingConsent::record('alice@example.com', 'en', '203.0.113.9', verifiedOwner: true);

        $this->assertTrue(MarketingConsent::isActiveFor('alice@example.com'));
        $this->assertSame('en', $again->language);
        $this->assertSame(1, MarketingConsent::count());
    }

    public function test_a_third_party_cannot_undo_a_withdrawal(): void
    {
        MarketingConsent::record('alice@example.com', 'fr', '203.0.113.1')->update(['withdrawn_at' => now()]);

        MarketingConsent::record('alice@example.com', 'fr', '198.51.100.66');

        $this->assertFalse(MarketingConsent::isActiveFor('alice@example.com'));
    }

    public function test_the_unsubscribe_page_follows_the_link_language_and_the_switcher(): void
    {
        MarketingConsent::record('alice@example.com', 'en', '203.0.113.1');
        $url = MarketingConsent::unsubscribeUrl('alice@example.com', 'en');

        $this->get($url)->assertOk()->assertSee(__('messages.unsubscribe.button', [], 'en'));
        $this->get(str_replace('lang=en', 'lang=fr', $url))->assertOk()->assertSee(__('messages.unsubscribe.button', [], 'fr'));
    }

    public function test_an_active_consent_keeps_its_original_proof(): void
    {
        $first = MarketingConsent::record('alice@example.com', 'fr', '203.0.113.1');
        $this->travel(1)->days();
        MarketingConsent::record('alice@example.com', 'en', '203.0.113.9');

        $this->assertSame('fr', $first->fresh()->language);
        $this->assertSame('203.0.113.1', $first->fresh()->ip_address);
    }

    public function test_the_consent_outlives_the_purge_of_tests(): void
    {
        $this->travel(-10)->days();
        Test::create([
            'unique_id' => 'MS-OLD001', 'visitor_email' => 'alice@example.com', 'visitor_ip' => '203.0.113.1',
            'timeout_at' => now(), 'expires_at' => now()->addDays(7),
            'marketing_consent' => true, 'marketing_consent_at' => now(),
        ]);
        MarketingConsent::record('alice@example.com', 'fr', '203.0.113.1');
        $this->travelBack();

        $this->artisan('tests:clean', ['--force' => true])->assertSuccessful();

        $this->assertSame(0, Test::count());
        $admin = AdminUser::create(['name' => 'S', 'email' => 's@example.com', 'role' => 'super_admin', 'is_active' => true]);
        $this->actingAs($admin, 'admin')->get(route('admin.newsletter.index'))->assertOk()->assertSee('alice@example.com');
    }

    private function createTestFor(string $email, bool $verifiedOwner = false): void
    {
        // Un test sans boîte est refusé (T-036)
        EmailAccount::firstOrCreate(['email' => 'box@example.com'], ['provider' => 'gmail', 'account_type' => 'b2c', 'is_active' => true]);

        app(TestService::class)->createTest([
            'visitor_email' => $email, 'visitor_ip' => '198.51.100.7', 'audience_type' => 'b2c',
            'language' => 'fr', 'marketing_consent' => true, 'verified_owner' => $verifiedOwner,
        ]);
    }

    public function test_test_creation_by_a_stranger_does_not_undo_a_withdrawal(): void
    {
        MarketingConsent::record('alice@example.com', 'fr', '203.0.113.1')->update(['withdrawn_at' => now()]);

        $this->createTestFor('alice@example.com');

        $this->assertFalse(MarketingConsent::isActiveFor('alice@example.com'));
        $this->assertFalse((bool) Test::where('visitor_email', 'alice@example.com')->value('marketing_consent'));
    }

    public function test_test_creation_from_the_verified_owner_session_consents_again(): void
    {
        MarketingConsent::record('alice@example.com', 'fr', '203.0.113.1')->update(['withdrawn_at' => now()]);
        $this->createTestFor('alice@example.com', verifiedOwner: true);

        $this->assertTrue(MarketingConsent::isActiveFor('alice@example.com'));
    }

    public function test_without_a_portal_no_hubspot_link_is_built(): void
    {
        // Hors production sans clé : pas de lien « //record » cassé (revue r20)
        config(['services.hubspot.portal_id' => null]);

        $this->assertNull(app(HubSpotLeadService::class)->contactUrl('123'));
    }

    public function test_contact_id_for_finds_the_contact_by_email_or_returns_null(): void
    {
        // Utilisé par gdpr:erase pour retrouver un contact HubSpot sans test en base (T-062)
        config(['services.hubspot.access_token' => 'token']);
        Http::fake([
            'api.hubapi.com/crm/v3/objects/contacts/alice%40example.com*' => Http::response(['id' => '987', 'properties' => []]),
            'api.hubapi.com/crm/v3/objects/contacts/*' => Http::response([], 404),
        ]);
        $service = app(HubSpotLeadService::class);

        $this->assertSame('987', $service->contactIdFor('alice@example.com'));
        $this->assertNull($service->contactIdFor('nobody@example.com'));
        Http::assertSent(fn ($request) => str_contains($request->url(), 'idProperty=email'));
    }

    public function test_contact_id_for_does_nothing_without_hubspot(): void
    {
        config(['services.hubspot.access_token' => null]);
        Http::fake();

        $this->assertNull(app(HubSpotLeadService::class)->contactIdFor('alice@example.com'));
        Http::assertNothingSent();
    }

    public function test_a_hubspot_connection_failure_carries_no_address_out_of_the_lookup(): void
    {
        // Le worker écrit dans le journal le message de l'exception du job, et ses exceptions chaînées :
        // celui de cURL finit par l'URL de la recherche, donc l'adresse (revue de 29fcf9a)
        config(['services.hubspot.access_token' => 'token']);
        Http::fake(fn ($request) => throw new ConnectException(
            'cURL error 28: Operation timed out after 10001 milliseconds for '.$request->url(), $request->toPsrRequest(),
            null, ['errno' => 28]));

        try {
            app()->call([new WithdrawMarketingConsentJob('alice@example.com'), 'handle']);
            $this->fail('La panne de HubSpot doit faire échouer le job');
        } catch (ConnectionException $e) {
            for ($chained = $e; $chained !== null; $chained = $chained->getPrevious()) {
                $this->assertStringNotContainsString('alice', $chained->getMessage());
            }
            // Le numéro d'erreur cURL survit, lu sur l'exception Guzzle d'origine (revue de 4b25564)
            $this->assertStringContainsString('(cURL error 28)', $e->getMessage());
        }
    }

    public function test_a_hubspot_transfer_failure_carries_no_address_out_of_the_lookup(): void
    {
        // Hors des 5 erreurs de connexion, Guzzle lève sa RequestException, que Laravel ne convertit pas :
        // son message finit aussi par l'URL (cURL 56, connexion coupée ; revue de 595b172)
        config(['services.hubspot.access_token' => 'token']);
        Http::fake(fn ($request) => throw new RequestException(
            'cURL error 56: Recv failure: Connection reset by peer for '.$request->url(), $request->toPsrRequest(),
            null, null, ['errno' => 56]));

        try {
            app()->call([new WithdrawMarketingConsentJob('alice@example.com'), 'handle']);
            $this->fail('La panne de HubSpot doit faire échouer le job');
        } catch (\Throwable $e) {
            $this->assertNotInstanceOf(AssertionFailedError::class, $e);
            for ($chained = $e; $chained !== null; $chained = $chained->getPrevious()) {
                $this->assertStringNotContainsString('alice', $chained->getMessage());
            }
            $this->assertStringContainsString('56', $e->getMessage());
        }
    }

    public function test_a_withdrawal_that_never_reaches_hubspot_alerts_without_the_address(): void
    {
        // Le job en échec est purgé à 7 jours : l'échec définitif prévient le canal technique (revue r40)
        config(['services.slack_feedback.bot_token' => 'xoxb-test', 'services.slack_feedback.alerts_channel_id' => 'C123']);
        Http::fake(['slack.com/*' => Http::response(['ok' => true])]);

        // Le message d'une panne réseau contient l'URL HubSpot, donc l'adresse (revue r41)
        (new WithdrawMarketingConsentJob('alice@example.com'))->failed(new ConnectionException(
            'cURL error 28: Operation timed out for https://api.hubapi.com/crm/v3/objects/contacts/alice%40example.com'));

        Http::assertSent(fn ($request) => str_contains($request->url(), 'slack.com')
            && str_contains($request['text'], '@example.com')
            && str_contains($request['text'], 'ConnectionException')
            && ! str_contains($request['text'], 'alice'));
    }

    public function test_consents_without_activity_for_three_years_are_purged_and_withdrawn_in_hubspot(): void
    {
        // Durée de conservation décidée le 2026-12-04 : 3 ans après la dernière activité
        Queue::fake();
        $this->travel(-(3 * 365 + 2))->days();
        MarketingConsent::record('old-active@example.com', 'fr', null);
        MarketingConsent::record('old-withdrawn@example.com', 'fr', null)->forceFill(['withdrawn_at' => now()])->save();
        MarketingConsent::record('confirmed@example.com', 'fr', null);
        $this->travelBack();
        // Nouveau test coché par une adresse déjà consentante : la preuve reste, l'activité avance
        MarketingConsent::record('confirmed@example.com', 'fr', null);
        MarketingConsent::record('recent@example.com', 'fr', null);

        $this->artisan('tests:clean', ['--force' => true])->assertSuccessful();

        $this->assertEqualsCanonicalizing(['confirmed@example.com', 'recent@example.com'], MarketingConsent::pluck('email')->all());
        $this->assertTrue(MarketingConsent::where('email', 'confirmed@example.com')->value('consented_at')->lt(now()->subYears(3)));
        Queue::assertPushed(WithdrawMarketingConsentJob::class, 1);
        Queue::assertPushed(WithdrawMarketingConsentJob::class, fn ($job) => $job->email === 'old-active@example.com');
    }

    public function test_a_dry_run_counts_expired_consents_without_deleting(): void
    {
        $this->travel(-(3 * 365 + 2))->days();
        MarketingConsent::record('old@example.com', 'fr', null);
        $this->travelBack();

        $this->artisan('tests:clean', ['--dry-run' => true])->expectsOutputToContain('marketing_consents: 1')->assertSuccessful();

        $this->assertSame(1, MarketingConsent::count());
    }
}
