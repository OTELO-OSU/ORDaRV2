<?php

namespace App\MessageHandler;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use App\Message\RegisterDataciteMessage;
use App\Repository\DatasetRepository;
use App\Service\DataSetService;
use App\Service\DataCiteAuth;
use App\Service\MailService;
use App\Entity\Dataset;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use App\Exception\InternalErrorException;

#[AsMessageHandler]
class RegisterDataciteHandler
{
    private DatasetRepository $datasetRepository;
    private LoggerInterface $logger;
    private DataSetService $datasetService;
    private HttpClientInterface $httpClient;

    public function __construct(DatasetRepository $datasetRepository, DataSetService $dataSetService, LoggerInterface $logger, HttpClientInterface $httpClient, private MailService $mailService)
    {
        $this->datasetRepository = $datasetRepository;
        $this->datasetService = $dataSetService;
        $this->logger = $logger;
        $this->httpClient = $httpClient;
    }

    public function __invoke(RegisterDataciteMessage $message): void
    {
        $dataset = $this->datasetRepository->findOneBy(['DOI' => $message->doi]);
        try {
            if ($dataset === null) {
                throw new \RuntimeException('Dataset not found for DOI ' . $message->doi);
            }
            $this->sendDatacite($dataset);
            $this->updateSyncState($dataset, 'datacite', 'done');
        } catch (\Throwable $e) {
            $this->logger->error('DataCite registration failed for ' . $message->doi . ': ' . $e->getMessage(), ['exception' => $e, 'previous' => $e->getPrevious()?->getMessage()]);
            try {
                $this->mailService->sendDataCiteFailureAlert($message->doi, 'registration', $e->getMessage());
            } catch (\Throwable $mailError) {
                $this->logger->error('Could not send DataCite failure alert for ' . $message->doi, ['exception' => $mailError]);
            }
            if ($dataset !== null) {
                $this->updateSyncState($dataset, 'datacite', 'failed', $e->getMessage());
            }
            throw $e;
        }
    }

    private function updateSyncState(Dataset $dataset, string $key, string $status, ?string $errorMessage = null): void
    {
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

    public function sendDatacite(Dataset $dataset): void
    {
        $authConfig = DataCiteAuth::getAuthConfig();
        $doi = $dataset->getDoi();
        $xml = $this->datasetService->generateXML($dataset)->asXML();

        if (empty($_ENV['DATACITE_URL'])) {
            $this->logger->error('DataCite API credentials are not properly configured.');
            throw new InternalErrorException();
        }

        try {
            $doiEndpoint = $_ENV['DATACITE_URL'] . 'dois';
            $landingPageUrl = $_ENV['FRONTEND_LINK'] . '/data/show/' . $dataset->getDOI(); // URL-encode the DOI for the landing page URL

            // Validate DOI and URL
            if (empty($doi) || empty($landingPageUrl)) {
                $this->logger->error('DOI or landing page URL is missing for dataset: ' . $dataset->getId());
                throw new InternalErrorException();
            }

            // Send the request
            try{
                $doiResponse = $this->httpClient->request('POST', $doiEndpoint, [
                            'json' => [
                        'data' => [
                            'type' => 'dois',
                            'attributes' => [
                                'doi' => $doi,
                                'event' => 'publish',
                                'url' => $landingPageUrl,
                                'xml' => base64_encode($xml), // Encode XML as base64 to safely include in JSON
                            ],
                        ],
                    ],
                    'auth_basic' => $authConfig,
                    'timeout' => 30,
                ]);

            } catch (\Throwable $e) {
                $this->logger->error('Failed to register DOI with DataCite: ' . $e->getMessage());
                throw new \RuntimeException('DataCite request failed: ' . $e->getMessage(), 0, $e);
            }
    
            // Check the response
            if ($doiResponse->getStatusCode() !== 201) {
                $body = $doiResponse->getContent(false);
                $this->logger->error('Failed to register DOI with DataCite. Response: ' . $body);
                throw new \RuntimeException('DataCite responded ' . $doiResponse->getStatusCode() . ': ' . $body);
            }

        } catch (InternalErrorException $e) {
            throw $e;
        } catch (\Exception $e) {
            $this->logger->error('Error communicating with DataCite API: ' . $e->getMessage());
            throw $e;
        }
    }
}