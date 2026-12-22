<?php

namespace App\MessageHandler;

use App\Entity\Dataset;
use App\Entity\DatasetVersioning;
use App\Message\UpdateDataciteMessage;
use App\Repository\DatasetRepository;
use App\Service\DataCiteAuth;
use App\Service\DataciteRegistrar;
use App\Service\DataSetService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[AsMessageHandler]
class UpdateDataciteHandler
{
    private const VERSION_RELATION_TYPES = ['IsNewVersionOf', 'IsPreviousVersionOf'];

    public function __construct(
        private DatasetRepository $datasetRepository,
        private DataSetService $datasetService,
        private LoggerInterface $logger,
        private HttpClientInterface $httpClient,
        private EntityManagerInterface $entityManager,
        private DataciteRegistrar $registrar,
    ) {
    }

    public function __invoke(UpdateDataciteMessage $message): void
    {
        $dataset = $this->datasetRepository->findOneBy(['DOI' => $message->getDoi()]);
        // Kept in syncState so a lost job can be rebuilt exactly (app:datacite:retry-failed)
        $context = ['linkedDoi' => $message->getLinkedDoi(), 'isMajorVersion' => $message->isMajorVersion()];
        try {
            if ($dataset === null) {
                throw new \RuntimeException('Dataset not found for DOI ' . $message->getDoi());
            }
            if ($message->isMajorVersion()) {
                $oldDataset = $this->entityManager->getRepository(DatasetVersioning::class)->findOneBy(['DOI' => $message->getLinkedDoi()]);
                if ($oldDataset === null) {
                    throw new \Exception('Old dataset not found for DOI: ' . $message->getLinkedDoi());
                }
                $this->datasetService->modifyDataciteVersion($oldDataset, $dataset);
            } else {
                $this->updateDataciteVersion($dataset);
            }
            $this->updateSyncState($dataset, 'datacite', 'done', null, $context);
        } catch (\Throwable $e) {
            $this->logger->error('DataCite update failed for ' . $message->getDoi() . ': ' . $e->getMessage(), ['exception' => $e]);
            if ($dataset !== null) {
                $this->updateSyncState($dataset, 'datacite', 'failed', $e->getMessage(), $context);
            }
            throw $e; // Messenger applies the retry strategy, JobFailureSubscriber sends the emails
        }
    }

    private function updateSyncState(Dataset $dataset, string $key, string $status, ?string $errorMessage, array $context): void
    {
        $syncState = $dataset->getSyncState();
        $syncState[$key] = [
            'status' => $status,
            'updatedAt' => (new \DateTime())->format('c'),
            'error' => $errorMessage,
            'operation' => 'update',
        ] + $context;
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

        if (!$this->registrar->isFindable($doi)) {
            // Registration never succeeded: register now with the full metadata instead of failing with a 404
            $this->registrar->publish($doi, $this->datasetService->generateXML($newDataset)->asXML());

            return;
        }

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
