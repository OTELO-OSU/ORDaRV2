<?php

namespace App\MessageHandler;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use App\Message\UpdateEmbeddingMessage;
use App\Repository\DatasetRepository;
use App\Service\EmbeddingTokenService;
use App\Service\MetadataVectorService;
use App\Service\OutBoxStatusUpdater;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use App\Entity\Dataset;
use App\Exception\InternalErrorException;

#[AsMessageHandler]
class UpdateEmbeddingHandler
{
    public function __construct(
        private EntityManagerInterface $em,
        private DatasetRepository $datasetRepository,
        private HttpClientInterface $httpClient,
        private EmbeddingTokenService $embeddingTokenService,
        private MetadataVectorService $vectorService,
        private OutBoxStatusUpdater $outboxStatus,
        private LoggerInterface $logger,
    ) {}

    public function __invoke(UpdateEmbeddingMessage $message): void
    {
        $dataset = $this->datasetRepository->findOneBy(['DOI' => $message->doi]);
        if (!$dataset) {
            $this->logger->error('UpdateEmbeddingHandler : dataset not found for doi ' . $message->doi);
            $this->outboxStatus->markFailed($message->outboxId, 'Dataset not found for doi ' . $message->doi);
            return;
        }

        // Idempotence : si déjà fait pour cet événement, ne pas recalculer inutilement
        // (utile en cas de livraison dupliquée du message par le broker)
        $state = $dataset->getSyncState();
        if (($state['embedding']['status'] ?? null) === 'done') {
            $this->outboxStatus->markDone($message->outboxId);
            return;
        }

        try {
            $textToEmbed = $this->vectorService->metadataToText($dataset->getMetadata());

            $response = $this->httpClient->request('POST', $_ENV['EMBEDDING_URL'], [
                'headers' => ['Authorization' => 'Bearer ' . $this->embeddingTokenService->issue('search')],
                'json'    => ['text' => $textToEmbed],
                'timeout' => 30,
            ]);

            $data = $response->toArray();
            if (!isset($data['embedding'])) {
                $this->logger->error('UpdateEmbeddingHandler : response from embedding service does not contain "embedding" key for doi ' . $message->doi);
                throw new InternalErrorException();
            }

            $dataset->setMetadataVector($this->vectorService->ensureDimensions($data['embedding']));
            $this->setSyncState($dataset, 'embedding', 'done');

            $this->em->persist($dataset);
            $this->em->flush();

            $this->outboxStatus->markDone($message->outboxId);

        } catch (\Throwable $e) {
            $this->logger->error('UpdateEmbeddingHandler échec pour ' . $message->doi . ': ' . $e->getMessage());

            $this->setSyncState($dataset, 'embedding', 'failed', $e->getMessage());
            $this->em->persist($dataset);
            $this->em->flush();

            $this->outboxStatus->markFailed($message->outboxId, $e->getMessage());

            throw $e; // Messenger applique le retry_strategy configuré pour async_index,
                      // puis route vers le failure transport si les tentatives sont épuisées
        }
    }

    private function setSyncState(Dataset $dataset, string $key, string $status, ?string $error = null): void
    {
        $state = $dataset->getSyncState();
        $state[$key] = [
            'status'    => $status,
            'updatedAt' => (new \DateTimeImmutable())->format(DATE_ATOM),
            'error'     => $error,
        ];
        $dataset->setSyncState($state);
    }
}