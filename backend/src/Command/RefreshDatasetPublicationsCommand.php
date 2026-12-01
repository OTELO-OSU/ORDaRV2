<?php

namespace App\Command;

use App\Entity\Dataset;
use App\Repository\DatasetRepository;
use App\Service\DataSetService;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\Process;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[AsCommand(
    name: 'app:refresh-dataset-publications',
    description: 'Discover publications citing datasets (HAL for all datasets, OpenAlex until the daily budget runs out) and synchronize DataCite.',
)]
class RefreshDatasetPublicationsCommand extends Command
{
    /** OpenAlex: a dataset is checked again once its last complete check is older than this. */
    private const OPENALEX_RECHECK_AFTER_SECONDS = 30 * 86400;

    private const HAL_PAGE_SIZE = 100;
    private const HAL_MAX_PAGES = 20;

    public function __construct(
        private readonly DatasetRepository $datasetRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly HttpClientInterface $httpClient,
        private readonly DataSetService $dataSetService,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('doi', null, InputOption::VALUE_REQUIRED, 'Process only the dataset with this DOI (HAL and OpenAlex, ignores the OpenAlex recheck delay)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show changes without persisting or updating DataCite')
            ->addOption('max-candidates', null, InputOption::VALUE_REQUIRED, 'OpenAlex: max candidate publications verified via full-text per dataset (lower = faster, less thorough)', 8)
            ->addOption('pdf-timeout', null, InputOption::VALUE_REQUIRED, 'OpenAlex: timeout in seconds for each candidate PDF extraction', 8)
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'OpenAlex: max datasets to process this run (HAL always covers all datasets)', 0)
            ->addOption('min-budget-usd', null, InputOption::VALUE_REQUIRED, 'OpenAlex: stop for today when daily budget remaining drops below this', '0.03');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $isDryRun = (bool) $input->getOption('dry-run');
        $onlyDoi = trim((string) $input->getOption('doi'));

        /** @var list<Dataset> $datasets */
        $datasets = array_values(array_filter(
            $this->datasetRepository->findAll(),
            static fn (mixed $d): bool => $d instanceof Dataset && str_starts_with((string) $d->getDoi(), '10.')
        ));

        if ($onlyDoi !== '') {
            $datasets = array_values(array_filter(
                $datasets,
                static fn (Dataset $d): bool => strtolower((string) $d->getDoi()) === strtolower($onlyDoi)
            ));
        }

        if ($datasets === []) {
            $io->warning($onlyDoi !== '' ? sprintf('No dataset found with DOI %s.', $onlyDoi) : 'No datasets found.');
            return Command::SUCCESS;
        }

        if ($isDryRun) {
            $io->note('DRY-RUN: nothing is saved and DataCite is not called.');
        }

        // Phase 1: HAL, every dataset, every run (no credits involved).
        $io->section(sprintf('HAL: checking %d dataset(s)', count($datasets)));
        $hal = $this->runHalPhase($datasets, $isDryRun, $io);

        // Phase 2: OpenAlex, resumable, stops when the daily budget runs out.
        $io->section('OpenAlex');
        $oa = $this->runOpenAlexPhase($datasets, $input, $isDryRun, $onlyDoi !== '', $io);
        if ($oa['checked'] === null) {
            return Command::FAILURE;
        }

        $this->printSummary($io, $hal, $oa, $isDryRun);

        return Command::SUCCESS;
    }

    /** 
     * @return array<string, int> 
    */
    private function newStats(): array
    {
        return [
            'checked'          => 0, // datasets looked up
            'lookup_failed'    => 0, // source unreachable / detector error
            'no_citation'      => 0, // lookup OK, nothing found
            'with_citations'   => 0, // datasets with at least one citation DOI found
            'citations_found'  => 0, // citation DOIs found (all)
            'citations_known'  => 0, // ...already in the dataset metadata
            'citations_new'    => 0, // ...not yet in the dataset metadata
            'only_known'       => 0, // datasets where everything found was already known
            'updated'          => 0, // datasets saved (or would be, in dry-run)
            'update_failed'    => 0, // datasets with new citations that could not be saved
        ];
    }

    /**
     * True only if $doi appears as a complete DOI in $haystack:
     * not preceded by an alphanumeric char, and not followed by something that
     * would extend it (ORDAR-1 must not match ORDAR-156, ORDAR-1A, ORDAR-1/2, ORDAR-1.5).
     * A trailing sentence period ("...ORDAR-1.") is still accepted.
     */
    private function containsExactDoi(string $haystack, string $doi): bool
    {
        $pattern = '~(?<![A-Za-z0-9])' . preg_quote($doi, '~') . '(?![A-Za-z0-9_/-]|\.[A-Za-z0-9])~i';

        return preg_match($pattern, $haystack) === 1;
    }

    /**
     * @param array<string, int> $hal
     * @param array{stats: array<string, int>, checked: int|null, remaining: int} $oa
     */
    private function printSummary(SymfonyStyle $io, array $hal, array $oa, bool $isDryRun): void
    {
        $o = $oa['stats'];

        $io->section('Summary');
        $io->table(
            ['', 'HAL', 'OpenAlex'],
            [
                ['Datasets checked', $hal['checked'], $o['checked']],
                ['Lookup failures (source/detector error)', $hal['lookup_failed'], $o['lookup_failed']],
                ['Datasets with no citation found', $hal['no_citation'], $o['no_citation']],
                ['Datasets with citation(s) found', $hal['with_citations'], $o['with_citations']],
                ['Citation DOIs found', $hal['citations_found'], $o['citations_found']],
                ['  already in dataset metadata (ignored)', $hal['citations_known'], $o['citations_known']],
                ['  new', $hal['citations_new'], $o['citations_new']],
                ['Datasets with only already-known citations', $hal['only_known'], $o['only_known']],
                [$isDryRun ? 'Datasets that WOULD be updated' : 'Datasets updated and saved', $hal['updated'], $o['updated']],
                ['Datasets whose update FAILED (retried next run)', $hal['update_failed'], $o['update_failed']],
            ]
        );

        $io->writeln(sprintf(
            'Date of actual run : %s',
            (new DateTimeImmutable())->format('Y-m-d H:i:s')
        ));

        $io->writeln(sprintf(
            'OpenAlex: %d dataset(s) checked this run, %d remaining.',
            $oa['checked'],
            $oa['remaining']
        ));

        $failures = $hal['lookup_failed'] + $hal['update_failed'] + $o['lookup_failed'] + $o['update_failed'];
        if ($failures > 0) {
            $io->warning(sprintf(
                '%d failure(s) (HAL: %d lookup + %d update, OpenAlex: %d lookup + %d update). Those datasets are retried next run.',
                $failures,
                $hal['lookup_failed'], $hal['update_failed'],
                $o['lookup_failed'], $o['update_failed']
            ));
        } else {
            $io->success(sprintf(
                'No failures. %d dataset(s) %s.',
                $hal['updated'] + $o['updated'],
                $isDryRun ? 'would be updated' : 'updated'
            ));
        }
    }

    /**
     * @param list<Dataset> $datasets
     * @return array<string, int> stats
     */
    private function runHalPhase(array $datasets, bool $isDryRun, SymfonyStyle $io): array
    {
        $stats = $this->newStats();

        foreach ($datasets as $dataset) {
            $doi = (string) $dataset->getDoi();
            ++$stats['checked'];

            try {
                $publications = $this->findHalPublications($doi, $io);
            } catch (\Throwable $e) {
                $io->warning(sprintf('HAL lookup failed for %s: %s', $doi, $e->getMessage()));
                ++$stats['lookup_failed'];
                continue;
            }

            $this->persistPublications($dataset, $publications, $isDryRun, $io, 'HAL', $stats);

            usleep(100000); // be polite to the HAL API
        }

        return $stats;
    }

    /**
     * @param list<Dataset> $datasets
     * @return array{stats: array<string, int>, checked: int|null, remaining: int} checked = null on fatal setup error
     */
    private function runOpenAlexPhase(array $datasets, InputInterface $input, bool $isDryRun, bool $ignoreDelay, SymfonyStyle $io): array
    {
        $stats = $this->newStats();
        $fatal = ['stats' => $stats, 'checked' => null, 'remaining' => 0];

        $script = $this->projectDir . '/scripts/dataset_publications_v9_4.py';
        if (!is_file($script)) {
            $io->error(sprintf('Publication detector not found: %s', $script));
            return $fatal;
        }

        $python = $this->resolveDetectorPython($io);
        if ($python === null) {
            return $fatal;
        }

        $limit = (int) $input->getOption('limit');
        $minBudget = (float) $input->getOption('min-budget-usd');
        $stateFile = $this->projectDir . '/var/dataset-publications-state.json';
        $state = $this->loadState($stateFile);
        $now = time();

        $due = $ignoreDelay
            ? $datasets
            : array_values(array_filter(
                $datasets,
                fn (Dataset $d): bool => ($now - ($state[strtolower((string) $d->getDoi())] ?? 0)) >= self::OPENALEX_RECHECK_AFTER_SECONDS
            ));

        if ($due === []) {
            $io->note('Every dataset was fully checked on OpenAlex recently; nothing to do.');
            return ['stats' => $stats, 'checked' => 0, 'remaining' => 0];
        }

        // Never-checked / stalest datasets first, so the daily budget rotates through everything.
        usort($due, fn (Dataset $a, Dataset $b): int => ($state[strtolower((string) $a->getDoi())] ?? 0) <=> ($state[strtolower((string) $b->getDoi())] ?? 0));

        $total = count($due);

        foreach ($due as $dataset) {
            $doi = (string) $dataset->getDoi();

            if ($limit > 0 && $stats['checked'] >= $limit) {
                $io->note('Reached --limit for this run; resume next run.');
                break;
            }

            try {
                if (!$this->openAlexBudgetOk($minBudget, $io)) {
                    $io->warning('OpenAlex daily budget nearly exhausted; stopping. Resume next run.');
                    break;
                }
            } catch (\Throwable $e) {
                $io->warning(sprintf('Could not read OpenAlex budget (%s); stopping. Resume next run.', $e->getMessage()));
                break;
            }

            $io->writeln(sprintf('[%d/%d] Checking %s...', $stats['checked'] + 1, $total, $doi));
            flush();

            try {
                $publications = $this->findOpenAlexPublications($script, $doi, $input, $python);
            } catch (\RuntimeException $e) {
                $io->error(sprintf('%s: OpenAlex lookup failed: %s', $doi, $e->getMessage()));
                ++$stats['lookup_failed'];
                ++$stats['checked'];
                continue;
            }

            $result = $this->persistPublications($dataset, $publications, $isDryRun, $io, 'OpenAlex', $stats);
            ++$stats['checked'];

            // Only a successful, non-dry run counts as "checked".
            if (!$isDryRun && $result !== 'failed') {
                $state[strtolower($doi)] = time();
                $this->saveState($stateFile, $state);
            }
        }

        return ['stats' => $stats, 'checked' => $stats['checked'], 'remaining' => $total - $stats['checked']];
    }

    /**
     * Applies publications to the dataset and logs exactly what happened.
     *
     * @param list<array<string, mixed>> $publications
     * @param array<string, int> $stats updated in place
     * @return 'unchanged'|'updated'|'failed'
     */
    private function persistPublications(Dataset $dataset, array $publications, bool $isDryRun, SymfonyStyle $io, string $source, array &$stats): string
    {
        $doi = (string) $dataset->getDoi();

        // Always work on the current row: a previous version creation replaced it.
        $current = $this->datasetRepository->findOneBy(['DOI' => $doi]);
        if ($current === null) {
            ++$stats['update_failed'];
            $io->warning(sprintf('%s: dataset no longer found, skipped.', $doi));

            return 'failed';
        }
        $dataset = $current;

        $applied = $this->applyPublications($dataset, $publications);
        $new = $applied['new'];
        $known = $applied['known'];

        if ($applied['skipped'] > 0) {
            $io->writeln(sprintf('  [%s] %s: %d publication(s) without DOI ignored', $source, $doi, $applied['skipped']));
        }

        $stats['citations_found'] += count($new) + count($known);
        $stats['citations_new'] += count($new);
        $stats['citations_known'] += count($known);

        if ($new === [] && $known === []) {
            ++$stats['no_citation'];
            if ($io->isVerbose()) {
                $io->writeln(sprintf('  [%s] %s: no citation found', $source, $doi));
            }

            return 'unchanged';
        }

        ++$stats['with_citations'];

        foreach ($known as $citationDoi) {
            $io->writeln(sprintf('  [%s] citation DOI %s for dataset %s: <comment>already in metadata (ignored)</comment>', $source, $citationDoi, $doi));
        }
        foreach ($new as $citationDoi) {
            $io->writeln(sprintf('  [%s] citation DOI %s for dataset %s: <info>NEW</info>', $source, $citationDoi, $doi));
        }

        if ($new === []) {
            ++$stats['only_known'];
            $io->writeln(sprintf('  %s: nothing to update, all found citations were already known', $doi));

            return 'unchanged';
        }

        if ($isDryRun) {
            ++$stats['updated'];
            $io->writeln(sprintf('  %s: DRY-RUN, would add %d new citation(s)', $doi, count($new)));

            return 'updated';
        }

       try {
            $this->dataSetService->addCitationVersion($dataset, $applied['metadata']);

            ++$stats['updated'];
            $io->writeln(sprintf('  %s: <info>new version created with %d new citation(s)</info>', $doi, count($new)));

            return 'updated';
        } catch (\Throwable $e) {
            ++$stats['update_failed'];
            $io->error(sprintf('%s: %d new citation(s) found but NOT saved: %s', $doi, count($new), $e->getMessage()));
            $this->entityManager->clear();
            return 'failed';
        }
    }

    /**
     * Merges found publications into metadata['citationDoi'] (deduplicated case-insensitively).
     *
     * @param list<array<string, mixed>> $publications
     * @return array{new: list<string>, known: list<string>, skipped: int, metadata: array<string, mixed>}
     */
    private function applyPublications(Dataset $dataset, array $publications): array
    {
        $metadata = $dataset->getMetadata();
        $citationDois = $metadata['citationDoi'] ?? [];
        if (!is_array($citationDois)) {
            $citationDois = [$citationDois];
        }

        /** @var array<string, array{doi: string, author: string, title: string}> $normalized */
        $normalized = [];
        foreach ($citationDois as $item) {
            if (is_string($item) && $item !== '') {
                $normalized[strtolower($item)] = ['doi' => $item, 'author' => '', 'title' => ''];
            } elseif (is_array($item) && !empty($item['doi'])) {
                $normalized[strtolower((string) $item['doi'])] = [
                    'doi' => (string) $item['doi'],
                    'author' => (string) ($item['author'] ?? ''),
                    'title' => (string) ($item['title'] ?? ''),
                ];
            }
        }

        $existing = $normalized; // what the dataset had before this call
        $new = [];
        $known = [];
        $skipped = 0;
        $seen = [];

        foreach ($publications as $publication) {
            $doi = $publication['doi'] ?? null;
            if (!is_string($doi) || $doi === '') {
                ++$skipped;
                continue;
            }

            $key = strtolower($doi);
            if (isset($seen[$key])) { // same DOI twice in one batch
                continue;
            }
            $seen[$key] = true;

            if (isset($existing[$key])) {
                $known[] = $doi;
                continue;
            }

            $authors = $this->toStringList($publication['authors'] ?? null);
            $normalized[$key] = [
                'doi' => $doi,
                'author' => implode(', ', array_slice($authors, 0, 3)),
                'title' => (string) ($publication['title'] ?? ''),
            ];
            $new[] = $doi;
        }

        $mergedMetadata = $metadata;
        if ($new !== []) {
            $mergedMetadata['citationDoi'] = array_values($normalized);
        }

        return ['new' => $new, 'known' => $known, 'skipped' => $skipped, 'metadata' => $mergedMetadata];

    }

    /** @return array<string, int> lowercase DOI => timestamp of last complete OpenAlex check */
    private function loadState(string $stateFile): array
    {
        if (!is_file($stateFile)) {
            return [];
        }
        $data = json_decode((string) file_get_contents($stateFile), true);
        if (!is_array($data)) {
            return [];
        }

        $state = [];
        foreach ($data as $key => $value) {
            if (is_string($value)) {
                // Legacy format (list of DOIs): treat as stale so they are rechecked once.
                $state[strtolower($value)] = 0;
            } elseif (is_string($key) && is_int($value)) {
                $state[strtolower($key)] = $value;
            }
        }

        return $state;
    }

    /** @param array<string, int> $state */
    private function saveState(string $stateFile, array $state): void
    {
        $dir = dirname($stateFile);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $tmp = $stateFile . '.tmp';
        file_put_contents($tmp, json_encode($state));
        rename($tmp, $stateFile);
    }

    private function env(string $name): string
    {
        $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);

        return is_string($value) ? $value : '';
    }

    private function openAlexBudgetOk(float $minBudget, SymfonyStyle $io): bool
    {
        $response = $this->httpClient->request('GET', 'https://api.openalex.org/rate-limit', [
            'query' => ['api_key' => $this->env('OPENALEX_API_KEY')],
            'timeout' => 10,
        ]);
        $remaining = (float) ($response->toArray()['rate_limit']['daily_remaining_usd'] ?? 0);
        $io->writeln(sprintf('OpenAlex budget remaining today: $%.4f', $remaining));

        return $remaining >= $minBudget;
    }

    private function resolveDetectorPython(SymfonyStyle $io): ?string
    {
        $venvDir = $this->projectDir . '/var/dataset-publications-venv';
        $venvPython = $venvDir . '/bin/python3';

        if (is_file($venvPython) && $this->detectorRuntimeIsAvailable($venvPython)) {
            return $venvPython;
        }

        $requirements = $this->projectDir . '/scripts/requirements-publications.txt';
        if (!is_file($requirements)) {
            $io->error(sprintf('Requirements file not found: %s', $requirements));
            return null;
        }

        if (!is_file($venvPython)) {
            $io->writeln(sprintf('Creating virtual environment at %s...', $venvDir));

            $createVenv = new Process(['python3', '-m', 'venv', $venvDir]);
            $createVenv->setTimeout(120);
            $createVenv->run();

            if (!$createVenv->isSuccessful()) {
                $io->error(sprintf("Failed to create venv:\n%s", trim($createVenv->getErrorOutput())));
                return null;
            }
        }

        $io->writeln('Installing publication detector requirements into venv...');

        $install = new Process([$venvPython, '-m', 'pip', 'install', '-r', $requirements]);
        $install->setTimeout(300);
        $install->run();

        if (!$install->isSuccessful()) {
            $io->error(sprintf("Failed to install requirements:\n%s", trim($install->getErrorOutput()) ?: trim($install->getOutput())));
            return null;
        }

        if (!$this->detectorRuntimeIsAvailable($venvPython)) {
            $io->error('requests/pymupdf still not importable after installing into the venv.');
            return null;
        }

        return $venvPython;
    }

    private function detectorRuntimeIsAvailable(string $python): bool
    {
        $process = new Process([$python, '-c', 'import requests, pymupdf']);
        $process->run();

        return $process->isSuccessful();
    }

    /** @return list<array<string, mixed>> */
    private function findOpenAlexPublications(string $script, string $doi, InputInterface $input, string $python): array
    {
        $process = new Process([
            $python, $script, $doi, '--json',
            '--max-openalex-candidates', (string) $input->getOption('max-candidates'),
            '--pdf-timeout', (string) $input->getOption('pdf-timeout'),
        ]);
        $process->setTimeout(600);

        try {
            $process->run();
        } catch (\Throwable $e) {
            throw new \RuntimeException('Detector process error: ' . $e->getMessage(), previous: $e);
        }

        if (!$process->isSuccessful()) {
            throw new \RuntimeException(trim($process->getErrorOutput()) ?: 'Detector process failed.');
        }

        try {
            $result = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new \RuntimeException('Detector did not return valid JSON.', previous: $exception);
        }

        return is_array($result['publications'] ?? null) ? $result['publications'] : [];
    }

    /** Escape every Solr query special character. */
    private function escapeSolr(string $value): string
    {
        return (string) preg_replace('/([\\\\+\\-!(){}\\[\\]^"~*?:\\/&|])/', '\\\\$1', $value);
    }

    /** @return list<string> */
    private function toStringList(mixed $value): array
    {
        if ($value === null) {
            return [];
        }

        return array_values(array_filter(
            array_map(static fn (mixed $v): string => is_scalar($v) ? (string) $v : '', (array) $value),
            static fn (string $v): bool => $v !== ''
        ));
    }

    /**
     * Finds HAL records that declare the dataset as a related resource ("Ressources associées" =
     * relatedData_s) or as research data (researchData_s). Throws on any HAL failure.
     *
     * @return list<array{doi: string, title: string, authors: list<string>, found_by: string}>
     */
    private function findHalPublications(string $datasetDoi, SymfonyStyle $io): array
    {
        // Stored values are case-sensitive strings, so try the usual case variants.
        $variants = array_values(array_unique([$datasetDoi, strtolower($datasetDoi), strtoupper($datasetDoi)]));
        $clauses = [];
        foreach ($variants as $variant) {
            $escaped = $this->escapeSolr($variant);
            $clauses[] = sprintf('relatedData_s:*%s*', $escaped);
            $clauses[] = sprintf('researchData_s:*%s*', $escaped);
        }
        $query = implode(' OR ', $clauses);

        $needle = strtolower($datasetDoi);
        $docs = [];
        $start = 0;
        for ($page = 0; $page < self::HAL_MAX_PAGES; ++$page) {
            $data = $this->httpClient->request('GET', 'https://api.archives-ouvertes.fr/search/', [
                'query' => [
                    'q' => $query,
                    'fl' => 'halId_s,doiId_s,title_s,authFullName_s,relatedData_s,researchData_s',
                    'wt' => 'json',
                    'rows' => self::HAL_PAGE_SIZE,
                    'start' => $start,
                ],
                'timeout' => 20,
            ])->toArray();

            $pageDocs = $data['response']['docs'] ?? [];
            $numFound = (int) ($data['response']['numFound'] ?? 0);
            array_push($docs, ...$pageDocs);
            $start += self::HAL_PAGE_SIZE;
            if ($pageDocs === [] || $start >= $numFound) {
                break;
            }
        }

        $publications = [];
        $seen = [];
        foreach ($docs as $doc) {
            // Verify the DOI really is in the record's linked-data fields (wildcards can over-match).
            $linked = array_merge(
                $this->toStringList($doc['relatedData_s'] ?? null),
                $this->toStringList($doc['researchData_s'] ?? null)
            );
            $matches = false;
            foreach ($linked as $value) {
                if ($this->containsExactDoi($value, $datasetDoi)) {
                    $matches = true;
                    break;
                }
            }
            if (!$matches) {
                continue;
            }

            $doi = $this->toStringList($doc['doiId_s'] ?? null)[0] ?? '';
            if ($doi === '') {
                $io->writeln(sprintf('  HAL record %s declares %s but has no DOI; skipped.', $doc['halId_s'] ?? '?', $datasetDoi));
                continue;
            }

            $key = strtolower($doi);
            // The dataset itself may be deposited in HAL; it is not a citing publication.
            if ($key === $needle || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $publications[] = [
                'doi' => $doi,
                'title' => $this->toStringList($doc['title_s'] ?? null)[0] ?? '',
                'authors' => $this->toStringList($doc['authFullName_s'] ?? null),
                'found_by' => 'HAL',
            ];
        }

        return $publications;
    }
}