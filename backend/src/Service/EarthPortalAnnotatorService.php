<?php

namespace App\Service;

use Symfony\Contracts\HttpClient\HttpClientInterface;
use App\Exception\InternalErrorException;
use Psr\Log\LoggerInterface;

/**
 * Fetches keyword suggestions from EarthPortal annotator API.
 * 
 * public functions:
 * - getKeywordSuggestions   : Find suggestions for keywords from EarthPortal annotator API.
 * - searchKeywords          : Find suggestions for keywords from EarthPortal search API.
 * 
 * private functions:
 * - extractSuggestions       : Extract suggestions from annotator API response payload.
 * - extractSearchSuggestions : Extract suggestions from search API response payload.
 * 
 * Provides keyword suggestions from the EarthPortal annotator and search APIs,
 * with bounded request timeouts and normalized result payloads.
 */
class EarthPortalAnnotatorService
{
    private const ANNOTATOR_URL = 'https://data.earthportal.eu/annotator';
    private const SEARCH_URL = 'https://data.earthportal.eu/search';
    private const TIMEOUT_SECONDS = 3;

    public function __construct(
        private HttpClientInterface $httpClient,
        private LoggerInterface $logger
    ) {
    }

    /**
     * Fetches keyword suggestions from the EarthPortal annotator API.
     * 
     * @param string $text The input text for which to fetch keyword suggestions.
     * @param int $limit The maximum number of suggestions to return.
     * @return array<int, string>
     */
    public function getKeywordSuggestions(string $text, int $limit = 10): array
    {
        $normalizedText = trim($text);
        if ($normalizedText === '') {
            return [];
        }

        $apiKey = trim((string) ($_ENV['EARTHPORTAL_API_KEY'] ?? ''));
        if ($apiKey === '') {
            $this->logger->error('Missing API key for EarthPortal annotator service');
            throw new InternalErrorException();
        }

        try {
            $response = $this->httpClient->request('GET', self::ANNOTATOR_URL, [
                'headers' => [
                    'Authorization' => sprintf('apikey token=%s', $apiKey),
                    'Accept' => 'application/json',
                ],
                'query' => [
                    'text' => $normalizedText,
                    'longest_only' => 'true',
                    'whole_word_only' => 'true',
                    'exclude_numbers' => 'true',
                ],
                'timeout' => self::TIMEOUT_SECONDS,
            ]);

            $statusCode = $response->getStatusCode();
            if ($statusCode < 200 || $statusCode >= 300) {
                $this->logger->error(sprintf('Unexpected response status code %d from EarthPortal annotator API', $statusCode));
                throw new InternalErrorException();
            }

            $payload = $response->toArray(false);
            return $this->extractSuggestions($payload, $limit);
        } catch (\Throwable $error) {
            $this->logger->error('Failed to fetch keyword suggestions from EarthPortal annotator API: ' . $error->getMessage());
            throw new InternalErrorException();
        }
    }

    /**
     * Extracts search suggestions from the API response payload.
     * 
     * @param mixed $payload
     * @return array<int, string>
     */
    private function extractSuggestions(mixed $payload, int $limit): array
    {
        $items = is_array($payload) ? $payload : [];
        $seen = [];
        $suggestions = [];

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }

            $candidates = [];

            $prefLabel = $item['annotatedClass']['prefLabel'] ?? null;
            if (is_string($prefLabel) && trim($prefLabel) !== '') {
                $candidates[] = trim($prefLabel);
            }

            $ontologyLabel = $item['annotatedClass']['label'] ?? null;
            if (is_string($ontologyLabel) && trim($ontologyLabel) !== '') {
                $candidates[] = trim($ontologyLabel);
            }

            $annotations = $item['annotations'] ?? [];
            if (is_array($annotations)) {
                foreach ($annotations as $annotation) {
                    if (!is_array($annotation)) {
                        continue;
                    }

                    $text = $annotation['text'] ?? null;
                    if (is_string($text) && trim($text) !== '') {
                        $candidates[] = trim($text);
                    }
                }
            }

            foreach ($candidates as $candidate) {
                $key = mb_strtolower($candidate);
                if (isset($seen[$key])) {
                    continue;
                }

                $seen[$key] = true;
                $suggestions[] = mb_strtolower($candidate);

                if (count($suggestions) >= $limit) {
                    return $suggestions;
                }
            }
        }

        return $suggestions;
    }

    /**
     * New: partial-term / autocomplete-style search, good for "as you type" in the keyword field.
     * 
     * @param string $query
     * @param int $limit
     * @return array<int, string>
     */
    public function searchKeywords(string $query, int $limit = 10): array
    {
        $normalized = trim($query);
        if ($normalized === '') {
            return [];
        }

        $apiKey = trim((string) ($_ENV['EARTHPORTAL_API_KEY'] ?? ''));
        if ($apiKey === '') {
            $this->logger->error('Missing API key for EarthPortal annotator service');
            throw new InternalErrorException();
        }

        try {
            $response = $this->httpClient->request('GET', self::SEARCH_URL, [
                'headers' => [
                    'Authorization' => sprintf('apikey token=%s', $apiKey),
                    'Accept' => 'application/json',
                ],
                'query' => [
                    'q' => $normalized,
                    'pagesize' => $limit,
                    // 'suggest' => 'true', // some OntoPortal instances support this to enable prefix/fuzzy matching, try it if 'q' alone is too strict
                ],
                'timeout' => self::TIMEOUT_SECONDS,
            ]);

            $statusCode = $response->getStatusCode();
            if ($statusCode < 200 || $statusCode >= 300) {
                $this->logger->error(sprintf('Unexpected status %d from EarthPortal search API', $statusCode));
                throw new InternalErrorException();
            }

            $payload = $response->toArray(false);
            return $this->extractSearchSuggestions($payload, $limit);
        } catch (\Throwable $error) {
            $this->logger->error('Failed to fetch keyword suggestions from EarthPortal search API: ' . $error->getMessage());
            throw new InternalErrorException();
        }
    }

    /**
     * Whether an exact preferred label exists in EarthPortal. Multiple concepts
     * with the same label still count as a match.
     */
    public function hasExactKeyword(string $keyword): bool
    {
        $normalized = trim($keyword);
        if ($normalized === '') {
            return false;
        }

        $apiKey = trim((string) ($_ENV['EARTHPORTAL_API_KEY'] ?? ''));
        if ($apiKey === '') {
            $this->logger->error('Missing API key for EarthPortal exact term lookup');
            throw new \RuntimeException('Missing EarthPortal API key.');
        }

        try {
            $page = 1;
            do {
                $response = $this->httpClient->request('GET', self::SEARCH_URL, [
                    'headers' => [
                        'Authorization' => sprintf('apikey token=%s', $apiKey),
                        'Accept' => 'application/json',
                    ],
                    'query' => [
                        'q' => $normalized,
                        'require_exact_match' => 'true',
                        'pagesize' => 50,
                        'page' => $page,
                    ],
                    'timeout' => self::TIMEOUT_SECONDS,
                ]);
                if ($response->getStatusCode() !== 200) {
                    throw new \RuntimeException('EarthPortal search returned HTTP ' . $response->getStatusCode());
                }
                $payload = $response->toArray(false);
                $collection = $payload['collection'] ?? null;
                $pageCount = $payload['pageCount'] ?? null;
                if (!is_array($collection) || !is_int($pageCount) || $pageCount < 0) {
                    throw new \RuntimeException('Invalid EarthPortal search response.');
                }
                foreach ($collection as $item) {
                    if (!is_array($item) || !is_string($item['prefLabel'] ?? null)
                        || mb_strtolower(trim($item['prefLabel'])) !== mb_strtolower($normalized)) {
                        continue;
                    }
                    return true;
                }
                if ($pageCount > 100) {
                    throw new \RuntimeException('EarthPortal search response has too many pages to verify.');
                }
                ++$page;
            } while ($page <= $pageCount);

            return false;
        } catch (\Throwable $error) {
            $this->logger->error('EarthPortal exact term lookup failed: ' . $error->getMessage());
            throw new \RuntimeException('EarthPortal exact term lookup failed: ' . $error->getMessage(), 0, $error);
        }
    }

    /**
     * Extracts search suggestions from the API response payload.
     * 
     * @param mixed $payload
     * @return array<int, string>
     */
    private function extractSearchSuggestions(mixed $payload, int $limit): array
    {
        // OntoPortal /search typically returns { collection: [ { prefLabel, synonym: [...] }, ... ] }
        $collection = is_array($payload) ? ($payload['collection'] ?? $payload) : [];
        if (!is_array($collection)) {
            return [];
        }

        $seen = [];
        $suggestions = [];

        foreach ($collection as $item) {
            if (!is_array($item)) {
                continue;
            }

            $prefLabel = $item['prefLabel'] ?? null;
            if (is_string($prefLabel) && trim($prefLabel) !== '') {
                $key = mb_strtolower(trim($prefLabel));
                if (!isset($seen[$key])) {
                    $seen[$key] = true;
                    $suggestions[] = mb_strtolower(trim($prefLabel));
                }
            }

            if (count($suggestions) >= $limit) {
                break;
            }
        }

        return $suggestions;
    }
}