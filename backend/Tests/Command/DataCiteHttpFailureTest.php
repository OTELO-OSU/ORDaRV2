<?php

namespace App\Tests\Command;

use App\Entity\Dataset;
use App\Entity\DatasetVersioning;
use App\Message\RegisterDataciteMessage;
use App\Message\UpdateDataciteMessage;
use App\MessageHandler\RegisterDataciteHandler;
use App\MessageHandler\UpdateDataciteHandler;
use App\Repository\CategoryRepository;
use App\Repository\DatasetRepository;
use App\Service\DataciteRegistrar;
use App\Service\DataSetService;
use App\Service\EmbeddingTokenService;
use App\Service\MailService;
use App\Service\OutBoxStatusUpdater;
use App\Service\SearchService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use FOS\ElasticaBundle\Finder\PaginatedFinderInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Handlers never send email: they record the failure in syncState and rethrow, so Messenger
 * retries and JobFailureSubscriber sends the notifications (see JobFailureSubscriberTest).
 *
 * DataCite is reached through DataciteRegistrar: a DOI that is not findable (404 or draft) is
 * published, one that is already findable is never overwritten by a registration.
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

    // ---------------------------------------------------------------- registration

    public function testRegistrationPreservesResponseAndFailedState(): void
    {
        $dataset = (new Dataset())->setDoi('10.1234/example');
        $repo = $this->datasetRepo($dataset);
        $repo->expects(self::once())->method('save')->with($dataset, true);
        $client = $this->dataciteClient(422, '{"errors":["bad XML"]}', unregistered: ['10.1234/example']);
        $handler = $this->registerHandler($repo, $client);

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
    public function testRegistrationPublishesMissingDoi(int $status): void
    {
        $dataset = (new Dataset())->setDoi('10.1234/example');
        $repo = $this->datasetRepo($dataset);
        $repo->expects(self::once())->method('save')->with($dataset, true);
        $requests = [];
        $client = $this->dataciteClient($status, '{}', requests: $requests, unregistered: ['10.1234/example']);

        $this->registerHandler($repo, $client)(new RegisterDataciteMessage('10.1234/example'));

        self::assertSame('done', $dataset->getSyncState()['datacite']['status']);
        $puts = $this->puts($requests);
        self::assertCount(1, $puts);
        self::assertStringEndsWith('/dois/10.1234/example', $puts[0][1]);
        self::assertStringContainsString('"event":"publish"', $puts[0][2]);
    }

    public static function successStatusProvider(): iterable
    {
        yield 'created' => [201];
        yield 'accepted as an update' => [200];
    }

    public function testRegistrationPublishesADraft(): void
    {
        // A PUT without "event" leaves a draft, which is not visible: it must be published
        $dataset = (new Dataset())->setDoi('10.1234/example');
        $requests = [];
        $client = $this->dataciteClient(200, '{}', requests: $requests, state: 'draft');

        $this->registerHandler($this->datasetRepo($dataset), $client)(new RegisterDataciteMessage('10.1234/example'));

        self::assertCount(1, $this->puts($requests));
    }

    public function testRegistrationNeverOverwritesAFindableDoi(): void
    {
        // e.g. an update job published it first, or an earlier attempt succeeded but its answer was lost
        $dataset = (new Dataset())->setDoi('10.1234/example');
        $repo = $this->datasetRepo($dataset);
        $repo->expects(self::once())->method('save')->with($dataset, true);
        $requests = [];
        $client = $this->dataciteClient(200, '{}', requests: $requests);

        $this->registerHandler($repo, $client)(new RegisterDataciteMessage('10.1234/example'));

        self::assertSame([], $this->puts($requests));
        self::assertSame('done', $dataset->getSyncState()['datacite']['status']);
    }

    public function testRegistrationOfAnOldVersionUsesTheVersioningTable(): void
    {
        $repo = $this->createMock(DatasetRepository::class);
        $repo->method('findOneBy')->willReturn(null);
        $repo->expects(self::never())->method('save'); // old versions have no syncState
        $requests = [];
        $client = $this->dataciteClient(201, '{}', requests: $requests, unregistered: ['10.1234/old']);
        $handler = new RegisterDataciteHandler(
            $repo,
            $this->xmlService(),
            $this->createStub(LoggerInterface::class),
            $this->registrar($client),
            $this->entityManagerWithVersion('10.1234/old'),
        );

        $handler(new RegisterDataciteMessage('10.1234/old'));

        $puts = $this->puts($requests);
        self::assertCount(1, $puts);
        self::assertStringEndsWith('/dois/10.1234/old', $puts[0][1]);
    }

    public function testRegistrationLogsAndRethrows(): void
    {
        $dataset = (new Dataset())->setDoi('10.1234/example');
        $messages = [];
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('error')->willReturnCallback(
            static function (string|\Stringable $message) use (&$messages): void {
                $messages[] = (string) $message;
            }
        );
        $client = $this->dataciteClient(422, '{"errors":["bad XML"]}', unregistered: ['10.1234/example']);
        $handler = $this->registerHandler($this->datasetRepo($dataset), $client, $logger);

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

    // ---------------------------------------------------------------- minor updates

    public function testMinorUpdatePreservesResponseAndFailedState(): void
    {
        $dataset = (new Dataset())->setDoi('10.1234/example');
        $repo = $this->datasetRepo($dataset);
        $repo->expects(self::once())->method('save')->with($dataset, true);
        $handler = $this->updateHandler($repo, $this->dataciteClient(422, '{"errors":["bad XML"]}'));

        try {
            $handler(new UpdateDataciteMessage('10.1234/example', 1));
            self::fail('Expected DataCite request failure.');
        } catch (\RuntimeException $error) {
            self::assertSame('DataCite responded 422: {"errors":["bad XML"]}', $error->getMessage());
            self::assertSame('failed', $dataset->getSyncState()['datacite']['status']);
            self::assertSame($error->getMessage(), $dataset->getSyncState()['datacite']['error']);
        }
    }

    public function testMinorUpdateRegistersADoiThatWasNeverRegistered(): void
    {
        $dataset = (new Dataset())->setDoi('10.1234/example');
        $repo = $this->datasetRepo($dataset);
        $repo->expects(self::once())->method('save')->with($dataset, true);
        $requests = [];
        $client = $this->dataciteClient(201, '{}', requests: $requests, unregistered: ['10.1234/example']);

        $this->updateHandler($repo, $client)(new UpdateDataciteMessage('10.1234/example', 1));

        $puts = $this->puts($requests);
        self::assertCount(1, $puts);
        self::assertStringContainsString('"event":"publish"', $puts[0][2]);
        self::assertSame('done', $dataset->getSyncState()['datacite']['status']);
    }

    public function testSuccessfulUpdateRecordsDone(): void
    {
        $dataset = (new Dataset())->setDoi('10.1234/example');
        $repo = $this->datasetRepo($dataset);
        $repo->expects(self::once())->method('save')->with($dataset, true);

        $this->updateHandler($repo, $this->dataciteClient(200, '{}'))(new UpdateDataciteMessage('10.1234/example', 1));

        self::assertSame('done', $dataset->getSyncState()['datacite']['status']);
    }

    public function testNetworkFailureIsRethrownSoMessengerRetries(): void
    {
        $dataset = (new Dataset())->setDoi('10.1234/example');
        $client = new MockHttpClient(static function (): MockResponse {
            throw new \Symfony\Component\HttpClient\Exception\TransportException('Could not resolve host');
        });

        $this->expectException(\Throwable::class);
        $this->expectExceptionMessage('Could not resolve host');
        $this->updateHandler($this->datasetRepo($dataset), $client)(new UpdateDataciteMessage('10.1234/example', 1));
    }

    public function testMissingDatasetIsRethrownForRetry(): void
    {
        $repo = $this->createMock(DatasetRepository::class);
        $repo->method('findOneBy')->willReturn(null);
        $repo->expects(self::never())->method('save');

        $this->expectExceptionMessage('Dataset not found for DOI 10.1234/missing');
        $this->updateHandler($repo, $this->dataciteClient(422, '{}'))(new UpdateDataciteMessage('10.1234/missing', 1));
    }

    // ---------------------------------------------------------------- major updates

    public function testFailedMajorUpdateKeepsWhatIsNeededToRebuildIt(): void
    {
        // app:datacite:retry-failed rebuilds the message from these two values
        $dataset = (new Dataset())->setDoi('10.1234/new');
        $service = $this->createStub(DataSetService::class);
        $service->method('modifyDataciteVersion')->willThrowException(new \RuntimeException('boom'));
        $client = $this->dataciteClient(200, '{}');
        $handler = new UpdateDataciteHandler(
            $this->datasetRepo($dataset),
            $service,
            $this->createStub(LoggerInterface::class),
            $client,
            $this->entityManagerWithVersion('10.1234/old'),
            $this->registrar($client),
        );

        try {
            $handler(new UpdateDataciteMessage('10.1234/new', 1, '10.1234/old', true));
            self::fail('Expected the update to fail.');
        } catch (\RuntimeException) {
            $state = $dataset->getSyncState()['datacite'];
            self::assertSame('failed', $state['status']);
            self::assertSame('10.1234/old', $state['linkedDoi']);
            self::assertTrue($state['isMajorVersion']);
        }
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

    public function testMajorUpdateRegistersAnUnregisteredOldVersionBeforeLinkingIt(): void
    {
        // Version 1 failed to register, then the user published version 2
        $requests = [];
        $client = $this->dataciteClient(200, '{}', requests: $requests, unregistered: ['10.1234/old']);
        $service = $this->realService($client, stubXml: true);
        $old = (new DatasetVersioning())->setDOI('10.1234/old')->setMetadata([]);
        $new = (new Dataset())->setDoi('10.1234/new')->setMetadata([]);

        $service->modifyDataciteVersion($old, $new);

        // The very first write must be the registration of the old DOI, before any link is added
        $puts = $this->puts($requests);
        self::assertStringEndsWith('/10.1234/old', $puts[0][1]);
        self::assertStringContainsString('"event":"publish"', $puts[0][2]);
    }

    // ---------------------------------------------------------------- helpers

    /** @return \PHPUnit\Framework\MockObject\MockObject&DatasetRepository */
    private function datasetRepo(?Dataset $dataset)
    {
        $repo = $this->createMock(DatasetRepository::class);
        $repo->method('findOneBy')->willReturn($dataset);

        return $repo;
    }

    private function registerHandler(DatasetRepository $repo, MockHttpClient $client, ?LoggerInterface $logger = null): RegisterDataciteHandler
    {
        $logger ??= $this->createStub(LoggerInterface::class);

        return new RegisterDataciteHandler($repo, $this->xmlService(), $logger, $this->registrar($client, $logger), $this->createStub(EntityManagerInterface::class));
    }

    private function updateHandler(DatasetRepository $repo, MockHttpClient $client): UpdateDataciteHandler
    {
        return new UpdateDataciteHandler(
            $repo,
            $this->xmlService(),
            $this->createStub(LoggerInterface::class),
            $client,
            $this->createStub(EntityManagerInterface::class),
            $this->registrar($client),
        );
    }

    private function registrar(MockHttpClient $client, ?LoggerInterface $logger = null): DataciteRegistrar
    {
        return new DataciteRegistrar($client, $logger ?? $this->createStub(LoggerInterface::class));
    }

    private function entityManagerWithVersion(string $doi): EntityManagerInterface
    {
        $versions = $this->createStub(EntityRepository::class);
        $versions->method('findOneBy')->willReturn((new DatasetVersioning())->setDOI($doi));
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($versions);

        return $em;
    }

    private function xmlService(): DataSetService
    {
        $service = $this->createStub(DataSetService::class);
        $service->method('generateXML')->willReturn(new \SimpleXMLElement('<resource/>'));

        return $service;
    }

    private function realService(MockHttpClient $client, bool $stubXml = false): DataSetService
    {
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($this->createStub(DatasetRepository::class));

        $args = [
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
            $this->registrar($client), // last constructor argument of DataSetService
        ];

        if (!$stubXml) {
            return new DataSetService(...$args);
        }

        // Real class, but generateXML() is stubbed: an empty entity would not pass its validation
        $service = $this->getMockBuilder(DataSetService::class)
            ->setConstructorArgs($args)
            ->onlyMethods(['generateXML'])
            ->getMock();
        $service->method('generateXML')->willReturn(new \SimpleXMLElement('<resource/>'));

        return $service;
    }

    /** @return list<array{0: string, 1: string, 2: string}> the PUT requests, as [method, url, body] */
    private function puts(array $requests): array
    {
        return array_values(array_filter($requests, static fn (array $r) => $r[0] === 'PUT'));
    }

    /**
     * Fake DataCite.
     *
     * @param array<int, array{0: string, 1: string, 2: string}> $requests filled with [method, url, body] of every request
     * @param list<string> $unregistered DOIs answered with a 404 until a successful PUT creates them
     * @param string $state "state" returned for the other DOIs (findable, draft...)
     */
    private function dataciteClient(int $writeStatus, string $writeBody, ?string $failOnDoi = null, array &$requests = [], array $unregistered = [], string $state = 'findable'): MockHttpClient
    {
        $body = json_encode(['data' => ['attributes' => ['xml' => base64_encode('<resource/>'), 'state' => $state]]]);
        $created = [];

        return new MockHttpClient(
            static function (string $method, string $url, array $options) use ($body, $writeStatus, $writeBody, $failOnDoi, $unregistered, &$requests, &$created): MockResponse {
                $requests[] = [$method, $url, (string) ($options['body'] ?? '')];
                $plainUrl = urldecode($url);

                if ($method === 'GET') {
                    foreach ($unregistered as $doi) {
                        if (str_contains($plainUrl, $doi) && !isset($created[$plainUrl])) {
                            return new MockResponse('{}', ['http_code' => 404]);
                        }
                    }

                    return new MockResponse($body, ['http_code' => 200]);
                }

                if ($failOnDoi === null || str_contains($plainUrl, $failOnDoi)) {
                    if ($writeStatus < 300) {
                        $created[$plainUrl] = true;
                    }

                    return new MockResponse($writeBody, ['http_code' => $writeStatus]);
                }

                return new MockResponse('{}', ['http_code' => 200]);
            }
        );
    }
}
