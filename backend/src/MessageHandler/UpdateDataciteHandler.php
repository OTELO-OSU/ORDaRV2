<?php

namespace App\MessageHandler;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use App\Repository\DatasetRepository;
use App\Service\DataSetService;
use App\Service\DataCiteAuth;
use App\Service\MailService;
use App\Entity\Dataset;
use App\Message\UpdateDataciteMessage;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Doctrine\ORM\EntityManagerInterface;

#[AsMessageHandler]
class UpdateDataciteHandler
{
    private DatasetRepository $datasetRepository;
    private LoggerInterface $logger;
    private DataSetService $datasetService;
    private HttpClientInterface $httpClient;
    private EntityManagerInterface $entityManager;
    private const VERSION_RELATION_TYPES = ['IsNewVersionOf', 'IsPreviousVersionOf'];

    public function __construct(DatasetRepository $datasetRepository, DataSetService $dataSetService, LoggerInterface $logger, HttpClientInterface $httpClient, EntityManagerInterface $entityManager, private MailService $mailService)
    {
        $this->datasetRepository = $datasetRepository;
        $this->datasetService = $dataSetService;
        $this->logger = $logger;
        $this->httpClient = $httpClient;
        $this->entityManager = $entityManager;
    }

    public function __invoke(UpdateDataciteMessage $message): void
    {
        $dataset = $this->datasetRepository->findOneBy(['DOI' => $message->getDoi()]);
        try {
            if ($dataset === null) {
                throw new \RuntimeException('Dataset not found for DOI ' . $message->getDoi());
            }
            if ($message->isMajorVersion()) {
                $datasetRepo = $this->entityManager->getRepository(\App\Entity\DatasetVersioning::class);
                $oldDataset = $datasetRepo->findOneBy(['DOI' => $message->getLinkedDoi()]);
                if ($oldDataset === null) {
                    throw new \Exception('Old dataset not found for DOI: ' . $message->getLinkedDoi());
                }
                $this->datasetService->modifyDataciteVersion($oldDataset, $dataset);
            } else {
                $this->updateDataciteVersion($dataset);
            }
            $this->updateSyncState($dataset, 'datacite', 'done');
        } catch (\Throwable $e) {
            $this->logger->error('DataCite update failed for ' . $message->getDoi() . ': ' . $e->getMessage(), ['exception' => $e]);
            try {
                $this->mailService->sendDataCiteFailureAlert($message->getDoi(), 'update', $e->getMessage());
            } catch (\Throwable $mailError) {
                $this->logger->error('Could not send DataCite failure alert for ' . $message->getDoi(), ['exception' => $mailError]);
            }
            if ($dataset !== null) {
                $this->updateSyncState($dataset, 'datacite', 'failed', $e->getMessage());
            }
            throw $e; // relance -> Messenger applique le retry_strategy configuré
        }
    }

    private function updateSyncState(Dataset $dataset, string $key, string $status, ?string $errorMessage = null): void
    {
        $syncState = $dataset->getSyncState();
        $syncState[$key] = [
            'status' => $status,
            'updatedAt' => (new \DateTime())->format('c'),
            'error' => $errorMessage,
            'operation' => 'update',
        ];
        $dataset->setSyncState($syncState);
        $this->datasetRepository->save($dataset, true);
    }

    /**
     * Read the version links currently registered on DataCite for this DOI.
     */
    private function fetchVersionRelations(string $doi): array
    {
        $response = $this->httpClient->request('GET', $_ENV['DATACITE_URL'] . 'dois/' . $doi, [
            'auth_basic' => DataCiteAuth::getAuthConfig(),
            'timeout' => 30,
        ]);
        if ($response->getStatusCode() !== 200) {
            throw new \RuntimeException('Cannot read DOI ' . $doi . ' from DataCite (' . $response->getStatusCode() . ').');
        }

        $xml = base64_decode((string) ($response->toArray(false)['data']['attributes']['xml'] ?? ''), true);
        if ($xml === false || $xml === '') {
            // Throw instead of continuing: continuing would wipe the links
            throw new \RuntimeException('No XML found on DataCite for ' . $doi);
        }

        $previous = libxml_use_internal_errors(true);
        $dom = new \DOMDocument();
        $loaded = $dom->loadXML($xml);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$loaded || $dom->documentElement === null) {
            throw new \RuntimeException('Could not parse DataCite XML for ' . $doi);
        }

        $xp = new \DOMXPath($dom);
        $xp->registerNamespace('d', $dom->documentElement->namespaceURI ?? '');

        $relations = [];
        foreach ($xp->query('//d:relatedIdentifiers/d:relatedIdentifier') as $node) {
            if (!$node instanceof \DOMElement) {
                continue;
            }
            $type = $node->getAttribute('relationType');
            if (!in_array($type, self::VERSION_RELATION_TYPES, true)) {
                continue;
            }
            $relations[] = [
                'relationType'          => $type,
                'relatedIdentifier'     => trim($node->textContent),
                'relatedIdentifierType' => $node->getAttribute('relatedIdentifierType') ?: 'DOI',
                'resourceTypeGeneral'   => $node->getAttribute('resourceTypeGeneral') ?: null,
            ];
        }

        return $relations;
    }

    private function updateDataciteVersion(Dataset $newDataset): void
    {
        $doi = $newDataset->getDoi();
        $doiEndpoint = $_ENV['DATACITE_URL'] . 'dois/' . $doi;

        $versionRelations = $this->fetchVersionRelations($doi);

        // Inject in memory only. updateSyncState() later calls save(), so the original
        // metadata MUST be restored or this temporary key would be persisted.
        $originalMetadata = $newDataset->getMetadata();
        try {
            $newDataset->setMetadata(array_merge($originalMetadata, ['versionRelatedIdentifiers' => $versionRelations]));
            $xml = $this->datasetService->generateXML($newDataset)->asXML();
        } finally {
            $newDataset->setMetadata($originalMetadata);
        }

        try {
            $doiResponse = $this->httpClient->request('PUT', $doiEndpoint, [
                'json' => ['data' => ['type' => 'dois', 'attributes' => [
                    'xml' => base64_encode($xml),
                ]]],
                'auth_basic' => DataCiteAuth::getAuthConfig(),
                'timeout' => 30,
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('Error communicating with DataCite API: ' . $e->getMessage());
            throw new \RuntimeException('DataCite request failed: ' . $e->getMessage(), 0, $e);
        }

        if ($doiResponse->getStatusCode() !== 200) {
            $body = $doiResponse->getContent(false);
            $this->logger->error('Failed to update DOI with DataCite. Response: ' . $body);
            throw new \RuntimeException('DataCite responded ' . $doiResponse->getStatusCode() . ': ' . $body);
        }
    }
}