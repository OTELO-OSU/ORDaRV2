<?php

namespace App\Command;

use App\Message\RegisterDataciteMessage;
use App\Message\UpdateDataciteMessage;
use App\Repository\DatasetRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsCommand(
    name: 'app:datacite:retry-failed',
    description: 'Re-queues DataCite jobs that syncState shows as failed (or queued but never run) and that nothing is retrying any more.'
)]
final class RetryFailedDataciteCommand extends Command
{
    public function __construct(
        private DatasetRepository $datasetRepository,
        private MessageBusInterface $bus,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only list what would be re-queued')
            ->addOption('stale-after', null, InputOption::VALUE_REQUIRED, 'Minutes without any attempt before a job counts as lost (retries run hourly)', '120')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Re-queue at most N jobs');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dryRun = (bool) $input->getOption('dry-run');
        $limit = $input->getOption('limit') !== null ? (int) $input->getOption('limit') : null;
        $threshold = new \DateTimeImmutable('-'.max(0, (int) $input->getOption('stale-after')).' minutes');

        $rows = $this->datasetRepository->createQueryBuilder('d')
            ->select('d.DOI', 'd.syncState')
            ->where('d.DOI IS NOT NULL')
            ->andWhere("UPPER(d.DOI) NOT LIKE 'DRAFT-%'")
            ->getQuery()
            ->getScalarResult();

        $queued = $retrying = 0;
        foreach ($rows as $row) {
            if ($limit !== null && $queued >= $limit) {
                $io->note("Limit of $limit reached, stopping.");
                break;
            }

            $doi = $row['DOI'];
            $state = is_string($row['syncState']) ? (json_decode($row['syncState'], true) ?: []) : (array) $row['syncState'];

            $registration = $state['dataciteRegistration'] ?? null;
            $datacite = $state['datacite'] ?? null;
            if ($this->isStuck($registration)) {
                // A DOI that was never registered comes first: an update would fail with a 404
                [$operation, $entry] = ['register', $registration];
            } elseif ($this->isStuck($datacite)) {
                $operation = ($datacite['operation'] ?? 'register') === 'update' ? 'update' : 'register';
                $entry = $datacite;
            } else {
                continue;
            }

            if (new \DateTimeImmutable($entry['updatedAt']) > $threshold) {
                // Each retry attempt refreshes updatedAt, so Messenger is still working on it
                ++$retrying;
                continue;
            }

            if ($dryRun) {
                $io->text("$doi: $operation would be re-queued (last state: {$entry['status']})");
                ++$queued;
                continue;
            }

            // Mark as queued first, so running the command twice does not queue the job twice.
            // The handler then sets 'done' on success or 'failed' on error, as usual.
            $this->markQueued($doi, $operation);
            $this->bus->dispatch($operation === 'update'
                // outboxId 0: not coming from the outbox. Check that OutBoxStatusUpdater tolerates it.
                ? new UpdateDataciteMessage($doi, 0, $entry['linkedDoi'] ?? null, (bool) ($entry['isMajorVersion'] ?? false))
                : new RegisterDataciteMessage($doi)
            );
            $io->text("$doi: $operation re-queued");
            ++$queued;
        }

        $io->success(sprintf('%s: %d job(s), %d still being retried by Messenger.', $dryRun ? 'Dry run' : 'Done', $queued, $retrying));

        return Command::SUCCESS;
    }

    /** Failed, or queued by this command, with a known date: pending without a date has simply never run. */
    private function isStuck(mixed $entry): bool
    {
        return is_array($entry)
            && in_array($entry['status'] ?? null, ['failed', 'pending'], true)
            && !empty($entry['updatedAt']);
    }

    private function markQueued(string $doi, string $operation): void
    {
        $dataset = $this->datasetRepository->findOneBy(['DOI' => $doi]);
        if ($dataset === null) {
            return;
        }

        $queued = ['status' => 'pending', 'updatedAt' => (new \DateTime())->format('c'), 'error' => null, 'operation' => $operation];
        $state = $dataset->getSyncState();
        $state['datacite'] = array_merge($state['datacite'] ?? [], $queued);
        if ($operation === 'register') {
            $state['dataciteRegistration'] = array_merge($state['dataciteRegistration'] ?? [], $queued);
        }
        $dataset->setSyncState($state);
        $this->datasetRepository->save($dataset, true);
    }
}