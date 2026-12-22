<?php

namespace App\Service;

use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Talks to DataCite about one DOI at a time. It works on a DOI and an XML string,
 * so it can serve both current datasets and old versions.
 */
final class DataciteRegistrar
{
    public function __construct(
        private HttpClientInterface $httpClient,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * True only if the DOI exists AND is findable. A 404 or a draft (what a PUT without
     * "event" creates) both mean "still to publish". Any other answer is an error: never guess.
     */
    public function isFindable(string $doi): bool
    {
        $response = $this->httpClient->request('GET', $this->endpoint($doi), [
            'auth_basic' => DataCiteAuth::getAuthConfig(),
            'timeout' => 30,
        ]);

        $status = $response->getStatusCode();
        if ($status === 404) {
            return false;
        }
        if ($status !== 200) {
            throw new \RuntimeException('Cannot read DOI '.$doi.' from DataCite ('.$status.').');
        }

        return ($response->toArray(false)['data']['attributes']['state'] ?? null) === 'findable';
    }

    /** Creates the DOI as findable, or updates it if it already exists (PUT is idempotent, so retries are safe). */
    public function publish(string $doi, string $xml): void
    {
        if (empty($_ENV['FRONTEND_LINK'])) {
            throw new \RuntimeException('FRONTEND_LINK is not configured.');
        }

        try {
            $response = $this->httpClient->request('PUT', $this->endpoint($doi), [
                'json' => ['data' => [
                    'type' => 'dois',
                    'attributes' => [
                        'doi' => $doi,
                        'event' => 'publish',
                        'url' => $_ENV['FRONTEND_LINK'].'/data/show/'.$doi,
                        'xml' => base64_encode($xml),
                    ],
                ]],
                'auth_basic' => DataCiteAuth::getAuthConfig(),
                'timeout' => 30,
            ]);
            $status = $response->getStatusCode();
        } catch (\Throwable $e) {
            $this->logger->error('Failed to register DOI '.$doi.' with DataCite: '.$e->getMessage());
            throw new \RuntimeException('DataCite request failed: '.$e->getMessage(), 0, $e);
        }

        if (!in_array($status, [200, 201], true)) {
            $body = $response->getContent(false);
            $this->logger->error('Failed to register DOI '.$doi.' with DataCite. Response: '.$body);
            throw new \RuntimeException('DataCite responded '.$status.': '.$body);
        }
    }

    private function endpoint(string $doi): string
    {
        if (empty($_ENV['DATACITE_URL'])) {
            throw new \RuntimeException('DATACITE_URL is not configured.');
        }

        return $_ENV['DATACITE_URL'].'dois/'.$doi;
    }
}
