<?php
namespace App\MessageHandler;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use App\Message\SendDatasetMailMessage;
use App\Service\MailService;
use App\Exception\InternalErrorException;
use App\Repository\DatasetRepository;
use App\Entity\Dataset;
use Psr\Log\LoggerInterface;

#[AsMessageHandler]
class SendDatasetMailHandler
{
    private MailService $mailerService;
    private DatasetRepository $datasetRepository;
    private LoggerInterface $logger;

    public function __construct(MailService $mailerService, DatasetRepository $datasetRepository, LoggerInterface $logger)
    {
        $this->mailerService = $mailerService;
        $this->datasetRepository = $datasetRepository;
        $this->logger = $logger;
    }

    public function __invoke(SendDatasetMailMessage $message): void
    {
        $dataset = $this->datasetRepository->findOneBy(['DOI' => $message->getDatasetId()]);
        if (!$dataset) {
            $this->logger->error('Dataset not found for DOI: ' . $message->getDatasetId());
            throw new InternalErrorException();
        }
        try{
            if ($message->isNewVersion()) {
                $this->mailerService->notifyAuthorVersion($dataset, $message->getUserId(), $message->isFirstAuthorOnly());
                if (!$message->isFirstAuthorOnly()) {
                    $this->mailerService->sendDatasetCreationNotification($dataset, true);
                }
                $this->updateSyncState($dataset, 'mail', 'done');
            } else {
                $this->mailerService->notifyAuthor($dataset, $message->getUserId());
                $this->mailerService->sendDatasetCreationNotification($dataset);
                $this->updateSyncState($dataset, 'mail', 'done');
            }
        } catch (\Throwable $e) {
            $this->updateSyncState($dataset, 'mail', 'failed', $e->getMessage());
            throw new InternalErrorException(); // relance -> Messenger applique le retry_strategy configuré
        }
    }

    private function updateSyncState(Dataset $dataset, string $key, string $status, ?string $errorMessage = null): void
    {
        $syncState = $dataset->getSyncState();
        $syncState[$key] = [
            'status' => $status,
            'updatedAt' => (new \DateTime())->format('c'),
            'error' => $errorMessage,
        ];
        $dataset->setSyncState($syncState);
        $this->datasetRepository->save($dataset, true);
    }
}