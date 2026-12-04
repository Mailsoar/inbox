<?php

namespace Tests\Feature;

use App\Models\EmailAccount;
use App\Models\EmailFolderMapping;
use App\Models\EmailProvider;
use App\Models\Test;
use App\Services\EmailServices\GenericImapService;
use App\Services\EmailServices\YahooService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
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
    private function yahoo(array $folders, bool $serverSearch = true): YahooService
    {
        $service = new YahooService($this->account->fresh());
        $client = new FakeImapClient($folders, $serverSearch);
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

        $results = $this->yahoo(['Inbox' => $messages], serverSearch: false)->searchByUniqueId('MS-IMAP01', $this->test);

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
        $client = new FakeImapClient(['Trash' => [new FakeImapMessage('Test MS-IMAP01')]], true);
        (fn () => $this->client = $client)->call($service);

        $this->assertSame([], $service->searchByUniqueId('MS-IMAP01', $this->test));
    }

    public function test_a_generic_box_searches_its_mapped_folders(): void
    {
        $this->account->update(['provider' => 'imap']);
        $this->map('INBOX', 'inbox');
        $service = new GenericImapService($this->account->fresh());
        $client = new FakeImapClient(['INBOX' => [new FakeImapMessage('Test MS-IMAP01')]], true);
        (fn () => $this->client = $client)->call($service);

        $results = $service->searchByUniqueId('MS-IMAP01', $this->test);

        $this->assertSame('inbox', $results[0]['placement']);
        $this->assertSame('INBOX', $results[0]['folder']);
    }
}

/** Client IMAP simulé : dossiers par nom. */
class FakeImapClient
{
    public function __construct(private array $folders, private bool $serverSearch) {}

    public function getFolder(string $name): ?FakeImapFolder
    {
        return isset($this->folders[$name]) ? new FakeImapFolder($this->folders[$name], $this->serverSearch) : null;
    }

    public function getFolders(): array
    {
        return array_map(fn ($m) => new FakeImapFolder($m, $this->serverSearch), array_values($this->folders));
    }

    public function disconnect(): void {}
}

class FakeImapFolder
{
    public string $name = 'Folder';

    public function __construct(private array $messages, private bool $serverSearch) {}

    public function query(): FakeImapQuery
    {
        return new FakeImapQuery($this->messages, $this->serverSearch);
    }

    public function messages(): FakeImapQuery
    {
        return $this->query();
    }

    public function hasChildren(): bool
    {
        return false;
    }
}

/** Requête simulée : ordre croissant par défaut, comme webklex. */
class FakeImapQuery
{
    private ?string $text = null;

    private bool $desc = false;

    private int $limit = PHP_INT_MAX;

    public function __construct(private array $messages, private bool $serverSearch) {}

    public function since($date): static
    {
        return $this;
    }

    public function text(string $value): static
    {
        if (! $this->serverSearch) {
            throw new \RuntimeException('SEARCH TEXT not supported');
        }
        $this->text = $value;

        return $this;
    }

    public function setFetchOrderDesc(): static
    {
        $this->desc = true;

        return $this;
    }

    public function limit(int $limit): static
    {
        $this->limit = $limit;

        return $this;
    }

    public function get(): Collection
    {
        $messages = $this->messages;
        if ($this->text !== null) {
            $messages = array_filter($messages, fn ($m) => stripos($m->subject.' '.$m->text.' '.$m->html, $this->text) !== false);
        }
        if ($this->desc) {
            $messages = array_reverse($messages);
        }

        return collect(array_slice(array_values($messages), 0, $this->limit));
    }
}

class FakeImapMessage
{
    public function __construct(public string $subject, public string $text = '', public string $html = '') {}

    public function getSubject(): string
    {
        return $this->subject;
    }

    public function getTextBody(): string
    {
        return $this->text;
    }

    public function getHTMLBody(): string
    {
        return $this->html;
    }

    public function getDate(): string
    {
        return now()->toDateTimeString();
    }

    public function getFrom(): array
    {
        return [];
    }

    public function getHeader(): object
    {
        return (object) ['raw' => 'Subject: '.$this->subject];
    }

    public function getUid(): int
    {
        return 1;
    }
}
