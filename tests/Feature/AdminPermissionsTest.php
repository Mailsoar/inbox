<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\EmailAccount;
use App\Models\FilterRule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Permissions du panel admin (T-024, T-025).
 */
class AdminPermissionsTest extends TestCase
{
    use RefreshDatabase;

    /** Routes de l'espace admin connecté qui restent ouvertes à tout admin, volontairement. */
    private const OPEN_ADMIN_ROUTES = [
        'admin',                 // tableau de bord
        'admin/imap-providers',  // simples redirections de compatibilité
        'admin/email-providers',
    ];

    private function admin(string $role, string $email): AdminUser
    {
        return AdminUser::create([
            'name' => ucfirst($role),
            'email' => $email,
            'role' => $role,
            'is_active' => true,
        ]);
    }

    public function test_every_authenticated_admin_route_requires_a_permission(): void
    {
        $unguarded = collect(Route::getRoutes()->getRoutes())
            ->filter(fn (RoutingRoute $r) => in_array('admin.auth', $r->gatherMiddleware(), true))
            ->reject(fn (RoutingRoute $r) => in_array($r->uri(), self::OPEN_ADMIN_ROUTES, true))
            ->reject(fn (RoutingRoute $r) => collect($r->gatherMiddleware())
                ->contains(fn ($m) => is_string($m) && str_starts_with($m, 'permission:')))
            ->map(fn (RoutingRoute $r) => implode('|', $r->methods()).' '.$r->uri())
            ->values()
            ->all();

        $this->assertSame([], $unguarded, 'Routes admin sans permission');
    }

    public function test_viewer_cannot_toggle_an_email_account(): void
    {
        $account = EmailAccount::create([
            'email' => 'box@example.com',
            'provider' => 'imap',
            'is_active' => true,
        ]);

        $this->actingAs($this->admin('viewer', 'viewer@example.com'), 'admin')
            ->patch(route('admin.email-accounts.toggle-status', $account))
            ->assertRedirect(route('admin.dashboard'));

        $this->assertTrue($account->fresh()->is_active);
    }

    public function test_viewer_can_read_but_not_change_filter_rules(): void
    {
        $rule = FilterRule::create([
            'type' => 'domain',
            'value' => 'mailinator.com',
            'action' => 'block',
            'is_active' => true,
        ]);
        $viewer = $this->admin('viewer', 'viewer@example.com');

        $this->actingAs($viewer, 'admin')
            ->get(route('admin.filter-rules.index'))
            ->assertOk();

        $this->actingAs($viewer, 'admin')
            ->patch(route('admin.filter-rules.toggle', $rule))
            ->assertRedirect(route('admin.dashboard'));

        $this->assertTrue($rule->fresh()->is_active);
    }

    public function test_admin_with_manage_admins_cannot_grant_super_admin(): void
    {
        $manager = AdminUser::create([
            'name' => 'Manager', 'email' => 'manager@example.com', 'role' => 'admin',
            'is_active' => true, 'permissions' => ['manage_admins'],
        ]);
        $target = $this->admin('viewer', 'target@example.com');

        $this->actingAs($manager, 'admin')
            ->put(route('admin.users.update', $target), ['role' => 'super_admin', 'is_active' => '1'])
            ->assertForbidden();
        $this->actingAs($manager, 'admin')
            ->put(route('admin.users.update', $manager), ['role' => 'super_admin', 'is_active' => '1'])
            ->assertForbidden();

        $this->assertSame('viewer', $target->fresh()->role);
        $this->assertSame('admin', $manager->fresh()->role);
    }

    public function test_admin_with_manage_admins_cannot_grant_a_permission_it_lacks(): void
    {
        $manager = AdminUser::create([
            'name' => 'Manager', 'email' => 'manager@example.com', 'role' => 'admin',
            'is_active' => true, 'permissions' => ['manage_admins'],
        ]);
        $target = $this->admin('viewer', 'target@example.com');

        $this->actingAs($manager, 'admin')
            ->put(route('admin.users.update', $target), [
                'role' => 'viewer', 'is_active' => '1', 'permissions' => ['run_commands'],
            ]);

        $this->assertNotContains('run_commands', $target->fresh()->permissions ?? []);
    }

    public function test_admin_with_manage_admins_cannot_change_a_super_admin(): void
    {
        $manager = AdminUser::create([
            'name' => 'Manager', 'email' => 'manager@example.com', 'role' => 'admin',
            'is_active' => true, 'permissions' => ['manage_admins'],
        ]);
        $super = $this->admin('super_admin', 'super@example.com');
        $this->admin('super_admin', 'super2@example.com');

        $this->actingAs($manager, 'admin')
            ->put(route('admin.users.update', $super), ['role' => 'viewer', 'is_active' => '1'])
            ->assertForbidden();
        $this->actingAs($manager, 'admin')
            ->post(route('admin.users.toggle-active', $super))
            ->assertForbidden();

        $this->assertSame('super_admin', $super->fresh()->role);
        $this->assertTrue($super->fresh()->is_active);
    }

    public function test_super_admin_can_still_promote(): void
    {
        $super = $this->admin('super_admin', 'super@example.com');
        $target = $this->admin('viewer', 'target@example.com');

        $this->actingAs($super, 'admin')
            ->put(route('admin.users.update', $target), ['role' => 'admin', 'is_active' => '1'])
            ->assertRedirect(route('admin.users.index'));

        $this->assertSame('admin', $target->fresh()->role);
    }

    public function test_manage_admins_cannot_raise_a_role_above_its_own_permissions(): void
    {
        $manager = AdminUser::create([
            'name' => 'Manager', 'email' => 'manager@example.com', 'role' => 'viewer',
            'is_active' => true, 'permissions' => ['manage_admins'],
        ]);
        $target = $this->admin('viewer', 'target@example.com');

        $this->actingAs($manager, 'admin')
            ->put(route('admin.users.update', $manager), ['role' => 'admin', 'is_active' => '1'])
            ->assertSessionHas('error');
        $this->actingAs($manager, 'admin')
            ->put(route('admin.users.update', $target), ['role' => 'admin', 'is_active' => '1'])
            ->assertSessionHas('error');

        $this->assertSame('viewer', $manager->fresh()->role);
        $this->assertSame('viewer', $target->fresh()->role);
    }

    public function test_manage_admins_cannot_demote_or_deactivate_a_wider_account(): void
    {
        $manager = AdminUser::create([
            'name' => 'Manager', 'email' => 'manager@example.com', 'role' => 'viewer',
            'is_active' => true, 'permissions' => ['manage_admins'],
        ]);
        $target = $this->admin('admin', 'target@example.com');

        $this->actingAs($manager, 'admin')
            ->put(route('admin.users.update', $target), ['role' => 'viewer', 'is_active' => '1'])
            ->assertForbidden();
        $this->actingAs($manager, 'admin')
            ->postJson(route('admin.users.toggle-active', $target))
            ->assertForbidden();

        $this->assertSame('admin', $target->fresh()->role);
        $this->assertTrue($target->fresh()->is_active);
    }

    public function test_saving_keeps_permissions_the_editor_cannot_grant(): void
    {
        $manager = AdminUser::create([
            'name' => 'Manager', 'email' => 'manager@example.com', 'role' => 'admin',
            'is_active' => true, 'permissions' => ['manage_admins'],
        ]);
        $target = AdminUser::create([
            'name' => 'Target', 'email' => 'target@example.com', 'role' => 'viewer',
            'is_active' => true, 'permissions' => ['run_commands', 'view_logs'],
        ]);

        // Formulaire renvoyé sans run_commands (case que l'éditeur ne peut pas cocher) ni view_logs
        $this->actingAs($manager, 'admin')
            ->put(route('admin.users.update', $target), ['role' => 'viewer', 'is_active' => '1'])
            ->assertRedirect(route('admin.users.index'));

        $permissions = $target->fresh()->permissions;
        $this->assertContains('run_commands', $permissions);   // hors de portée : conservée
        $this->assertNotContains('view_logs', $permissions);   // à sa portée : retirée
    }

    public function test_read_only_pages_exist_for_a_viewer(): void
    {
        $viewer = $this->admin('viewer', 'viewer@example.com');

        $this->actingAs($viewer, 'admin')->get(route('admin.antispam-systems.index'))
            ->assertOk()
            ->assertDontSee(route('admin.antispam-systems.create'));
        $this->actingAs($viewer, 'admin')->get(route('admin.filter-rules.index'))
            ->assertOk()
            ->assertDontSee(route('admin.filter-rules.create'));
        $this->assertFalse(Route::has('admin.filter-rules.show'));
        $this->assertFalse(Route::has('admin.antispam-systems.show'));
    }

    public function test_pages_with_permission_gated_controls_render_for_a_super_admin(): void
    {
        $super = $this->admin('super_admin', 'super@example.com');
        $other = $this->admin('viewer', 'other@example.com');

        $this->actingAs($super, 'admin')->get(route('admin.dashboard'))->assertOk();
        $this->actingAs($super, 'admin')->get(route('admin.filter-rules.index'))
            ->assertOk()->assertSee(route('admin.filter-rules.create'));
        $this->actingAs($super, 'admin')->get(route('admin.antispam-systems.index'))
            ->assertOk()->assertSee(route('admin.antispam-systems.create'));
        $this->actingAs($super, 'admin')->get(route('admin.users.edit', $other))->assertOk();
    }
}
