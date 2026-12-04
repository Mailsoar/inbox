<?php

namespace Tests\Feature;

use App\Models\EmailAccount;
use App\Models\EmailFolderMapping;
use App\Models\EmailProvider;
use App\Models\Test;
use App\Services\EmailServices\GenericImapService;
use App\Services\EmailServices\MailboxUnavailableException;
use App\Services\EmailServices\YahooService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fakes\FakeImapClient;
use Tests\Fakes\FakeImapMessage;
use Tests\Fakes\FakeImapQuery;
use Tests\TestCase;

/**
 * Recherche de l'email d'un test dans une boîte IMAP (T-042, T-043) : un client IMAP simulé
 * rend les messages dans l'ordre du serveur, du plus ancien au plus récent.
 */
class ImapTestSearchTest extends TestCase
{
    use RefreshDatabase;

    private EmailAccount $account;

    private Test $test;

    protected function setUp(): void
    {
        parent::setUp();

        $provider = EmailProvider::create([
            'name' => 'yahoo', 'display_name' => 'Yahoo', 'type' => 'b2c', 'is_valid' => true, 'detection_priority' => 10,
        ]);
        $this->account = EmailAccount::create(['email' => 'box@example.com', 'provider' => 'yahoo', 'is_active' => true]);
        $this->provider = $provider;
        $this->test = Test::create([
            'unique_id' => 'MS-IMAP01', 'visitor_email' => 'alice@example.com', 'visitor_ip' => '203.0.113.1',
            'timeout_at' => now()->addMinutes(30), 'expires_at' => now()->addDays(7),
        ]);
    }

    private EmailProvider $provider;

    private function map(string $folder, string $type, bool $additional = false): void
    {
        EmailFolderMapping::create([
            'email_account_id' => $this->account->id, 'email_provider_id' => $this->provider->id,
            'folder_name' => $folder, 'folder_type' => $type, 'is_additional_inbox' => $additional,
        ]);
    }

    /** @param array<string, array<int, object>> $folders */
    private function yahoo(array $folders, string $search = 'ok'): YahooService
    {
        $service = new YahooService($this->account->fresh());
        $client = new FakeImapClient($folders, $search);
        (fn () => $this->client = $client)->call($service);

        return $service;
    }

    /** @return array<int, object> */
    private function noise(int $count): array
    {
        return array_map(fn ($i) => new FakeImapMessage("Newsletter {$i}"), range(1, $count));
    }

    public function test_the_test_email_after_many_messages_of_the_day_is_found(): void
    {
        $this->map('Inbox', 'inbox');
        $messages = [...$this->noise(150), new FakeImapMessage('Hello', html: '<p>Votre code ms-imap01</p>')];

        $results = $this->yahoo(['Inbox' => $messages], search: 'refused')->searchByUniqueId('MS-IMAP01', $this->test);

        $this->assertCount(1, $results);
        $this->assertSame('inbox', $results[0]['placement']);
    }

    public function test_an_additional_inbox_does_not_replace_the_inbox(): void
    {
        $this->map('Inbox', 'inbox');
        $this->map('Archive', 'additional_inbox', additional: true);

        $results = $this->yahoo([
            'Inbox' => [new FakeImapMessage('Test MS-IMAP01')],
            'Archive' => [],
        ])->searchByUniqueId('MS-IMAP01', $this->test);

        $this->assertCount(1, $results);
        $this->assertSame('Inbox', $results[0]['folder']);
    }

    public function test_the_spam_folder_is_still_searched(): void
    {
        $this->map('Inbox', 'inbox');
        $this->map('Bulk', 'spam');

        $results = $this->yahoo([
            'Inbox' => $this->noise(3),
            'Bulk' => [new FakeImapMessage('Test MS-IMAP01')],
        ])->searchByUniqueId('MS-IMAP01', $this->test);

        $this->assertSame('spam', $results[0]['placement']);
    }

    public function test_a_generic_box_without_mapping_is_not_searched_blindly(): void
    {
        $this->account->update(['provider' => 'imap']);
        $service = new GenericImapService($this->account->fresh());
        $client = new FakeImapClient(['Trash' => [new FakeImapMessage('Test MS-IMAP01')]]);
        (fn () => $this->client = $client)->call($service);

        $this->assertSame([], $service->searchByUniqueId('MS-IMAP01', $this->test));
    }

    public function test_a_generic_box_searches_its_mapped_folders(): void
    {
        $this->account->update(['provider' => 'imap']);
        $this->map('INBOX', 'inbox');
        $service = new GenericImapService($this->account->fresh());
        $client = new FakeImapClient(['INBOX' => [new FakeImapMessage('Test MS-IMAP01')]]);
        (fn () => $this->client = $client)->call($service);

        $results = $service->searchByUniqueId('MS-IMAP01', $this->test);

        $this->assertSame('inbox', $results[0]['placement']);
        $this->assertSame('INBOX', $results[0]['folder']);
    }

    public function test_a_lagging_server_index_is_backed_up_by_the_recent_subjects(): void
    {
        $this->map('Inbox', 'inbox');
        $messages = [...$this->noise(20), new FakeImapMessage('Test ms-imap01', text: 'corps complet')];

        FakeImapQuery::$bodiesFetched = 0;

        $results = $this->yahoo(['Inbox' => $messages], search: 'lagging')->searchByUniqueId('MS-IMAP01', $this->test);

        $this->assertCount(1, $results);
        $this->assertSame('corps complet', $results[0]['body']);
        // Seul le message retrouvé est chargé en entier, pas les 20 autres
        $this->assertSame(1, FakeImapQuery::$bodiesFetched);
    }

    public function test_the_window_starts_the_day_before_the_test(): void
    {
        $this->travelTo(now()->setTime(1, 30));
        $test = Test::create([
            'unique_id' => 'MS-NIGHT1', 'visitor_email' => 'alice@example.com', 'visitor_ip' => '203.0.113.1',
            'timeout_at' => now()->addMinutes(30), 'expires_at' => now()->addDays(7),
        ]);
        $service = new YahooService($this->account->fresh());

        $since = (fn () => $this->searchSince($test))->call($service);

        $this->assertTrue($since->isSameDay(now()->subDay()));
    }

    public function test_an_id_in_the_body_only_is_found_when_the_index_lags(): void
    {
        $this->map('Inbox', 'inbox');
        $messages = [...$this->noise(30), new FakeImapMessage('Notre newsletter', text: 'Code de test : MS-IMAP01')];

        $results = $this->yahoo(['Inbox' => $messages], search: 'lagging')->searchByUniqueId('MS-IMAP01', $this->test);

        $this->assertCount(1, $results);
    }

    public function test_an_unreadable_folder_does_not_stop_the_others(): void
    {
        $this->map('Inbox', 'inbox');
        $this->map('Bulk', 'spam');

        $results = $this->yahoo([
            'Inbox' => 'broken',
            'Bulk' => [new FakeImapMessage('Test MS-IMAP01')],
        ])->searchByUniqueId('MS-IMAP01', $this->test);

        $this->assertSame('spam', $results[0]['placement']);
    }

    public function test_every_pending_test_is_found_in_one_pass(): void
    {
        $this->map('Inbox', 'inbox');
        $other = Test::create([
            'unique_id' => 'MS-IMAP02', 'visitor_email' => 'bob@example.com', 'visitor_ip' => '203.0.113.2',
            'timeout_at' => now()->addMinutes(30), 'expires_at' => now()->addDays(7),
        ]);

        $found = $this->yahoo(['Inbox' => [
            new FakeImapMessage('Test MS-IMAP01'), ...$this->noise(5), new FakeImapMessage('Test MS-IMAP02'),
        ]])->searchForTests([$this->test, $other]);

        $this->assertSame(['MS-IMAP01', 'MS-IMAP02'], array_keys($found));
    }

    public function test_a_connection_dropped_during_the_search_makes_the_box_unavailable(): void
    {
        $this->map('Inbox', 'inbox');

        $this->expectException(MailboxUnavailableException::class);

        $this->yahoo(['Inbox' => [new FakeImapMessage('Test MS-IMAP01')]], search: 'dropped')->searchForTests([$this->test]);
    }

    public function test_a_subject_match_is_kept_when_the_body_budget_is_spent(): void
    {
        $this->map('Inbox', 'inbox');
        $service = $this->yahoo(['Inbox' => [new FakeImapMessage('Test MS-IMAP01')]], search: 'lagging');
        (fn () => $this->bodyLimit = 0)->call($service);

        $this->assertCount(1, $service->searchByUniqueId('MS-IMAP01', $this->test));
    }

    public function test_the_body_budget_moves_on_from_one_check_to_the_next(): void
    {
        $this->map('Inbox', 'inbox');
        // 30 messages plus récents que celui du test, ID dans le corps seulement
        $messages = [new FakeImapMessage('Notre newsletter', text: 'Code MS-IMAP01'), ...$this->noise(30)];

        $first = $this->yahoo(['Inbox' => $messages], search: 'lagging')->searchByUniqueId('MS-IMAP01', $this->test);
        $second = $this->yahoo(['Inbox' => $messages], search: 'lagging')->searchByUniqueId('MS-IMAP01', $this->test);

        $this->assertSame([], $first);
        $this->assertCount(1, $second);
    }

    public function test_a_missing_folder_does_not_end_the_session(): void
    {
        $this->map('Inbox', 'inbox');
        $this->map('Bulk', 'spam');

        $results = $this->yahoo([
            'Inbox' => 'missing',
            'Bulk' => [new FakeImapMessage('Test MS-IMAP01')],
        ])->searchByUniqueId('MS-IMAP01', $this->test);

        $this->assertSame('spam', $results[0]['placement']);
    }

    public function test_a_failed_body_read_is_retried_on_the_next_pass(): void
    {
        $this->map('Inbox', 'inbox');
        $messages = [new FakeImapMessage('Notre newsletter', text: 'Code MS-IMAP01')];
        FakeImapQuery::$bodyFailures = 1;

        $first = $this->yahoo(['Inbox' => $messages], search: 'lagging')->searchByUniqueId('MS-IMAP01', $this->test);
        $second = $this->yahoo(['Inbox' => $messages], search: 'lagging')->searchByUniqueId('MS-IMAP01', $this->test);

        $this->assertSame([], $first);
        $this->assertCount(1, $second);
    }

    public function test_an_unparsable_body_is_not_refetched_on_every_pass(): void
    {
        $this->map('Inbox', 'inbox');
        $broken = new FakeImapMessage('Notre newsletter', text: 'Code MS-IMAP01');
        $broken->unparsable = true;
        $before = FakeImapQuery::$bodiesFetched;

        $this->yahoo(['Inbox' => [$broken]], search: 'lagging')->searchByUniqueId('MS-IMAP01', $this->test);
        $this->yahoo(['Inbox' => [$broken]], search: 'lagging')->searchByUniqueId('MS-IMAP01', $this->test);
        $this->assertSame(1, FakeImapQuery::$bodiesFetched - $before);

        // Réessayé une fois le marqueur expiré (15 min)
        $this->travel(16)->minutes();
        $this->yahoo(['Inbox' => [$broken]], search: 'lagging')->searchByUniqueId('MS-IMAP01', $this->test);
        $this->assertSame(2, FakeImapQuery::$bodiesFetched - $before);
    }

    public function test_an_unreadable_text_part_does_not_hide_the_id_in_the_html_part(): void
    {
        $this->map('Inbox', 'inbox');
        $message = new FakeImapMessage('Notre newsletter', html: '<p>Code MS-IMAP01</p>');
        $message->unparsable = true;

        $results = $this->yahoo(['Inbox' => [$message]], search: 'lagging')->searchByUniqueId('MS-IMAP01', $this->test);

        $this->assertCount(1, $results);
    }
}
