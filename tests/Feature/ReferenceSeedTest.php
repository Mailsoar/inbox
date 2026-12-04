<?php

namespace Tests\Feature;

use App\Models\AntispamSystem;
use App\Models\EmailProvider;
use App\Models\FilterRule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Le seed installe les données de référence de production et n'écrase jamais l'existant (T-051).
 */
class ReferenceSeedTest extends TestCase
{
    use RefreshDatabase;

    private function counts(): array
    {
        return [EmailProvider::count(), AntispamSystem::count(), FilterRule::count()];
    }

    public function test_the_seed_runs_and_installs_the_production_reference_data(): void
    {
        EmailProvider::query()->delete();
        AntispamSystem::query()->delete();
        FilterRule::query()->delete();

        $this->artisan('db:seed', ['--force' => true])->assertSuccessful();

        $this->assertSame([18, 12, 33], $this->counts());
        $this->assertSame(['gmail.com', 'googlemail.com'], EmailProvider::where('name', 'gmail')->value('domains'));
    }

    public function test_a_second_run_changes_nothing_and_keeps_live_edits(): void
    {
        $this->artisan('db:seed', ['--force' => true])->assertSuccessful();
        $before = $this->counts();

        // Réglages changés dans l'admin
        FilterRule::where('value', 'yopmail.com')->update(['is_active' => false]);
        EmailProvider::where('name', 'gmail')->update(['max_connections_per_hour' => 7]);

        $this->artisan('db:seed', ['--force' => true])->assertSuccessful();

        $this->assertSame($before, $this->counts());
        $this->assertFalse((bool) FilterRule::where('value', 'yopmail.com')->value('is_active'));
        $this->assertSame(7, (int) EmailProvider::where('name', 'gmail')->value('max_connections_per_hour'));
    }
}
