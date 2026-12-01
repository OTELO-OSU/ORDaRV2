<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class OutboxMessage
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column(type: 'bigint')]
    private ?int $id = null;

    #[ORM\Column]
    private string $aggregateType; // "dataset"

    #[ORM\Column]
    private string $aggregateId;   // DOI ou id interne

    #[ORM\Column]
    private string $type;          // "datacite.register", "mail.creation", "index.embedding", "notify.subscribers"

    #[ORM\Column(type: 'json')]
    private array $payload;

    #[ORM\Column]
    private string $status = 'pending'; // pending | dispatched | done | failed

    #[ORM\Column(nullable: true)]
    private ?string $lastError = null;

    #[ORM\Column]
    private int $attempts = 0;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $processedAt = null;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setAggregateType(string $aggregateType): void
    {
        $this->aggregateType = $aggregateType;
    }

    public function setAggregateId(string $aggregateId): void
    {
        $this->aggregateId = $aggregateId;
    }
    public function getType(): string
    {
        return $this->type;
    }
    public function setType(string $type): void
    {
        $this->type = $type;
    }
    public function setPayload(array $payload): void
    {
        $this->payload = $payload;
    }
    public function getPayload(): array
    {
        return $this->payload;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
    public function setCreatedAt(\DateTimeImmutable $createdAt): void
    {
        $this->createdAt = $createdAt;
    }

    public function markDispatched(): void
    {
        $this->status = 'dispatched';
        $this->attempts++;
    }

}