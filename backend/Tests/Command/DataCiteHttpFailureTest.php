<?php

namespace App\Tests\Command;

use App\Entity\Dataset;
use App\Message\RegisterDataciteMessage;
use App\Message\UpdateDataciteMessage;
use App\MessageHandler\RegisterDataciteHandler;
use App\MessageHandler\UpdateDataciteHandler;
use App\Repository\CategoryRepository;
use App\Repository\DatasetRepository;
use App\Service\DataSetService;
use App\Service\EmbeddingTokenService;
use App\Service\MailService;
use App\Service\OutBoxStatusUpdater;
use App\Service\SearchService;
use Doctrine\ORM\EntityManagerInterface;
use FOS\ElasticaBundle\Finder\PaginatedFinderInterface;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Handlers no longer send any email: they record the failure in syncState and
 * rethrow, so Messenger retries and JobFailureSubscriber sends the notifications
 * (see JobFailureSubscriberTest).
 *
 * The handlers' constructors no longer take MailService: remove that argument from
 * RegisterDataciteHandler and UpdateDataciteHandler.
 */
class DataCiteHttpFailureTest extends TestCase
{
    private array $originalEnv;

    protected function setUp(): void
    {
        $this->originalEnv = $_ENV;
        $_ENV['DATACITE_URL'] = 'https://example.test/';
        $_ENV['FRONTEND_LINK'] = 'https://frontend.test';
        $_ENV['AUTH_CONFIG_DATACITE'] = 'user:password';
    }

    protected function tearDown(): void
    {
        $_ENV = $this->originalEnv;
    }

    public function testRegistrationPreservesResponseAndFailedState(): void
    {
        $dataset = (new Dataset())->setDoi('10.1234/example');
        $repo = $this->createMock(DatasetRepository::class);
        $repo->method('findOneBy')->willReturn($dataset);
        $repo->expects(self::once())->method('save')->with($dataset, true);
        $handler = new RegisterDataciteHandler($repo, $this->xmlService(), $this->createStub(LoggerInterface::class), $this->dataciteClient(422, '{"errors":["bad XML"]}'));
        try {
            $handler(new RegisterDataciteMessage('10.1234/example'));
            self::fail('Expected DataCite request failure.');
        } catch (\RuntimeException $error) {
            self::assertSame('DataCite responded 422: {"errors":["bad XML"]}', $error->getMessage());
            self::assertSame('failed', $dataset->getSyncState()['dataciteRegistration']['status']);
            self::assertSame($error->getMessage(), $dataset->getSyncState()['dataciteRegistration']['error']);
        }
    }

    #[DataProvider('successStatusProvider')]
    public function testRegistrationIsRetrySafe(int $status): void
    {
        // A retry after a lost answer hits an existing DOI: PUT must succeed with 200 as well as 201.
        $dataset = (new Dataset())->setDoi('10.1234/example');
        $repo = $this->createMock(DatasetRepository::class);
        $repo->method('findOneBy')->willReturn($dataset);
        $repo->expects(self::once())->method('save')->with($dataset, true);
        $requests = [];
        $handler = new RegisterDataciteHandler($repo, $this->xmlService(), $this->createStub(LoggerInterface::class), $this->dataciteClient($status, '{}', null, $requests));

        $handler(new RegisterDataciteMessage('10.1234/example'));

        self::assertSame('done', $dataset->getSyncState()['datacite']['status']);
        self::assertSame('PUT', $requests[0][0]);
        self::assertStringEndsWith('/dois/10.1234/example', $requests[0][1]);
    }

    public static function successStatusProvider(): iterable
    {
        yield 'created' => [201];
        yield 'already existed, updated' => [200];
    }

    public function testMinorUpdatePreservesResponseAndFailedState(): void
    {
        $dataset = (new Dataset())->setDoi('10.1234/example');
        $repo = $this->createMock(DatasetRepository::class);
        $repo->method('findOneBy')->willReturn($dataset);
        $repo->expects(self::once())->method('save')->with($dataset, true);
        $handler = new UpdateDataciteHandler($repo, $this->xmlService(), $this->createStub(LoggerInterface::class), $this->dataciteClient(422, '{"errors":["bad XML"]}'), $this->createStub(EntityManagerInterface::class));
        try {
            $handler(new UpdateDataciteMessage('10.1234/example', 1));
            self::fail('Expected DataCite request failure.');
        } catch (\RuntimeException $error) {
            self::assertSame('DataCite responded 422: {"errors":["bad XML"]}', $error->getMessage());
            self::assertSame('failed', $dataset->getSyncState()['datacite']['status']);
            self::assertSame($error->getMessage(), $dataset->getSyncState()['datacite']['error']);
        }
    }

    public function testNetworkFailureIsRethrownSoMessengerRetries(): void
    {
        $dataset = (new Dataset())->setDoi('10.1234/example');
        $repo = $this->createMock(DatasetRepository::class);
        $repo->method('findOneBy')->willReturn($dataset);
        $client = new MockHttpClient(static function (): MockResponse {
            throw new \Symfony\Component\HttpClient\Exception\TransportException('Could not resolve host');
        });
        $handler = new UpdateDataciteHandler($repo, $this->xmlService(), $this->createStub(LoggerInterface::class), $client, $this->createStub(EntityManagerInterface::class));

        $this->expectException(\Throwable::class);
        $this->expectExceptionMessage('Could not resolve host');
        $handler(new UpdateDataciteMessage('10.1234/example', 1));
    }

    public function testRegistrationLogsAndRethrowsWithoutMailService(): void
    {
        $dataset = (new Dataset())->setDoi('10.1234/example');
        $repo = $this->createMock(DatasetRepository::class);
        $repo->method('findOneBy')->willReturn($dataset);

        $messages = [];
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('error')->willReturnCallback(
            static function (string|\Stringable $message) use (&$messages): void {
                $messages[] = (string) $message;
            }
        );

        $handler = new RegisterDataciteHandler(
            $repo,
            $this->xmlService(),
            $logger,
            $this->dataciteClient(422, '{"errors":["bad XML"]}'),
        );

        try {
            $handler(new RegisterDataciteMessage('10.1234/example'));
            self::fail('Expected registration to fail.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('422', $e->getMessage());
            self::assertNotEmpty(
                array_filter($messages, static fn (string $m) => str_contains($m, 'DataCite registration failed for 10.1234/example')),
                'Handler did not log the registration failure. Logged: ' . implode(' | ', $messages)
            );
        }
    }

    public function testSuccessfulUpdateRecordsDone(): void
    {
        $dataset = (new Dataset())->setDoi('10.1234/example');
        $repo = $this->createMock(DatasetRepository::class);
        $repo->method('findOneBy')->willReturn($dataset);
        $repo->expects(self::once())->method('save')->with($dataset, true);
        $handler = new UpdateDataciteHandler($repo, $this->xmlService(), $this->createStub(LoggerInterface::class), $this->dataciteClient(200, '{}'), $this->createStub(EntityManagerInterface::class));
        $handler(new UpdateDataciteMessage('10.1234/example', 1));
        self::assertSame('done', $dataset->getSyncState()['datacite']['status']);
    }

    public function testMissingDatasetIsRethrownForRetry(): void
    {
        $repo = $this->createMock(DatasetRepository::class);
        $repo->method('findOneBy')->willReturn(null);
        $repo->expects(self::never())->method('save');
        $handler = new UpdateDataciteHandler(
            $repo,
            $this->createStub(DataSetService::class),
            $this->createStub(LoggerInterface::class),
            $this->dataciteClient(422, '{"errors":["bad XML"]}'),
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(MailService::class),
        );
        $this->expectExceptionMessage('Dataset not found for DOI 10.1234/missing');
        $handler(new UpdateDataciteMessage('10.1234/missing', 1));
    }

    public function testMajorUpdatePropagatesDataCiteResponse(): void
    {
        $service = $this->realService($this->dataciteClient(422, '{"errors":["bad XML"]}', '10.1234/new'));
        $old = (new Dataset())->setDoi('10.1234/old')->setMetadata([]);
        $new = (new Dataset())->setDoi('10.1234/new')->setMetadata([]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('DataCite responded 422 for 10.1234/new: {"errors":["bad XML"]}');
        $service->modifyDataciteVersion($old, $new);
    }

    public function testMajorUpdatePropagatesFailureForOldDoi(): void
    {
        $service = $this->realService($this->dataciteClient(422, '{"errors":["bad relation"]}', '10.1234/old'));
        $old = (new Dataset())->setDoi('10.1234/old')->setMetadata([]);
        $new = (new Dataset())->setDoi('10.1234/new')->setMetadata([]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('DataCite responded 422 for 10.1234/old: {"errors":["bad relation"]}');
        $service->modifyDataciteVersion($old, $new);
    }

    private function xmlService(): DataSetService
    {
        $service = $this->createStub(DataSetService::class);
        $service->method('generateXML')->willReturn(new \SimpleXMLElement('<resource/>'));

        return $service;
    }

    private function realService(MockHttpClient $client): DataSetService
    {
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($this->createStub(DatasetRepository::class));

        return new DataSetService(
            $em,
            $client,
            $this->createStub(LoggerInterface::class),
            $this->createStub(CategoryRepository::class),
            $this->createStub(PaginatedFinderInterface::class),
            $this->createStub(MailService::class),
            $this->createStub(SearchService::class),
            $this->createStub(EmbeddingTokenService::class),
            $this->createStub(MessageBusInterface::class),
            $this->createStub(OutBoxStatusUpdater::class),
            $this->createStub(\Elastica\Client::class),
        );
    }

    /** @param array<int, array{0: string, 1: string}> $requests filled with [method, url] of each request */
    private function dataciteClient(int $writeStatus, string $writeBody, ?string $failOnDoi = null, array &$requests = []): MockHttpClient
    {
        $xmlBody = json_encode([
            'data' => ['attributes' => ['xml' => base64_encode('<resource/>')]],
        ]);

        return new MockHttpClient(
            static function (string $method, string $url) use ($xmlBody, $writeStatus, $writeBody, $failOnDoi, &$requests): MockResponse {
                $requests[] = [$method, $url];
                if ($method === 'GET') {
                    return new MockResponse($xmlBody, ['http_code' => 200]);
                }
                if ($failOnDoi === null || str_contains(urldecode($url), $failOnDoi)) {
                    return new MockResponse($writeBody, ['http_code' => $writeStatus]);
                }
                return new MockResponse('{}', ['http_code' => 200]);
            }
        );
    }
}