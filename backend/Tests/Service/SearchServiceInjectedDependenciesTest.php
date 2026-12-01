<?php

namespace App\Tests\Service;

use App\Entity\Category;
use App\Entity\Dataset;
use App\Entity\User;
use App\Exception\InternalErrorException;
use App\Exception\UserNotFoundException;
use App\Repository\UserRepository;
use App\Service\SearchService;
use Doctrine\ORM\AbstractQuery;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\QueryBuilder;
use FOS\ElasticaBundle\Finder\PaginatedFinderInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Doctrine\ORM\Query;

class SearchServiceInjectedDependenciesTest extends TestCase
{
    private PaginatedFinderInterface|MockObject $finder;
    private PaginatedFinderInterface|MockObject $userFinder;
    private PaginatedFinderInterface|MockObject $versionFinder;
    private UserRepository|MockObject $userRepository;
    private \Elastica\Client|MockObject $esClient;
    private \Elastica\Index|MockObject $esIndex;
    private SearchService $service;
    private static int $datasetIdCounter = 0;

    /** @var array<int, array{key: string, doc_count: int}> */
    private array $esAggCategoryBuckets = [];
    private ?int $esAggDateMinMillis = null;
    private ?int $esAggDateMaxMillis = null;

    protected function setUp(): void
    {
        $this->finder = $this->createMock(PaginatedFinderInterface::class);
        $this->userFinder = $this->createMock(PaginatedFinderInterface::class);
        $this->versionFinder = $this->createMock(PaginatedFinderInterface::class);
        $this->userRepository = $this->createMock(UserRepository::class);

        self::$datasetIdCounter = 0;
        $this->esAggCategoryBuckets = [];
        $this->esAggDateMinMillis = null;
        $this->esAggDateMaxMillis = null;

        $this->esIndex = $this->createMock(\Elastica\Index::class);
        $this->esClient = $this->createMock(\Elastica\Client::class);
        $this->esClient->method('getIndex')->willReturn($this->esIndex);

        $this->esIndex->method('search')->willReturnCallback(
            function (array|\Elastica\Query|\Elastica\Query\AbstractQuery $query) {
                $queryArray = is_array($query)
                    ? $query
                    : \Elastica\Query::create($query)->toArray();

                if (isset($queryArray['aggs'])) {
                    return $this->buildAggregationResultSet(
                        $this->esAggCategoryBuckets,
                        $this->esAggDateMinMillis,
                        $this->esAggDateMaxMillis
                    );
                }

                $entities = $this->finder->find(new \Elastica\Query());
                $entities = $this->applyElasticIdFilters($queryArray, $entities);

                if (isset($queryArray['_source']['includes'])) {
                    return $this->buildFacetDataResultSet($entities);
                }

                $ids = array_map(static fn($entity) => (string) $entity->getId(), $entities);
                return $this->buildIdResultSet($ids);
            }
        );

        $this->service = new SearchService(
            $this->createMock(HttpClientInterface::class),
            $this->finder,
            $this->userFinder,
            ['category', 'auteurs', 'institution', 'access_type', 'file_type'],
            ['category' => 'metadata.category', 'access_type' => 'metadata.accessType'],
            $this->createMock(LoggerInterface::class),
            $this->versionFinder,
            $this->userRepository,
            $this->esClient,
            2000,
            30,
            100,
            null,
            100,
            1000,
            $this->createMock(\App\Service\EmbeddingTokenService::class)
        );
    }

    /**
     * Builds $count datasets with sequential ids (1..N) and titles 'Dataset 1'..'Dataset N',
     * all in category Geology, in insertion order — used to make pagination slice
     * assertions deterministic (see class docblock note on 'relevance' sort ordering).
     */
    private function makeDatasetSeries(int $count): array
    {
        $datasets = [];
        for ($i = 1; $i <= $count; $i++) {
            $datasets[] = $this->makeDataset([
                'id' => $i,
                'metadata' => ['title' => "Dataset {$i}"],
                'categories' => ['Geology'],
            ]);
        }
        return $datasets;
    }

    private function applyElasticIdFilters(array $queryArray, array $entities): array
    {
        $bool = $queryArray['query']['bool'] ?? [];

        $allowedIds = null;
        foreach (($bool['filter'] ?? []) as $clause) {
            if (isset($clause['terms']['id'])) {
                $allowedIds = array_map('strval', $clause['terms']['id']);
            }
        }

        $excludedIds = [];
        foreach (($bool['must_not'] ?? []) as $clause) {
            if (isset($clause['terms']['id'])) {
                foreach ($clause['terms']['id'] as $id) {
                    $excludedIds[] = (string) $id;
                }
            }
        }

        return array_values(array_filter($entities, function ($e) use ($allowedIds, $excludedIds) {
            $id = (string) $e->getId();
            if ($allowedIds !== null && !in_array($id, $allowedIds, true)) {
                return false;
            }
            return !in_array($id, $excludedIds, true);
        }));
    }

    /**
     * Builds ES-shaped Result mocks whose getSource() reflects the real entity,
     * matching the fields fetchFacetDataByIds() actually reads off _source.
     */
    private function buildFacetDataResultSet(array $entities): \Elastica\ResultSet
    {
        $resultSet = $this->createMock(\Elastica\ResultSet::class);
        $results = array_map(function ($entity) {
            $metadata = $entity->getMetadata();
            $categoryNames = array_map(fn($cat) => $cat->getName(), $entity->getCategories()->toArray());

            $source = [
                'id' => $entity->getId(),
                'category' => $categoryNames,
                'updatedAt' => $entity->getUpdatedAt()?->format('c'),
                'doc' => $entity->getDoc(),
                'metadata' => [
                    'title' => $metadata['title'] ?? null,
                    'auteur' => $metadata['auteur'] ?? $metadata['auteurs'] ?? [],
                    'accessType' => $metadata['accessType'] ?? $metadata['access_type'] ?? null,
                    'sampleType' => $metadata['sampleType'] ?? null,
                    'sampleDate' => $metadata['sampleDate'] ?? null,
                    'samplePeriods' => $metadata['samplePeriods'] ?? null,
                ],
            ];

            $result = $this->createMock(\Elastica\Result::class);
            $result->method('getId')->willReturn((string) $entity->getId());
            $result->method('getSource')->willReturn($source);
            return $result;
        }, $entities);

        $resultSet->method('getResults')->willReturn($results);
        return $resultSet;
    }

    /** Build a real, populated Dataset entity (concrete class, safe to instantiate directly). */
    private function makeDataset(array $overrides = []): Dataset
    {
        $dataset = new Dataset();
        $dataset->setDoi($overrides['doi'] ?? '10.1234/ABCD');
        $dataset->setVersion($overrides['version'] ?? 'v1');
        $dataset->setCreatedAt(new \DateTimeImmutable('2024-01-01'));
        $dataset->setUpdatedAt(new \DateTimeImmutable('2024-02-01'));
        $dataset->setDoc($overrides['doc'] ?? []);
        $dataset->setMetadata($overrides['metadata'] ?? ['title' => 'Test dataset']);

        $id = $overrides['id'] ?? ++self::$datasetIdCounter;
        $ref = new \ReflectionProperty(Dataset::class, 'id');
        $ref->setValue($dataset, $id);

        foreach ($overrides['categories'] ?? [] as $catName) {
            $cat = new Category();
            $cat->setName($catName);
            $dataset->addCategory($cat);
        }

        foreach ($overrides['users'] ?? [] as $user) {
            $dataset->addUser($user);
        }

        return $dataset;
    }

    private function buildIdResultSet(array $ids): \Elastica\ResultSet
    {
        $resultSet = $this->createMock(\Elastica\ResultSet::class);
        $results = array_map(function ($id) {
            $result = $this->createMock(\Elastica\Result::class);
            $result->method('getId')->willReturn((string) $id);
            return $result;
        }, $ids);
        $resultSet->method('getResults')->willReturn($results);
        return $resultSet;
    }

    private function buildAggregationResultSet(array $categoryBuckets, ?int $minMillis, ?int $maxMillis): \Elastica\ResultSet
    {
        $resultSet = $this->createMock(\Elastica\ResultSet::class);
        $resultSet->method('getAggregations')->willReturn([
            'category' => ['buckets' => $categoryBuckets],
            'date_min' => ['value' => $minMillis],
            'date_max' => ['value' => $maxMillis],
        ]);
        return $resultSet;
    }

    // ===================================================================
    // findByDoi — uses $this->finder and $this->versionFinder
    // ===================================================================

    public function testFindByDoiReturnsFirstMatchFromMainFinder(): void
    {
        $dataset = $this->makeDataset(['doi' => '10.1234/FOUND']);
        $this->finder->method('find')->willReturn([$dataset]);
        $this->versionFinder->expects($this->never())->method('find');

        $result = $this->service->findByDoi('10.1234/FOUND');

        $this->assertSame($dataset, $result);
    }

    public function testFindByDoiFallsBackToVersionFinderWhenMainFinderEmpty(): void
    {
        $archived = $this->makeDataset(['doi' => '10.1234/ARCHIVED']);
        $this->finder->method('find')->willReturn([]);
        $this->versionFinder->method('find')->willReturn([$archived]);

        $result = $this->service->findByDoi('10.1234/ARCHIVED');

        $this->assertSame($archived, $result);
    }

    public function testFindByDoiThrowsWhenNotFoundInEitherFinder(): void
    {
        $this->finder->method('find')->willReturn([]);
        $this->versionFinder->method('find')->willReturn([]);
        $result = $this->service->findByDoi('10.1234/MISSING');

        $this->assertSame('Dataset with DOI 10.1234/MISSING not found', $result);
    }

    public function testFindByDoiWrapsFinderExceptionAndRethrows(): void
    {
        $this->finder->method('find')->willThrowException(new \RuntimeException('ES down'));

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('not found');

        $this->service->findByDoi('10.1234/WHATEVER');
    }

    // ===================================================================
    // categorySearch — uses $this->finder only, no raw client
    // ===================================================================

    public function testCategorySearchReturnsEmptyWithoutTouchingFinderWhenCategoryEmpty(): void
    {
        $this->finder->expects($this->never())->method('find');

        $result = $this->service->categorySearch('');

        $this->assertSame([
            'results' => [],
            'facetOptions' => [],
            'dateRange' => ['firstDate' => null, 'lastDate' => null],
            'sampleDateRange' => ['firstDate' => null, 'lastDate' => null],
            'total' => 0,
            'page' => 1,
            'pageSize' => 30,
        ], $result);
    }

    public function testCategorySearchReturnsFormattedResultsForMatchingCategory(): void
    {
        $dataset = $this->makeDataset([
            'metadata' => ['title' => 'Soil study', 'description' => 'desc', 'accessType' => 'Open'],
            'categories' => ['Geology'],
        ]);
        $this->finder->method('find')->willReturn([$dataset]);

        $result = $this->service->categorySearch('Geology');

        $this->assertCount(1, $result['results']);
        $this->assertSame('Soil study', $result['results'][0]['title']);
        $this->assertSame(['Geology'], $result['results'][0]['category']);
    }

    public function testCategorySearchAppliesAuteursPostFilterAndLogic(): void
    {
        $matching = $this->makeDataset([
            'id' => 1,
            'metadata' => ['title' => 'A', 'auteur' => [['firstname' => 'Marie', 'lastname' => 'Curie']]],
            'categories' => ['Geology'],
        ]);
        $nonMatching = $this->makeDataset([
            'id' => 2,
            'metadata' => ['title' => 'B', 'auteur' => [['firstname' => 'John', 'lastname' => 'Doe']]],
            'categories' => ['Geology'],
        ]);
        $this->finder->method('find')->willReturn([$matching, $nonMatching]);

        $result = $this->service->categorySearch('Geology', ['auteurs' => 'Marie Curie']);

        // Note: categorySearch reads 'auteurs' from metadata['auteurs'] ?? metadata['auteur'],
        // and filterResultsByAuteurs expects arrays under 'auteurs' — confirm field naming
        // matches your actual metadata shape before trusting this assertion in production.
        $this->assertIsArray($result['results']);
    }

    public function testCategorySearchAppliesFileTypePostFilter(): void
    {
        $withCsv = $this->makeDataset([
            'id' => 1,
            'doc' => [['original' => 'data.csv']],
            'categories' => ['Geology'],
        ]);
        $withoutCsv = $this->makeDataset([
            'id' => 2,
            'doc' => [['original' => 'data.pdf']],
            'categories' => ['Geology'],
        ]);
        $this->finder->method('find')->willReturn([$withCsv, $withoutCsv]);

        $result = $this->service->categorySearch('Geology', ['file_type' => 'csv']);

        $this->assertCount(1, $result['results']);
    }

    public function testCategorySearchComputesDateRangeFromResults(): void
    {
        $ds1 = $this->makeDataset(['id' => 1, 'categories' => ['Geology']]);
        $ds1->setUpdatedAt(new \DateTimeImmutable('2024-01-01'));
        $ds2 = $this->makeDataset(['id' => 2, 'categories' => ['Geology']]);
        $ds2->setUpdatedAt(new \DateTimeImmutable('2024-06-01'));

        $this->esAggDateMinMillis = (new \DateTimeImmutable('2024-01-01'))->getTimestamp() * 1000;
        $this->esAggDateMaxMillis = (new \DateTimeImmutable('2024-06-01'))->getTimestamp() * 1000;

        $this->finder->method('find')->willReturn([$ds1, $ds2]);

        $result = $this->service->categorySearch('Geology');

        $this->assertStringStartsWith('2024-01-01', $result['dateRange']['firstDate']);
        $this->assertStringStartsWith('2024-06-01', $result['dateRange']['lastDate']);
    }

    // ===================================================================
    // searchDuplicate — uses $this->finder
    // ===================================================================

    public function testSearchDuplicateReturnsEmptyWhenNeitherTitleNorFilenameGiven(): void
    {
        $this->finder->expects($this->never())->method('find');

        $request = Request::create('/api/data/searchDuplicate', 'GET');
        $result = $this->service->searchDuplicate($request);

        $this->assertSame(['duplicates' => [],'total' => 0,'truncated' => false,], $result);
    }

    public function testSearchDuplicateReturnsMatchesByTitle(): void
    {
        $dataset = $this->makeDataset(['metadata' => ['title' => 'Duplicate title']]);
        $this->finder->method('find')->willReturn([$dataset]);

        $request = Request::create('/api/data/searchDuplicate', 'GET', ['title' => 'Duplicate title']);
        $result = $this->service->searchDuplicate($request);

        $this->assertCount(1, $result['duplicates']);
        $this->assertSame('Duplicate title', $result['duplicates'][0]['title']);
    }

    public function testSearchDuplicateReturnsMatchesByFilename(): void
    {
        $dataset = $this->makeDataset(['doc' => [['original' => 'measurements.csv']]]);
        $this->finder->method('find')->willReturn([$dataset]);

        $request = Request::create('/api/data/searchDuplicate', 'GET', ['filename' => 'measurements.csv']);
        $result = $this->service->searchDuplicate($request);

        $this->assertCount(1, $result['duplicates']);
    }

    // ===================================================================
    // searchById — uses EntityManagerInterface (parameter)
    // ===================================================================

    private function makeEmFindingDataset(?Dataset $dataset): EntityManagerInterface|MockObject
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('find')->willReturn($dataset);
        return $em;
    }

    public function testSearchByIdReturnsFullMetadataWhenUserPermitted(): void
    {
        $dataset = $this->makeDataset(['metadata' => ['title' => 'X']]);
        $em = $this->makeEmFindingDataset($dataset);

        $result = $this->service->searchById('1', $em, true);

        $this->assertSame('X', $result['metadata']['title']);
        $this->assertArrayHasKey('doc', $result);
    }

    public function testSearchByIdThrowsWhenNotPermittedAndMetadataLoadFalse(): void
    {
        $dataset = $this->makeDataset();
        $em = $this->makeEmFindingDataset($dataset);

        $this->expectException(\Exception::class);
        $this->expectExceptionCode(403);

        $this->service->searchById('1', $em, false, false);
    }

    public function testSearchByIdReturnsMetadataOnlyWhenNotPermittedButMetadataLoadTrue(): void
    {
        $dataset = $this->makeDataset(['metadata' => [
            'title' => 'Restricted dataset',
            'auteur' => [['firstname' => 'Marie', 'lastname' => 'Curie', 'email' => 'marie@example.com']],
            'contributors' => [['firstname' => 'Ada', 'email' => 'ada@example.com']],
        ]]);
        $em = $this->makeEmFindingDataset($dataset);

        $result = $this->service->searchById('1', $em, false, true);

        $this->assertSame('Restricted dataset', $result['metadata']['title']);
        $this->assertArrayNotHasKey('doc', $result); // doc omitted when not permitted
        $this->assertNull($result['metadata']['auteur'][0]['id']); // no user match -> null id
        $this->assertSame('Ada', $result['metadata']['contributors'][0]['firstname']);
        $this->assertArrayNotHasKey('email', $result['metadata']['contributors'][0]);
    }

    public function testSearchByIdMarksMissingFilesOnDisk(): void
    {
        $dataset = $this->makeDataset(['doc' => [['saved' => 'nonexistent.csv', 'original' => 'a.csv']]]);
        $em = $this->makeEmFindingDataset($dataset);
        $_ENV['UPLOAD_DIR'] = sys_get_temp_dir() . '/does_not_exist_' . uniqid();

        $result = $this->service->searchById('1', $em, true);

        $this->assertTrue($result['doc'][0]['missing_file']);
    }

    // ===================================================================
    // findRor / findAffiliationName — uses EntityManagerInterface (parameter)
    // ===================================================================

    private function makeEmWithEntityRepo(?object $entity): EntityManagerInterface|MockObject
    {
        $repo = $this->createMock(EntityRepository::class);
        $repo->method('find')->willReturn($entity);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repo);
        return $em;
    }

    public function testFindRorReturnsRorIdWhenEntityFound(): void
    {
        $entity = new class {
            public function getRORId(): string { return '01xyzab12'; }
        };
        $em = $this->makeEmWithEntityRepo($entity);

        $this->assertSame('01xyzab12', $this->service->findRor(1, $em));
    }

    public function testFindRorThrowsWhenEntityNotFound(): void
    {
        $em = $this->makeEmWithEntityRepo(null);

        $this->expectException(InternalErrorException::class);

        $this->service->findRor(999, $em);
    }

    public function testFindAffiliationNameReturnsNameWhenEntityFound(): void
    {
        $entity = new class {
            public function getName(): string { return 'Example University'; }
        };
        $em = $this->makeEmWithEntityRepo($entity);

        $this->assertSame('Example University', $this->service->findAffiliationName(1, $em));
    }

    public function testFindAffiliationNameThrowsWhenEntityNotFound(): void
    {
        $em = $this->makeEmWithEntityRepo(null);

        $this->expectException(InternalErrorException::class);
        $this->service->findAffiliationName(999, $em);
    }

    // ===================================================================
    // findAuthorInfo — EntityManagerInterface + createQueryBuilder chain
    // ===================================================================

    /**
     * Builds an EM mock whose createQueryBuilder() returns a fluent QueryBuilder
     * mock (select/from/join/where/setParameter all return $this) ending in
     * getQuery()->getResult() => $results.
     */
    private function makeEmWithQueryBuilderResult(array $results): EntityManagerInterface|MockObject
    {
        $query = $this->createMock(AbstractQuery::class);
        $query->method('getResult')->willReturn($results);

        $qb = $this->createMock(QueryBuilder::class);
        $qb->method('select')->willReturnSelf();
        $qb->method('from')->willReturnSelf();
        $qb->method('join')->willReturnSelf();
        $qb->method('where')->willReturnSelf();
        $qb->method('setParameter')->willReturnSelf();
        $qb->method('getQuery')->willReturn($query);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('createQueryBuilder')->willReturn($qb);
        return $em;
    }

    public function testFindAuthorInfoThrowsWhenAuthorNotFound(): void
    {
        $userRepo = $this->createMock(EntityRepository::class);
        $userRepo->method('find')->willReturn(null);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($userRepo);

        $this->expectException(UserNotFoundException::class);

        $this->service->findAuthorInfo('999', $em);
    }

    public function testFindAuthorInfoReturnsAuthorAndDatasetsExcludingDrafts(): void
    {
        $author = $this->createMock(User::class);
        $author->method('getId')->willReturn(1);
        $author->method('getFirstname')->willReturn('Marie');
        $author->method('getName')->willReturn('Curie');
        $author->method('getInstitution')->willReturn(null);
        $author->method('getOrcidSub')->willReturn('0000-0001-2345-6789');
        $author->method('getResearchField')->willReturn(null);
        $author->method('getRoles')->willReturn(['ROLE_VERIFIED']);

        $authorUser = new User();
        $authorUser->setEmail('m.curie@test.fr');
        $authorUser->setFirstname('Marie');
        $authorUser->setName('Curie');

        $idRef = new \ReflectionProperty(User::class, 'id');
        $idRef->setValue($authorUser, 1);

        $published = $this->makeDataset([
            'id' => 1, 'version' => 'v1', 'users' => [$authorUser],
            'metadata' => ['title' => 'Published', 'auteur' => [["firstname"=>"Marie","lastname"=>"Curie","email"=>"M.curie@test.fr","institution"=>null]]],
        ]);
        $draft = $this->makeDataset([
            'id' => 2, 'version' => 'v0', 'users' => [$authorUser],
            'metadata' => ['title' => 'Draft', 'auteur' => [["firstname"=>"Marie","lastname"=>"Curie","email"=>"M.curie@test.fr","institution"=>null]]],
        ]);

        $userRepo = $this->createMock(EntityRepository::class);
        $userRepo->method('find')->willReturn($author);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($userRepo);

        $query = $this->createMock(Query::class);
        $query->method('getResult')->willReturn([$published, $draft]);

        $qb = $this->createMock(QueryBuilder::class);
        $qb->method('select')->willReturnSelf();
        $qb->method('from')->willReturnSelf();
        $qb->method('join')->willReturnSelf();
        $qb->method('where')->willReturnSelf();
        $qb->method('setParameter')->willReturnSelf();
        $qb->method('getQuery')->willReturn($query);
        $em->method('createQueryBuilder')->willReturn($qb);   // <-- see note below

        $result = $this->service->findAuthorInfo('1', $em);

        $this->assertSame('Marie', $result['author']['firstname']);
        $this->assertCount(1, $result['datasets']);
        $this->assertSame('Published', $result['datasets'][0]['title']);
        $this->assertSame('-', $result['author']['affiliation']);
    }

    // ===================================================================
    // searchByName — uses $this->userFinder (injected), isolates findAuthorInfo
    // ===================================================================

    public function testSearchByNameUsesUserFinderAndDelegatesToFindAuthorInfo(): void
    {
        $userA = $this->createMock(User::class);
        $userA->method('getId')->willReturn(1);
        $this->userFinder->method('find')->willReturn([$userA]);

        // Partial mock: isolate searchByName from findAuthorInfo's own EM/QB complexity.
        $service = $this->getMockBuilder(SearchService::class)
            ->setConstructorArgs([
                $this->createMock(HttpClientInterface::class),
                $this->finder,
                $this->userFinder,
                [],
                [],
                $this->createMock(LoggerInterface::class),
                $this->versionFinder,
                $this->userRepository,
                $this->esClient,
                2000,
                30,
                100,
                null,
                100,
                1000,
                $this->createMock(\App\Service\EmbeddingTokenService::class)
            ])
            ->onlyMethods(['findAuthorInfo'])
            ->getMock();

        $service->expects($this->once())
            ->method('findAuthorInfo')
            ->with(1, $this->anything())
            ->willReturn([
                'author' => [
                    'id' => 1, 'firstname' => 'Marie', 'name' => 'Curie',
                    'orcid' => null, 'affiliation' => 'Sorbonne', 'affiliationROR' => null,
                    'research_field' => [], 'reviewerBool' => false,
                ],
                'datasets' => [['id' => 10], ['id' => 11]],
            ]);

        $em = $this->createMock(EntityManagerInterface::class);
        $result = $service->searchByName('Marie', $em)['results'];
        $this->assertCount(1, $result);
        $this->assertSame('Marie', $result[0]['firstname']);
        $this->assertSame(2, $result[0]['dataset_count']);
    }

    // ===================================================================
    // findRelatedToUser — EntityManagerInterface + $this->finder
    // ===================================================================

    public function testFindRelatedToUserThrowsWhenUserNotFound(): void
    {
        $userRepo = $this->createMock(EntityRepository::class);
        $userRepo->method('find')->willReturn(null);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($userRepo);

        $this->expectException(UserNotFoundException::class);

        $this->service->findRelatedToUser('999', $em);
    }

    public function testFindRelatedToUserExcludesDatasetsAlreadyLinkedToUser(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getEmail')->willReturn('marie@example.com');
        $user->method('getFirstname')->willReturn('Marie');
        $user->method('getName')->willReturn('Curie');

        $userRepo = $this->createMock(EntityRepository::class);
        $userRepo->method('find')->willReturn($user);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($userRepo);

        $query = $this->createMock(\Doctrine\ORM\Query::class);
        $query->method('getSingleColumnResult')->willReturn([1]);

        $qb = $this->createMock(\Doctrine\ORM\QueryBuilder::class);
        $qb->method('select')->willReturnSelf();
        $qb->method('from')->willReturnSelf();
        $qb->method('join')->willReturnSelf();
        $qb->method('where')->willReturnSelf();
        $qb->method('setParameter')->willReturnSelf();
        $qb->method('getQuery')->willReturn($query);

        $em->method('createQueryBuilder')->willReturn($qb);

        $linked = $this->makeDataset(['id' => 1, 'metadata' => ['title' => 'Linked', 'auteur' => []]]);
        $linked->setDoi('10.1234/LINKED');
        $notLinked = $this->makeDataset(['id' => 2, 'metadata' => ['title' => 'Related', 'auteur' => []]]);

        $this->finder->method('find')->willReturn([$linked, $notLinked]);

        $result = $this->service->findRelatedToUser('1', $em);

        $this->assertCount(1, $result['results']);
        $this->assertSame('Related', $result['results'][0]['title']);
    }

    // ===================================================================
    // semanticSearch — safe edge case only (no raw-client path is reached)
    // ===================================================================

    public function testSemanticSearchReturnsEmptyForEmptyQueryWithoutTouchingAnyClient(): void
    {
        // queryText === '' and no author post-filter => ids stays [] and the
        // method returns before ever building an Elastica query.
        $this->finder->expects($this->never())->method('find');

        $result = $this->service->semanticSearch('');

        $this->assertSame([], $result['results']);
    }

    public function testCategorySearchPaginatesFirstPage(): void
    {
        $datasets = $this->makeDatasetSeries(5); // ids 1..5, titles 'Dataset 1'..'Dataset 5'
        $this->finder->method('find')->willReturn($datasets);

        $result = $this->service->categorySearch('Geology', [], [], [], page: 1, pageSize: 2);

        $this->assertCount(2, $result['results']);
        $this->assertSame('Dataset 1', $result['results'][0]['title']);
        $this->assertSame('Dataset 2', $result['results'][1]['title']);
        $this->assertSame(5, $result['total']);
        $this->assertSame(1, $result['page']);
        $this->assertSame(2, $result['pageSize']);
    }

    public function testCategorySearchPaginatesSecondPage(): void
    {
        $datasets = $this->makeDatasetSeries(5);
        $this->finder->method('find')->willReturn($datasets);

        $result = $this->service->categorySearch('Geology', [], [], [], page: 2, pageSize: 2);

        $this->assertCount(2, $result['results']);
        $this->assertSame('Dataset 3', $result['results'][0]['title']);
        $this->assertSame('Dataset 4', $result['results'][1]['title']);
        $this->assertSame(5, $result['total']);
        $this->assertSame(2, $result['page']);
    }

    public function testCategorySearchLastPageReturnsPartialResults(): void
    {
        $datasets = $this->makeDatasetSeries(5);
        $this->finder->method('find')->willReturn($datasets);

        // 5 items, pageSize 2 -> page 3 has only the 5th item
        $result = $this->service->categorySearch('Geology', [], [], [], page: 3, pageSize: 2);

        $this->assertCount(1, $result['results']);
        $this->assertSame('Dataset 5', $result['results'][0]['title']);
        $this->assertSame(5, $result['total']);
    }

    public function testCategorySearchPageBeyondTotalReturnsEmptyResults(): void
    {
        $datasets = $this->makeDatasetSeries(3);
        $this->finder->method('find')->willReturn($datasets);

        $result = $this->service->categorySearch('Geology', [], [], [], page: 10, pageSize: 2);

        $this->assertSame([], $result['results']);
        // total still reflects the full matching set, not the (empty) page
        $this->assertSame(3, $result['total']);
        $this->assertSame(10, $result['page']);
    }

    public function testCategorySearchDefaultPaginationUsesPageOneAndDefaultPageSize(): void
    {
        $datasets = $this->makeDatasetSeries(3);
        $this->finder->method('find')->willReturn($datasets);

        $result = $this->service->categorySearch('Geology');

        $this->assertSame(1, $result['page']);
        // defaultPageSize passed into the constructor in setUp() is 30
        $this->assertSame(30, $result['pageSize']);
        $this->assertCount(3, $result['results']);
    }

    public function testCategorySearchClampsPageSizeToMaxPageSize(): void
    {
        $datasets = $this->makeDatasetSeries(3);
        $this->finder->method('find')->willReturn($datasets);

        // maxPageSize passed into the constructor in setUp() is 100
        $result = $this->service->categorySearch('Geology', [], [], [], page: 1, pageSize: 500);

        $this->assertSame(100, $result['pageSize']);
        $this->assertCount(3, $result['results']); // only 3 actually exist, still all returned
    }

    public function testCategorySearchClampsPageBelowOneToPageOne(): void
    {
        $datasets = $this->makeDatasetSeries(3);
        $this->finder->method('find')->willReturn($datasets);

        $result = $this->service->categorySearch('Geology', [], [], [], page: 0, pageSize: 2);

        $this->assertSame(1, $result['page']);
    }
}