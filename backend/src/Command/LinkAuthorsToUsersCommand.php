<?php

namespace App\Command;

use App\Entity\Dataset;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:link-authors-to-users',
    description: 'Parse metadata.auteur for all datasets and link matching users via dataset_user table',
)]
class LinkAuthorsToUsersCommand extends Command
{
    public function __construct(
        private EntityManagerInterface $entityManager
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Run without saving changes to the database')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $isDryRun = $input->getOption('dry-run');

        $io->title('Linking metadata authors to users');
        if ($isDryRun) {
            $io->warning('Running in DRY-RUN mode. No changes will be saved.');
        }

        try {
            $datasets = $this->entityManager->getRepository(Dataset::class)->findAll();
            $userRepository = $this->entityManager->getRepository(User::class);

            $linked = 0;
            $alreadyLinked = 0;
            $notFound = 0;
            $skipped = 0;

            $io->progressStart(count($datasets));

            foreach ($datasets as $dataset) {
                $authors = $dataset->getMetadata()['auteur'] ?? [];

                if (is_string($authors)) {
                    $authors = json_decode($authors, true) ?? [];
                }

                if (empty($authors) || !is_array($authors)) {
                    $skipped++;
                    $io->progressAdvance();
                    continue;
                }

                foreach ($authors as $author) {
                    $email = $author['email'] ?? null;
                    if (empty($email)) {
                        continue;
                    }

                    $user = $userRepository->findOneBy(['email' => $email]);
                    if ($user === null) {
                        $notFound++;
                        continue;
                    }

                    if ($dataset->getUsers()->contains($user)) {
                        $alreadyLinked++;
                        continue;
                    }

                    $dataset->addUser($user);
                    $linked++;
                }

                $io->progressAdvance();
            }

            $io->progressFinish();

            if (!$isDryRun) {
                $this->entityManager->flush();
            }

            $io->newLine();
            $io->success('Done!');
            $io->table(
                ['Metric', 'Count'],
                [
                    ['New links created', $linked],
                    ['Already linked (skipped)', $alreadyLinked],
                    ['Authors without matching user', $notFound],
                    ['Datasets without auteur metadata', $skipped],
                ]
            );

            if ($isDryRun) {
                $io->warning('This was a dry-run. Use without --dry-run to save changes.');
            }

            return Command::SUCCESS;

        } catch (\Exception $e) {
            $io->error('Command failed: ' . $e->getMessage());
            return Command::FAILURE;
        }
    }
}
