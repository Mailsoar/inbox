<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\MarketingConsent;
use App\Models\Test;
use App\Services\HubSpotLeadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
        $this->mock(HubSpotLeadService::class)->shouldReceive('withdrawMarketingConsent')->once()->with('alice@example.com');

        $this->post(MarketingConsent::unsubscribeUrl('alice@example.com'))->assertOk();

        $this->assertFalse(MarketingConsent::isActiveFor('alice@example.com'));
        $this->assertNotNull(MarketingConsent::where('email', 'alice@example.com')->value('withdrawn_at'));
    }

    public function test_a_new_consent_after_withdrawal_reactivates_with_new_proof(): void
    {
        $first = MarketingConsent::record('alice@example.com', 'fr', '203.0.113.1');
        $first->update(['withdrawn_at' => now()]);

        $this->travel(1)->days();
        $again = MarketingConsent::record('alice@example.com', 'en', '203.0.113.9');

        $this->assertTrue(MarketingConsent::isActiveFor('alice@example.com'));
        $this->assertSame('en', $again->language);
        $this->assertSame(1, MarketingConsent::count());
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
}
