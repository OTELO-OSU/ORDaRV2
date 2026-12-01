<?php

namespace App\Tests\Command;

use App\Command\RetryDataciteRegistrationsCommand;
use App\Entity\Dataset;
use App\Message\RegisterDataciteMessage;
use App\Repository\DatasetRepository;
use App\Service\DataSetService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

class RetryDataciteRegistrationsCommandTest extends TestCase
{
    public function testDryRunPrintsExactXmlWithoutDispatch(): void
    {
        $dataset = (new Dataset())->setDoi('10.1234/example');
        $repository = $this->createMock(DatasetRepository::class);
        $repository->expects(self::once())->method('findFailedDataciteRegistrations')
            ->with('10.1234/example')->willReturn([['dataset_id' => 1]]);
        $repository->method('find')->with(1)->willReturn($dataset);
        $service = $this->createMock(DataSetService::class);
        $xml = new \SimpleXMLElement('<resource><title>Example &amp; test</title></resource>');
        $service->expects(self::once())->method('generateXML')->with($dataset)->willReturn($xml);
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');

        $tester = new CommandTester(new RetryDataciteRegistrationsCommand($repository, $service, $bus));
        self::assertSame(Command::SUCCESS, $tester->execute(['--doi' => '10.1234/example', '--dry-run' => true]));
        self::assertStringContainsString($xml->asXML(), $tester->getDisplay());
    }

    public function testQueuesEachRegistrationWithoutAnOutboxRecord(): void
    {
        $repository = $this->createMock(DatasetRepository::class);
        $repository->expects(self::once())->method('findFailedDataciteRegistrations')->with(null)->willReturn([
            ['dataset_id' => 1],
            ['dataset_id' => 2],
        ]);
        $repository->method('find')->willReturnMap([
            [1, null, null, (new Dataset())->setDoi('10.1234/one')],
            [2, null, null, (new Dataset())->setDoi('10.1234/two')],
        ]);
        $service = $this->createMock(DataSetService::class);
        $service->expects(self::never())->method('generateXML');
        $bus = $this->createMock(MessageBusInterface::class);
        $messages = [];
        $bus->expects(self::exactly(2))->method('dispatch')->willReturnCallback(
            static function (object $message) use (&$messages): Envelope {
                $messages[] = $message;
                return new Envelope($message);
            }
        );

        $tester = new CommandTester(new RetryDataciteRegistrationsCommand($repository, $service, $bus));
        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertInstanceOf(RegisterDataciteMessage::class, $messages[0]);
        self::assertSame(['10.1234/one', null], [$messages[0]->doi, $messages[0]->outboxId]);
        self::assertSame(['10.1234/two', null], [$messages[1]->doi, $messages[1]->outboxId]);
    }

    public function testErrorsAreReportedAndOtherRegistrationsContinue(): void
    {
        $repository = $this->createStub(DatasetRepository::class);
        $repository->method('findFailedDataciteRegistrations')->willReturn([
            ['dataset_id' => 1],
            ['dataset_id' => 2],
        ]);
        $repository->method('find')->willReturnMap([
            [1, null, null, (new Dataset())->setDoi('10.1234/one')],
            [2, null, null, (new Dataset())->setDoi('10.1234/two')],
        ]);
        $service = $this->createStub(DataSetService::class);
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::exactly(2))->method('dispatch')->willReturnCallback(
            static function (RegisterDataciteMessage $message): Envelope {
                if ($message->doi === '10.1234/one') {
                    throw new \RuntimeException('queue unavailable');
                }
                return new Envelope($message);
            }
        );
        $tester = new CommandTester(new RetryDataciteRegistrationsCommand($repository, $service, $bus));
        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('queue unavailable', $tester->getDisplay());
        self::assertStringContainsString('Queued 10.1234/two', $tester->getDisplay());
    }

    public function testMissingOrEmptyDoiIsReported(): void
    {
        $repository = $this->createMock(DatasetRepository::class);
        $repository->expects(self::once())->method('findFailedDataciteRegistrations')
            ->with('10.1234/missing')->willReturn([]);
        $tester = new CommandTester(new RetryDataciteRegistrationsCommand(
            $repository,
            $this->createStub(DataSetService::class),
            $this->createStub(MessageBusInterface::class),
        ));
        self::assertSame(Command::FAILURE, $tester->execute(['--doi' => '']));
        self::assertSame(Command::FAILURE, $tester->execute(['--doi' => '10.1234/missing']));
    }
}
