<?php

namespace App\Message;

class SimpleMessage
{
    private $content;
    private $timestamp;

    public function __construct(string $content)
    {
        $this->content = $content;
        $this->timestamp = new \DateTimeImmutable();
    }

    public function getContent(): string
    {
        return $this->content;
    }

    public function getTimestamp(): \DateTimeImmutable
    {
        return $this->timestamp;
    }
}
