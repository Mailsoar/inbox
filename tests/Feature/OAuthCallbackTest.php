<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\EmailAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use Tests\TestCase;

/**
 * Callbacks OAuth des boîtes du panel : admin connecté et état vérifié (T-007), route morte (T-014).
 */
class OAuthCallbackTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): AdminUser
    {
        return AdminUser::create([
            'name' => 'Admin', 'email' => 'admin@example.com', 'role' => 'admin', 'is_active' => true,
        ]);
    }

    private function fakeGmailUser(string $email = 'box@gmail.com'): void
    {
        $user = (new SocialiteUser)->map(['email' => $email, 'name' => 'Box']);
        $user->token = 'access-token';
        $user->refreshToken = 'refresh-token';
        $user->expiresIn = 3600;

        $driver = Mockery::mock();
        $driver->shouldReceive('stateless')->andReturnSelf();
        $driver->shouldReceive('user')->andReturn($user);
        Socialite::shouldReceive('driver')->with('gmail')->andReturn($driver);
    }

    public function test_callback_without_admin_session_creates_nothing(): void
    {
        $this->fakeGmailUser();

        $this->get('/oauth/gmail/callback?code=abc&state=whatever')
            ->assertRedirect(route('admin.login'));

        $this->assertSame(0, EmailAccount::count());
    }

    public function test_callback_with_a_wrong_state_creates_nothing(): void
    {
        $this->fakeGmailUser();

        $this->actingAs($this->admin(), 'admin')
            ->withSession(['oauth_state' => 'expected-state', 'oauth_provider' => 'gmail'])
            ->get('/oauth/gmail/callback?code=abc&state=forged-state');

        $this->assertSame(0, EmailAccount::count());
    }

    public function test_callback_without_a_state_in_session_creates_nothing(): void
    {
        $this->fakeGmailUser();

        $this->actingAs($this->admin(), 'admin')
            ->get('/oauth/gmail/callback?code=abc&state=anything');

        $this->assertSame(0, EmailAccount::count());
    }

    public function test_callback_with_the_right_state_saves_the_account(): void
    {
        $this->fakeGmailUser();

        $this->actingAs($this->admin(), 'admin')
            ->withSession(['oauth_state' => 'expected-state', 'oauth_provider' => 'gmail'])
            ->get('/oauth/gmail/callback?code=abc&state=expected-state')
            ->assertRedirect();

        $account = EmailAccount::where('email', 'box@gmail.com')->first();
        $this->assertNotNull($account);
        $this->assertFalse((bool) $account->is_active);
        $this->assertSame('oauth', $account->auth_type);
    }

    public function test_connect_sends_the_session_state_to_the_provider(): void
    {
        $response = $this->actingAs($this->admin(), 'admin')->get(route('oauth.gmail.connect'));

        $location = $response->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertNotEmpty($query['state'] ?? null);
        $this->assertSame(session('oauth_state'), $query['state']);
    }

    public function test_no_admin_route_points_to_an_undefined_oauth_route(): void
    {
        $this->assertFalse(Route::has('admin.email-accounts.oauth'));
    }
}
