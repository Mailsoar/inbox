<?php

namespace Tests\Feature;

use App\Models\EmailVerification;
use App\Models\Test;
use App\Models\TrustedDevice;
use App\Models\UserPreference;
use App\Models\VerificationRateLimit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * tests:clean purge aussi les tables de données personnelles (T-032).
 */
class PersonalDataPurgeTest extends TestCase
{
    use RefreshDatabase;

    public function test_answering_no_purges_nothing(): void
    {
        $device = TrustedDevice::create(['email' => 'old@example.com', 'token' => str_repeat('c', 64), 'ip_address' => '203.0.113.1',
            'last_used_at' => now(), 'session_started_at' => now(), 'expires_at' => now()->subDay()]);

        $this->artisan('tests:clean')->expectsConfirmation('⚠️  Supprimer les tests expirés et purger les données personnelles expirées ?', 'no')->assertSuccessful();

        $this->assertNotNull(TrustedDevice::find($device->id));
    }

    public function test_expired_personal_data_is_purged_and_live_data_kept(): void
    {
        $this->travel(-10)->days();
        $oldCode = EmailVerification::create(['email' => 'old@example.com', 'code' => '111111', 'ip_address' => '203.0.113.1', 'expires_at' => now()->addHour()]);
        $oldPref = UserPreference::create(['email' => 'old@example.com', 'language' => 'fr']);
        $keptPref = UserPreference::create(['email' => 'Alice@Example.com', 'language' => 'en']);
        $oldLimit = VerificationRateLimit::create(['type' => 'email', 'identifier' => 'old@example.com', 'attempts' => 3, 'reset_at' => now()->endOfDay()]);
        $this->travelBack();

        $expiredDevice = TrustedDevice::create(['email' => 'old@example.com', 'token' => str_repeat('a', 64), 'ip_address' => '203.0.113.1', 'last_used_at' => now(), 'session_started_at' => now(), 'expires_at' => now()->subDay()]);
        $liveDevice = TrustedDevice::create(['email' => 'bob@example.com', 'token' => str_repeat('b', 64), 'ip_address' => '203.0.113.2', 'last_used_at' => now(), 'session_started_at' => now(), 'expires_at' => now()->addDays(20)]);
        $liveCode = EmailVerification::create(['email' => 'bob@example.com', 'code' => '222222', 'ip_address' => '203.0.113.2', 'expires_at' => now()->addHour()]);
        $liveLimit = VerificationRateLimit::create(['type' => 'email', 'identifier' => 'bob@example.com', 'attempts' => 1, 'reset_at' => now()->endOfDay()]);
        Test::create(['unique_id' => 'MS-KEEP01', 'visitor_email' => 'alice@example.com', 'visitor_ip' => '203.0.113.3', 'timeout_at' => now(), 'expires_at' => now()->addDays(7)]);

        $this->artisan('tests:clean', ['--force' => true])->assertSuccessful();

        $this->assertNull(EmailVerification::find($oldCode->id));
        $this->assertNull(UserPreference::find($oldPref->id));
        $this->assertNull(VerificationRateLimit::find($oldLimit->id));
        $this->assertNull(TrustedDevice::find($expiredDevice->id));

        $this->assertNotNull(UserPreference::find($keptPref->id));   // a encore un test, adresse en autre casse
        $this->assertNotNull(TrustedDevice::find($liveDevice->id));
        $this->assertNotNull(EmailVerification::find($liveCode->id));
        $this->assertNotNull(VerificationRateLimit::find($liveLimit->id));
    }
}
