<?php

namespace Tests\Fakes;

use Illuminate\Support\Collection;

/** Requête simulée : ordre croissant par défaut et corps chargés, comme webklex. */
class FakeImapQuery
{
    /** Messages rendus avec leur corps depuis le dernier remise à zéro. */
    public static int $bodiesFetched = 0;

    /** Lectures de corps qui échouent encore (échec passager du serveur). */
    public static int $bodyFailures = 0;

    private ?string $text = null;

    private bool $desc = false;

    private bool $fetchBody = true;

    private int $limit = PHP_INT_MAX;

    public function __construct(private array $messages, private string $search) {}

    public function since($date): static
    {
        return $this;
    }

    public function text(string $value): static
    {
        if ($this->search === 'refused') {
            throw new \RuntimeException('SEARCH TEXT not supported');
        }
        if ($this->search === 'dropped') {
            // Connexion tombée, telle que webklex la signale
            throw new \Webklex\PHPIMAP\Exceptions\RuntimeException('empty response');
        }
        $this->text = $value;

        return $this;
    }

    public function setFetchOrderDesc(): static
    {
        $this->desc = true;

        return $this;
    }

    public function setFetchBody(bool $fetchBody): static
    {
        $this->fetchBody = $fetchBody;

        return $this;
    }

    public function limit(int $limit): static
    {
        $this->limit = $limit;

        return $this;
    }

    public function getMessageByUid($uid): FakeImapMessage
    {
        if (self::$bodyFailures > 0) {
            self::$bodyFailures--;
            throw new \RuntimeException('FETCH failed, try again');
        }
        foreach ($this->messages as $message) {
            if ($message->getUid() === $uid) {
                self::$bodiesFetched++;

                return $message;
            }
        }

        throw new \RuntimeException('no such uid');
    }

    public function get(): Collection
    {
        $messages = $this->messages;
        if ($this->text !== null) {
            $messages = $this->search === 'lagging' ? [] : array_filter(
                $messages,
                fn ($m) => stripos($m->subject.' '.$m->text.' '.$m->html, $this->text) !== false
            );
        }
        if ($this->desc) {
            $messages = array_reverse($messages);
        }
        $page = array_slice(array_values($messages), 0, $this->limit);

        // Sans corps chargé, le texte et le HTML sont vides, comme avec webklex
        if ($this->fetchBody) {
            self::$bodiesFetched += count($page);
        }

        return collect($this->fetchBody ? $page : array_map(fn ($m) => $m->withoutBody(), $page));
    }
}
