<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\TestAdminController;
use App\Models\AdminUser;
use App\Models\EmailAccount;
use App\Models\Test;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Pages admin et poll public sans requête par ligne, période bornée, index des recherches
 * d'adresse (T-049).
 */
class AdminPagesLoadTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): AdminUser
    {
        return AdminUser::create(['name' => 'S', 'email' => 's@example.com', 'role' => 'super_admin', 'is_active' => true]);
    }

    private function seedTests(int $count): void
    {
        $account = EmailAccount::create(['email' => 'box@example.com', 'provider' => 'gmail', 'is_active' => true]);
        foreach (range(1, $count) as $i) {
            $test = Test::create([
                'unique_id' => sprintf('MS-ADM%03d', $i), 'visitor_email' => "v{$i}@example.com", 'visitor_ip' => '203.0.113.1',
                'status' => 'completed', 'timeout_at' => now(), 'expires_at' => now()->addDays(7),
            ]);
            $test->emailAccounts()->attach($account->id, ['email_received' => true]);
            DB::table('test_results')->insert([
                'test_id' => $test->id, 'email_account_id' => $account->id, 'placement' => 'spam', 'spf_result' => 'pass',
                'subject' => 'S', 'from_email' => 'a@b.example', 'folder_name' => 'Spam', 'size_bytes' => 1,
                'raw_headers' => str_repeat('X-Header: y', 10), 'email_date' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function queriesFor(callable $request): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $request();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    public function test_the_test_list_does_not_grow_with_the_number_of_tests(): void
    {
        $admin = $this->admin();
        $this->seedTests(2);
        // Premier appel : enregistre la préférence de période, hors mesure
        $this->actingAs($admin, 'admin')->get(route('admin.tests.index', ['period' => 7]))->assertOk();
        $few = $this->queriesFor(fn () => $this->actingAs($admin, 'admin')->get(route('admin.tests.index', ['period' => 7]))->assertOk());

        $this->seedTestsMore(8);
        $many = $this->queriesFor(fn () => $this->actingAs($admin, 'admin')->get(route('admin.tests.index', ['period' => 7]))->assertOk());

        $this->assertSame($few, $many);
    }

    private function seedTestsMore(int $count): void
    {
        $account = EmailAccount::first();
        foreach (range(100, 99 + $count) as $i) {
            $test = Test::create([
                'unique_id' => sprintf('MS-ADM%03d', $i), 'visitor_email' => "v{$i}@example.com", 'visitor_ip' => '203.0.113.1',
                'status' => 'completed', 'timeout_at' => now(), 'expires_at' => now()->addDays(7),
            ]);
            $test->emailAccounts()->attach($account->id, ['email_received' => true]);
        }
    }

    public function test_an_unknown_period_falls_back_to_seven_days(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin, 'admin')->get(route('admin.dashboard', ['period' => '100000']))->assertOk();

        $this->assertSame('7', (string) $admin->fresh()->dashboard_period);
        $this->assertSame('7', session('admin_period'));
    }

    public function test_the_public_status_does_not_load_raw_headers(): void
    {
        $this->seedTests(1);

        DB::enableQueryLog();
        $this->getJson('/test/MS-ADM001/status')->assertOk();
        $selects = collect(DB::getQueryLog())->pluck('query')->filter(fn ($q) => str_contains($q, 'from "test_results"'));

        $this->assertNotEmpty($selects);
        $this->assertTrue($selects->every(fn ($q) => ! str_contains($q, '*') && ! str_contains($q, 'raw_headers')));
    }

    public function test_case_insensitive_address_lookups_are_indexed(): void
    {
        $indexes = DB::table('pg_indexes')->where('schemaname', 'public')->pluck('indexname');

        foreach (['tests_visitor_email_lower_index', 'trusted_devices_email_lower_index', 'email_verifications_email_lower_index',
            'user_preferences_email_lower_unique', 'tests_created_at_index'] as $index) {
            $this->assertContains($index, $indexes);
        }
    }

    public function test_the_admin_spam_rate_divides_by_every_box_like_the_public_page(): void
    {
        $this->seedTests(1);
        $test = Test::first();
        foreach (range(1, 3) as $i) {
            $test->emailAccounts()->attach(EmailAccount::create(['email' => "other{$i}@example.com", 'provider' => 'gmail', 'is_active' => true])->id);
        }

        $rows = $this->actingAs($this->admin(), 'admin')->get(route('admin.tests.index', ['period' => 7]))->viewData('tests');

        // 1 spam sur 4 boîtes : 25 %, pas 100 % des emails reçus
        $this->assertSame(25, $rows->first()->spam_rate);
    }

    public function test_the_admin_spam_rate_leaves_unreachable_boxes_out(): void
    {
        $this->seedTests(1);
        $test = Test::first();
        foreach (range(1, 3) as $i) {
            $test->emailAccounts()->attach(EmailAccount::create(['email' => "other{$i}@example.com", 'provider' => 'gmail', 'is_active' => true])->id,
                ['check_error' => $i === 1 ? 'Boîte en pause' : null]);
        }

        $rows = $this->actingAs($this->admin(), 'admin')->get(route('admin.tests.index', ['period' => 7]))->viewData('tests');

        // 1 spam sur 3 boîtes joignables, comme la page publique (revue r14)
        $this->assertSame(33, $rows->first()->spam_rate);
    }

    public function test_every_period_of_the_menu_is_kept(): void
    {
        $admin = $this->admin();

        foreach (array_keys(AdminUser::DASHBOARD_PERIODS) as $days) {
            $page = $this->actingAs($admin, 'admin')->get(route('admin.dashboard', ['period' => $days]))->assertOk();

            $this->assertSame((string) $days, (string) $admin->fresh()->dashboard_period);
            $page->assertSee('<option value="'.$days.'" selected', false);
        }
    }

    public function test_the_admin_test_detail_page_renders(): void
    {
        // Liée par Slack, HubSpot et le tableau de bord ; sa vue manquait (revue r14)
        $this->seedTests(1);
        $test = Test::first();
        $test->emailAccounts()->attach(EmailAccount::create(['email' => 'down@example.com', 'provider' => 'outlook', 'is_active' => true])->id,
            ['check_error' => 'Boîte en pause']);

        $this->actingAs($this->admin(), 'admin')->get(route('admin.tests.show', $test))
            ->assertOk()
            ->assertSee('MS-ADM001')
            ->assertSee('down@example.com')
            ->assertSee('injoignable')
            ->assertSee('Boîte en pause');
    }

    public function test_an_admin_can_cancel_a_test_in_progress(): void
    {
        $this->seedTests(1);
        $test = Test::first();
        $test->forceFill(['status' => 'in_progress'])->save();

        $this->actingAs($this->admin(), 'admin')->patch(route('admin.tests.cancel', $test))->assertRedirect();

        $this->assertSame('cancelled', $test->fresh()->status);
    }

    public function test_the_detail_page_hides_actions_the_admin_cannot_run(): void
    {
        $this->seedTests(1);
        $viewer = AdminUser::create(['name' => 'V', 'email' => 'v@example.com', 'role' => 'viewer', 'is_active' => true]);

        $page = $this->actingAs($viewer, 'admin')->get(route('admin.tests.show', Test::first()))->assertOk();

        $page->assertSee(route('admin.tests.force-recheck', Test::first()), false);
        $page->assertDontSee('>Supprimer<', false);
    }

    public function test_the_detail_page_does_not_reload_the_raw_headers(): void
    {
        $this->seedTests(1);
        $admin = $this->admin();
        DB::enableQueryLog();

        $this->actingAs($admin, 'admin')->get(route('admin.tests.show', Test::first()))->assertOk();

        $results = collect(DB::getQueryLog())->pluck('query')->filter(fn ($q) => str_contains($q, 'from "test_results"'));
        $this->assertCount(1, $results);
        $this->assertStringNotContainsString('*', $results->first());
    }

    public function test_the_detail_counts_ignore_results_of_deleted_boxes(): void
    {
        $this->seedTests(1);
        $test = Test::first();
        $gone = EmailAccount::create(['email' => 'gone@example.com', 'provider' => 'gmail', 'is_active' => true]);
        $test->emailAccounts()->attach($gone->id, ['email_received' => true]);
        DB::table('test_results')->insert(['test_id' => $test->id, 'email_account_id' => $gone->id, 'placement' => 'inbox',
            'subject' => 'S', 'from_email' => 'a@b.example', 'folder_name' => 'INBOX', 'size_bytes' => 1, 'raw_headers' => '',
            'email_date' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $gone->delete();

        $stats = $this->actingAs($this->admin(), 'admin')->get(route('admin.tests.show', $test))->viewData('stats');

        $this->assertSame(1, $stats['total_accounts']);
        $this->assertSame(1, $stats['received_count']);
    }

    public function test_an_admin_cannot_cancel_a_test_that_just_finished(): void
    {
        $this->seedTests(1);
        $test = Test::first();
        $test->forceFill(['status' => 'in_progress'])->save();
        $stale = Test::first();
        // Terminé entre l'affichage de la liste et le clic (revue r17)
        $test->forceFill(['status' => 'completed'])->save();

        // Contrôleur appelé avec le modèle périmé : la liaison de route relirait le statut et
        // s'arrêterait avant le verrou (revue r18)
        $this->actingAs($this->admin(), 'admin');
        $response = app(TestAdminController::class)->cancel($stale);

        $this->assertStringContainsString('vient de se terminer', $response->getSession()->get('error'));

        $this->assertSame('completed', $test->fresh()->status);
    }
}
