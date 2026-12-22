<?php

namespace App\Tests\Service;

use App\Entity\Category;
use App\Entity\Dataset;
use App\Repository\CategoryRepository;
use App\Repository\DatasetRepository;
use App\Service\DataSetService;
use App\Service\EmbeddingTokenService;
use App\Service\EarthPortalAnnotatorService;
use App\Service\MailService;
use App\Service\SearchService;
use Doctrine\ORM\EntityManagerInterface;
use FOS\ElasticaBundle\Finder\PaginatedFinderInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class DataSetServiceXmlTest extends TestCase
{
    private DataSetService $service;
    private SearchService $searchService;
    private \Elastica\Client $esClient;
    private \Elastica\Index $esIndex;
    private \App\Service\DataciteRegistrar $dataciteRegistrar;

    protected function setUp(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($this->createMock(DatasetRepository::class));

        $this->searchService = $this->createMock(SearchService::class);
        $this->searchService->method('findAffiliationName')->willReturn('Example University');
        $this->searchService->method('findRor')->willReturn('01xyzab12');

        $this->esIndex = $this->createMock(\Elastica\Index::class);
        $this->esClient = $this->createMock(\Elastica\Client::class);
        $this->esClient->method('getIndex')->willReturn($this->esIndex);

        $this->dataciteRegistrar = $this->createMock(\App\Service\DataciteRegistrar::class);

        $this->service = new DataSetService(
            $em,
            $this->createMock(HttpClientInterface::class),
            $this->createMock(LoggerInterface::class),
            $this->createMock(CategoryRepository::class),
            $this->createMock(PaginatedFinderInterface::class),
            $this->createMock(MailService::class),
            $this->searchService,
            $this->createMock(EmbeddingTokenService::class),
            $this->createMock(\Symfony\Component\Messenger\MessageBusInterface::class),
            $this->createMock(\App\Service\OutBoxStatusUpdater::class),
            $this->esClient,
            $this->dataciteRegistrar
        );
    }

    /** Build a fully populated, realistic Dataset entity for XML export tests. */
    private function makeCompleteDataset(): Dataset
    {
        $dataset = new Dataset();
        $dataset->setDoi('10.1234/ABCD-1234');
        $dataset->setVersion('v1');
        $dataset->setCreatedAt(new \DateTimeImmutable('2024-03-15'));
        $dataset->setUpdatedAt(new \DateTimeImmutable('2024-04-01'));

        $category = new Category();
        $category->setName('Geology');
        $dataset->addCategory($category);

        $dataset->setDoc([
            ['original' => 'samples.csv', 'saved' => 'samples_x1.csv'],
            ['original' => 'readme.pdf', 'saved' => 'readme_x2.pdf'],
        ]);

        $dataset->setMetadata([
            'title' => 'Soil erosion measurements 2023',
            'subtitle' => 'A regional survey',
            'description' => 'Detailed measurements of soil erosion across sample sites.',
            'language' => 'English',
            'license' => 'Creative Commons Attribution Alone',
            'publisher' => '3',
            'auteur' => [
                [
                    'firstname' => 'Marie',
                    'lastname' => 'Curie',
                    'orcid' => '0000-0001-2345-6789',
                    'institution' => '3',
                ],
            ],
            'keywords' => ['erosion', 'soil'],
            'sampleType' => ['soil'],
            "citationDoi" => [["doi" => "10.5555/other-dataset","author" => "Curie, Marie", "title" => "Related dataset"]],
            'igsn' => 'IGSN12345',
            'fundings' => ['7'],
        ]);

        return $dataset;
    }

    public function testGenerateXmlIncludesDoiAsIdentifier(): void
    {
        $dataset = $this->makeCompleteDataset();
        $xml = $this->service->generateXML($dataset);

        $this->assertSame('10.1234/ABCD-1234', (string) $xml->identifier);
        $this->assertSame('DOI', (string) $xml->identifier['identifierType']);
    }

    public function testGenerateXmlIncludesCreatorWithOrcid(): void
    {
        $dataset = $this->makeCompleteDataset();
        $xml = $this->service->generateXML($dataset);

        $creator = $xml->creators->creator;
        $this->assertSame('Marie', (string) $creator->givenName);
        $this->assertSame('Curie', (string) $creator->familyName);
        $this->assertStringContainsString('0000-0001-2345-6789', (string) $creator->nameIdentifier);
        $this->assertSame('ORCID', (string) $creator->nameIdentifier['nameIdentifierScheme']);
    }

    public function testGenerateXmlIncludesNamedContributorsOnly(): void
    {
        $dataset = $this->makeCompleteDataset();
        $dataset->setMetadata(array_merge($dataset->getMetadata(), [
            'contributors' => [
                ['firstname' => 'Ada', 'lastname' => 'Lovelace', 'email' => 'private@example.org', 'orcid' => '0000-0001-2345-6789', 'institution' => '3', 'type' => ['Other']],
                ['email' => 'other@example.org'],
            ],
        ]));

        $xml = $this->service->generateXML($dataset);
        self::assertCount(1, $xml->contributors->contributor);
        $contributor = $xml->contributors->contributor;
        self::assertSame('Other', (string) $contributor['contributorType']);
        self::assertSame('Lovelace, Ada', (string) $contributor->contributorName);
        self::assertSame('Example University', (string) $contributor->affiliation);
        self::assertStringNotContainsString('example.org', $xml->asXML());
    }

    public function testGenerateXmlIncludesTitleAndSubtitle(): void
    {
        $dataset = $this->makeCompleteDataset();
        $xml = $this->service->generateXML($dataset);

        $titles = $xml->titles->title;
        $this->assertSame('Soil erosion measurements 2023', (string) $titles[0]);
        $this->assertSame('A regional survey', (string) $titles[1]);
        $this->assertSame('Subtitle', (string) $titles[1]['titleType']);
    }

    public function testGenerateXmlIncludesCategoryAsSubject(): void
    {
        $dataset = $this->makeCompleteDataset();
        $xml = $this->service->generateXML($dataset);

        $this->assertSame('Geology', (string) $xml->subjects->subject);
    }

    public function testGenerateXmlIncludesFileFormatsWithoutDuplicates(): void
    {
        $dataset = $this->makeCompleteDataset();
        $xml = $this->service->generateXML($dataset);

        $formats = array_map('strval', iterator_to_array($xml->formats->format, false));
        $this->assertSame(['csv', 'pdf'], $formats);
    }

    public function testGenerateXmlUsesOneSizesElementForLocalFiles(): void
    {
        $dataset = $this->makeCompleteDataset();
        $dataset->setDoc([
            ['original' => 'samples.csv', 'url' => __FILE__],
            ['original' => 'missing.txt', 'url' => __DIR__ . '/missing-file-for-xml-test'],
        ]);

        $xml = $this->service->generateXML($dataset);

        self::assertCount(1, $xml->sizes);
        self::assertCount(1, $xml->sizes->size);
        self::assertNotSame('', (string) $xml->sizes->size);
    }

    public function testMergeDoesNotDuplicateGeneratedRelatedIdentifiers(): void
    {
        $dataset = $this->makeCompleteDataset();
        $dataset->setMetadata(array_merge($dataset->getMetadata(), [
            'swhid' => 'swh:1:cnt:1234',
            'RAiD' => '10.11148/example',
            'pidinst' => '21.T11148/example',
        ]));
        $generated = $this->service->generateXML($dataset);
        $existing = new \SimpleXMLElement($generated->asXML());
        $version = $existing->relatedIdentifiers->addChild('relatedIdentifier', '10.1234/older');
        $version->addAttribute('relatedIdentifierType', 'DOI');
        $version->addAttribute('relationType', 'IsNewVersionOf');

        $merge = new \ReflectionMethod(DataSetService::class, 'mergeExistingDataciteXml');
        $merge->invoke($this->service, $generated, $existing->asXML());
        $merge->invoke($this->service, $generated, $existing->asXML());

        $values = array_map('strval', iterator_to_array($generated->relatedIdentifiers->relatedIdentifier, false));
        self::assertSame(1, count(array_keys($values, 'swh:1:cnt:1234', true)));
        self::assertSame(1, count(array_keys($values, '10.11148/example', true)));
        self::assertSame(1, count(array_keys($values, '21.T11148/example', true)));
        self::assertSame(1, count(array_keys($values, '10.1234/older', true)));
    }

    public function testRefreshSendsCorrectedXmlAndPreservesVersionLinks(): void
    {
        $dataset = $this->makeCompleteDataset();
        $dataset->setDoc([['original' => 'samples.csv', 'url' => __FILE__]]);
        $dataset->setMetadata(array_merge($dataset->getMetadata(), [
            'project' => 'Project & test',
            'swhid' => 'swh:1:cnt:1234',
        ]));
        $existing = $this->service->generateXML($dataset);
        $version = $existing->relatedIdentifiers->addChild('relatedIdentifier', '10.1234/older');
        $version->addAttribute('relatedIdentifierType', 'DOI');
        $version->addAttribute('relationType', 'IsNewVersionOf');

        $getResponse = $this->createMock(\Symfony\Contracts\HttpClient\ResponseInterface::class);
        $getResponse->method('getStatusCode')->willReturn(200);
        $getResponse->method('toArray')->willReturn(['data' => ['attributes' => ['xml' => base64_encode($existing->asXML())]]]);
        $putResponse = $this->createMock(\Symfony\Contracts\HttpClient\ResponseInterface::class);
        $putResponse->method('getStatusCode')->willReturn(200);
        $http = $this->createMock(HttpClientInterface::class);
        $requests = [];
        $http->expects(self::exactly(2))->method('request')->willReturnCallback(
            static function (string $method, string $url, array $options) use (&$requests, $getResponse, $putResponse) {
                $requests[] = [$method, $url, $options];
                return $method === 'GET' ? $getResponse : $putResponse;
            }
        );
        $earthPortal = $this->createMock(EarthPortalAnnotatorService::class);
        $earthPortal->method('hasExactKeyword')->willReturn(false);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($this->createMock(DatasetRepository::class));
        $service = new DataSetService(
            $em, $http, $this->createMock(LoggerInterface::class), $this->createMock(CategoryRepository::class),
            $this->createMock(PaginatedFinderInterface::class), $this->createMock(MailService::class),
            $this->searchService, $this->createMock(EmbeddingTokenService::class),
            $this->createMock(\Symfony\Component\Messenger\MessageBusInterface::class),
            $this->createMock(\App\Service\OutBoxStatusUpdater::class), $this->esClient, $this->dataciteRegistrar, $earthPortal
        );
        $previousEnv = $_ENV;
        try {
            $_ENV['DATACITE_URL'] = 'https://example.org/';
            $_ENV['FRONTEND_LINK'] = 'https://example.org';
            $_ENV['DATACITE_USERNAME'] = 'test';
            $_ENV['DATACITE_PASSWORD'] = 'test';
            $service->refreshDatacite($dataset, false, true);
        } finally {
            $_ENV = $previousEnv;
        }

        self::assertSame('GET', $requests[0][0]);
        self::assertSame('PUT', $requests[1][0]);
        self::assertSame(['test', 'test'], $requests[0][2]['auth_basic']);
        self::assertSame(['test', 'test'], $requests[1][2]['auth_basic']);
        self::assertSame('https://example.org/dois/10.1234/ABCD-1234', $requests[1][1]);
        $xml = new \SimpleXMLElement(base64_decode($requests[1][2]['json']['data']['attributes']['xml'], true));
        self::assertCount(1, $xml->sizes);
        $descriptions = array_map('strval', iterator_to_array($xml->descriptions->description, false));
        self::assertContains('Project - Project & test', $descriptions);
        $values = array_map('strval', iterator_to_array($xml->relatedIdentifiers->relatedIdentifier, false));
        self::assertSame(1, count(array_keys($values, 'swh:1:cnt:1234', true)));
        self::assertSame(1, count(array_keys($values, '10.1234/older', true)));
    }

    public function testGenerateXmlAddsEarthPortalSchemeOnlyToVerifiedKeywords(): void
    {
        $dataset = $this->makeCompleteDataset();
        $dataset->setMetadata(array_merge($dataset->getMetadata(), [
            'keywords' => ['soil', 'my own term'],
            'earthPortalKeywords' => ['soil', 'gone'],
        ]));

        $xml = $this->service->generateXML($dataset);

        $bySubject = [];
        foreach ($xml->subjects->subject as $subject) {
            if ((string) $subject['subjectScheme'] === 'sampleType') {
                continue;
            }
            $bySubject[(string) $subject] = $subject;
        }
        $this->assertSame('EarthPortal', (string) $bySubject['soil']['subjectScheme']);
        $this->assertSame('https://earthportal.eu/', (string) $bySubject['soil']['schemeURI']);
        $this->assertFalse(isset($bySubject['soil']['valueURI']));
        $this->assertCount(0, $bySubject['my own term']->attributes());
        $this->assertArrayNotHasKey('gone', $bySubject);
    }

    public function testSavedKeywordFlagsAreNormalizedAndUsedInXml(): void
    {
        $input = [
            'keywords' => [' soil ', 'water', 'custom'],
            'earthPortalKeywords' => [' soil ', 'soil', 'removed'],
            'keywordUris' => ['water' => 'https://example.org/old'],
        ];
        $method = new \ReflectionMethod(DataSetService::class, 'createMetadataWithoutEmbedding');
        [$metadata] = $method->invoke($this->service, $input);
        self::assertSame(['soil', 'water', 'custom'], $metadata['keywords']);
        self::assertSame(['soil'], $metadata['earthPortalKeywords']);
        self::assertArrayNotHasKey('keywordUris', $metadata);

        $dataset = $this->makeCompleteDataset();
        $dataset->setMetadata(array_merge($dataset->getMetadata(), $metadata));
        $xml = $this->service->generateXML($dataset);
        $subjects = [];
        foreach ($xml->subjects->subject as $subject) {
            if ((string) $subject['subjectScheme'] !== 'sampleType') {
                $subjects[(string) $subject] = $subject;
            }
        }
        self::assertSame('EarthPortal', (string) $subjects['soil']['subjectScheme']);
        self::assertSame('https://earthportal.eu/', (string) $subjects['soil']['schemeURI']);
        self::assertSame('', (string) $subjects['water']['subjectScheme']);
        self::assertSame('', (string) $subjects['custom']['subjectScheme']);
        self::assertFalse(isset($subjects['soil']['valueURI']));
    }

    public function testInvalidKeywordVerificationListIsRejected(): void
    {
        $method = new \ReflectionMethod(DataSetService::class, 'createMetadataWithoutEmbedding');

        $this->expectException(\InvalidArgumentException::class);
        $method->invoke($this->service, ['keywords' => ['soil'], 'earthPortalKeywords' => 'not a list']);
    }

    public function testDraftMetadataKeepsOnlyCurrentVerifiedKeywords(): void
    {
        $response = $this->createMock(\Symfony\Contracts\HttpClient\ResponseInterface::class);
        $response->method('toArray')->willReturn(['embedding' => array_fill(0, 384, 0.1)]);
        $http = $this->createMock(HttpClientInterface::class);
        $http->method('request')->willReturn($response);
        (new \ReflectionProperty(DataSetService::class, 'httpClient'))->setValue($this->service, $http);
        $previousUrl = $_ENV['EMBEDDING_URL'] ?? null;
        $_ENV['EMBEDDING_URL'] = 'http://embedding.example/embed';
        try {
            $method = new \ReflectionMethod(DataSetService::class, 'createMetadata');
            [$metadata] = $method->invoke($this->service, [
                'keywords' => ['soil', 'water'],
                'earthPortalKeywords' => ['water', 'deleted'],
                'keywordUris' => ['soil' => 'https://example.org/legacy'],
                'authors' => [['firstname' => ' mARIE ', 'lastname' => ' cURIE ']],
                'contributors' => [['firstname' => ' aDA ', 'lastname' => ' lOVELACE ']],
            ]);
        } finally {
            if ($previousUrl === null) {
                unset($_ENV['EMBEDDING_URL']);
            } else {
                $_ENV['EMBEDDING_URL'] = $previousUrl;
            }
        }

        self::assertSame(['water'], $metadata['earthPortalKeywords']);
        self::assertArrayNotHasKey('keywordUris', $metadata);
        self::assertSame('Marie', $metadata['auteur'][0]['firstname']);
        self::assertSame('Curie', $metadata['auteur'][0]['lastname']);
        self::assertSame('Ada', $metadata['contributors'][0]['firstname']);
        self::assertSame('Lovelace', $metadata['contributors'][0]['lastname']);
    }

    public function testAuthorsAndContributorsNamesAreNormalized(): void
    {
        $input = [
            'authors' => [['firstname' => ' mARIE ', 'lastname' => ' cURIE ']],
            'contributors' => [
                ['firstname' => ' aDA ', 'lastname' => ' lOVELACE ', 'name' => ' lOVELACE '],
            ],
        ];
        $method = new \ReflectionMethod(DataSetService::class, 'createMetadataWithoutEmbedding');
        [$metadata] = $method->invoke($this->service, $input);

        self::assertSame('Marie', $metadata['auteur'][0]['firstname']);
        self::assertSame('Curie', $metadata['auteur'][0]['lastname']);
        self::assertSame('Ada', $metadata['contributors'][0]['firstname']);
        self::assertSame('Lovelace', $metadata['contributors'][0]['lastname']);
        self::assertSame('Lovelace', $metadata['contributors'][0]['name']);
    }

    public function testRefreshRechecksStoredAndLegacyKeywords(): void
    {
        $dataset = $this->makeCompleteDataset();
        $dataset->setMetadata(array_merge($dataset->getMetadata(), [
            'keywords' => ['soil', 'water', 'unknown'],
            'keywordUris' => ['soil' => 'https://old.example.org/soil', 'water' => 'https://old.example.org/water'],
            'earthPortalKeywords' => ['water'],
        ]));
        $earthPortal = $this->createMock(EarthPortalAnnotatorService::class);
        $earthPortal->expects(self::exactly(3))->method('hasExactKeyword')->willReturnCallback(
            static fn (string $keyword) => $keyword === 'soil'
        );
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($this->createMock(DatasetRepository::class));
        $http = $this->createMock(HttpClientInterface::class);
        $response = $this->createMock(\Symfony\Contracts\HttpClient\ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(404);
        $http->expects(self::once())->method('request')->willReturn($response);
        $service = new DataSetService(
            $em, $http, $this->createMock(LoggerInterface::class), $this->createMock(CategoryRepository::class),
            $this->createMock(PaginatedFinderInterface::class), $this->createMock(MailService::class),
            $this->searchService, $this->createMock(EmbeddingTokenService::class),
            $this->createMock(\Symfony\Component\Messenger\MessageBusInterface::class),
            $this->createMock(\App\Service\OutBoxStatusUpdater::class), $this->esClient, $this->dataciteRegistrar, $earthPortal
        );
        $previousEnv = $_ENV;
        try {
            $_ENV['DATACITE_URL'] = 'https://example.org/';
            $_ENV['FRONTEND_LINK'] = 'https://example.org';
            $_ENV['DATACITE_USERNAME'] = 'test';
            $_ENV['DATACITE_PASSWORD'] = 'test';
            $payload = $service->refreshDatacite($dataset, true);
            $publishedXml = $service->generateXML($dataset);
        } finally {
            $_ENV = $previousEnv;
        }

        $xml = new \SimpleXMLElement(base64_decode($payload['data']['attributes']['xml'], true));
        $subjects = [];
        foreach ($xml->subjects->subject as $subject) {
            if ((string) $subject['subjectScheme'] === 'sampleType') {
                continue;
            }
            $subjects[(string) $subject] = $subject;
        }
        self::assertSame('EarthPortal', (string) $subjects['soil']['subjectScheme']);
        self::assertSame('https://earthportal.eu/', (string) $subjects['soil']['schemeURI']);
        self::assertSame('', (string) $subjects['soil']['valueURI']);
        self::assertSame('', (string) $subjects['water']['subjectScheme']);
        self::assertSame('', (string) $subjects['water']['valueURI']);
        self::assertSame('', (string) $subjects['unknown']['valueURI']);
        self::assertSame('https://old.example.org/soil', $dataset->getMetadata()['keywordUris']['soil']);
        $publishedSubjects = [];
        foreach ($publishedXml->subjects->subject as $subject) {
            if ((string) $subject['subjectScheme'] !== 'sampleType') {
                $publishedSubjects[(string) $subject] = $subject;
            }
        }
        self::assertSame('', (string) $publishedSubjects['soil']['subjectScheme']);
        self::assertSame('EarthPortal', (string) $publishedSubjects['water']['subjectScheme']);
    }

    public function testGenerateXmlDoesNotUseLegacyOntologyUris(): void
    {
        $dataset = $this->makeCompleteDataset();
        $dataset->setMetadata(array_merge($dataset->getMetadata(), [
            'keywordUris' => ['soil' => 'https://saref.etsi.org/saref4watr/Water'],
        ]));
        $xml = $this->service->generateXML($dataset);
        foreach ($xml->subjects->subject as $subject) {
            if ((string) $subject === 'soil' && (string) $subject['subjectScheme'] !== 'sampleType') {
                self::assertSame('', (string) $subject['valueURI']);
                return;
            }
        }
        self::fail('Keyword subject was not generated.');
    }

    public function testGenerateXmlIncludesLicenseRights(): void
    {
        $dataset = $this->makeCompleteDataset();
        $dataset->setMetadata(array_merge($dataset->getMetadata(), [
            'license' => 'Creative Commons Attribution Alone',
        ]));
        $xml = $this->service->generateXML($dataset);

        $rights = $xml->rightsList->rights;
        $this->assertSame('Creative Commons Attribution 4.0 International', (string) $rights);
        $this->assertSame('CC-BY-4.0', (string) $rights['rightsIdentifier']);
        $this->assertSame('SPDX', (string) $rights['rightsIdentifierScheme']);
        $this->assertSame('https://creativecommons.org/licenses/by/4.0/', (string) $rights['rightsURI']);
    }

    public function testGenerateXmlOmitsRightsForUnknownLicense(): void
    {
        $dataset = $this->makeCompleteDataset();
        $dataset->setMetadata(array_merge($dataset->getMetadata(), [
            'license' => 'Some unknown license',
        ]));
        $xml = $this->service->generateXML($dataset);

        $this->assertCount(0, $xml->rightsList->rights);
    }

    public function testGenerateXmlAddsEmbargoDateWhenPresent(): void
    {
        $dataset = $this->makeCompleteDataset();
        $metadata = $dataset->getMetadata();
        $metadata['embargoDate'] = '2024-06-01';
        $dataset->setMetadata($metadata);

        $xml = $this->service->generateXML($dataset);

        $found = false;
        foreach ($xml->dates->date as $date) {
            if ((string) $date['dateType'] === 'Available') {
                $this->assertSame('2024-06-01', (string) $date);
                $found = true;
            }
        }
        $this->assertTrue($found, 'Expected an Available date node for embargoDate');
    }

    public function testGenerateXmlIncludesRelatedIdentifiersForCitationDoiAndIgsn(): void
    {
        $dataset = $this->makeCompleteDataset();
        $xml = $this->service->generateXML($dataset);

        $related = $xml->relatedIdentifiers->relatedIdentifier;
        $values = array_map('strval', iterator_to_array($related, false));

        $this->assertContains('10.5555/other-dataset', $values);
        $this->assertContains('IGSN12345', $values);
    }

    public function testGenerateXmlVersionStripsVPrefixAndAppendsPointZero(): void
    {
        $dataset = $this->makeCompleteDataset(); // version 'v1'
        $xml = $this->service->generateXML($dataset);

        $this->assertSame('1.0', (string) $xml->version);
    }

    public function testGenerateXmlDraftWithMissingField(): void
    {
        $dataset = new Dataset();
        $dataset->setDoi('10.1234/MINIMAL');
        $dataset->setVersion('v0');
        $dataset->setCreatedAt(new \DateTimeImmutable('2024-01-01'));
        $dataset->setUpdatedAt(new \DateTimeImmutable('2024-01-01'));
        $dataset->setDoc([]);
        $dataset->setMetadata(['title' => 'Minimal dataset', 'license' => '']);

        // Should not throw despite missing publisher, authors, keywords, etc.
        $xml = $this->service->generateXML($dataset);

        $this->assertSame(
            'Minimal dataset',
            (string) $xml->titles->title
        );
    }

    public function testGenerateXmlDatasetWithMissingField(): void
    {
        $dataset = new Dataset();
        $dataset->setDoi('10.1234/MINIMAL');
        $dataset->setVersion('v1');
        $dataset->setCreatedAt(new \DateTimeImmutable('2024-01-01'));
        $dataset->setUpdatedAt(new \DateTimeImmutable('2024-01-01'));
        $dataset->setDoc([]);
        $dataset->setMetadata(['title' => 'Minimal dataset', 'license' => '']);

        // Should throw despite missing publisher, authors, keywords, etc.
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Missing required metadata field "language" for dataset 10.1234/MINIMAL (version v1)');
        $xml = $this->service->generateXML($dataset);

        $this->assertSame(
            'Minimal dataset',
            (string) $xml->titles->title
        );
    }


    // -----------------------------------------------------------------
    // Dublin Core
    // -----------------------------------------------------------------

    public function testGenerateDublinCoreIncludesDoiAsIdentifier(): void
    {
        $dataset = $this->makeCompleteDataset();
        $xml = $this->service->generateDublinCore($dataset);

        $dc = $xml->children('http://purl.org/dc/elements/1.1/');
        $identifiers = array_map('strval', iterator_to_array($dc->identifier, false));

        $this->assertContains('doi:10.1234/ABCD-1234', $identifiers);
    }

    public function testGenerateDublinCoreIncludesTitleAndCreator(): void
    {
        $dataset = $this->makeCompleteDataset();
        $xml = $this->service->generateDublinCore($dataset);
        $dc = $xml->children('http://purl.org/dc/elements/1.1/');

        $titles = array_map('strval', iterator_to_array($dc->title, false));
        $this->assertContains('Soil erosion measurements 2023', $titles);

        $creators = array_map('strval', iterator_to_array($dc->creator, false));
        $this->assertContains('Curie, Marie', $creators);
    }

    public function testGenerateDublinCoreIncludesLicenseAsRights(): void
    {
        $dataset = $this->makeCompleteDataset();
        $xml = $this->service->generateDublinCore($dataset);
        $dc = $xml->children('http://purl.org/dc/elements/1.1/');

        $rights = array_map('strval', iterator_to_array($dc->rights, false));
        $this->assertSame(['Creative Commons Attribution 4.0 International'], $rights);
    }

    public function testGenerateDublinCoreHandlesMissingOptionalFieldsGracefully(): void
    {
        $dataset = new Dataset();
        $dataset->setDoi('10.1234/MINIMAL');
        $dataset->setVersion('v1');
        $dataset->setCreatedAt(new \DateTimeImmutable('2024-01-01'));
        $dataset->setUpdatedAt(new \DateTimeImmutable('2024-01-01'));
        $dataset->setDoc([]);
        $dataset->setMetadata(['title' => 'Minimal dataset', 'license' => '']);

        // Should not throw despite missing publisher, authors, keywords, etc.
        $xml = $this->service->generateDublinCore($dataset);

        $this->assertSame(
            'Minimal dataset',
            (string) $xml->children('http://purl.org/dc/elements/1.1/')->title
        );
    }

    public function testGenerateDublinCoreDraftWithMissingField(): void
    {
        $dataset = new Dataset();
        $dataset->setDoi('10.1234/MINIMAL');
        $dataset->setVersion('v0');
        $dataset->setCreatedAt(new \DateTimeImmutable('2024-01-01'));
        $dataset->setUpdatedAt(new \DateTimeImmutable('2024-01-01'));
        $dataset->setDoc([]);
        $dataset->setMetadata(['title' => 'Minimal dataset', 'license' => '']);

        // Should not throw despite missing publisher, authors, keywords, etc.
        $xml = $this->service->generateDublinCore($dataset);

        $this->assertSame(
            'Minimal dataset',
            (string) $xml->children('http://purl.org/dc/elements/1.1/')->title
        );
    }
}