<?php

namespace App\Command;

use App\Entity\Entity;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:migrate-institutions-to-ids',
    description: 'Migrate institution names to entity IDs in user, dataset, dataset_versioning and dataset_deactivated tables',
)]
class MigrateInstitutionsToIdsCommand extends Command
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Run without saving changes to the database');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $isDryRun = (bool) $input->getOption('dry-run');
        $connection = $this->entityManager->getConnection();

        $io->title('Migrating Institution Names to Entity IDs');
        if ($isDryRun) {
            $io->warning('Running in DRY-RUN mode. No changes will be written.');
        }

        $mapping = $this->buildInstitutionMapping();
        if ($mapping === []) {
            $io->error('No institutions found in entity table.');
            return Command::FAILURE;
        }

        $io->info(sprintf('Loaded %d institution labels from entity table.', count($mapping)));

        try {
            if (!$isDryRun) {
                $connection->beginTransaction();
            }

            $summary = [];

            $io->section('User table');
            $summary[] = ['user.institution', $this->migrateUserInstitution($connection, $mapping, $isDryRun)];

            $io->section('Dataset tables metadata');
            $summary[] = ['dataset.metadata', $this->migrateDatasetTable($connection, 'dataset', $mapping, $isDryRun, $io)];
            $summary[] = ['dataset_versioning.metadata', $this->migrateDatasetTable($connection, 'dataset_versioning', $mapping, $isDryRun, $io)];
            $summary[] = ['dataset_deactivated.metadata', $this->migrateDatasetTable($connection, 'dataset_deactivated', $mapping, $isDryRun, $io)];

            if (!$isDryRun) {
                $connection->commit();
            }

            $io->success('Migration completed.');
            $io->table(['Target', 'Updated rows'], $summary);
            if ($isDryRun) {
                $io->note('Dry-run mode: no data was modified.');
            }

            return Command::SUCCESS;
        } catch (\Throwable $e) {
            if (!$isDryRun && $connection->isTransactionActive()) {
                $connection->rollBack();
            }

            $io->error('Migration failed: ' . $e->getMessage());
            return Command::FAILURE;
        }
    }

    /**
     * @return array<string,int>
     */
    private function buildInstitutionMapping(): array
    {
        $entities = $this->entityManager->getRepository(Entity::class)->findAll();
        $mapping = [];

        foreach ($entities as $entity) {
            $id = $entity->getId();
            if ($id === null) {
                continue;
            }

            foreach ([$entity->getName(), $entity->getEnName(), $entity->getAcronym()] as $label) {
                $normalized = $this->normalizeLabel($label);
                if ($normalized !== null && !isset($mapping[$normalized])) {
                    $mapping[$normalized] = $id;
                }
            }
        }

        return $mapping;
    }

    /**
     * @param array<string,int> $mapping
     */
    private function migrateUserInstitution(Connection $connection, array $mapping, bool $isDryRun): int
    {
        $rows = $connection->fetchAllAssociative('SELECT id, institution FROM "user"');
        $updated = 0;

        foreach ($rows as $row) {
            $raw = $row['institution'] ?? null;
            $resolved = $this->resolveInstitutionId($raw, $mapping);
            if ($resolved === null) {
                continue;
            }

            if (!$isDryRun) {
                $connection->executeStatement(
                    'UPDATE "user" SET institution = :institution WHERE id = :id',
                    [
                        'institution' => $resolved,
                        'id' => (int) $row['id'],
                    ]
                );
            }
            $updated++;
        }

        return $updated;
    }

    /**
     * @param array<string,int> $mapping
     */
    private function migrateDatasetTable(Connection $connection, string $table, array $mapping, bool $isDryRun, SymfonyStyle $io): int
    {
        $rows = $connection->fetchAllAssociative(sprintf('SELECT id, metadata FROM %s', $table));
        $updated = 0;

        $io->progressStart(count($rows));
        foreach ($rows as $row) {
            $metadataJson = $row['metadata'] ?? null;
            if (!is_string($metadataJson) || trim($metadataJson) === '') {
                $io->progressAdvance();
                continue;
            }

            $metadata = json_decode($metadataJson, true);
            if (!is_array($metadata)) {
                $io->progressAdvance();
                continue;
            }

            $hasChanges = false;

            if ($this->migrateAuthorInstitutions($metadata, $mapping)) {
                $hasChanges = true;
            }
            if ($this->migratePublisherInstitution($metadata, $mapping)) {
                $hasChanges = true;
            }
            if ($this->migrateFundingInstitutions($metadata, $mapping)) {
                $hasChanges = true;
            }

            if ($hasChanges) {
                if (!$isDryRun) {
                    $connection->update($table, ['metadata' => json_encode($metadata, JSON_UNESCAPED_UNICODE)], ['id' => (int) $row['id']]);
                }
                $updated++;
            }

            $io->progressAdvance();
        }
        $io->progressFinish();

        return $updated;
    }

    /**
     * @param array<string,mixed> $metadata
     * @param array<string,int> $mapping
     */
    private function migrateAuthorInstitutions(array &$metadata, array $mapping): bool
    {
        $changed = false;

        foreach (['auteur', 'authors'] as $authorsKey) {
            if (!isset($metadata[$authorsKey]) || !is_array($metadata[$authorsKey])) {
                continue;
            }

            foreach ($metadata[$authorsKey] as $index => $author) {
                if (!is_array($author) || !array_key_exists('institution', $author)) {
                    continue;
                }

                $resolved = $this->resolveInstitutionId($author['institution'], $mapping);
                if ($resolved !== null) {
                    $metadata[$authorsKey][$index]['institution'] = $resolved;
                    $changed = true;
                }
            }
        }

        return $changed;
    }

    /**
     * @param array<string,mixed> $metadata
     * @param array<string,int> $mapping
     */
    private function migratePublisherInstitution(array &$metadata, array $mapping): bool
    {
        if (!array_key_exists('publisher', $metadata)) {
            return false;
        }

        $resolved = $this->resolveInstitutionId($metadata['publisher'], $mapping);
        if ($resolved === null) {
            return false;
        }

        $metadata['publisher'] = $resolved;
        return true;
    }

    /**
     * @param array<string,mixed> $metadata
     * @param array<string,int> $mapping
     */
    private function migrateFundingInstitutions(array &$metadata, array $mapping): bool
    {
        $changed = false;

        foreach (['fundings', 'funding'] as $fundingKey) {
            if (!isset($metadata[$fundingKey])) {
                continue;
            }

            $value = $metadata[$fundingKey];
            if (is_array($value)) {
                foreach ($value as $idx => $entry) {
                    if (is_array($entry)) {
                        foreach (['institution', 'funderName', 'funder', 'name'] as $subKey) {
                            if (!array_key_exists($subKey, $entry)) {
                                continue;
                            }
                            $resolved = $this->resolveInstitutionId($entry[$subKey], $mapping);
                            if ($resolved !== null) {
                                $metadata[$fundingKey][$idx][$subKey] = $resolved;
                                $changed = true;
                            }
                        }
                        continue;
                    }

                    $resolved = $this->resolveInstitutionId($entry, $mapping);
                    if ($resolved !== null) {
                        $metadata[$fundingKey][$idx] = $resolved;
                        $changed = true;
                    }
                }
                continue;
            }

            $resolved = $this->resolveInstitutionId($value, $mapping);
            if ($resolved !== null) {
                $metadata[$fundingKey] = $resolved;
                $changed = true;
            }
        }

        return $changed;
    }

    /**
     * @param array<string,int> $mapping
     */
    private function resolveInstitutionId(mixed $value, array $mapping): ?int
    {
        if ($value === null) {
            return null;
        }

        if (is_int($value)) {
            return null;
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '') {
                return null;
            }

            if (ctype_digit($trimmed)) {
                return (int) $trimmed;
            }

            $normalized = $this->normalizeLabel($trimmed);
            if ($normalized !== null && isset($mapping[$normalized])) {
                return $mapping[$normalized];
            }
        }

        return null;
    }

    private function normalizeLabel(?string $label): ?string
    {
        if ($label === null) {
            return null;
        }

        $normalized = trim(mb_strtolower($label));
        if ($normalized === '') {
            return null;
        }

        return preg_replace('/\s+/', ' ', $normalized) ?: null;
    }
}