<?php

namespace App\MessageHandler;

use App\Entity\Dataset;
use App\Entity\DatasetVersioning;
use App\Message\RegisterDataciteMessage;
use App\Repository\DatasetRepository;
use App\Service\DataciteRegistrar;
use App\Service\DataSetService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
class RegisterDataciteHandler
{
    public function __construct(
        private DatasetRepository $datasetRepository,
        private DataSetService $datasetService,
        private LoggerInterface $logger,
        private DataciteRegistrar $registrar,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function __invoke(RegisterDataciteMessage $message): void
    {
        // The current version, or an old one that moved to the versioning table after an update
        $dataset = $this->datasetRepository->findOneBy(['DOI' => $message->doi])
            ?? $this->entityManager->getRepository(DatasetVersioning::class)->findOneBy(['DOI' => $message->doi]);

        try {
            if ($dataset === null) {
                throw new \RuntimeException('Dataset not found for DOI ' . $message->doi);
            }
            $this->register($dataset);
            $this->updateSyncState($dataset, 'datacite', 'done');
        } catch (\Throwable $e) {
            $this->logger->error('DataCite registration failed for ' . $message->doi . ': ' . $e->getMessage(), ['exception' => $e, 'previous' => $e->getPrevious()?->getMessage()]);
            if ($dataset !== null) {
                $this->updateSyncState($dataset, 'datacite', 'failed', $e->getMessage());
            }
            throw $e; // Messenger applies the retry strategy, JobFailureSubscriber sends the emails
        }
    }

    private function register(Dataset|DatasetVersioning $dataset): void
    {
        $doi = $dataset->getDoi();
        if (empty($doi)) {
            throw new \RuntimeException('Dataset ' . $dataset->getId() . ' has no DOI.');
        }

        // Never overwrite a DOI that is already findable: update jobs keep it current,
        // and an overwrite would remove the version links they added.
        if ($this->registrar->isFindable($doi)) {
            return;
        }

        $this->registrar->publish($doi, $this->datasetService->generateXML($dataset)->asXML());
    }

    private function updateSyncState(Dataset|DatasetVersioning $dataset, string $key, string $status, ?string $errorMessage = null): void
    {
        if (!$dataset instanceof Dataset) {
            return; // old versions carry no sync state
        }

        $syncState = $dataset->getSyncState();
        $syncState[$key] = [
            'status' => $status,
            'updatedAt' => (new \DateTime())->format('c'),
            'error' => $errorMessage,
            'operation' => 'register',
        ];
        $syncState['dataciteRegistration'] = $syncState[$key];
        $dataset->setSyncState($syncState);
        $this->datasetRepository->save($dataset, true);
    }
}
