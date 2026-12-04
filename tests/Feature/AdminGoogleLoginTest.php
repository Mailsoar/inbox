<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use Tests\TestCase;

/**
 * Connexion admin par Google : compte désactivé (T-010), email vérifié et domaine Workspace (T-030).
 */
class AdminGoogleLoginTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.google.allowed_domains' => 'example.com', 'services.google.allowed_emails' => '']);
    }

    private function googleReturns(string $email, bool $verified = true, ?string $hd = 'example.com'): void
    {
        $user = (new SocialiteUser)
            ->setRaw(array_filter(['email' => $email, 'email_verified' => $verified, 'hd' => $hd], fn ($v) => $v !== null))
            ->map(['id' => 'g-1', 'email' => $email, 'name' => 'Someone', 'avatar' => null]);

        $driver = Mockery::mock();
        $driver->shouldReceive('user')->andReturn($user);
        Socialite::shouldReceive('driver')->with('google')->andReturn($driver);
    }

    public function test_a_deactivated_admin_is_not_reactivated_by_logging_in(): void
    {
        $admin = AdminUser::create([
            'name' => 'Old', 'email' => 'old@example.com', 'role' => 'admin', 'is_active' => false,
        ]);
        $this->googleReturns('old@example.com');

        $this->get(route('admin.auth.google.callback'))->assertRedirect(route('admin.login'));

        $this->assertFalse($admin->fresh()->is_active);
        $this->assertGuest('admin');
    }

    public function test_a_session_of_a_deactivated_admin_is_cut(): void
    {
        $admin = AdminUser::create([
            'name' => 'Old', 'email' => 'old@example.com', 'role' => 'admin', 'is_active' => false,
        ]);

        $this->actingAs($admin, 'admin')->get('/admin')->assertRedirect(route('admin.login'));
        $this->assertGuest('admin');
    }

    public function test_an_unverified_google_email_is_refused(): void
    {
        $this->googleReturns('new@example.com', verified: false);

        $this->get(route('admin.auth.google.callback'))->assertRedirect(route('admin.login'));

        $this->assertSame(0, AdminUser::count());
        $this->assertGuest('admin');
    }

    public function test_an_account_outside_the_workspace_domain_is_refused(): void
    {
        $this->googleReturns('new@example.com', hd: null);

        $this->get(route('admin.auth.google.callback'))->assertRedirect(route('admin.login'));

        $this->assertSame(0, AdminUser::count());
    }

    public function test_a_new_workspace_user_becomes_an_active_viewer(): void
    {
        $this->googleReturns('new@example.com');

        $this->get(route('admin.auth.google.callback'));

        $admin = AdminUser::where('email', 'new@example.com')->first();
        $this->assertNotNull($admin);
        $this->assertTrue($admin->is_active);
        $this->assertSame('viewer', $admin->role);
        $this->assertAuthenticatedAs($admin, 'admin');
    }

    public function test_a_secondary_domain_of_an_allowed_workspace_can_log_in(): void
    {
        // hd = domaine principal du Workspace, comparé à la liste autorisée (T-062)
        config(['services.google.allowed_domains' => 'example.com, example.fr']);
        AdminUser::create(['name' => 'Fr', 'email' => 'fr@example.fr', 'role' => 'admin', 'is_active' => true]);
        $this->googleReturns('fr@example.fr', hd: 'example.com');

        $this->get(route('admin.auth.google.callback'));

        $this->assertAuthenticated('admin');
    }

    public function test_a_workspace_outside_the_allowed_list_is_refused(): void
    {
        $this->googleReturns('someone@example.com', hd: 'other.example');

        $this->get(route('admin.auth.google.callback'))->assertRedirect(route('admin.login'));
        $this->assertGuest('admin');
    }
}
