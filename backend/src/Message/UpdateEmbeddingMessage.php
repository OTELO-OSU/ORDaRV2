<?php

namespace App\Message;

final class UpdateEmbeddingMessage
{
    public function __construct(
        public readonly string $doi,
        public readonly int $outboxId,
    ) {}
}