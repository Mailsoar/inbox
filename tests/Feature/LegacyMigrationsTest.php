<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Anciennes migrations rejouées ou annulées (T-052).
 */
class LegacyMigrationsTest extends TestCase
{
    use RefreshDatabase;

    private function migration(string $name): object
    {
        return require database_path("migrations/{$name}.php");
    }

    public function test_no_table_named_false_is_created(): void
    {
        $this->migration('2025_08_05_170143_rename_unused_models')->up();

        $this->assertFalse(Schema::hasTable('false'));
    }

    public static function irreversible(): array
    {
        return [
            ['2025_08_04_232411_fix_email_account_cascade_deletion'],
            ['2025_08_04_170000_consolidate_connection_fields'],
            ['2026_12_03_120000_update_gmx_and_add_proton_providers'],
        ];
    }

    /** @dataProvider irreversible */
    public function test_a_rollback_that_would_lose_data_is_refused(string $name): void
    {
        // Le refus voulu, pas une autre erreur (QueryException hérite aussi de RuntimeException)
        $this->expectExceptionMessage('Migration irréversible');

        $this->migration($name)->down();
    }

    public function test_system_super_admins_come_from_the_configuration(): void
    {
        config(['services.google.allowed_emails' => ' boss@example.com , other@example.com']);
        $admin = AdminUser::create(['name' => 'B', 'email' => 'boss@example.com', 'role' => 'viewer', 'is_active' => true]);

        $this->migration('2025_08_08_update_system_super_admins')->up();

        $this->assertSame('super_admin', $admin->fresh()->role);
    }
}
