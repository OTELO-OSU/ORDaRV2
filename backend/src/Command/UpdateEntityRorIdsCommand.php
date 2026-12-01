<?php

namespace App\Command;

use App\Entity\Entity;
use App\Repository\EntityRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use App\Service\MailService;

/**
 * Fetch ROR organization IDs and update entity.ror_id values from the ROR REST API.
 */
#[AsCommand(
    name: 'app:update-entity-ror-ids',
    description: 'Fetch ROR organization IDs and update entity.ror_id values from the ROR REST API.',
)]
class UpdateEntityRorIdsCommand extends Command
{
    private const ROR_API_URL = 'https://api.ror.org/v2/organizations';

    public function __construct(
        private readonly EntityRepository $entityRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly HttpClientInterface $httpClient,
        private readonly MailService $mailService,
    ) {
        parent::__construct();
    }

    /**
     * Configures the command options.
     */
    protected function configure(): void
    {
        $this
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Limit the number of entities to process');
    }

    /**
     * Executes the command to update entity ROR IDs.
     * 
     * @param InputInterface $input The input interface.
     * @param OutputInterface $output The output interface.
     * @return int The command exit code.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $limit = $this->readLimit($input->getOption('limit'));

        if ($limit === 0) {
            $io->error('The --limit option must be a positive integer.');
            return Command::INVALID;
        }

        // Only take entity from category 1,2,3,5,9
        $entities = $this->entityRepository->findBy(['category' => [1, 2, 3, 5, 9]]);
        if ($limit !== null) {
            $entities = array_slice($entities, 0, $limit);
        }

        if ($entities === []) {
            $io->success('No entities found to process.');
            return Command::FAILURE;
        }

        $io->title('Updating entity ROR IDs from ROR API');

        $stats = [
            'processed' => 0,
            'updated' => 0,
            'unchanged' => 0,
            'skipped' => 0,
            'errors' => 0,
            'updatedDetails' => [],
            'errorDetails' => '',
        ];

        $io->progressStart(count($entities));

        foreach ($entities as $entity) {
            $stats['processed']++;

            if (in_array($entity->getId(), [108,9,173])) { // Add other id to skip if needed
                $io->progressAdvance();
                continue;
            }

            try {
                $rorId = $this->findRorIdForEntity($entity);
            } catch (\Throwable $e) {
                $stats['errors']++;
                $stats['errorDetails'] = $e->getMessage();
                $io->warning(sprintf('Entity #%d (%s): %s', $entity->getId(), $entity->getName() ?? 'n/a', $e->getMessage()));
                $io->progressAdvance();
                continue;
            }

            if ($rorId === null) {
                $stats['skipped']++;
                $io->progressAdvance();
                continue;
            }

            $currentRorId = $this->normalizeRorId($entity->getRORId());
            if ($currentRorId === $rorId) {
                $stats['unchanged']++;
                $io->progressAdvance();
                continue;
            }

            if (!in_array($rorId, $entity->getRejectedROR()??[], true)) {
                $entity->setSuggestionRORId($rorId);
                $stats['updated']++;
                $stats['updatedDetails'][] = sprintf('Entity #%d (%s): ROR ID updated from %s to %s', $entity->getId(), $entity->getName() ?? 'n/a', $currentRorId, $rorId);
            }
            
            if (($stats['updated'] % 50) === 0) {
                $this->entityManager->flush();
            }

            $io->progressAdvance();
        }

        $io->progressFinish();

        $this->entityManager->flush();

        $io->table(['Metric', 'Count'], [
            ['Processed', (string) $stats['processed']],
            ['Updated', (string) $stats['updated']],
            ['Unchanged', (string) $stats['unchanged']],
            ['Skipped', (string) $stats['skipped']],
            ['Errors', (string) $stats['errors']],
        ]);

        if (!empty($stats['updatedDetails'])) {
            $io->section('Updated Entities:');
            foreach ($stats['updatedDetails'] as $detail) {
                $io->writeln($detail);
            }
        }

        // Only send email if there were errors or updates
        if ($stats['errors'] > 0 || $stats['updated'] > 0) {
            try{
                $this->mailService->sendRORSyncReport($stats);
            }
            catch (\Exception $e) {
                $io->error('Failed to send ROR synchronization report email: ' . $e->getMessage());
                return Command::FAILURE;
            }
        }
        

        $io->success('ROR synchronization completed.');

        return Command::SUCCESS;
    }

    /**
     * Reads and normalizes the limit value.
     *
     * @param mixed $rawLimit The raw limit value.
     * @return ?int The normalized limit value or null if invalid.
     */
    private function readLimit(mixed $rawLimit): ?int
    {
        if ($rawLimit === null) {
            return null;
        }

        if (is_int($rawLimit)) {
            return $rawLimit;
        }

        if (!is_string($rawLimit)) {
            return 0;
        }

        $trimmed = trim($rawLimit);
        if ($trimmed === '') {
            return null;
        }

        if (!ctype_digit($trimmed)) {
            return 0;
        }

        return (int) $trimmed;
    }

    /**
     * Finds the ROR ID for a given entity.
     *
     * @param Entity $entity The entity for which to find the ROR ID.
     * @return ?string The ROR ID or null if not found.
     */
    private function findRorIdForEntity(Entity $entity): ?string
    {
        foreach ($this->buildQueries($entity) as $query) {
            $items = $this->searchOrganizations($query);

            foreach ($items as $item) {
                if (!is_array($item)) {
                    continue;
                }

                $rorId = $this->normalizeRorId($item['id'] ?? null);
                if ($rorId === null) {
                    continue;
                }

                if ($this->organizationMatchesEntity($entity, $item)) {
                    return $rorId;
                }
            }
        }

        return null;
    }

    /**
     * Builds search queries for the given entity.
     *
     * @param Entity $entity The entity for which to build queries.
     * @return list<string>
     */
    private function buildQueries(Entity $entity): array
    {
        $queries = [];

        foreach ([$entity->getName(), $entity->getEnName(), $entity->getAcronym()] as $value) {
            if (!is_string($value)) {
                continue;
            }

            $trimmed = trim($value);
            if ($trimmed === '') {
                continue;
            }

            $queries[$trimmed] = true;
        }

        return array_keys($queries);
    }

    /**
     * Searches for organizations using the ROR API.
     * 
     * @param string $query The search query.
     * @return list<array<string,mixed>>
     */
    private function searchOrganizations(string $query): array
    {
        try {
            $response = $this->httpClient->request('GET', self::ROR_API_URL, [
                'query' => [
                    'query' => $query,
                ],
                'timeout' => 20,
            ]);
            $data = $response->toArray(false);
        } catch (ExceptionInterface $e) {
            throw new \RuntimeException(sprintf('ROR API request failed for query "%s": %s', $query, $e->getMessage()));
        }

        if (!is_array($data) || !isset($data['items']) || !is_array($data['items'])) {
            return [];
        }

        return $data['items'];
    }

    /**
     * Checks if the given organization matches the entity based on labels and website.
     * 
     * @param Entity $entity The entity to match.
     * @param array<string,mixed> $organization The organization to check.
     * @return bool True if the organization matches the entity, false otherwise.
     */
    private function organizationMatchesEntity(Entity $entity, array $organization): bool
    {
        $entityLabels = $this->extractEntityLabels($entity);
        $entityAcronym = $this->normalizeLabel($entity->getAcronym());
        $organizationLabels = $this->extractOrganizationLabels($organization);

        $matchedOnlyAcronym = false;

        foreach ($entityLabels as $entityLabel) {
            if (in_array($entityLabel, $organizationLabels, true)) {
                if ($entityAcronym !== null && $entityLabel === $entityAcronym) {
                    $matchedOnlyAcronym = true;
                    continue;
                }

                return true;
            }
        }

        $entityWebsiteHost = $this->extractHost($entity->getWebSite());
        if ($entityWebsiteHost === null) {
            return false;
        }

        if (!isset($organization['links']) || !is_array($organization['links'])) {
            return false;
        }

        foreach ($organization['links'] as $link) {
            if (!is_string($link)) {
                continue;
            }

            $host = $this->extractHost($link);
            if ($host !== null && $host === $entityWebsiteHost) {
                return true;
            }
        }

        if ($matchedOnlyAcronym) {
            return false;
        }

        return false;
    }

    /**
     * Extracts labels from the given entity.
     *
     * @param Entity $entity The entity from which to extract labels.
     * @return list<string>
     */
    private function extractEntityLabels(Entity $entity): array
    {
        $labels = [];

        foreach ([$entity->getName(), $entity->getEnName(), $entity->getAcronym()] as $rawLabel) {
            $normalized = $this->normalizeLabel($rawLabel);
            if ($normalized !== null) {
                $labels[$normalized] = true;
            }
        }

        return array_keys($labels);
    }

    /**
     * Extracts labels from the given organization data.
     * 
     * @param array<string,mixed> $organization
     * @return list<string>
     */
    private function extractOrganizationLabels(array $organization): array
    {
        $labels = [];

        if (isset($organization['names']) && is_array($organization['names'])) {
            foreach ($organization['names'] as $nameEntry) {
                if (!is_array($nameEntry)) {
                    continue;
                }
                $normalized = $this->normalizeLabel($nameEntry['value'] ?? null);
                if ($normalized !== null) {
                    $labels[$normalized] = true;
                }
            }
        }

        foreach (['aliases', 'acronyms'] as $key) {
            if (!isset($organization[$key]) || !is_array($organization[$key])) {
                continue;
            }

            foreach ($organization[$key] as $value) {
                $normalized = $this->normalizeLabel($value);
                if ($normalized !== null) {
                    $labels[$normalized] = true;
                }
            }
        }

        if (isset($organization['labels']) && is_array($organization['labels'])) {
            foreach ($organization['labels'] as $labelEntry) {
                if (!is_array($labelEntry)) {
                    continue;
                }
                $normalized = $this->normalizeLabel($labelEntry['label'] ?? null);
                if ($normalized !== null) {
                    $labels[$normalized] = true;
                }
            }
        }

        return array_keys($labels);
    }

    /**
     * Normalizes a label by converting it to lowercase, trimming whitespace, and removing non-alphanumeric characters.
     * 
     * @param mixed $value The label value to normalize.
     * @return ?string The normalized label or null if the input is not a valid string
     */
    private function normalizeLabel(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $normalized = mb_strtolower(trim($value));
        if ($normalized === '') {
            return null;
        }

        $normalized = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $normalized);
        if (!is_string($normalized)) {
            return null;
        }

        $normalized = preg_replace('/\s+/u', ' ', trim($normalized));
        return $normalized ?: null;
    }

    /**
     * Normalizes a ROR ID by ensuring it is in the correct format (https://ror.org/XXXXXXX).
     * 
     * @param mixed $value The ROR ID value to normalize.
     * @return ?string The normalized ROR ID or null if the input is not a
     */
    private function normalizeRorId(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }

        if (preg_match('~(?:https?://ror\.org/)?([0-9a-z]{9})$~i', $trimmed, $matches) !== 1) {
            return null;
        }

        return 'https://ror.org/' . strtolower($matches[1]);
    }

    /**
     * Extracts the host from a given URL.
     * 
     * @param ?string $url The URL from which to extract the host.
     * @return ?string The extracted host in lowercase, or null if the URL is invalid
     */
    private function extractHost(?string $url): ?string
    {
        if (!is_string($url) || trim($url) === '') {
            return null;
        }

        $trimmed = trim($url);
        if (!str_starts_with($trimmed, 'http://') && !str_starts_with($trimmed, 'https://')) {
            $trimmed = 'https://' . $trimmed;
        }

        $host = parse_url($trimmed, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return null;
        }

        return mb_strtolower($host);
    }
}