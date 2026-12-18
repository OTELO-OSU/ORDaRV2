<?php

namespace App\Message;

final class RegisterDataciteMessage implements NotifiableJob
{
    public function __construct(
        public readonly string $doi,
        public readonly ?int $outboxId = null,
    ) {}

    public function getDatasetId(): string
    {
        return $this->doi;
    }
    
    public function getDatasetDoi(): string { return $this->doi; }
    public function shouldNotifyAuthor(): bool { return true; } // false for quiet jobs
}