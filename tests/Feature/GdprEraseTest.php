<?php

namespace Tests\Feature;

use App\Models\EmailVerification;
use App\Models\Test;
use App\Models\TrustedDevice;
use App\Models\UserPreference;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * gdpr:erase efface tout pour une adresse, et rien pour les autres (T-032).
 */
class GdprEraseTest extends TestCase
{
    use RefreshDatabase;

    private function seedFor(string $email, string $suffix): void
    {
        Test::create(['unique_id' => 'MS-ER'.$suffix, 'visitor_email' => $email, 'visitor_ip' => '203.0.113.1',
            'timeout_at' => now(), 'expires_at' => now()->addDays(7)]);
        Test::where('unique_id', 'MS-ER'.$suffix)->update(['hubspot_contact_id' => '9'.$suffix]);
        EmailVerification::create(['email' => $email, 'code' => '123456', 'ip_address' => '203.0.113.1', 'expires_at' => now()->addHour()]);
        TrustedDevice::create(['email' => $email, 'token' => str_repeat($suffix[0], 64), 'ip_address' => '203.0.113.1', 'last_used_at' => now(), 'session_started_at' => now(), 'expires_at' => now()->addDay()]);
        UserPreference::create(['email' => $email, 'language' => 'fr']);
    }

    public function test_everything_kept_for_an_address_is_erased(): void
    {
        $this->seedFor('Alice@Example.com', '1111');
        $this->seedFor('bob@example.com', '2222');

        $this->artisan('gdpr:erase', ['email' => 'alice@example.com'])
            ->expectsOutputToContain('Fiche HubSpot à effacer à la main')
            ->assertSuccessful();

        $this->assertSame(0, Test::whereRaw('LOWER(visitor_email) = ?', ['alice@example.com'])->count());
        $this->assertSame(0, EmailVerification::where('email', 'Alice@Example.com')->count());
        $this->assertSame(0, TrustedDevice::where('email', 'Alice@Example.com')->count());
        $this->assertSame(0, UserPreference::where('email', 'Alice@Example.com')->count());

        $this->assertSame(1, Test::where('visitor_email', 'bob@example.com')->count());
        $this->assertSame(1, TrustedDevice::where('email', 'bob@example.com')->count());
    }

    public function test_dry_run_erases_nothing(): void
    {
        $this->seedFor('alice@example.com', '1111');

        $this->artisan('gdpr:erase', ['email' => 'alice@example.com', '--dry-run' => true])->assertSuccessful();

        $this->assertSame(1, Test::count());
    }
}
