<?php

namespace App\Message;

final class RegisterDataciteMessage
{
    public function __construct(
        public readonly string $doi,
        public readonly ?int $outboxId = null,
    ) {}

    public function getDatasetId(): string
    {
        return $this->doi;
    }
}