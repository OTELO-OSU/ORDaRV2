<?php

namespace App\Command;

use App\Message\RegisterDataciteMessage;
use App\Repository\DatasetRepository;
use App\Service\DataSetService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsCommand(
    name: 'app:retry-datacite-registrations',
    description: 'Queue failed DataCite registrations for the worker.',
)]
class RetryDataciteRegistrationsCommand extends Command
{
    public function __construct(
        private readonly DatasetRepository $datasets,
        private readonly DataSetService $datasetService,
        private readonly MessageBusInterface $bus,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('doi', null, InputOption::VALUE_REQUIRED, 'Only retry the dataset with this DOI');
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Print the DataCite XML without queueing or sending');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $doi = $input->getOption('doi');
        if ($doi !== null && trim($doi) === '') {
            $io->error('--doi must not be empty.');
            return Command::FAILURE;
        }

        $dryRun = $input->getOption('dry-run');
        $rows = $this->datasets->findFailedDataciteRegistrations($doi);
        if ($rows === []) {
            $io->warning('No matching failed DataCite registrations found.');
            return $doi === null ? Command::SUCCESS : Command::FAILURE;
        }

        $failed = 0;
        foreach ($rows as $row) {
            $dataset = $this->datasets->find($row['dataset_id']);
            if ($dataset === null || $dataset->getDoi() === null || $dataset->getDoi() === '') {
                $io->error(sprintf('Dataset %s is missing or has no DOI.', $row['dataset_id']));
                ++$failed;
                continue;
            }

            try {
                if ($dryRun) {
                    $xml = $this->datasetService->generateXML($dataset)->asXML();
                    if ($xml === false) {
                        throw new \RuntimeException('Could not serialize DataCite XML.');
                    }
                    $io->writeln(sprintf('DataCite XML for %s:', $dataset->getDoi()));
                    $output->writeln($xml, OutputInterface::OUTPUT_RAW);
                } else {
                    $this->bus->dispatch(new RegisterDataciteMessage($dataset->getDoi()));
                    $io->writeln(sprintf('Queued %s', $dataset->getDoi()));
                }
            } catch (\Throwable $e) {
                ++$failed;
                $io->error(sprintf('%s: %s', $dataset->getDoi(), $e->getMessage()));
            }
        }

        if (!$dryRun) {
            $io->note('Queued registrations may still be retried automatically. Do not rerun until the worker has finished.');
        }

        return $failed > 0 ? Command::FAILURE : Command::SUCCESS;
    }
}
