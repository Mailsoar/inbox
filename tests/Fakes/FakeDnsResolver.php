<?php

namespace Tests\Fakes;

use App\Services\DomainAuthentication\DnsResolver;

/** DNS simulé : entrées TXT par hôte, aucune requête réseau ; les hôtes interrogés sont notés. */
class FakeDnsResolver extends DnsResolver
{
    /** @var array<int, string> */
    public array $asked = [];

    /** @param array<string, array<int, string>> $txt */
    public function __construct(private array $txt = []) {}

    public function txtAll(string $host): array
    {
        $host = rtrim(strtolower($host), '.');
        $this->asked[] = $host;

        return $this->txt[$host] ?? [];
    }

    public function hostExists(string $host): bool
    {
        return isset($this->txt[rtrim(strtolower($host), '.')]);
    }
}
