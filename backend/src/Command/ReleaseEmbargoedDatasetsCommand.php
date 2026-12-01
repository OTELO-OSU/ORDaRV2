<?php

namespace App\Command;

use App\Repository\DatasetRepository;
use App\Service\MailService;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:release-due-embargoes',
    description: 'Switch embargoed datasets to Open when their embargo date is today or already passed.',
)]
class ReleaseEmbargoedDatasetsCommand extends Command
{
    public function __construct(
        private readonly DatasetRepository $datasetRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly MailService $mailService,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $today = new DateTimeImmutable('today');
        $datasets = $this->datasetRepository->findEmbargoesDueUpTo($today);

        if ($datasets === []) {
            $io->success(sprintf('No embargoed datasets are due up to %s.', $today->format('Y-m-d')));
            return Command::SUCCESS;
        }

        $released = 0;
        foreach ($datasets as $dataset) {
            $metadata = $dataset->getMetadata();
            $metadata['accessType'] = 'Open';
            $dataset->setMetadata($metadata);
            $dataset->setUpdatedAt(new DateTimeImmutable());
            $this->mailService->sendEmbargoLiftedNotification($dataset);
            ++$released;
        }

        $this->entityManager->flush();

        $io->success(sprintf(
            'Released %d dataset(s) from embargo with due date up to %s.',
            $released,
            $today->format('Y-m-d')
        ));

        return Command::SUCCESS;
    }
}