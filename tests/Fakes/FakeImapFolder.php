<?php

namespace Tests\Fakes;

class FakeImapFolder
{
    public string $name = 'Folder';

    public function __construct(private array $messages, private string $search) {}

    public function query(): FakeImapQuery
    {
        return new FakeImapQuery($this->messages, $this->search);
    }

    public function messages(): FakeImapQuery
    {
        return $this->query();
    }
}
