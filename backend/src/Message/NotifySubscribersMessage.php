<?php

namespace App\Message;

final class NotifySubscribersMessage
{
    public function __construct(
        public readonly string $doi,
        public readonly int $outboxId,
        public readonly bool $notifyOpen = false,
        public readonly bool $skipMinor = false
    ) {}

    public function getDatasetId(): string
    {
        return $this->doi;
    }

    public function shouldSkipMinor(): bool
    {
        return $this->skipMinor;
    }
}