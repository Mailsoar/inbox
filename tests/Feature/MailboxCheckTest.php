<?php

namespace Tests\Feature;

use App\Jobs\ProcessEmailAddressJob;
use App\Models\EmailAccount;
use App\Models\EmailProvider;
use App\Models\Test;
use App\Models\TestResult;
use App\Services\EmailServiceFactory;
use App\Services\EmailServices\EmailServiceInterface;
use App\Services\EmailServices\GmailService;
use App\Services\EmailServices\MailboxUnavailableException;
use App\Services\OptimizedEmailCheckService;
use App\Services\SendingServerInspector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Relevé d'une boîte : une session pour tous les tests en attente (T-047), une panne enregistrée
 * comme erreur et non comme « rien reçu » (T-044), appels Gmail bornés et typés (T-046).
 */
class MailboxCheckTest extends TestCase
{
    use RefreshDatabase;

    private EmailAccount $account;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->account = EmailAccount::create([
            'email' => 'box@example.com', 'provider' => 'yahoo', 'is_active' => true, 'connection_status' => 'success',
        ]);
    }

    protected function tearDown(): void
    {
        EmailServiceFactory::resolveUsing(null);
        parent::tearDown();
    }

    private function pendingTest(string $id): Test
    {
        $test = Test::create([
            'unique_id' => $id, 'visitor_email' => 'alice@example.com', 'visitor_ip' => '203.0.113.1',
            'status' => 'in_progress', 'expected_emails' => 1,
            'timeout_at' => now()->addMinutes(30), 'expires_at' => now()->addDays(7),
        ]);
        $test->emailAccounts()->attach($this->account->id, ['email_received' => false]);

        return $test;
    }

    private function serviceDoing(\Closure $search): EmailServiceInterface
    {
        $service = \Mockery::mock(EmailServiceInterface::class);
        $service->shouldReceive('searchForTests')->andReturnUsing($search);
        $service->shouldNotReceive('searchByUniqueId');
        EmailServiceFactory::resolveUsing(fn () => $service);

        return $service;
    }

    public function test_all_pending_tests_of_a_box_are_searched_in_one_call(): void
    {
        $this->pendingTest('MS-ONE001');
        $this->pendingTest('MS-TWO002');
        $calls = [];
        $this->serviceDoing(function ($tests) use (&$calls) {
            $calls[] = collect($tests)->pluck('unique_id')->sort()->values()->all();

            return ['MS-TWO002' => [
                'subject' => 'Test MS-TWO002', 'from' => 'sender@example.org', 'placement' => 'spam',
                'folder' => 'Bulk', 'headers' => 'X: y', 'date' => now()->toDateTimeString(),
            ]];
        });

        (new ProcessEmailAddressJob($this->account))->handle();

        $this->assertSame([['MS-ONE001', 'MS-TWO002']], $calls);
        $this->assertSame('spam', DB::table('test_results')->value('placement'));
        $this->assertSame(2, DB::table('test_email_accounts')->whereNotNull('last_checked_at')->count());
    }

    public function test_an_unavailable_box_is_recorded_as_an_error_not_as_nothing_received(): void
    {
        $test = $this->pendingTest('MS-ERR001');
        $this->serviceDoing(fn () => throw new MailboxUnavailableException('Authentification refusée : bad token', authFailure: true));

        (new ProcessEmailAddressJob($this->account))->handle();

        $pivot = DB::table('test_email_accounts')->where('test_id', $test->id)->first();
        $this->assertFalse((bool) $pivot->email_received);
        $this->assertStringContainsString('bad token', $pivot->check_error);
        $this->assertSame('failed', $this->account->fresh()->connection_status);
        $this->assertSame(0, DB::table('test_results')->count());
    }

    public function test_a_recovered_box_clears_the_error(): void
    {
        $test = $this->pendingTest('MS-REC001');
        DB::table('test_email_accounts')->where('test_id', $test->id)->update(['check_error' => 'old']);
        $this->account->update(['connection_status' => 'error']);
        $this->serviceDoing(fn () => []);

        (new ProcessEmailAddressJob($this->account))->handle();

        $this->assertNull(DB::table('test_email_accounts')->where('test_id', $test->id)->value('check_error'));
        $this->assertSame('success', $this->account->fresh()->connection_status);
    }

    private function gmail(): GmailService
    {
        $this->account->update([
            'provider' => 'gmail', 'oauth_token' => encrypt('token-123'), 'oauth_expires_at' => now()->addHour(),
        ]);
        $this->account->folderMappings()->create(['email_provider_id' => EmailProvider::create([
            'name' => 'gmail', 'display_name' => 'Gmail', 'type' => 'b2c', 'is_valid' => true, 'detection_priority' => 10,
        ])->id, 'folder_name' => 'INBOX', 'folder_type' => 'inbox']);

        return new GmailService($this->account->fresh());
    }

    public function test_a_revoked_gmail_token_is_an_authentication_failure(): void
    {
        Http::fake(['*' => Http::response(['error' => ['code' => 401]], 401)]);

        try {
            $this->gmail()->searchForTests([$this->pendingTest('MS-GML001')]);
            $this->fail('Une réponse 401 doit lever MailboxUnavailableException');
        } catch (MailboxUnavailableException $e) {
            $this->assertTrue($e->authFailure);
        }
    }

    public function test_a_gmail_quota_error_is_transient(): void
    {
        Http::fake(['*' => Http::response(['error' => ['errors' => [['reason' => 'rateLimitExceeded']]]], 429)]);

        try {
            $this->gmail()->searchForTests([$this->pendingTest('MS-GML002')]);
            $this->fail('Une réponse 429 doit lever MailboxUnavailableException');
        } catch (MailboxUnavailableException $e) {
            $this->assertFalse($e->authFailure);
        }
    }

    public function test_gmail_finds_the_test_email_with_one_search_per_test(): void
    {
        Http::fake([
            'gmail.googleapis.com/gmail/v1/users/me/messages?*' => Http::response(['messages' => [['id' => 'abc']]]),
            'gmail.googleapis.com/gmail/v1/users/me/messages/abc' => Http::response([
                'id' => 'abc', 'labelIds' => ['INBOX', 'CATEGORY_SOCIAL'],
                'payload' => ['headers' => [['name' => 'Subject', 'value' => 'Test MS-GML003']]],
            ]),
        ]);

        $found = $this->gmail()->searchForTests([$this->pendingTest('MS-GML003')]);

        $this->assertSame('social', $found['MS-GML003']['placement']);
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer token-123'));
    }

    private function foundEmail(string $id): array
    {
        return ['subject' => "Test {$id}", 'from' => 'sender@example.org', 'placement' => 'inbox',
            'folder' => 'Inbox', 'headers' => 'X: y', 'date' => now()->toDateTimeString()];
    }

    public function test_a_result_left_by_an_interrupted_run_no_longer_blocks_the_test(): void
    {
        $test = $this->pendingTest('MS-HLF001');
        // Un relevé précédent a créé le résultat puis échoué avant le pivot
        DB::table('test_results')->insert([
            'test_id' => $test->id, 'email_account_id' => $this->account->id, 'placement' => 'inbox',
            'subject' => 'Test MS-HLF001', 'from_email' => 'sender@example.org', 'folder_name' => 'Inbox',
            'size_bytes' => 1, 'raw_headers' => 'X: y', 'email_date' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->serviceDoing(fn () => ['MS-HLF001' => $this->foundEmail('MS-HLF001')]);

        (new ProcessEmailAddressJob($this->account))->handle();

        $this->assertTrue((bool) DB::table('test_email_accounts')->where('test_id', $test->id)->value('email_received'));
        $this->assertSame('completed', $test->fresh()->status);
        $this->assertSame(1, $test->fresh()->received_emails);
    }

    public function test_a_box_disabled_during_the_test_does_not_hold_it_until_the_timeout(): void
    {
        $test = $this->pendingTest('MS-DIS001');
        $test->update(['expected_emails' => 2]);
        $other = EmailAccount::create(['email' => 'other@example.com', 'provider' => 'yahoo', 'is_active' => true]);
        $test->emailAccounts()->attach($other->id, ['email_received' => false]);
        $this->serviceDoing(fn () => ['MS-DIS001' => $this->foundEmail('MS-DIS001')]);

        (new ProcessEmailAddressJob($this->account))->handle();
        $this->assertSame('in_progress', $test->fresh()->status);

        $other->update(['is_active' => false]);
        app(OptimizedEmailCheckService::class)->processPendingChecks();

        $this->assertSame('completed', $test->fresh()->status);
    }

    public function test_a_box_checked_55_seconds_ago_is_checked_again(): void
    {
        $test = $this->pendingTest('MS-GAP001');
        DB::table('test_email_accounts')->where('test_id', $test->id)->update(['last_checked_at' => now()->subSeconds(55)]);
        $calls = 0;
        $this->serviceDoing(function () use (&$calls) {
            $calls++;

            return [];
        });

        (new ProcessEmailAddressJob($this->account))->handle();

        $this->assertSame(1, $calls);
    }

    public function test_a_test_cancelled_during_the_check_stays_cancelled(): void
    {
        $test = $this->pendingTest('MS-CAN001');
        $this->serviceDoing(function () use ($test) {
            // Le visiteur annule pendant que la boîte est relevée
            Test::whereKey($test->id)->update(['status' => 'cancelled']);

            return ['MS-CAN001' => $this->foundEmail('MS-CAN001')];
        });

        (new ProcessEmailAddressJob($this->account))->handle();

        $this->assertSame('cancelled', $test->fresh()->status);
    }

    public function test_a_gmail_message_deleted_between_list_and_read_is_skipped(): void
    {
        Http::fake([
            'gmail.googleapis.com/gmail/v1/users/me/messages?*' => Http::response(['messages' => [['id' => 'gone']]]),
            'gmail.googleapis.com/gmail/v1/users/me/messages/gone' => Http::response(['error' => ['code' => 404]], 404),
        ]);

        $this->assertSame([], $this->gmail()->searchForTests([$this->pendingTest('MS-GML004')]));
    }

    public function test_a_gmail_daily_quota_is_not_an_authentication_failure(): void
    {
        Http::fake(['*' => Http::response(['error' => ['errors' => [['reason' => 'dailyLimitExceeded']]]], 403)]);

        try {
            $this->gmail()->searchForTests([$this->pendingTest('MS-GML005')]);
            $this->fail('Une réponse 403 doit lever MailboxUnavailableException');
        } catch (MailboxUnavailableException $e) {
            $this->assertFalse($e->authFailure);
        }
    }

    public function test_the_sending_server_and_detected_filters_are_stored_with_the_result(): void
    {
        // Colonnes lues par le score (reverse_dns) et le tableau de bord (filtres), jamais écrites (T-054)
        $this->pendingTest('MS-ENR001');
        DB::table('antispam_systems')->insert(['name' => 'vade', 'display_name' => 'Vade', 'is_active' => true,
            'header_patterns' => json_encode(['X-VR-SPAMSCORE']), 'created_at' => now(), 'updated_at' => now()]);
        // Filtre du récepteur au-dessus de son saut d'entrée ; en dessous, ceux de l'expéditeur et
        // le poste qui a soumis le message (revue r19)
        DB::table('antispam_systems')->insert(['name' => 'spamassassin', 'display_name' => 'SpamAssassin', 'is_active' => true,
            'header_patterns' => json_encode(['X-Spam-Status']), 'created_at' => now(), 'updated_at' => now()]);
        $headers = "X-VR-SPAMSCORE: 12\r\nReceived: from out.brand.example (out.brand.example [198.51.100.7])\r\n\tby mx.yahoo.com\r\n"
            ."X-Spam-Status: No\r\nReceived: from laptop-alice.corp.brand.example ([203.0.113.50]) by out.brand.example\r\n";
        SendingServerInspector::$resolver = fn (string $host, int $type) => match ($type) {
            DNS_PTR => $host === '7.100.51.198.in-addr.arpa' ? [['target' => 'out.brand.example']] : [],
            DNS_A => $host === 'out.brand.example' ? [['ip' => '198.51.100.7']] : [],
        };
        $this->serviceDoing(fn () => ['MS-ENR001' => ['headers' => $headers] + $this->foundEmail('MS-ENR001')]);

        (new ProcessEmailAddressJob($this->account))->handle();

        $result = TestResult::first();
        $this->assertSame('198.51.100.7', $result->sending_ip);
        $this->assertSame('out.brand.example', $result->sending_hostname);
        $this->assertTrue($result->reverse_dns_valid);
        $this->assertSame(['vade'], $result->spam_filters_detected);
    }

    public function test_a_ptr_that_does_not_resolve_back_is_not_a_valid_reverse_dns(): void
    {
        SendingServerInspector::$resolver = fn (string $host, int $type) => $type === DNS_PTR
            ? [['target' => 'spoofed.example']] : [['ip' => '192.0.2.99']];
        $this->assertFalse(SendingServerInspector::forwardConfirmed('198.51.100.7'));

        // Requête en échec : non vérifiable, hors de la note plutôt qu'un échec
        SendingServerInspector::$resolver = fn () => false;
        $this->assertNull(SendingServerInspector::forwardConfirmed('198.51.100.8'));
    }

    public function test_the_ip_seen_by_the_receiver_wins_over_lower_hops_and_ipv6_is_read(): void
    {
        // Champ du récepteur, IPv6 : l'ancien analyseur IPv4 descendait au poste de l'expéditeur (revue r19)
        $headers = "Received-SPF: pass (google.com: domain designates 2001:db8:4860::25 as permitted sender) client-ip=2a00:1450:4864:20::25;\r\n"
            ."Received: from mail.brand.example (mail.brand.example. [2a00:1450:4864:20::25]) by mx.google.com\r\n"
            ."Received: from laptop.corp.example ([198.51.100.99]) by mail.brand.example\r\n";
        SendingServerInspector::$resolver = fn (string $host, int $type) => match ($type) {
            DNS_PTR => str_ends_with($host, '.ip6.arpa') ? [['target' => 'mail.brand.example']] : [],
            DNS_AAAA => [['ipv6' => '2a00:1450:4864:20:0:0:0:25']],
            default => [],
        };

        $server = SendingServerInspector::inspect($headers);

        $this->assertSame('2a00:1450:4864:20::25', $server['sending_ip']);
        $this->assertSame('mail.brand.example', $server['sending_hostname']);
        $this->assertTrue($server['reverse_dns_valid']);
    }

    public function test_a_postfix_ipv6_hop_bounds_the_receiver_block_and_a_dns_failure_is_not_cached(): void
    {
        // Forme Postfix [IPv6:…] : le bloc du récepteur s'arrête à ce saut, les en-têtes de
        // l'expéditeur restent hors des filtres détectés (revue r20)
        $headers = "X-Receiver: yes\r\nReceived: from mail.brand.example (mail.brand.example [IPv6:2a00:1450:4864:20::25]) by mx.example\r\n"
            ."X-Spam-Status: No\r\n";
        $this->assertStringNotContainsString('X-Spam-Status', SendingServerInspector::receiverBlock($headers));

        // Requête en échec : non mémorisée, l'email suivant réessaie
        SendingServerInspector::$resolver = fn () => false;
        $this->assertNull(SendingServerInspector::forwardConfirmed('2a00:1450:4864:20::25'));
        $this->assertFalse(Cache::has('rdns:2a00:1450:4864:20::25'));
    }
}
