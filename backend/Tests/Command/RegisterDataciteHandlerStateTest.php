<?php

namespace App\Tests\Command;

use App\Entity\Dataset;
use App\Message\RegisterDataciteMessage;
use App\MessageHandler\RegisterDataciteHandler;
use App\Repository\DatasetRepository;
use App\Service\DataSetService;
use App\Service\MailService;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class RegisterDataciteHandlerStateTest extends TestCase
{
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
        $mail = $this->createMock(MailService::class);
        $mail->expects(self::never())->method('sendDataCiteFailureAlert');
        $handler = $this->getMockBuilder(RegisterDataciteHandler::class)
            ->setConstructorArgs([
                $repository,
                $this->createStub(DataSetService::class),
                $this->createStub(LoggerInterface::class),
                $this->createStub(HttpClientInterface::class),
                $mail,
            ])
            ->onlyMethods(['sendDatacite'])
            ->getMock();
        $handler->expects(self::once())->method('sendDatacite')->with($dataset);
        $handler(new RegisterDataciteMessage('10.1234/example', 7));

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
        $mail = $this->createMock(MailService::class);
        $mail->expects(self::once())->method('sendDataCiteFailureAlert')->with('10.1234/example', 'registration', 'registration failed');
        $handler = $this->getMockBuilder(RegisterDataciteHandler::class)
            ->setConstructorArgs([
                $repository,
                $this->createStub(DataSetService::class),
                $this->createStub(LoggerInterface::class),
                $this->createStub(HttpClientInterface::class),
                $mail,
            ])
            ->onlyMethods(['sendDatacite'])
            ->getMock();
        $handler->expects(self::once())->method('sendDatacite')->with($dataset)
            ->willThrowException(new \RuntimeException('registration failed'));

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
}
