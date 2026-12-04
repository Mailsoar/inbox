<?php

namespace Tests\Fakes;

/** Client IMAP simulé : dossiers par nom. */
class FakeImapClient
{
    /** @param string $search ok, lagging (l'index ne trouve rien) ou refused (TEXT refusé) */
    public function __construct(private array $folders, private string $search = 'ok') {}

    public function getFolder(string $name): ?FakeImapFolder
    {
        return isset($this->folders[$name]) ? new FakeImapFolder($this->folders[$name], $this->search) : null;
    }

    public function disconnect(): void {}
}
