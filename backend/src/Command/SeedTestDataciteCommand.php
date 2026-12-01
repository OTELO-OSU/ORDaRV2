<?php

namespace App\Command;

use App\Service\DataCiteAuth;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[AsCommand(
    name: 'app:seed-test-datacite',
    description: 'Create in the TEST DataCite (test prefix) legacy-schema records built from the old project dump (datasets.json), to try app:update-datacite.',
)]
class SeedTestDataciteCommand extends Command
{
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        #[Autowire('%kernel.project_dir%')] private readonly string $projectDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('file', null, InputOption::VALUE_REQUIRED, 'Old project dump (JSON list of datasets)', $this->projectDir . '/scripts/datasets.json');
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Only seed the first N datasets');
        $this->addOption('doi', null, InputOption::VALUE_REQUIRED, 'Only seed this DOI (original or test prefix)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $target = (string) ($_ENV['DATACITE_URL'] ?? '');
        $prefix = (string) ($_ENV['DATACITE_PREFIX'] ?? '');
        if (!str_contains($target, 'test.datacite.org') || $prefix === '') {
            $io->error('DATACITE_URL must be the test DataCite (api.test.datacite.org) and DATACITE_PREFIX must be set. Aborting.');
            return Command::FAILURE;
        }

        $file = (string) $input->getOption('file');
        $datasets = is_readable($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (!is_array($datasets)) {
            $io->error(sprintf('Cannot read a JSON list of datasets from %s.', $file));
            return Command::FAILURE;
        }

        $wanted = $input->getOption('doi') ? $this->suffix((string) $input->getOption('doi')) : null;
        $limit = (int) $input->getOption('limit');
        $auth = DataCiteAuth::getAuthConfig();
        $created = $failed = 0;

        foreach ($datasets as $entry) {
            $realDoi = (string) ($entry['doi'] ?? '');
            if ($realDoi === '' || !str_contains($realDoi, '/') || str_starts_with(strtoupper($realDoi), 'DRAFT-')) {
                continue;
            }
            if ($wanted !== null && $this->suffix($realDoi) !== $wanted) {
                continue;
            }
            if ($limit > 0 && $created + $failed >= $limit) {
                break;
            }

            $testDoi = $prefix . '/' . substr($realDoi, strpos($realDoi, '/') + 1);
            try {
                $response = $this->httpClient->request('POST', $target . 'dois', [
                    'json' => ['data' => ['type' => 'dois', 'attributes' => [
                        'doi' => $testDoi,
                        'event' => 'publish',
                        // Deliberately stale URL so the refresh visibly fixes it.
                        'url' => 'https://example.org/old-landing-page/' . $testDoi,
                        'xml' => base64_encode($this->buildLegacyXml($entry, $testDoi)),
                    ]]],
                    'auth_basic' => $auth,
                    'timeout' => 30,
                ]);
                if ($response->getStatusCode() !== 201) {
                    throw new \RuntimeException($response->getStatusCode() . ': ' . $response->getContent(false));
                }
                ++$created;
                $io->writeln(sprintf('<info>OK</info>   %s -> %s', $realDoi, $testDoi));
            } catch (\Throwable $e) {
                ++$failed;
                $io->writeln(sprintf('<error>FAIL</error> %s: %s', $realDoi, $e->getMessage()));
            }
        }

        if ($created + $failed === 0) {
            $io->warning('No matching dataset found in ' . $file);
            return Command::SUCCESS;
        }
        $io->success(sprintf('%d created, %d failed.', $created, $failed));

        return $failed > 0 ? Command::FAILURE : Command::SUCCESS;
    }

    private function suffix(string $doi): string
    {
        return strtolower(substr($doi, (int) strpos($doi, '/') + 1));
    }

    private function esc(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_XML1, 'UTF-8');
    }

    /**
     * XML as produced by the previous version of the project (Postprocessing_publish), from an old dump
     * entry: kernel-4 schema, "LASTNAME Firstname" creators, up to 3 subjects, abstract only,
     * publisher as stored, Issued date (year), no language, version 1. Missing fields are skipped.
     */
    private function buildLegacyXml(array $entry, string $doi): string
    {
        $xml = new \SimpleXMLElement('<resource xmlns="http://datacite.org/schema/kernel-4" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:schemaLocation="http://datacite.org/schema/kernel-4 http://schema.datacite.org/meta/kernel-4/metadata.xsd"/>');

        $identifier = $xml->addChild('identifier', $this->esc($doi));
        $identifier->addAttribute('identifierType', 'DOI');

        $creators = $xml->addChild('creators');
        foreach ((array) ($entry['auteur'] ?? []) as $author) {
            $name = trim((string) ($author['displayName'] ?? ''));
            if ($name === '') {
                $name = trim(($author['lastname'] ?? '') . ' ' . ($author['firstname'] ?? ''));
            }
            if ($name === '') {
                continue;
            }
            $creator = $creators->addChild('creator');
            $creator->addChild('creatorName', $this->esc($name));
            if (!empty($author['orcid'])) {
                $id = $creator->addChild('nameIdentifier', $this->esc('https://orcid.org/' . $author['orcid']));
                $id->addAttribute('schemeURI', 'http://orcid.org/');
                $id->addAttribute('nameIdentifierScheme', 'ORCID');
            }
        }
        if (count($creators->children()) === 0) {
            $creators->addChild('creator')->addChild('creatorName', 'Unknown');
        }

        $xml->addChild('titles')->addChild('title', $this->esc($entry['title'] ?? $doi));

        if (!empty($entry['publisher'])) {
            $xml->addChild('publisher', $this->esc($entry['publisher']));
        }

        $year = !empty($entry['createdAt']) ? date('Y', (int) strtotime((string) $entry['createdAt'])) : date('Y');
        $xml->addChild('publicationYear', $year);

        $subjects = array_slice(array_filter((array) ($entry['categorySource'] ?? [])), 0, 3);
        if ($subjects !== []) {
            $subjectsNode = $xml->addChild('subjects');
            foreach ($subjects as $subject) {
                $subjectsNode->addChild('subject', $this->esc($subject));
            }
        }

        $xml->addChild('resourceType', 'Dataset')->addAttribute('resourceTypeGeneral', 'Dataset');
        $xml->addChild('version', '1');
        $xml->addChild('dates')->addChild('date', $year)->addAttribute('dateType', 'Issued');

        if (!empty($entry['description'])) {
            $descriptions = $xml->addChild('descriptions');
            $descriptions->addChild('description', $this->esc($entry['description']))->addAttribute('descriptionType', 'Abstract');
        }

        return $xml->asXML();
    }
}
