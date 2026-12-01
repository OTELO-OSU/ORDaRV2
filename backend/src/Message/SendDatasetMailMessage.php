<?php

namespace App\Message;

final class SendDatasetMailMessage
{
    public function __construct(
        public readonly string $doi,
        public readonly int $outboxId,
        public readonly int $userId,
        public readonly bool $isNewVersion,
        public readonly bool $firstAuthorOnly = false,
    ) {}

    public function getDatasetId(): string
    {
        return $this->doi;
    }
    public function getUserId(): int
    {
        return $this->userId;
    }
    public function isNewVersion(): bool
    {
        return $this->isNewVersion;
    }
    public function isFirstAuthorOnly(): bool
    {
        return $this->firstAuthorOnly;
    }
}