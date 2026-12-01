<?php

namespace App\Command;

use App\Entity\Dataset;
use App\Service\DataSetService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:update-datacite',
    description: 'Update DataCite metadata and landing page URL for all non-draft datasets.',
)]
class UpdateDataciteCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly DataSetService $dataSetService,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('doi', null, InputOption::VALUE_REQUIRED, 'Only update this DOI');
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Only process the first N datasets');
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Print the JSON that would be sent to DataCite (xml decoded) without sending it');
        $this->addOption('remap-prefix', null, InputOption::VALUE_NONE, 'TEST ONLY: use DATACITE_PREFIX instead of the stored DOI prefix (see app:seed-test-datacite)');
        $this->addOption('merge-existing', null, InputOption::VALUE_NONE, 'Merge existing DataCite XML metadata with the generated XML (default: false)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $dryRun = (bool) $input->getOption('dry-run');
        $remap = (bool) $input->getOption('remap-prefix');
        $mergeExisting = (bool) $input->getOption('merge-existing');
        $prefix = (string) ($_ENV['DATACITE_PREFIX'] ?? '');
        if ($remap && (!str_contains((string) ($_ENV['DATACITE_URL'] ?? ''), 'test.datacite.org') || $prefix === '')) {
            $io->error('--remap-prefix is only allowed on the test DataCite with DATACITE_PREFIX set.');
            return Command::FAILURE;
        }

        $isTestApi = str_contains((string) ($_ENV['DATACITE_URL'] ?? ''), 'test.datacite.org');
        if ($isTestApi && !$remap) {
            $io->error('DATACITE_URL is the test DataCite: your real DOIs are not registered there. Use --remap-prefix after app:seed-test-datacite.');
            return Command::FAILURE;
        }

        $qb = $this->entityManager->getRepository(Dataset::class)->createQueryBuilder('d')
            ->where('d.version != :draft')
            ->andWhere('d.DOI IS NOT NULL')
            ->andWhere('d.DOI NOT LIKE :draftDoi')
            ->setParameter('draft', 'v0')
            ->setParameter('draftDoi', 'DRAFT-%')
            ->orderBy('d.id', 'ASC');
        if ($input->getOption('doi')) {
            $wanted = (string) $input->getOption('doi');
            if ($remap) {
                // Accept the test DOI too: match on the suffix, whatever the stored prefix.
                $qb->andWhere('d.DOI LIKE :doi')->setParameter('doi', '%/' . substr($wanted, (int) strpos($wanted, '/') + 1));
            } else {
                $qb->andWhere('d.DOI = :doi')->setParameter('doi', $wanted);
            }
        }

        $ok = 0;
        $failed = 0;

        if ($input->getOption('limit')) {
            $qb->setMaxResults((int) $input->getOption('limit'));
        }

        foreach ($qb->getQuery()->toIterable() as $dataset) {
            $doi = $dataset->getDoi();
            try {
                if ($remap) {
                    // In memory only: nothing is flushed by this command.
                    $dataset->setDoi($prefix . '/' . substr($doi, (int) strpos($doi, '/') + 1));
                    $doi = $dataset->getDoi();
                }
                $payload = $this->dataSetService->refreshDatacite($dataset, $dryRun, $mergeExisting);
                ++$ok;
                if ($dryRun) {
                    $display = $payload;
                    $display['data']['attributes']['xml'] = base64_decode($payload['data']['attributes']['xml']);
                    $io->writeln(sprintf('<info>DRY-RUN</info> %s', $doi));
                    $io->writeln(json_encode($display, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
                } else {
                    $io->writeln(sprintf('<info>OK</info>   %s', $doi));
                }
            } catch (\Throwable $e) {
                ++$failed;
                $io->writeln(sprintf('<error>FAIL</error> %s: %s', $doi, $e->getMessage()));
            }
        }

        if ($ok + $failed === 0) {
            $io->warning('No matching non-draft dataset found (--doi must be the DOI stored in the database).');
            return Command::SUCCESS;
        }

        $io->success(sprintf($dryRun ? '%d previewed (nothing sent), %d failed.' : '%d updated, %d failed.', $ok, $failed));

        return $failed > 0 ? Command::FAILURE : Command::SUCCESS;
    }
}
