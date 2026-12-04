<?php

namespace Tests\Fakes;

/** Client IMAP simulé : dossiers par nom. */
class FakeImapClient
{
    /** @param string $search ok, lagging (l'index ne trouve rien), refused (TEXT refusé) ou dropped (connexion tombée) ; un dossier « broken » lève une exception */
    public function __construct(private array $folders, private string $search = 'ok') {}

    public function getFolder(string $name): ?FakeImapFolder
    {
        if (($this->folders[$name] ?? null) === 'broken') {
            throw new \RuntimeException("SELECT {$name} refused");
        }
        if (($this->folders[$name] ?? null) === 'missing') {
            // Dossier absent, tel que webklex 6 le signale : sa RuntimeException, session intacte
            throw new \Webklex\PHPIMAP\Exceptions\RuntimeException("folder {$name} not found");
        }

        return isset($this->folders[$name]) ? new FakeImapFolder($this->folders[$name], $this->search) : null;
    }

    public function disconnect(): void {}
}
