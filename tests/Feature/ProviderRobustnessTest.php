<?php

namespace Tests\Feature;

use App\Models\EmailAccount;
use App\Models\EmailProvider;
use App\Models\Test;
use App\Services\EmailServiceFactory;
use App\Services\EmailServices\EmailServiceInterface;
use App\Services\EmailServices\GmailService;
use App\Services\EmailServices\MailboxUnavailableException;
use App\Services\OAuthTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Robustesse des fournisseurs (T-046) : rafraîchissement unique, échec passager, réparation vérifiée,
 * libellés Gmail personnels.
 */
class ProviderRobustnessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.gmail.client_id' => 'gid', 'services.gmail.client_secret' => 'gsecret',
            'services.microsoft.client_id' => 'mid', 'services.microsoft.client_secret' => 'msecret',
        ]);
    }

    protected function tearDown(): void
    {
        EmailServiceFactory::resolveUsing(null);
        parent::tearDown();
    }

    private function gmailAccount(array $attributes = []): EmailAccount
    {
        return EmailAccount::create($attributes + [
            'email' => 'box@gmail.example', 'provider' => 'gmail', 'auth_type' => 'oauth', 'is_active' => true,
            'oauth_token' => encrypt('old'), 'oauth_refresh_token' => encrypt('refresh'), 'oauth_expires_at' => now()->subMinute(),
        ]);
    }

    public function test_a_provider_outage_during_token_refresh_is_not_an_authentication_failure(): void
    {
        Http::fake(['oauth2.googleapis.com/*' => Http::response(['error' => 'backendError'], 503)]);
        $account = $this->gmailAccount();
        $provider = EmailProvider::create(['name' => 'gmail', 'display_name' => 'Gmail', 'type' => 'b2c', 'is_valid' => true, 'detection_priority' => 1]);
        $account->folderMappings()->create(['email_provider_id' => $provider->id, 'folder_name' => 'INBOX', 'folder_type' => 'inbox']);
        $test = Test::create(['unique_id' => 'MS-RBS001', 'visitor_email' => 'a@example.com', 'visitor_ip' => '203.0.113.1',
            'timeout_at' => now()->addMinutes(30), 'expires_at' => now()->addDays(7)]);

        try {
            (new GmailService($account))->searchForTests([$test]);
            $this->fail('Une indisponibilité était attendue');
        } catch (MailboxUnavailableException $e) {
            // Une panne passagère de Google ne met pas la boîte en pause comme un jeton révoqué
            $this->assertFalse($e->authFailure);
        }
    }

    public function test_a_token_refreshed_by_another_process_is_reused(): void
    {
        Http::fake();
        $stale = $this->gmailAccount(['last_token_refresh' => now()->subHour()]);
        // Un autre processus vient de rafraîchir : la ligne en base a un jeton neuf
        EmailAccount::whereKey($stale->id)->update(['last_token_refresh' => now(), 'oauth_expires_at' => now()->addHour()]);

        $this->assertTrue((new OAuthTokenService)->refreshGmailToken($stale));

        // Pas de second échange du refresh token
        Http::assertNothingSent();
    }

    public function test_a_repaired_microsoft_account_is_successful_only_if_imap_opens(): void
    {
        Http::fake(['login.microsoftonline.com/*' => Http::response(['access_token' => 'new', 'expires_in' => 3600])]);
        $account = EmailAccount::create(['email' => 'box@outlook.example', 'provider' => 'outlook', 'auth_type' => 'oauth',
            'is_active' => true, 'connection_status' => 'failed', 'oauth_token' => encrypt('old'),
            'oauth_refresh_token' => encrypt('refresh')]);

        // La garde des tests refuse la session IMAP : la connexion échoue
        $this->artisan('microsoft:repair-accounts', ['--force' => true]);

        $this->assertSame('failed', $account->fresh()->connection_status);
        $this->assertStringContainsString('Jeton renouvelé mais connexion IMAP refusée', $account->fresh()->connection_error);
    }

    public function test_a_gmail_box_that_answers_after_token_refresh_is_marked_successful(): void
    {
        Mail::fake();
        Http::fake(['oauth2.googleapis.com/*' => Http::response(['access_token' => 'new', 'expires_in' => 3600])]);
        $account = $this->gmailAccount(['connection_status' => 'success']);
        $service = \Mockery::mock(EmailServiceInterface::class);
        $service->shouldReceive('testConnection')->andReturn(['status' => false, 'error' => 'Unknown connection error'], ['status' => true]);
        EmailServiceFactory::resolveUsing(fn () => $service);

        $this->artisan('email:check-connections');

        $this->assertSame('success', $account->fresh()->connection_status);
    }

    public function test_a_personal_gmail_label_is_searched(): void
    {
        Http::fake(['gmail.googleapis.com/*' => Http::response(['messages' => []])]);
        $account = $this->gmailAccount(['oauth_token' => encrypt('token'), 'oauth_expires_at' => now()->addHour()]);
        $provider = EmailProvider::create(['name' => 'gmail', 'display_name' => 'Gmail', 'type' => 'b2c', 'is_valid' => true, 'detection_priority' => 1]);
        foreach (['INBOX' => 'inbox', 'Clients/Newsletters VIP' => 'additional_inbox'] as $folder => $type) {
            $account->folderMappings()->create(['email_provider_id' => $provider->id, 'folder_name' => $folder, 'folder_type' => $type]);
        }
        $test = Test::create(['unique_id' => 'MS-RBS002', 'visitor_email' => 'a@example.com', 'visitor_ip' => '203.0.113.1',
            'timeout_at' => now()->addMinutes(30), 'expires_at' => now()->addDays(7)]);

        (new GmailService($account->fresh()))->searchForTests([$test]);

        Http::assertSent(fn ($request) => str_contains(urldecode($request->url()), 'label:clients-newsletters-vip'));
    }

    public function test_gmail_pseudo_folders_and_odd_names_do_not_leak_into_the_query(): void
    {
        // « INBOX (Primary) » vise l'onglet principal ; dossiers système ignorés ; un nom
        // d'admin ne sort pas du groupe de libellés (revue r21)
        Http::fake(['gmail.googleapis.com/*' => Http::response(['messages' => []])]);
        $account = $this->gmailAccount(['oauth_token' => encrypt('token'), 'oauth_expires_at' => now()->addHour()]);
        $provider = EmailProvider::create(['name' => 'gmail', 'display_name' => 'Gmail', 'type' => 'b2c', 'is_valid' => true, 'detection_priority' => 1]);
        foreach (['INBOX (Primary)' => 'inbox', 'TRASH' => 'additional_inbox', 'x)in:anywhere(' => 'additional_inbox'] as $folder => $type) {
            $account->folderMappings()->create(['email_provider_id' => $provider->id, 'folder_name' => $folder, 'folder_type' => $type]);
        }
        $test = Test::create(['unique_id' => 'MS-RBS003', 'visitor_email' => 'a@example.com', 'visitor_ip' => '203.0.113.1',
            'timeout_at' => now()->addMinutes(30), 'expires_at' => now()->addDays(7)]);

        (new GmailService($account->fresh()))->searchForTests([$test]);

        Http::assertSent(function ($request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $q = $query['q'] ?? '';

            return str_contains($q, '(category:primary OR label:x-in-anywhere)') && ! str_contains($q, 'trash');
        });
    }

    public function test_a_forced_refresh_asks_for_a_new_token_and_keeps_the_callers_changes(): void
    {
        // Conversion d'un JWT : un jeton récent ne suffit pas, il en faut un autre ; les
        // modifications non enregistrées de l'appelant restent à enregistrer (revue r22)
        Http::fake(['login.microsoftonline.com/*' => Http::response(['access_token' => 'opaque', 'expires_in' => 3600])]);
        $account = EmailAccount::create(['email' => 'box@outlook.example', 'provider' => 'outlook', 'auth_type' => 'oauth',
            'is_active' => true, 'oauth_token' => encrypt('eyJjwt'), 'oauth_refresh_token' => encrypt('refresh'),
            'oauth_expires_at' => now()->addHour(), 'last_token_refresh' => now()->subHour()]);
        EmailAccount::whereKey($account->id)->update(['last_token_refresh' => now()]);
        $account->connection_error = 'note non enregistrée';

        $this->assertTrue((new OAuthTokenService)->refreshMicrosoftToken($account, force: true));

        Http::assertSentCount(1);
        // Toujours marquée modifiée sous le verrou, elle part avec l'enregistrement du jeton
        $this->assertSame('note non enregistrée', $account->fresh()->connection_error);
    }

    public function test_a_personal_label_named_like_a_tab_is_searched_as_the_label(): void
    {
        Http::fake(['gmail.googleapis.com/*' => Http::response(['messages' => []])]);
        $account = $this->gmailAccount(['oauth_token' => encrypt('token'), 'oauth_expires_at' => now()->addHour()]);
        $provider = EmailProvider::create(['name' => 'gmail', 'display_name' => 'Gmail', 'type' => 'b2c', 'is_valid' => true, 'detection_priority' => 1]);
        $account->folderMappings()->create(['email_provider_id' => $provider->id, 'folder_name' => 'Social Club', 'folder_type' => 'additional_inbox']);
        $test = Test::create(['unique_id' => 'MS-RBS004', 'visitor_email' => 'a@example.com', 'visitor_ip' => '203.0.113.1',
            'timeout_at' => now()->addMinutes(30), 'expires_at' => now()->addDays(7)]);

        (new GmailService($account->fresh()))->searchForTests([$test]);

        Http::assertSent(fn ($request) => str_contains(urldecode($request->url()), 'label:social-club')
            && ! str_contains(urldecode($request->url()), 'category:social'));
    }

    public function test_inbox_named_labels_and_bare_tab_names_are_searched_correctly(): void
    {
        // « Inbox Clients » est un libellé personnel ; « Promotions » nu reste l'onglet (revue r23)
        Http::fake(['gmail.googleapis.com/*' => Http::response(['messages' => []])]);
        $account = $this->gmailAccount(['oauth_token' => encrypt('token'), 'oauth_expires_at' => now()->addHour()]);
        $provider = EmailProvider::create(['name' => 'gmail', 'display_name' => 'Gmail', 'type' => 'b2c', 'is_valid' => true, 'detection_priority' => 1]);
        foreach (['Inbox Clients', 'Promotions'] as $folder) {
            $account->folderMappings()->create(['email_provider_id' => $provider->id, 'folder_name' => $folder, 'folder_type' => 'additional_inbox']);
        }
        $test = Test::create(['unique_id' => 'MS-RBS005', 'visitor_email' => 'a@example.com', 'visitor_ip' => '203.0.113.1',
            'timeout_at' => now()->addMinutes(30), 'expires_at' => now()->addDays(7)]);

        (new GmailService($account->fresh()))->searchForTests([$test]);

        Http::assertSent(fn ($request) => str_contains(urldecode($request->url()), 'label:inbox-clients')
            && str_contains(urldecode($request->url()), 'category:promotions')
            && ! str_contains(urldecode($request->url()), 'label:promotions'));
    }
}
