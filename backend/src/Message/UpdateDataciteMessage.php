<?php 

namespace App\Message;

final class UpdateDataciteMessage
{
    public function __construct(
        private readonly string $doi,
        private readonly int $outboxId,
        // when set, the handler also links this DOI <-> $linkedDoi via
        // IsNewVersionOf / IsPreviousVersionOf before/instead of a plain PUT
        private readonly ?string $linkedDoi = null,
        private readonly bool $isMajorVersion = false
    ) {}

    public function getDoi(): string { return $this->doi; }
    public function getOutboxId(): int { return $this->outboxId; }
    public function getLinkedDoi(): ?string { return $this->linkedDoi; }
    public function isMajorVersion(): bool { return $this->isMajorVersion; }
}