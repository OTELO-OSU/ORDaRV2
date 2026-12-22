<?php

namespace App\Tests\Service;

use App\Entity\Dataset;
use App\Entity\DatasetTokenAccess;
use App\Entity\User;
use App\Entity\Category;
use App\Repository\CategoryRepository;
use App\Repository\DatasetRepository;
use App\Service\DataSetService;
use App\Service\EmbeddingTokenService;
use App\Service\MailService;
use App\Service\SearchService;
use Doctrine\ORM\EntityManagerInterface;
use FOS\ElasticaBundle\Finder\PaginatedFinderInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use App\Service\OutBoxStatusUpdater;
use Symfony\Component\Messenger\Envelope;
use App\Exception\InternalErrorException;
use App\Exception\UserNotFoundException;
use App\Exception\CategoryNotFoundException;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Query;
use Elastica\ResultSet;
use Elastica\Result;

class DataSetServiceTest extends TestCase
{
    private EntityManagerInterface|MockObject $em;
    private HttpClientInterface|MockObject $httpClient;
    private LoggerInterface|MockObject $logger;
    private CategoryRepository|MockObject $categoryRepo;
    private PaginatedFinderInterface|MockObject $finder;
    private MailService|MockObject $mailService;
    private SearchService|MockObject $searchService;
    private EmbeddingTokenService|MockObject $embeddingTokenService;
    private DatasetRepository|MockObject $datasetRepo;
    private MessageBusInterface|MockObject $bus;
    private OutBoxStatusUpdater|MockObject $outboxStatus;
    private DataSetService $service;
    private array $repoMap = [];
    private \Elastica\Client|MockObject $esClient;
    private \Elastica\Index|MockObject $esIndex;
    private \App\Service\DataciteRegistrar|MockObject $dataciteRegistrar;

    protected function setUp(): void
    {
        $this->em = $this->createMock(EntityManagerInterface::class);
        $this->httpClient = $this->createMock(HttpClientInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->categoryRepo = $this->createMock(CategoryRepository::class);
        $this->finder = $this->createMock(PaginatedFinderInterface::class);
        $this->mailService = $this->createMock(MailService::class);
        $this->searchService = $this->createMock(SearchService::class);
        $this->embeddingTokenService = $this->createMock(EmbeddingTokenService::class);
        $this->dataciteRegistrar = $this->createMock(\App\Service\DataciteRegistrar::class);
        $this->bus = $this->createMock(\Symfony\Component\Messenger\MessageBusInterface::class);
        $this->bus->method('dispatch')->willReturnCallback(
            fn($message) => new Envelope($message)
        );
        $this->datasetRepo = $this->createMock(DatasetRepository::class);
        $this->repoMap = [Dataset::class => $this->datasetRepo];

        $this->em->method('getRepository')->willReturnCallback(
            fn($class) => $this->repoMap[$class] ?? $this->datasetRepo
        );

        $this->em->method('persist')->willReturnCallback(function ($entity) {
            static $nextId = 1;

            $reflection = new \ReflectionClass($entity);
            // Walk up the class hierarchy in case `id` is declared on a parent/base class.
            while ($reflection && !$reflection->hasProperty('id')) {
                $reflection = $reflection->getParentClass();
            }
            if ($reflection) {
                $idProp = $reflection->getProperty('id');
                if ($idProp->getValue($entity) === null) {
                    $idProp->setValue($entity, $nextId++);
                }
            }
        });

        $this->outboxStatus = $this->createMock(OutBoxStatusUpdater::class);

        $this->embeddingTokenService->method('issue')->willReturn('fake-token');

        $this->esIndex = $this->createMock(\Elastica\Index::class);
        $this->esClient = $this->createMock(\Elastica\Client::class);
        $this->esClient->method('getIndex')->willReturn($this->esIndex);

        $_ENV['EMBEDDING_URL'] = 'http://embedding:8001/embed';
        $_ENV['UPLOAD_DIR'] = sys_get_temp_dir() . '/uploads_test';
        $_ENV['DATACITE_URL'] = 'http://fake-datacite/';
        $_ENV['DATACITE_USERNAME'] = 'user';
        $_ENV['DATACITE_PASSWORD'] = 'pass';
        $_ENV['DATACITE_PREFIX'] = '10.1234';
        $_ENV['DOI_ALPHABET'] = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        $_ENV['FRONTEND_LINK'] = 'http://frontend';

        if (!is_dir($_ENV['UPLOAD_DIR'])) {
            mkdir($_ENV['UPLOAD_DIR'], 0777, true);
        }

        $this->service = new DataSetService(
            $this->em,
            $this->httpClient,
            $this->logger,
            $this->categoryRepo,
            $this->finder,
            $this->mailService,
            $this->searchService,
            $this->embeddingTokenService,
            $this->bus,
            $this->outboxStatus,
            $this->esClient,
            $this->createMock(\App\Service\DataciteRegistrar::class)
        );
    }

    protected function tearDown(): void
    {
        // clean up any files the service wrote during a test
        $this->recursiveDelete($_ENV['UPLOAD_DIR']);
    }

    private function recursiveDelete(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) as $item) {
            if ($item === '.' || $item === '..') continue;
            $path = $dir . '/' . $item;
            is_dir($path) ? $this->recursiveDelete($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    /**
     * Mocks a successful embedding-service HTTP response.
     * Every codepath that builds metadata calls this.
     */
    private function mockEmbeddingResponse(array $vector = []): void
    {
        $vector = $vector ?: array_fill(0, 384, 0.1);
        $response = $this->createMock(ResponseInterface::class);
        $response->method('toArray')->willReturn(['embedding' => $vector]);
        $this->httpClient->method('request')->willReturn($response);
    }

    // ---------------------------------------------------------------
    // CreateDraft
    // ---------------------------------------------------------------

    public function testCreateDraftSetsVersionV0AndDoi(): void
    {
        $this->mockEmbeddingResponse();

        $dataset = $this->service->CreateDraft(['title' => 'Test dataset']);

        $this->assertSame('v0', $dataset->getVersion());
        $this->assertStringStartsWith('DRAFT-', $dataset->getDoi());
        $this->assertFalse($dataset->isReviewed());
    }

    public function testCreateDraftThrowsWhenCategoryMissing(): void
    {
        $this->mockEmbeddingResponse();
        $this->categoryRepo->method('findOneBy')->willReturn(null);

        $this->expectException(CategoryNotFoundException::class);

        $this->service->CreateDraft([
            'title' => 'Test',
            'scientificDomains' => [999],
        ]);
    }

    public function testCreateDraftAssignsCategoryWhenFound(): void
    {
        $this->mockEmbeddingResponse();

        $category = new Category();
        $reflection = new \ReflectionProperty(Category::class, 'id');
        $reflection->setValue($category, 5);
        $category->setName('Biology');

        $this->categoryRepo->method('findOneBy')->willReturn($category);

        $dataset = $this->service->CreateDraft([
            'title' => 'Test',
            'scientificDomains' => [5],
        ]);

        $this->assertCount(1, $dataset->getCategories());
        $this->assertSame([5], $dataset->getMetadata()['category']);
    }

    // ---------------------------------------------------------------
    // createDatasetFromData
    // ---------------------------------------------------------------

    public function testCreateDatasetFromDataPublishesWhenNoDuplicateTitle(): void
    {
        $this->mockEmbeddingResponse();
        $this->finder->method('find')->willReturn([]); // no duplicate title

        // sendDatacite() will fire; make it succeed
        $doiResponse = $this->createMock(ResponseInterface::class);
        $doiResponse->method('getStatusCode')->willReturn(201);
        // NOTE: httpClient->request is already stubbed to return the embedding
        // response above for ALL calls. To distinguish the DataCite POST from
        // the embedding POST, use a callback instead of a blanket stub:
        $this->httpClient = $this->createMock(HttpClientInterface::class);
        $this->httpClient->method('request')->willReturnCallback(
            function (string $method, string $url) use ($doiResponse) {
                if (str_contains($url, 'embed')) {
                    $r = $this->createMock(ResponseInterface::class);
                    $r->method('toArray')->willReturn(['embedding' => array_fill(0, 384, 0.1)]);
                    return $r;
                }
                return $doiResponse; // DataCite POST
            }
        );
        $this->service = new DataSetService(
            $this->em, $this->httpClient, $this->logger, $this->categoryRepo,
            $this->finder, $this->mailService, $this->searchService, $this->embeddingTokenService, $this->bus, $this->outboxStatus, $this->esClient, $this->dataciteRegistrar
        );

        $dataset = $this->service->createDatasetFromData(['title' => 'Unique title'], 1);

        $this->assertSame('v1', $dataset->getVersion());
        $this->assertStringStartsWith('10.1234/', $dataset->getDoi());
    }

    public function testCreateDatasetFromDataFallsBackToDraftOnDuplicateTitle(): void
    {
        $this->mockEmbeddingResponse();
        $this->finder->method('find')->willReturn([new \stdClass()]);

        $this->expectException(\App\Exception\FailedToCreateDataset::class);

        $this->service->createDatasetFromData(['title' => 'Duplicate title'], 1);
    }

    public function testCreateDatasetFromDataRejectsUnknownCategory(): void
    {
        $this->mockEmbeddingResponse();
        $this->categoryRepo->method('findOneBy')->willReturn(null);

        $this->expectException(\App\Exception\FailedToCreateDataset::class);

        $this->service->createDatasetFromData([
            'title' => 'X',
            'scientificDomains' => [42],
        ], 1);
    }

    // ---------------------------------------------------------------
    // checkTokenAccess
    // ---------------------------------------------------------------

    public function testCheckTokenAccessReturnsTrueForValidToken(): void
    {
        $token = new DatasetTokenAccess();
        $token->setDatasetId(7);
        $token->setToken(hash('sha256', 'plain-token'));

        $repo = $this->createMock(\App\Repository\DatasetTokenAccessRepository::class);
        $repo->method('findOneBy')->willReturn($token);
        $this->repoMap[DatasetTokenAccess::class] = $repo;

        $this->assertTrue($this->service->checkTokenAccess(7, 'plain-token'));
    }

    public function testCheckTokenAccessReturnsFalseForMismatchedDataset(): void
    {
        $token = new DatasetTokenAccess();
        $token->setDatasetId(7);
        $token->setToken(hash('sha256', 'plain-token'));

        $repo = $this->createMock(\App\Repository\DatasetTokenAccessRepository::class);
        $repo->method('findOneBy')->willReturn($token);
        $this->repoMap[DatasetTokenAccess::class] = $repo;

        $this->assertFalse($this->service->checkTokenAccess(999, 'plain-token'));
    }

    public function testCheckTokenAccessReturnsFalseWhenTokenNotFound(): void
    {
        $repo = $this->createMock(\App\Repository\DatasetTokenAccessRepository::class);
        $repo->method('findOneBy')->willReturn(null);
        $this->repoMap[DatasetTokenAccess::class] = $repo;

        $this->assertFalse($this->service->checkTokenAccess(1, 'nope'));
    }

    // ---------------------------------------------------------------
    // createAccessToken
    // ---------------------------------------------------------------

    public function testCreateAccessTokenReturnsTakenWhenNameExists(): void
    {
        $tokenRepo = $this->createMock(\App\Repository\DatasetTokenAccessRepository::class);
        $tokenRepo->method('findOneBy')->willReturn(new DatasetTokenAccess());
        $this->repoMap[DatasetTokenAccess::class] = $tokenRepo;

        $dataset = new Dataset();
        $result = $this->service->createAccessToken($dataset, 'reused-name');

        $this->assertSame('taken', $result);
    }

    public function testCreateAccessTokenPersistsAndSendsMail(): void
    {
        $tokenRepo = $this->createMock(\App\Repository\DatasetTokenAccessRepository::class);
        $tokenRepo->method('findOneBy')->willReturn(null);
        $this->repoMap[DatasetTokenAccess::class] = $tokenRepo;

        $this->mailService->expects($this->once())->method('sendDatasetAccessToken');

        $dataset = new Dataset();
        $this->em->persist($dataset);
        $this->em->flush();
        $token = $this->service->createAccessToken($dataset, 'new-name');

        $this->assertIsString($token);
        $this->assertNotEmpty($token);
    }

    // ---------------------------------------------------------------
    // grantAccess
    // ---------------------------------------------------------------

    public function testGrantAccessByUserIdThrowsWhenUserNotFound(): void
    {
        $dataset = new Dataset();
        $dataset->setDoi('10.1234/ABC');
        $this->datasetRepo->method('findOneBy')
            ->with(['DOI' => '10.1234/ABC'])
            ->willReturn($dataset);

        $userRepo = $this->createMock(\App\Repository\UserRepository::class);
        $userRepo->method('find')->willReturn(null);
        $this->repoMap[User::class] = $userRepo;

        $this->expectException(UserNotFoundException::class);

        $this->service->grantAccess('10.1234/ABC', '99');
    }

    public function testGrantAccessByEmailCreatesToken(): void
    {
        $dataset = new Dataset();
        $dataset->setDoi('10.1234/ABC');
        $this->em->persist($dataset);
        $this->em->flush();
        $this->datasetRepo->method('findOneBy')
            ->with(['DOI' => '10.1234/ABC'])
            ->willReturn($dataset);

        $tokenRepo = $this->createMock(\App\Repository\DatasetTokenAccessRepository::class);
        $tokenRepo->method('findOneBy')->willReturn(null);
        $this->repoMap[DatasetTokenAccess::class] = $tokenRepo;

        $this->mailService->expects($this->once())->method('sendDatasetAccessGrantToken');

        $this->service->grantAccess('10.1234/ABC', 'author@exemple.fr');
    }

    public function testGrantAccessThrowsWhenEmailAlreadyHasAccess(): void
    {
        $dataset = new Dataset();
        $dataset->setDoi('10.1234/ABC');
        $this->datasetRepo->method('findOneBy')
            ->with(['DOI' => '10.1234/ABC'])
            ->willReturn($dataset);

        $tokenRepo = $this->createMock(\App\Repository\DatasetTokenAccessRepository::class);
        $tokenRepo->method('findOneBy')->willReturn(new DatasetTokenAccess());
        $this->repoMap[DatasetTokenAccess::class] = $tokenRepo;

        $this->expectException(InternalErrorException::class);

        $this->service->grantAccess('10.1234/ABC', 'someone@example.com');
    }

    // ---------------------------------------------------------------
    // review
    // ---------------------------------------------------------------

    public function testReviewThrowsWhenReviewerNotFound(): void
    {
        $userRepo = $this->createMock(\App\Repository\UserRepository::class);
        $userRepo->method('findOneBy')->willReturn(null);
        $this->repoMap[User::class] = $userRepo;

        $this->expectException(UserNotFoundException::class);

        $this->service->review(new Dataset(), true, 'ghost@example.com');
    }

    public function testReviewApprovedSetsFieldsAndSendsMail(): void
    {
        $reviewer = new User();
        $reviewer->setFirstname('Jane');
        $reviewer->setName('Doe');
        $reviewer->setEmail('jane@example.com');

        $userRepo = $this->createMock(\App\Repository\UserRepository::class);
        $userRepo->method('findOneBy')->willReturn($reviewer);
        $this->repoMap[User::class] = $userRepo;

        $this->em->expects($this->once())->method('persist');
        $this->em->expects($this->once())->method('flush');
        $this->mailService->expects($this->once())
            ->method('sendDatasetReviewNotification')
            ->with($this->anything(), true, null);

        $dataset = new Dataset();
        $this->service->review($dataset, true, 'jane@example.com');

        $this->assertTrue($dataset->isReviewed());
        $this->assertSame('Jane Doe', $dataset->getReviewedBy());
    }

    // ---------------------------------------------------------------
    // fetchReview
    // ---------------------------------------------------------------

    public function testFetchReviewThrowsWhenReviewerHasNoResearchField(): void
    {
        $reviewer = new User(); // getResearchField() defaults to null, roles default to non-admin

        $userRepo = $this->createMock(\App\Repository\UserRepository::class);
        $userRepo->method('find')->with('1')->willReturn($reviewer);
        $this->repoMap[User::class] = $userRepo;

        $this->expectException(InternalErrorException::class);

        $this->service->fetchReview('1', null, 1, 100);
    }

    public function testFetchReviewReturnsAllForAdmin(): void
    {
        $reviewer = new User();
        $reviewer->setResearchField(['1']);
        $reviewer->setRoles(['ROLE_ADMIN']);

        $userRepo = $this->createMock(\App\Repository\UserRepository::class);
        $userRepo->method('find')->with('1')->willReturn($reviewer);
        $this->repoMap[User::class] = $userRepo;

        // --- Elastica: client->getIndex('data')->search($query)->getResults() ---
        $esResult1 = $this->createMock(Result::class);
        $esResult1->method('getId')->willReturn('101');
        $esResult2 = $this->createMock(Result::class);
        $esResult2->method('getId')->willReturn('102');

        $resultSet = $this->createMock(ResultSet::class);
        $resultSet->method('getResults')->willReturn([$esResult1, $esResult2]);

        $this->esIndex->method('search')->willReturn($resultSet);

        // --- Doctrine: datasetRepo->createQueryBuilder('d')-> ... chain ... ---
        $ds1 = new Dataset();
        $ds2 = new Dataset();

        $query = $this->createMock(Query::class);
        $query->method('getSingleScalarResult')->willReturn(2);
        $query->method('getResult')->willReturn([$ds1, $ds2]);

        $qb = $this->createMock(QueryBuilder::class);
        // fluent methods must return $this so the chain keeps working
        $qb->method('where')->willReturnSelf();
        $qb->method('andWhere')->willReturnSelf();
        $qb->method('setParameter')->willReturnSelf();
        $qb->method('select')->willReturnSelf();
        $qb->method('orderBy')->willReturnSelf();
        $qb->method('setFirstResult')->willReturnSelf();
        $qb->method('setMaxResults')->willReturnSelf();
        $qb->method('getQuery')->willReturn($query);

        $this->datasetRepo->method('createQueryBuilder')->with('d')->willReturn($qb);

        $result = $this->service->fetchReview('1', null, 1, 100);

        $this->assertSame(['items' => [$ds1, $ds2], 'total' => 2], $result);
    }

    // ---------------------------------------------------------------
    // deleteRequest / delete
    // ---------------------------------------------------------------

    public function testDeleteRequestReturnsNotFoundJsonWhenMissing(): void
    {
        $this->datasetRepo->method('find')->willReturn(null);

        $result = $this->service->deleteRequest('123', 'msg', 'a@b.com');

        $this->assertSame(['status' => 'dataset not found'], json_decode($result, true));
    }

    public function testDeleteRequestSendsMailWhenFound(): void
    {
        $dataset = new Dataset();
        $dataset->setDoi('10.1234/ABC');
        $this->datasetRepo->method('find')->willReturn($dataset);

        $this->mailService->expects($this->once())->method('sendDatasetDeletionRequest');

        $result = $this->service->deleteRequest('123', 'msg', 'a@b.com');

        $this->assertSame(['status' => 'mail sent'], json_decode($result, true));
    }

    public function testDeleteReturnsFalseOnException(): void
    {
        $dataset = new Dataset();
        $this->datasetRepo->method('saveDeactivated')->willThrowException(new \Exception('DB down'));

        $this->assertFalse($this->service->delete($dataset));
    }

    // ---------------------------------------------------------------
    // Private-logic tests via Reflection
    // (only where the behavior is important enough to lock in directly)
    // ---------------------------------------------------------------

    /**
     * @dataProvider licenseProvider
     */
    public function testGetLicenseInfo(): void
    {
        $method = new \ReflectionMethod(DataSetService::class, 'getLicenseInfo');
 
        $result = $method->invoke($this->service, "Creative Commons Attribution + NonCommercial + NoDerivatives");

        $this->assertSame( [
                'name' => 'Creative Commons Attribution NonCommercial NoDerivatives 4.0 International',
                'identifier' => 'CC-BY-NC-ND-4.0',
                'uri' => 'https://creativecommons.org/licenses/by-nc-nd/4.0/',
                'schemeURI' => 'https://spdx.org/licenses/',
                'rightsIdentifierScheme' => 'SPDX',
        ], $result);
    }

    public static function licenseProvider(): array
    {
        return [
            'Attribution only' => ['Attribution', 1],
            'Attribution + ShareAlike' => ['Attribution-ShareAlike', 2],
            'CC0 Commons' => ['Commons', 1],
            'Unknown license' => ['SomeRandomLicense', 0],
        ];
    }

    public function testToISO639KnownAndUnknownLanguages(): void
    {
        $method = new \ReflectionMethod(DataSetService::class, 'toISO639');

        $this->assertSame('fr', $method->invoke($this->service, 'French'));
        $this->assertSame('en', $method->invoke($this->service, 'english'));
        $this->assertFalse($method->invoke($this->service, 'Klingon'));
    }

    public function testParseNamedStringsSplitsOnCommaAndSemicolon(): void
    {
        $method = new \ReflectionMethod(DataSetService::class, 'parseNamedStrings');

        $result = $method->invoke($this->service, ['soil, water; erosion', '  ']);

        $this->assertSame(['soil', 'water', 'erosion'], $result);
    }

    public function testVersionTypeIsMajorWhenFilesDiffer(): void
    {
        $old = new Dataset();
        $old->setDoc([['original' => 'a.csv', 'saved' => 'a1.csv']]);
        $old->setMetadata(['measurements' => 'x']);

        $new = new Dataset();
        $new->setDoc([]); // different
        $new->setMetadata(['measurements' => 'x']);

        $method = new \ReflectionMethod(DataSetService::class, 'versionType');

        $this->assertTrue($method->invoke($this->service, $old->getMetadata(), $new->getMetadata(), true));
    }

    public function testVersionTypeIsMinorWhenNothingRelevantChanges(): void
    {
        $old = new Dataset();
        $old->setDoc([]);
        $old->setMetadata(['title' => 'A']);

        $new = new Dataset();
        $new->setDoc([]);
        $new->setMetadata(['title' => 'B']); // title isn't a "major" key

        $method = new \ReflectionMethod(DataSetService::class, 'versionType');

        $this->assertFalse($method->invoke($this->service, $old->getMetadata(), $new->getMetadata(), false));
    }
}