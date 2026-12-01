<?php

namespace App\Tests\Service;

use App\Service\EarthPortalAnnotatorService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class EarthPortalExactTermTest extends TestCase
{
    private mixed $previousApiKey;

    protected function setUp(): void
    {
        $this->previousApiKey = $_ENV['EARTHPORTAL_API_KEY'] ?? null;
        $_ENV['EARTHPORTAL_API_KEY'] = 'test-key';
    }

    protected function tearDown(): void
    {
        if ($this->previousApiKey === null) {
            unset($_ENV['EARTHPORTAL_API_KEY']);
        } else {
            $_ENV['EARTHPORTAL_API_KEY'] = $this->previousApiKey;
        }
    }

    private function searchResponse(array $collection, int $pageCount = 1): MockResponse
    {
        return new MockResponse(json_encode(['collection' => $collection, 'pageCount' => $pageCount], JSON_THROW_ON_ERROR));
    }

    public function testExactMatchDoesNotFetchConceptUri(): void
    {
        $client = new MockHttpClient([$this->searchResponse([
            ['prefLabel' => 'Water'],
            ['prefLabel' => 'Water'],
        ])]);
        $service = new EarthPortalAnnotatorService($client, new NullLogger());

        self::assertTrue($service->hasExactKeyword(' water '));
        self::assertSame(1, $client->getRequestsCount());
    }

    public function testFindsExactMatchOnLaterPage(): void
    {
        $client = new MockHttpClient([
            $this->searchResponse([['prefLabel' => 'Water sample']], 2),
            $this->searchResponse([['prefLabel' => 'water']], 2),
        ]);
        $service = new EarthPortalAnnotatorService($client, new NullLogger());

        self::assertTrue($service->hasExactKeyword('water'));
        self::assertSame(2, $client->getRequestsCount());
    }

    public function testExactMatchInLargeResultSetIsVerified(): void
    {
        $client = new MockHttpClient([$this->searchResponse([['prefLabel' => 'water']], 101)]);
        $service = new EarthPortalAnnotatorService($client, new NullLogger());

        self::assertTrue($service->hasExactKeyword('water'));
        self::assertSame(1, $client->getRequestsCount());
    }

    public function testNonExactMatchIsNotVerified(): void
    {
        $client = new MockHttpClient([$this->searchResponse([['prefLabel' => 'Water sample']])]);
        $service = new EarthPortalAnnotatorService($client, new NullLogger());

        self::assertFalse($service->hasExactKeyword('water'));
    }

    public function testSearchFailureIsNotReportedAsNoMatch(): void
    {
        $client = new MockHttpClient([new MockResponse('', ['http_code' => 503])]);
        $service = new EarthPortalAnnotatorService($client, new NullLogger());

        $this->expectException(\RuntimeException::class);
        $service->hasExactKeyword('water');
    }

    public function testInvalidPaginationIsReported(): void
    {
        $client = new MockHttpClient([new MockResponse('{"collection":[]}')]);
        $service = new EarthPortalAnnotatorService($client, new NullLogger());

        $this->expectException(\RuntimeException::class);
        $service->hasExactKeyword('water');
    }
}
