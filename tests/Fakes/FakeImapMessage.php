<?php

namespace Tests\Fakes;

class FakeImapMessage
{
    private static int $nextUid = 1;

    public int $uid;

    public function __construct(public string $subject, public string $text = '', public string $html = '', ?int $uid = null)
    {
        $this->uid = $uid ?? self::$nextUid++;
    }

    public function withoutBody(): self
    {
        return new self($this->subject, '', '', $this->uid);
    }

    public function getSubject(): string
    {
        return $this->subject;
    }

    /** Corps que webklex ne sait pas décoder : getTextBody() lève. */
    public bool $unparsable = false;

    public function getTextBody(): string
    {
        if ($this->unparsable) {
            throw new \RuntimeException('charset not supported');
        }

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
        return $this->uid;
    }
}
