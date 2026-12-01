<?php

namespace App\Command;

use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use App\Message\RegisterDataciteMessage;
use App\Message\UpdateDataciteMessage;
use App\Message\SendDatasetMailMessage;
use App\Message\NotifySubscribersMessage;
use App\Message\UpdateEmbeddingMessage;

#[AsCommand(name: 'app:outbox:relay',
    description: 'Relay messages from the outbox table to the message bus',
)]
class OutboxRelayCommand extends Command
{
    public function __construct(
        private EntityManagerInterface $em,
        private MessageBusInterface $bus,
    ) { parent::__construct(); }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        while (true) {
            $rows = $this->em->getConnection()->fetchAllAssociative(
                "SELECT * FROM outbox_message WHERE status IN ('pending', 'failed') AND attempts < 5 ORDER BY id LIMIT 100 FOR UPDATE SKIP LOCKED"
            );

            foreach ($rows as $row) {
                try {
                    $this->bus->dispatch($this->toMessage($row));
                    $this->em->getConnection()->update('outbox_message', ['status' => 'dispatched'], ['id' => $row['id']]);
                } catch (\Throwable $e) {
                    $this->em->getConnection()->executeStatement(
                        'UPDATE outbox_message SET status = :status, last_error = :error, attempts = attempts + 1 WHERE id = :id',
                        ['status' => 'failed', 'error' => $e->getMessage(), 'id' => $row['id']]
                    );
                }
            }

            if (empty($rows)) usleep(500_000); // évite le busy-loop
        }
    }

    private function toMessage(array $row): object
    {
        $payload = json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR);
        $outboxId = (int) $row['id'];

        return match ($row['type']) {
            'datacite.register'  => new RegisterDataciteMessage($payload['doi'], $outboxId),
            'datacite.update'    => new UpdateDataciteMessage(
                $payload['doi'], $outboxId, $payload['linkedDoi'] ?? null, (bool) ($payload['isMajorVersion'] ?? false)
            ),
            'mail.creation'       => new SendDatasetMailMessage(
                $payload['doi'], $outboxId, (int) ($payload['userId'] ?? 0), (bool) ($payload['isNewVersion'] ?? false)
            ),
            'notify.subscribers'  => new NotifySubscribersMessage(
                $payload['doi'], $outboxId, (bool) ($payload['notifyOpen'] ?? false), (bool) ($payload['skipMinor'] ?? false)
            ),
            'embedding.compute'   => new UpdateEmbeddingMessage($payload['doi'], $outboxId),
            default => throw new \RuntimeException(sprintf(
                'Type de message outbox inconnu "%s" (outbox id %d)', $row['type'], $outboxId
            )),
        };
    }
}