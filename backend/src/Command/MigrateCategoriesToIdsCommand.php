<?php

namespace App\Command;

use App\Entity\Category;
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
    name: 'app:migrate-categories-to-ids',
    description: 'Migrate metadata.category from names to IDs in datasets and research_field from names to IDs in users',
)]
class MigrateCategoriesToIdsCommand extends Command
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
        
        $io->title('Migrating Categories from Names to IDs');
        if ($isDryRun) {
            $io->warning('Running in DRY-RUN mode. No changes will be saved.');
        }

        try {
            // Load all categories into memory for quick lookup
            $categories = $this->entityManager->getRepository(Category::class)->findAll();
            $nameToIdMap = [];
            foreach ($categories as $category) {
                $nameToIdMap[$category->getName()] = $category->getId();
            }

            $io->info('Loaded ' . count($nameToIdMap) . ' categories for mapping');
            $io->newLine();

            // Process Datasets
            $io->section('Processing Datasets');
            $datasetsUpdated = $this->migrateDatasetCategories($io, $nameToIdMap, $isDryRun);

            // Process Users
            $io->section('Processing Users');
            $usersUpdated = $this->migrateUserResearchFields($io, $nameToIdMap, $isDryRun);

            $io->newLine();
            $io->success('Migration completed!');
            $io->table(
                ['Resource', 'Count'],
                [
                    ['Datasets updated', $datasetsUpdated],
                    ['Users updated', $usersUpdated],
                ]
            );

            if ($isDryRun) {
                $io->warning('This was a dry-run. Use without --dry-run to save changes.');
            }

            return Command::SUCCESS;

        } catch (\Exception $e) {
            $io->error('Migration failed: ' . $e->getMessage());
            return Command::FAILURE;
        }
    }

    private function migrateDatasetCategories(SymfonyStyle $io, array $nameToIdMap, bool $isDryRun): int
    {
        $datasets = $this->entityManager->getRepository(Dataset::class)->findAll();
        $updated = 0;
        $failed = 0;

        $io->progressStart(count($datasets));

        foreach ($datasets as $dataset) {
            try {
                $metadata = $dataset->getMetadata();

                // Check if metadata.category exists and is not empty
                if (isset($metadata['category']) && !empty($metadata['category'])) {
                    $category = $metadata['category'];

                    // If it's already a list of integers, skip
                    if ($this->isNumericArray($category)) {
                        $io->progressAdvance();
                        continue;
                    }

                    // Convert names to IDs
                    $convertedCategories = [];
                    foreach ($category as $item) {
                        if (is_string($item)) {
                            if (isset($nameToIdMap[$item])) {
                                $convertedCategories[] = $nameToIdMap[$item];
                            } else {
                                $io->writeln("Warning: Category '$item' not found in database for dataset #" . $dataset->getId());
                            }
                        } else {
                            // Already an ID
                            $convertedCategories[] = $item;
                        }
                    }

                    // Update metadata with converted categories
                    $metadata['category'] = $convertedCategories;
                    $dataset->setMetadata($metadata);

                    if (!$isDryRun) {
                        $this->entityManager->persist($dataset);
                    }

                    $updated++;
                }
            } catch (\Exception $e) {
                $io->writeln("Error processing dataset #" . $dataset->getId() . ": " . $e->getMessage());
                $failed++;
            }

            $io->progressAdvance();
        }

        $io->progressFinish();

        if (!$isDryRun) {
            $this->entityManager->flush();
        }

        $io->info("Datasets processed: $updated updated, $failed failed");
        return $updated;
    }

    private function migrateUserResearchFields(SymfonyStyle $io, array $nameToIdMap, bool $isDryRun): int
    {
        $users = $this->entityManager->getRepository(User::class)->findAll();
        $updated = 0;
        $failed = 0;

        $io->progressStart(count($users));

        foreach ($users as $user) {
            try {
                $researchField = $user->getResearchField();

                // Check if research_field exists and is not empty
                if ($researchField !== null && !empty($researchField)) {
                    // If it's already a list of integers, skip
                    if ($this->isNumericArray($researchField)) {
                        $io->progressAdvance();
                        continue;
                    }

                    // Convert names to IDs
                    $convertedFields = [];
                    foreach ($researchField as $item) {
                        if (is_string($item)) {
                            if (isset($nameToIdMap[$item])) {
                                $convertedFields[] = $nameToIdMap[$item];
                            } else {
                                $io->writeln("Warning: Research field '$item' not found in database for user #" . $user->getId());
                            }
                        } else {
                            // Already an ID
                            $convertedFields[] = $item;
                        }
                    }

                    // Update research_field with converted IDs
                    $user->setResearchField($convertedFields);

                    if (!$isDryRun) {
                        $this->entityManager->persist($user);
                    }

                    $updated++;
                }
            } catch (\Exception $e) {
                $io->writeln("Error processing user #" . $user->getId() . ": " . $e->getMessage());
                $failed++;
            }

            $io->progressAdvance();
        }

        $io->progressFinish();

        if (!$isDryRun) {
            $this->entityManager->flush();
        }

        $io->info("Users processed: $updated updated, $failed failed");
        return $updated;
    }

    /**
     * Check if an array contains only numeric values (IDs).
     */
    private function isNumericArray(array $array): bool
    {
        if (empty($array)) {
            return false;
        }

        foreach ($array as $item) {
            if (!is_int($item) && !ctype_digit((string)$item)) {
                return false;
            }
        }

        return true;
    }
}
