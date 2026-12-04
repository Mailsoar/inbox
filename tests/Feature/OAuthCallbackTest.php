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

    private function fakeGmailUser(string $email = 'box@gmail.com', ?string $refreshToken = 'refresh-token'): void
    {
        $user = (new SocialiteUser)->map(['email' => $email, 'name' => 'Box']);
        $user->token = 'access-token';
        $user->refreshToken = $refreshToken;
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
            ->get('/oauth/gmail/callback?code=abc&state=forged-state')
            // Refus expliqué à l'admin, retour à la liste des boîtes (T-062)
            ->assertRedirect(route('admin.email-accounts.index'))
            ->assertSessionHas('error');

        $this->assertSame(0, EmailAccount::count());
    }

    public function test_callback_without_a_state_in_session_creates_nothing(): void
    {
        $this->fakeGmailUser();

        $this->actingAs($this->admin(), 'admin')
            ->get('/oauth/gmail/callback?code=abc&state=anything')
            ->assertRedirect(route('admin.email-accounts.index'))
            ->assertSessionHas('error');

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

    public function test_a_failed_reauth_does_not_turn_the_next_add_into_a_reauth(): void
    {
        $old = EmailAccount::create(['email' => 'old@gmail.com', 'provider' => 'gmail', 'is_active' => true]);
        $this->fakeGmailUser('other@gmail.com');
        $admin = $this->admin();

        // Réauthentification de old@ abandonnée sur un autre compte Google : refusée
        $this->actingAs($admin, 'admin')
            ->withSession(['oauth_state' => 's1', 'oauth_provider' => 'gmail', 'oauth_reauth_account_id' => $old->id])
            ->get('/oauth/gmail/callback?code=abc&state=s1');
        $this->assertNull(session('oauth_reauth_account_id'));

        // Ajout d'une nouvelle boîte ensuite : enregistrée comme nouvelle
        $this->actingAs($admin, 'admin')->get(route('oauth.gmail.connect'));
        $state = session('oauth_state');
        $this->get('/oauth/gmail/callback?code=abc&state='.$state)->assertRedirect();

        $this->assertNotNull(EmailAccount::where('email', 'other@gmail.com')->first());
    }

    public function test_connect_without_account_id_forgets_a_stale_reauth(): void
    {
        $this->actingAs($this->admin(), 'admin')
            ->withSession(['oauth_reauth_account_id' => 42])
            ->get(route('oauth.gmail.connect'));

        $this->assertNull(session('oauth_reauth_account_id'));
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

    public function test_a_reconnection_without_refresh_token_keeps_the_stored_one_and_lifts_the_pause(): void
    {
        $account = EmailAccount::create([
            'email' => 'box@gmail.com', 'provider' => 'gmail', 'auth_type' => 'oauth', 'is_active' => true,
            'oauth_refresh_token' => encrypt('old-refresh'),
        ]);
        $account->forceFill(['backoff_until' => now()->addMinutes(30)])->save();
        $this->fakeGmailUser(refreshToken: null);

        $this->actingAs($this->admin(), 'admin')
            ->withSession(['oauth_state' => 'expected-state', 'oauth_provider' => 'gmail'])
            ->get('/oauth/gmail/callback?code=abc&state=expected-state');

        $account->refresh();
        $this->assertSame('old-refresh', decrypt($account->oauth_refresh_token));
        $this->assertNull($account->backoff_until);
    }
}
