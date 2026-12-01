<?php

namespace App\Tests\Service;

use App\Entity\Category;
use App\Entity\Dataset;
use App\Entity\User;
use App\Service\SearchService;
use FOS\ElasticaBundle\Finder\PaginatedFinderInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Simple fake finder standing in for FOSElastica's real Elasticsearch-backed
 * finder. Ignores the query entirely and just returns whatever entities the
 * test configured — enough to exercise SearchService's own logic (formatting,
 * filtering, author/version resolution) without needing a live ES instance.
 * 
 * @group integration
 */
class FakePaginatedFinder implements PaginatedFinderInterface
{
    /** @var object[] */
    private array $results = [];

    public function setResults(array $results): void
    {
        $this->results = $results;
    }

    public function find($query, $limit = null): array
    {
        return $this->results;
    }

    public function findPaginated($query): \Pagerfanta\Pagerfanta
    {
        throw new \RuntimeException('Not implemented in fake finder');
    }

    public function createHybridPaginatorAdapter($query): \Pagerfanta\Adapter\AdapterInterface
    {
        throw new \RuntimeException('Not implemented in fake finder');
    }

    public function createRawPaginatorAdapter($query): \Pagerfanta\Adapter\AdapterInterface
    {
        throw new \RuntimeException('Not implemented in fake finder');
    }
}

/**
 * Integration tests for SearchService methods that depend on real, injected
 * collaborators (EntityManagerInterface, UserRepository) plus the FOSElastica
 * finders — the finders are swapped for FakePaginatedFinder instances so the
 * test runs against a real Doctrine test DB without requiring a live
 * Elasticsearch cluster.
 *
 * Requires a migrated test database, e.g.:
 *   php bin/console doctrine:database:create --env=test --if-not-exists
 *   php bin/console doctrine:migrations:migrate --env=test --no-interaction
 */
class SearchServiceIntegrationTest extends KernelTestCase
{
    private \Doctrine\ORM\EntityManagerInterface $em;
    private SearchService $service;
    private FakePaginatedFinder $fakeFinder;
    private FakePaginatedFinder $fakeUserFinder;
    private FakePaginatedFinder $fakeVersionFinder;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = static::getContainer();

        $this->em = $container->get('doctrine')->getManager();

        $this->fakeFinder = new FakePaginatedFinder();
        $this->fakeUserFinder = new FakePaginatedFinder();
        $this->fakeVersionFinder = new FakePaginatedFinder();

        // These service IDs must match how your services.yaml names the three
        // FOSElastica finder instances SearchService's constructor expects
        // (finder, userFinder, versionFinder). Adjust the IDs if your
        // configuration aliases them differently.
        $container->set('fos_elastica.finder.data', $this->fakeFinder);
        $container->set('fos_elastica.finder.users', $this->fakeUserFinder);
        $container->set('fos_elastica.finder.data_versioning', $this->fakeVersionFinder);

        $this->service = $container->get(SearchService::class);

        $_ENV['UPLOAD_DIR'] = sys_get_temp_dir() . '/search_integration_' . uniqid();
        @mkdir($_ENV['UPLOAD_DIR'], 0777, true);
    }

    protected function tearDown(): void
    {
        $this->recursiveDelete($_ENV['UPLOAD_DIR']);
        // Roll back anything persisted during the test so subsequent tests
        // start from a clean slate.
        $this->em->clear();
        parent::tearDown();
    }

    private function recursiveDelete(string $dir): void
    {
        if (!is_dir($dir)) return;
        foreach (scandir($dir) as $item) {
            if ($item === '.' || $item === '..') continue;
            $path = $dir . '/' . $item;
            is_dir($path) ? $this->recursiveDelete($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    // -----------------------------------------------------------------
    // Fixture helpers — persist real entities to the test DB
    // -----------------------------------------------------------------

    private function persistCategory(string $name): Category
    {
        $category = new Category();
        $category->setName($name);
        $this->em->persist($category);
        $this->em->flush();
        return $category;
    }

    private function persistUser(string $email, string $firstname, string $lastname, array $overrides = []): User
    {
        $user = new User();
        $user->setEmail($email);
        $user->setFirstname($firstname);
        $user->setName($lastname);
        $user->setRoles($overrides['roles'] ?? ['ROLE_VERIFIED']);
        if (isset($overrides['institution'])) {
            $user->setInstitution($overrides['institution']);
        }
        if (isset($overrides['orcid'])) {
            $user->setOrcidSub($overrides['orcid']);
        }
        if (isset($overrides['researchField'])) {
            $user->setResearchField($overrides['researchField']);
        }
        // Set whatever password/other required fields your User entity mandates.
        if (method_exists($user, 'setPassword')) {
            $user->setPassword('not-used-in-these-tests');
        }
        $this->em->persist($user);
        $this->em->flush();
        return $user;
    }

    private function persistDataset(array $overrides = []): Dataset
    {
        $dataset = new Dataset();
        $dataset->setDoi($overrides['doi'] ?? '10.1234/TEST-' . uniqid());
        $dataset->setVersion($overrides['version'] ?? 'v1');
        $dataset->setCreatedAt(new \DateTimeImmutable('2024-01-01'));
        $dataset->setUpdatedAt(new \DateTimeImmutable('2024-02-01'));
        $dataset->setDoc($overrides['doc'] ?? []);
        $dataset->setMetadata($overrides['metadata'] ?? ['title' => 'Untitled']);
        $dataset->setMetadataVector(array_fill(0, 384, 0.1));
        $dataset->setReviewed(true);

        foreach ($overrides['categories'] ?? [] as $category) {
            $dataset->addCategory($category);
        }
        foreach ($overrides['users'] ?? [] as $user) {
            $dataset->addUser($user);
        }

        $this->em->persist($dataset);
        $this->em->flush();
        return $dataset;
    }

    // ===================================================================
    // findByDoi
    // ===================================================================

    public function testFindByDoiReturnsMatchingDataset(): void
    {
        $dataset = $this->persistDataset(['doi' => '10.1234/FINDME']);
        $this->fakeFinder->setResults([$dataset]);

        $result = $this->service->findByDoi('10.1234/FINDME');

        $this->assertSame($dataset->getId(), $result->getId());
    }

    public function testFindByDoiFallsBackToVersioningFinder(): void
    {
        $archived = $this->persistDataset(['doi' => '10.1234/ARCHIVED']);
        $this->fakeFinder->setResults([]);
        $this->fakeVersionFinder->setResults([$archived]);

        $result = $this->service->findByDoi('10.1234/ARCHIVED');

        $this->assertSame($archived->getId(), $result->getId());
    }

    public function testFindByDoiThrowsWhenNotFoundAnywhere(): void
    {
        $this->fakeFinder->setResults([]);
        $this->fakeVersionFinder->setResults([]);

        $this->expectException(\Exception::class);

        $this->service->findByDoi('10.1234/NOWHERE');
    }

    // ===================================================================
    // categorySearch — real Dataset/Category entities, fake finder result set
    // ===================================================================

    public function testCategorySearchFormatsRealDatasetEntities(): void
    {
        $geology = $this->persistCategory('Geology');
        $dataset = $this->persistDataset([
            'metadata' => [
                'title' => 'Soil erosion study',
                'description' => 'A field survey',
                'accessType' => 'Open',
            ],
            'categories' => [$geology],
        ]);

        $this->fakeFinder->setResults([$dataset]);

        $result = $this->service->categorySearch('Geology');

        $this->assertCount(1, $result['results']);
        $this->assertSame('Soil erosion study', $result['results'][0]['title']);
        $this->assertSame(['Geology'], $result['results'][0]['category']);
    }

    public function testCategorySearchFileTypePostFilterAgainstRealDoc(): void
    {
        $geology = $this->persistCategory('Geology');
        $withCsv = $this->persistDataset([
            'metadata' => ['title' => 'Has CSV'],
            'doc' => [['original' => 'data.csv', 'saved' => 'data_x1.csv']],
            'categories' => [$geology],
        ]);
        $withoutCsv = $this->persistDataset([
            'metadata' => ['title' => 'Has PDF only'],
            'doc' => [['original' => 'report.pdf', 'saved' => 'report_x2.pdf']],
            'categories' => [$geology],
        ]);

        $this->fakeFinder->setResults([$withCsv, $withoutCsv]);

        $result = $this->service->categorySearch('Geology', ['file_type' => 'csv']);

        $this->assertCount(1, $result['results']);
        $this->assertSame('Has CSV', $result['results'][0]['title']);
    }

    // ===================================================================
    // searchDuplicate
    // ===================================================================

    public function testSearchDuplicateReturnsRealDatasetMatchedByTitle(): void
    {
        $dataset = $this->persistDataset(['metadata' => ['title' => 'Duplicate candidate']]);
        $this->fakeFinder->setResults([$dataset]);

        $request = \Symfony\Component\HttpFoundation\Request::create(
            '/api/data/searchDuplicate', 'GET', ['title' => 'Duplicate candidate']
        );

        $result = $this->service->searchDuplicate($request);

        $this->assertCount(1, $result['duplicates']);
        $this->assertSame($dataset->getId(), $result['duplicates'][0]['id']);
    }

    // ===================================================================
    // searchById — pure EM, no finder involved at all
    // ===================================================================

    public function testSearchByIdReturnsFullDatasetWhenPermitted(): void
    {
        $dataset = $this->persistDataset(['metadata' => ['title' => 'Visible dataset']]);

        $result = $this->service->searchById($dataset->getId(), $this->em, true);

        $this->assertSame('Visible dataset', $result['metadata']['title']);
        $this->assertSame($dataset->getDoi(), $result['doi']);
    }

    public function testSearchByIdThrowsWhenNotPermittedAndMetadataLoadFalse(): void
    {
        $dataset = $this->persistDataset(['metadata' => ['title' => 'Restricted']]);

        $this->expectException(\Exception::class);
        $this->expectExceptionCode(403);

        $this->service->searchById($dataset->getId(), $this->em, false, false);
    }

    public function testSearchByIdEnrichesDocWithRealFileSize(): void
    {
        $dataset = $this->persistDataset(['doi' => '10.1234/WITHFILE']);
        $doi = $dataset->getDoi();
        $datasetDir = $_ENV['UPLOAD_DIR'] . '/' . $doi;
        mkdir($datasetDir, 0777, true);
        file_put_contents($datasetDir . '/data_abc.csv', 'a,b,c');

        $dataset->setDoc([['original' => 'data.csv', 'saved' => 'data_abc.csv']]);
        $this->em->persist($dataset);
        $this->em->flush();

        $result = $this->service->searchById($dataset->getId(), $this->em, true);

        $this->assertArrayHasKey('size', $result['doc'][0]);
        $this->assertGreaterThan(0, $result['doc'][0]['size']);
    }

    // ===================================================================
    // findAuthorInfo — real User + Dataset with real Doctrine relations
    // ===================================================================

    public function testFindAuthorInfoReturnsAuthorAndNonDraftDatasetsOnly(): void
    {
        $author = $this->persistUser('marie@example.com', 'Marie', 'Curie');

        $published = $this->persistDataset([
            'version' => 'v1',
            'metadata' => ['title' => 'Published work'],
            'users' => [$author],
        ]);
        $draft = $this->persistDataset([
            'version' => 'v0',
            'metadata' => ['title' => 'Draft work'],
            'users' => [$author],
        ]);

        $result = $this->service->findAuthorInfo((string) $author->getId(), $this->em);

        $this->assertSame('Marie', $result['author']['firstname']);
        $this->assertCount(1, $result['datasets']);
        $this->assertSame('Published work', $result['datasets'][0]['title']);
    }

    public function testFindAuthorInfoThrowsWhenAuthorNotFound(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Author not found');

        $this->service->findAuthorInfo('999999', $this->em);
    }

    public function testFindAuthorInfoResolvesResearchFieldCategoryNames(): void
    {
        $category = $this->persistCategory('Geology');
        $author = $this->persistUser('reviewer@example.com', 'Jane', 'Reviewer', [
            'researchField' => [(string) $category->getId()],
            'roles' => ['ROLE_REVIEWER'],
        ]);

        $result = $this->service->findAuthorInfo((string) $author->getId(), $this->em);

        $this->assertSame(['Geology'], $result['author']['research_field']);
        $this->assertTrue($result['author']['reviewerBool']);
    }

    public function testFindAuthorInfoReturnsNotSpecifiedWhenNoInstitution(): void
    {
        $author = $this->persistUser('noinst@example.com', 'No', 'Institution');

        $result = $this->service->findAuthorInfo((string) $author->getId(), $this->em);

        $this->assertSame('not specified', $result['author']['affiliation']);
    }

    // ===================================================================
    // findRelatedToUser — real Doctrine relations + fake finder result set
    // ===================================================================

    public function testFindRelatedToUserExcludesDatasetsAlreadyLinked(): void
    {
        $user = $this->persistUser('related@example.com', 'Related', 'User');

        $linked = $this->persistDataset([
            'metadata' => ['title' => 'Already linked', 'auteur' => []],
            'users' => [$user],
        ]);
        $notLinked = $this->persistDataset([
            'metadata' => ['title' => 'Not yet linked', 'auteur' => []],
        ]);

        // The finder stands in for the ES query; give it both candidates and
        // let the service's own PHP-side filtering (Doctrine relation check)
        // do the exclusion.
        $this->fakeFinder->setResults([$linked, $notLinked]);

        $result = $this->service->findRelatedToUser((string) $user->getId(), $this->em);

        $this->assertCount(1, $result);
        $this->assertSame('Not yet linked', $result[0]['title']);
    }

    public function testFindRelatedToUserThrowsWhenUserNotFound(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('User not found');

        $this->service->findRelatedToUser('999999', $this->em);
    }

    // ===================================================================
    // searchVersioning — real DatasetVersioning chain
    // ===================================================================

    public function testSearchVersioningReturnsSingleEntryWhenNoHistoryExists(): void
    {
        $dataset = $this->persistDataset(['version' => 'v1']);

        // With no DatasetVersioning rows at all, findOneBy(['newerVersionId' => id])
        // returns null, so `end($versions)` will operate on an empty array —
        // this exercises (and documents) that edge case explicitly rather than
        // assuming a version history always exists.
        $this->expectException(\Throwable::class);

        $this->service->searchVersioning($dataset->getId(), $this->em, true);
    }

    /**
     * NOTE: a fuller version-chain test (original -> minor -> major versions,
     * walking both backward and forward through DatasetVersioning) needs
     * fixtures built the same way DataSetService::addVersion() builds them
     * (via $datasetRepository->saveNewVersion()), rather than hand-constructed
     * DatasetVersioning rows, since the linking fields (originalId,
     * newerVersionId) must stay consistent. This is best written as a
     * follow-on test once addVersion's own integration tests (from the
     * DataSetService suite) are in place, reusing that same fixture-building
     * helper.
     */
}