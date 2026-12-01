<?php

namespace App\Tests\Service;

use App\Exception\InternalErrorException;
use App\Service\AltchaService;
use App\Service\EarthPortalAnnotatorService;
use App\Service\EmbeddingTokenService;
use App\Service\MetadataVectorService;
use App\Service\OutBoxStatusUpdater;
use App\Service\RateLimitGuard;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

class InfrastructureServicesTest extends TestCase
{
    public function testEmbeddingTokenIsScopedAndSigned(): void
    {
        $service = new EmbeddingTokenService('secret');
        $token = $service->issue('search', 60);
        [$scope, $expiry, $signature] = explode(':', $token);

        self::assertSame('search', $scope);
        self::assertGreaterThanOrEqual(time() + 59, (int) $expiry);
        self::assertSame(hash_hmac('sha256', "$scope:$expiry", 'secret'), $signature);
    }

    public function testMetadataVectorTextAndDimensions(): void
    {
        $service = new MetadataVectorService();
        self::assertSame('A study soil keyword', $service->metadataToText([
            'title' => 'A study',
            'description' => 'soil',
            'keywords' => ['keyword'],
            'ignored' => 'secret',
        ]));

        $default = $service->defaultVector();
        self::assertCount(384, $default);
        self::assertSame(1.0, $default[0]);
        self::assertSame($default, $service->ensureDimensions(null));
        self::assertSame($default, $service->ensureDimensions(array_fill(0, 384, 0)));
        self::assertSame([1.0, 2.0], array_slice($service->ensureDimensions(array_merge([1, 2], array_fill(0, 382, 0.0))), 0, 2));
    }

    public function testOutboxStatusUpdaterUsesExpectedDatabaseOperations(): void
    {
        $connection = $this->createMock(Connection::class);
        $updates = [];
        $connection->expects(self::exactly(2))->method('update')->willReturnCallback(
            static function (string $table, array $values, array $criteria) use (&$updates): int {
                $updates[] = [$table, $values, $criteria];
                return 1;
            }
        );
        $connection->expects(self::once())->method('executeStatement')->with(
            'UPDATE outbox_message SET status = :status, last_error = :error, attempts = attempts + 1 WHERE id = :id',
            ['status' => 'failed', 'error' => 'boom', 'id' => 6],
        );

        $service = new OutBoxStatusUpdater($connection);
        $service->markDispatched(4);
        $service->markDone(5);
        $service->markFailed(6, 'boom');

        self::assertSame('dispatched', $updates[0][1]['status']);
        self::assertSame(4, $updates[0][2]['id']);
        self::assertSame('done', $updates[1][1]['status']);
        self::assertArrayHasKey('processed_at', $updates[1][1]);
    }

    public function testRateLimitGuardAllowsRequestsWithinLimit(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $factory = new RateLimiterFactory([
            'id' => 'test', 'policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 minute',
        ], new InMemoryStorage());

        (new RateLimitGuard($logger))->enforce($factory, 'key', 'test', 'unit', Request::create('/test'));
        self::assertTrue(true);
    }

    public function testRateLimitGuardRejectsExhaustedLimiter(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning');
        $factory = new RateLimiterFactory([
            'id' => 'test', 'policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 minute',
        ], new InMemoryStorage());
        $service = new RateLimitGuard($logger);
        $service->enforce($factory, 'key', 'test', 'unit');

        $this->expectException(TooManyRequestsHttpException::class);
        $service->enforce($factory, 'key', 'test', 'unit');
    }

    public function testAltchaCreatesChallengeAndRejectsInvalidPayload(): void
    {
        $cache = $this->createMock(CacheItemPoolInterface::class);
        $service = new AltchaService('secret', $cache);
        $challenge = $service->createChallenge();

        self::assertSame(['algorithm', 'challenge', 'maxnumber', 'salt', 'signature'], array_keys($challenge));
        self::assertFalse($service->verify(null));
        self::assertFalse($service->verify('invalid'));
    }

    public function testEarthPortalReturnsEmptyForBlankText(): void
    {
        $http = $this->createMock(HttpClientInterface::class);
        $logger = $this->createMock(LoggerInterface::class);
        $service = new EarthPortalAnnotatorService($http, $logger);

        self::assertSame([], $service->getKeywordSuggestions('   '));
        self::assertSame([], $service->searchKeywords(''));
    }

    public function testEarthPortalExtractsAndLimitsAnnotatorSuggestions(): void
    {
        $_ENV['EARTHPORTAL_API_KEY'] = 'test-key';
        $http = $this->createMock(HttpClientInterface::class);
        $http->expects(self::once())->method('request')->willReturn($this->response(200, [
            ['annotatedClass' => ['prefLabel' => 'Soil', 'label' => 'soil'], 'annotations' => [['text' => 'Earth']]],
        ]));
        $service = new EarthPortalAnnotatorService($http, $this->createMock(LoggerInterface::class));

        self::assertSame(['soil', 'earth'], $service->getKeywordSuggestions('soil', 2));
    }

    private function response(int $status, array $payload): ResponseInterface
    {
        return new class($status, $payload) implements ResponseInterface {
            public function __construct(private int $status, private array $payload) {}
            public function getStatusCode(): int { return $this->status; }
            public function getHeaders(bool $throw = true): array { return []; }
            public function getContent(bool $throw = true): string { return json_encode($this->payload); }
            public function toArray(bool $throw = true): array { return $this->payload; }
            public function cancel(): void {}
            public function getInfo(?string $type = null): mixed { return $type === null ? [] : null; }
        };
    }

    public function testEarthPortalConvertsApiFailureToInternalError(): void
    {
        $_ENV['EARTHPORTAL_API_KEY'] = 'test-key';
        $http = $this->createMock(HttpClientInterface::class);
        $http->method('request')->willReturn(new MockResponse('{}', ['http_code' => 500]));
        $service = new EarthPortalAnnotatorService($http, $this->createMock(LoggerInterface::class));

        $this->expectException(InternalErrorException::class);
        $service->searchKeywords('soil');
    }

    public function testEarthPortalExtractsSearchSuggestions(): void
    {
        $_ENV['EARTHPORTAL_API_KEY'] = 'test-key';
        $http = $this->createMock(HttpClientInterface::class);
        $http->expects(self::once())->method('request')->willReturn($this->response(200, [
            'collection' => [
                ['prefLabel' => 'Soil'],
                ['prefLabel' => 'soil'],
                ['prefLabel' => 'Water'],
            ],
        ]));
        $service = new EarthPortalAnnotatorService($http, $this->createMock(LoggerInterface::class));

        self::assertSame(['soil', 'water'], $service->searchKeywords('so', 10));
    }
}
