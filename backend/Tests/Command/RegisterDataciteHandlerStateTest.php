<?php

namespace App\Tests\Command;

use App\Entity\Dataset;
use App\Message\RegisterDataciteMessage;
use App\MessageHandler\RegisterDataciteHandler;
use App\Repository\DatasetRepository;
use App\Service\DataciteRegistrar;
use App\Service\DataSetService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class RegisterDataciteHandlerStateTest extends TestCase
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

    public function testSuccessfulRegistrationClearsPreviousFailure(): void
    {
        $dataset = (new Dataset())->setDoi('10.1234/example');
        $dataset->setSyncState([
            'dataciteRegistration' => ['status' => 'failed', 'error' => 'previous failure'],
            'mail' => ['status' => 'done'],
        ]);
        $repository = $this->createMock(DatasetRepository::class);
        $repository->method('findOneBy')->willReturn($dataset);
        $repository->expects(self::once())->method('save')->with($dataset, true);

        $requests = [];
        $service = $this->createStub(DataSetService::class);
        $service->method('generateXML')->willReturn(new \SimpleXMLElement('<resource/>'));
        $handler = $this->handler($repository, $service, $this->notRegisteredYet(201, $requests));

        $handler(new RegisterDataciteMessage('10.1234/example', 7));

        // GET (not findable) then PUT (publish)
        self::assertSame(['GET', 'PUT'], $requests);

        $state = $dataset->getSyncState();
        self::assertSame('done', $state['dataciteRegistration']['status']);
        self::assertNull($state['dataciteRegistration']['error']);
        self::assertSame($state['datacite'], $state['dataciteRegistration']);
        self::assertSame(['status' => 'done'], $state['mail']);
    }

    public function testRegistrationFailureKeepsItsOwnState(): void
    {
        $dataset = (new Dataset())->setDoi('10.1234/example');
        $repository = $this->createMock(DatasetRepository::class);
        $repository->method('findOneBy')->with(['DOI' => '10.1234/example'])->willReturn($dataset);
        $repository->expects(self::once())->method('save')->with($dataset, true);

        $requests = [];
        $service = $this->createStub(DataSetService::class);
        $service->method('generateXML')->willThrowException(new \RuntimeException('registration failed'));
        $handler = $this->handler($repository, $service, $this->notRegisteredYet(201, $requests));

        try {
            $handler(new RegisterDataciteMessage('10.1234/example', 7));
            self::fail('Expected registration to fail.');
        } catch (\RuntimeException $exception) {
            self::assertSame('registration failed', $exception->getMessage());
            $state = $dataset->getSyncState();
            self::assertSame('failed', $state['dataciteRegistration']['status']);
            self::assertSame('register', $state['dataciteRegistration']['operation']);
            self::assertSame('registration failed', $state['dataciteRegistration']['error']);
            self::assertSame($state['datacite'], $state['dataciteRegistration']);
        }
    }

    private function handler(DatasetRepository $repository, DataSetService $service, MockHttpClient $client): RegisterDataciteHandler
    {
        $logger = $this->createStub(LoggerInterface::class);

        return new RegisterDataciteHandler(
            $repository,
            $service,
            $logger,
            new DataciteRegistrar($client, $logger),
            $this->createStub(EntityManagerInterface::class),
        );
    }

    /**
     * Fake DataCite where the DOI does not exist yet: GET answers 404, a PUT answers $putStatus.
     *
     * @param list<string> $requests filled with the HTTP method of each request
     */
    private function notRegisteredYet(int $putStatus, array &$requests): MockHttpClient
    {
        return new MockHttpClient(static function (string $method) use ($putStatus, &$requests): MockResponse {
            $requests[] = $method;

            return $method === 'GET'
                ? new MockResponse('{}', ['http_code' => 404])
                : new MockResponse('{}', ['http_code' => $putStatus]);
        });
    }
}
