<?php

namespace Tests\Feature;

use App\Helpers\EmailHelper;
use App\Models\EmailProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * La détection de fournisseur par domaine ne relit pas la table à chaque appel (T-048).
 */
class ProviderDetectionCacheTest extends TestCase
{
    use RefreshDatabase;

    private function provider(): EmailProvider
    {
        return EmailProvider::create([
            'name' => 'gmail', 'display_name' => 'Gmail', 'type' => 'b2c', 'is_valid' => true, 'is_active' => true,
            'detection_priority' => 10, 'domains' => ['gmail.com'],
        ]);
    }

    public function test_a_known_domain_is_read_from_the_cache_on_the_next_calls(): void
    {
        $this->provider();
        $this->assertSame('Gmail', EmailHelper::detectProviderFromEmail('a@gmail.com'));

        DB::enableQueryLog();
        foreach (range(1, 5) as $call) {
            EmailHelper::detectProviderFromEmail('b@gmail.com');
        }

        $this->assertSame([], array_filter(DB::getQueryLog(), fn ($q) => str_contains($q['query'], 'email_providers')));
    }

    public function test_changing_a_provider_invalidates_the_detection(): void
    {
        $provider = $this->provider();
        $this->assertSame('Gmail', EmailHelper::detectProviderFromEmail('a@gmail.com'));

        $provider->update(['display_name' => 'Google Mail']);

        $this->assertSame('Google Mail', EmailHelper::detectProviderFromEmail('a@gmail.com'));
    }

    public function test_an_unknown_domain_is_retried_after_ten_minutes(): void
    {
        // « Aucun fournisseur » peut venir d'une panne DNS : gardé 10 min, pas 6 h (revue r14)
        $this->assertNull(EmailHelper::detectProviderFromEmail('a@unknown-domain.invalid'));
        EmailProvider::withoutEvents(fn () => EmailProvider::create(['name' => 'acme', 'display_name' => 'Acme',
            'domains' => ['unknown-domain.invalid'], 'is_active' => true]));

        $this->assertNull(EmailHelper::detectProviderFromEmail('a@unknown-domain.invalid'));
        $this->travel(11)->minutes();
        $this->assertSame('Acme', EmailHelper::detectProviderFromEmail('a@unknown-domain.invalid'));
    }

    public function test_the_cache_version_changes_only_once_the_change_is_committed(): void
    {
        $provider = $this->provider();
        $before = EmailProvider::cacheVersion();

        // Annulée : la version reste celle des lignes encore en base (revue r15)
        try {
            DB::transaction(function () use ($provider) {
                $provider->update(['display_name' => 'Google Mail']);
                throw new \RuntimeException('rollback');
            });
        } catch (\RuntimeException) {
        }
        $this->assertSame($before, EmailProvider::cacheVersion());

        DB::transaction(function () use ($provider, $before) {
            $provider->update(['display_name' => 'Google Mail']);
            $this->assertSame($before, EmailProvider::cacheVersion());
        });
        $this->assertNotSame($before, EmailProvider::cacheVersion());
    }
}
