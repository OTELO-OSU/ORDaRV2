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
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\MessageBusInterface;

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
        $service = $this->createStub(DataSetService::class);
        $service->method('generateXML')->willReturn(new \SimpleXMLElement('<resource/>'));
        $mail = $this->createMock(MailService::class);
        $mail->expects(self::once())->method('sendDataCiteFailureAlert')
            ->with('10.1234/example', 'registration', 'DataCite responded 422: {"errors":["bad XML"]}');
        $handler = new RegisterDataciteHandler($repo, $service, $this->createStub(LoggerInterface::class), $this->dataciteClient(422, '{"errors":["bad XML"]}'), $mail);
        try {
            $handler(new RegisterDataciteMessage('10.1234/example'));
            self::fail('Expected DataCite request failure.');
        } catch (\RuntimeException $error) {
            self::assertSame('DataCite responded 422: {"errors":["bad XML"]}', $error->getMessage());
            self::assertSame($error->getMessage(), $dataset->getSyncState()['dataciteRegistration']['error']);
        }
    }

    public function testMinorUpdatePreservesResponseAndFailedState(): void
    {
        $dataset = (new Dataset())->setDoi('10.1234/example');
        $repo = $this->createMock(DatasetRepository::class);
        $repo->method('findOneBy')->willReturn($dataset);
        $repo->expects(self::once())->method('save')->with($dataset, true);
        $service = $this->createStub(DataSetService::class);
        $service->method('generateXML')->willReturn(new \SimpleXMLElement('<resource/>'));
        $em = $this->createStub(EntityManagerInterface::class);
        $mail = $this->createMock(MailService::class);
        $mail->expects(self::once())->method('sendDataCiteFailureAlert')
            ->with('10.1234/example', 'update', 'DataCite responded 422: {"errors":["bad XML"]}');
        $handler = new UpdateDataciteHandler($repo, $service, $this->createStub(LoggerInterface::class), $this->dataciteClient(422, '{"errors":["bad XML"]}'), $em, $mail);
        try {
            $handler(new UpdateDataciteMessage('10.1234/example', 1));
            self::fail('Expected DataCite request failure.');
        } catch (\RuntimeException $error) {
            self::assertSame('DataCite responded 422: {"errors":["bad XML"]}', $error->getMessage());
            self::assertSame($error->getMessage(), $dataset->getSyncState()['datacite']['error']);
        }
    }

    public function testMailFailureIsLoggedWithoutMaskingRegistrationError(): void
    {
        $dataset = (new Dataset())->setDoi('10.1234/example');
        $repo = $this->createMock(DatasetRepository::class);
        $repo->method('findOneBy')->willReturn($dataset);
        $repo->expects(self::once())->method('save')->with($dataset, true);
        $service = $this->createStub(DataSetService::class);
        $service->method('generateXML')->willReturn(new \SimpleXMLElement('<resource/>'));
        $mail = $this->createStub(MailService::class);
        $mail->method('sendDataCiteFailureAlert')->willThrowException(new \RuntimeException('mail unavailable'));
        $logger = $this->createStub(LoggerInterface::class);
        $logged = [];
        $logger->method('error')->willReturnCallback(static function (string $message) use (&$logged): void {
            $logged[] = $message;
        });
        $handler = new RegisterDataciteHandler($repo, $service, $logger, $this->dataciteClient(422, '{"errors":["bad XML"]}'), $mail);
        try {
            $handler(new RegisterDataciteMessage('10.1234/example'));
            self::fail('Expected DataCite request failure.');
        } catch (\RuntimeException $error) {
            self::assertSame('DataCite responded 422: {"errors":["bad XML"]}', $error->getMessage());
            self::assertSame('failed', $dataset->getSyncState()['dataciteRegistration']['status']);
            self::assertContains('Could not send DataCite failure alert for 10.1234/example', $logged);
        }
    }

    public function testSuccessfulUpdateDoesNotSendAlert(): void
    {
        $dataset = (new Dataset())->setDoi('10.1234/example');
        $repo = $this->createMock(DatasetRepository::class);
        $repo->method('findOneBy')->willReturn($dataset);
        $repo->expects(self::once())->method('save')->with($dataset, true);
        $service = $this->createStub(DataSetService::class);
        $service->method('generateXML')->willReturn(new \SimpleXMLElement('<resource/>'));
        $mail = $this->createMock(MailService::class);
        $mail->expects(self::never())->method('sendDataCiteFailureAlert');
        $handler = new UpdateDataciteHandler(
            $repo,
            $service,
            $this->createStub(LoggerInterface::class),
            $this->dataciteClient(200, '{}'),
            $this->createStub(EntityManagerInterface::class),
            $mail,
        );
        $handler(new UpdateDataciteMessage('10.1234/example', 1));
        self::assertSame('done', $dataset->getSyncState()['datacite']['status']);
    }

    public function testMissingDatasetNotifiesAdmin(): void
    {
        $repo = $this->createStub(DatasetRepository::class);
        $repo->method('findOneBy')->willReturn(null);
        $mail = $this->createMock(MailService::class);
        $mail->expects(self::once())->method('sendDataCiteFailureAlert')
            ->with('10.1234/missing', 'update', 'Dataset not found for DOI 10.1234/missing');
        $handler = new UpdateDataciteHandler(
            $repo,
            $this->createStub(DataSetService::class),
            $this->createStub(LoggerInterface::class),
            $this->dataciteClient(422, '{"errors":["bad XML"]}'),
            $this->createStub(EntityManagerInterface::class),
            $mail,
        );
        $this->expectExceptionMessage('Dataset not found for DOI 10.1234/missing');
        $handler(new UpdateDataciteMessage('10.1234/missing', 1));
    }

    public function testMajorUpdatePropagatesDataCiteResponse(): void
    {
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($this->createStub(DatasetRepository::class));
        $service = new DataSetService(
            $em,
            $this->dataciteClient(422, '{"errors":["bad XML"]}', '10.1234/new'),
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
        $old = (new Dataset())->setDoi('10.1234/old')->setMetadata([]);
        $new = (new Dataset())->setDoi('10.1234/new')->setMetadata([]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('DataCite responded 422 for 10.1234/new: {"errors":["bad XML"]}');
        $service->modifyDataciteVersion($old, $new);
    }

    public function testMajorUpdatePropagatesFailureForOldDoi(): void
    {
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($this->createStub(DatasetRepository::class));
        $client = $this->dataciteClient(422, '{"errors":["bad relation"]}', '10.1234/old');
        $service = new DataSetService(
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
        $old = (new Dataset())->setDoi('10.1234/old')->setMetadata([]);
        $new = (new Dataset())->setDoi('10.1234/new')->setMetadata([]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('DataCite responded 422 for 10.1234/old: {"errors":["bad relation"]}');
        $service->modifyDataciteVersion($old, $new);
    }

    private function dataciteClient(int $writeStatus, string $writeBody, ?string $failOnDoi = null): MockHttpClient
{
    $xmlBody = json_encode([
        'data' => ['attributes' => ['xml' => base64_encode('<resource/>')]],
    ]);

    return new MockHttpClient(
        static function (string $method, string $url) use ($xmlBody, $writeStatus, $writeBody, $failOnDoi): MockResponse {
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
