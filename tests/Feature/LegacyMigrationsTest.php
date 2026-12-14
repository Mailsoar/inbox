<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\EmailProvider;
use App\Models\VerificationRateLimit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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

    public function test_free_mail_domains_join_their_provider_and_leave_on_rollback(): void
    {
        // Webmails absents de leur ligne : sans eux, hotmail.fr partageait un quota de domaine (T-067)
        $outlook = EmailProvider::create(['name' => 'outlook', 'display_name' => 'Outlook', 'provider_type' => 'b2c',
            'domains' => ['outlook.com', 'hotmail.com']]);
        $free = EmailProvider::create(['name' => 'free', 'display_name' => 'Free', 'provider_type' => 'b2c', 'domains' => ['free.fr']]);
        $sfr = EmailProvider::create(['name' => 'sfr', 'display_name' => 'SFR', 'provider_type' => 'b2c', 'domains' => ['sfr.fr']]);
        $migration = $this->migration('2026_12_14_090000_add_free_mail_domains_to_email_providers');

        $migration->up();
        $migration->up();
        $domains = $outlook->fresh()->domains;
        $this->assertContains('hotmail.fr', $domains);
        $this->assertSame(['outlook.com', 'hotmail.com'], array_slice($domains, 0, 2));
        $this->assertSame($domains, array_values(array_unique($domains)));
        $this->assertSame(['free.fr', 'aliceadsl.fr'], $free->fresh()->domains);
        $this->assertSame(['sfr.fr', 'club-internet.fr', 'numericable.fr'], $sfr->fresh()->domains);
        // Lignes absentes (yahoo, orange, zoho) : ignorées, jamais créées
        $this->assertSame(3, EmailProvider::count());

        $migration->down();
        $this->assertSame(['outlook.com', 'hotmail.com'], $outlook->fresh()->domains);
        $this->assertSame(['free.fr'], $free->fresh()->domains);
        $this->assertSame(['sfr.fr'], $sfr->fresh()->domains);
        $this->assertSame(3, EmailProvider::count());
    }

    public function test_the_rate_limit_type_widens_for_domain_counters_and_narrows_back(): void
    {
        // test_domain (11 caractères) ne tenait pas dans varchar(10) : le quota de domaine ne comptait rien (T-067)
        $width = fn () => DB::selectOne("SELECT character_maximum_length AS n FROM information_schema.columns
            WHERE table_name = 'verification_rate_limits' AND column_name = 'type'")->n;
        $migration = $this->migration('2026_12_14_085000_widen_verification_rate_limits_type');
        $this->assertSame(20, $width());
        VerificationRateLimit::record('domain', 'acme.com');
        VerificationRateLimit::record('ip', '203.0.113.5');

        $migration->down();
        $this->assertSame(10, $width());
        $this->assertSame(['test_ip'], VerificationRateLimit::pluck('type')->all());

        $migration->up();
        $this->assertSame(20, $width());
    }

    public function test_the_domain_contact_column_comes_and_goes_with_its_migration(): void
    {
        // Lien local d'un test vers la fiche HubSpot de son domaine (T-067)
        $migration = $this->migration('2026_12_14_100000_add_hubspot_domain_contact_id_to_tests');
        $this->assertTrue(Schema::hasColumn('tests', 'hubspot_domain_contact_id'));

        $migration->down();
        $this->assertFalse(Schema::hasColumn('tests', 'hubspot_domain_contact_id'));

        $migration->up();
        $migration->up();
        $this->assertTrue(Schema::hasColumn('tests', 'hubspot_domain_contact_id'));
    }

    public function test_system_super_admins_come_from_the_configuration(): void
    {
        config(['services.google.allowed_emails' => ' boss@example.com , other@example.com']);
        $admin = AdminUser::create(['name' => 'B', 'email' => 'boss@example.com', 'role' => 'viewer', 'is_active' => true]);

        $this->migration('2025_08_08_update_system_super_admins')->up();

        $this->assertSame('super_admin', $admin->fresh()->role);
    }
}
