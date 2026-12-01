<?php

namespace App\Service;

use Doctrine\DBAL\Connection;

/** Updates dispatch, completion, and failure state for persisted outbox messages. */
class OutBoxStatusUpdater
{
    public function __construct(private Connection $connection) {}

    public function markDispatched(int $id): void
    {
        $this->connection->update('outbox_message', ['status' => 'dispatched'], ['id' => $id]);
    }

    public function markDone(int $id): void
    {
        $this->connection->update('outbox_message', [
            'status' => 'done',
            'processed_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ], ['id' => $id]);
    }

    public function markFailed(int $id, string $error): void
    {
        $this->connection->executeStatement(
            'UPDATE outbox_message SET status = :status, last_error = :error, attempts = attempts + 1 WHERE id = :id',
            ['status' => 'failed', 'error' => $error, 'id' => $id]
        );
    }
}