<?php

namespace App\Tests\Controller;

use App\Controller\DataSetController;
use App\Entity\Dataset;
use App\Entity\User;
use App\Exception\BadRequestException;
use App\Exception\InternalErrorException;
use App\Repository\DatasetRepository;
use App\Repository\UserRepository;
use App\Service\DataSetService;
use App\Service\MailService;
use App\Service\SearchService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use App\Service\AltchaService;
use App\Service\RateLimitGuard;

/**
 * Minimal PSR container providing only the services AbstractController's
 * helpers (isGranted/getUser/json) look up, so DataSetController (final,
 * cannot be subclassed/mocked) can be unit tested without booting the kernel.
 */
class FakeContainer implements ContainerInterface
{
    /** @var array<string, mixed> */
    private array $services = [];

    public function set(string $id, mixed $service): void
    {
        $this->services[$id] = $service;
    }

    public function get(string $id): mixed
    {
        return $this->services[$id] ?? null;
    }

    public function has(string $id): bool
    {
        return isset($this->services[$id]);
    }
}

class DataSetControllerUnitTest extends TestCase
{
    private DatasetRepository|MockObject $datasetRepository;
    private UserRepository|MockObject $userRepository;
    private DataSetService|MockObject $datasetService;
    private SearchService|MockObject $searchService;
    private LoggerInterface|MockObject $logger;
    private MailService|MockObject $mailService;
    private EntityManagerInterface|MockObject $entityManager;
    private AuthorizationCheckerInterface|MockObject $authorizationChecker;
    private TokenStorageInterface|MockObject $tokenStorage;
    private DataSetController $controller;
    private RateLimiterFactory $IpLimiter;
    private RateLimiterFactory $mailLimiter;
    private RateLimitGuard|MockObject $rateLimitGuard;
    private AltchaService|MockObject $altcha;

    protected function setUp(): void
    {
        $this->datasetRepository = $this->createMock(DatasetRepository::class);
        $this->userRepository = $this->createMock(UserRepository::class);
        $this->datasetService = $this->createMock(DataSetService::class);
        $this->searchService = $this->createMock(SearchService::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->mailService = $this->createMock(MailService::class);
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $this->authorizationChecker = $this->createMock(AuthorizationCheckerInterface::class);
        $this->tokenStorage = $this->createMock(TokenStorageInterface::class);
        $this->authorizationChecker->method('isGranted')->willReturn(true);
        $this->rateLimitGuard = $this->createMock(RateLimitGuard::class);
        $this->altcha = $this->createMock(AltchaService::class);

        // RateLimiterFactory is a real instance, not a mock.
        $this->IpLimiter = new RateLimiterFactory(
            [
                'id' => 'access_ip',
                'policy' => 'fixed_window',
                'limit' => 100,
                'interval' => '1 minute',
            ],
            new InMemoryStorage()
        );
          $this->mailLimiter = new RateLimiterFactory(
            [
                'id' => 'access_account',
                'policy' => 'fixed_window',
                'limit' => 100,
                'interval' => '1 minute',
            ],
            new InMemoryStorage()
        );

        $this->controller = new DataSetController(
            $this->datasetRepository,
            $this->userRepository,
            $this->datasetService,
            $this->searchService,
            $this->logger,
            $this->mailService,
            $this->entityManager,
            $this->rateLimitGuard,
            $this->IpLimiter,
            $this->mailLimiter,
            $this->altcha
        );

        $container = new FakeContainer();
        $container->set('security.authorization_checker', $this->authorizationChecker);
        $container->set('security.token_storage', $this->tokenStorage);
        $this->controller->setContainer($container);
    }

    private function setGranted(bool $granted): void
    {
        $this->authorizationChecker = $this->createMock(AuthorizationCheckerInterface::class);
        $this->authorizationChecker->method('isGranted')->willReturn($granted);
        $container = new FakeContainer();
        $container->set('security.authorization_checker', $this->authorizationChecker);
        $container->set('security.token_storage', $this->tokenStorage);
        $this->controller->setContainer($container);
    }

    private function setCurrentUser(?User $user): void
    {
        $token = $this->createMock(TokenInterface::class);
        $token->method('getUser')->willReturn($user);
        $this->tokenStorage = $this->createMock(TokenStorageInterface::class);
        $this->tokenStorage->method('getToken')->willReturn($user ? $token : null);
        $container = new FakeContainer();
        $container->set('security.authorization_checker', $this->authorizationChecker);
        $container->set('security.token_storage', $this->tokenStorage);
        $this->controller->setContainer($container);
    }

    private function makeDataset(int $id = 1, array $metadata = [], string $doi = '10.1234/abcd'): Dataset
    {
        $dataset = new Dataset();
        $dataset->setDoi($doi);
        $dataset->setMetadata($metadata);
        $ref = new \ReflectionProperty(Dataset::class, 'id');
        $ref->setValue($dataset, $id);
        return $dataset;
    }

    private function makeUser(int $id = 1, string $email = 'user@example.com'): User
    {
        $user = new User();
        $user->setEmail($email);
        $user->setName('Doe');
        $user->setFirstname('Jane');
        $user->setPassword('hashed');
        $ref = new \ReflectionProperty(User::class, 'id');
        $ref->setValue($user, $id);
        return $user;
    }

    public function testShowResolvesContributorIdsWithoutExposingEmails(): void
    {
        $dataset = $this->makeDataset(1, [
            'accessType' => 'Open',
            'auteur' => [['firstname' => 'Author']],
            'contributors' => [
                ['firstname' => 'Matched', 'email' => ' matched@example.test ', 'type' => ['Analyst']],
                ['firstname' => 'Unknown', 'email' => 'missing@example.test', 'id' => 999],
                ['firstname' => 'No email'],
            ],
        ]);
        $dataset->setVersion('v0')->setCreatedAt(new \DateTimeImmutable())->setUpdatedAt(new \DateTimeImmutable());
        $this->searchService->method('findByDoi')->willReturn($dataset);
        $matched = $this->makeUser(42, 'matched@example.test');
        $this->userRepository->expects(self::exactly(2))->method('findOneBy')->willReturnCallback(
            static fn (array $criteria) => $criteria['email'] === 'matched@example.test' ? $matched : null
        );

        $response = $this->controller->show('DRAFT-1', new Request(['draft' => 'true']));
        $metadata = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR)['metadata'];
        self::assertNull($metadata['auteur'][0]['id']);
        self::assertSame(42, $metadata['contributors'][0]['id']);
        self::assertSame(['Analyst'], $metadata['contributors'][0]['type']);
        self::assertNull($metadata['contributors'][1]['id']);
        self::assertNull($metadata['contributors'][2]['id']);
        foreach ($metadata['contributors'] as $contributor) {
            self::assertArrayNotHasKey('email', $contributor);
        }
    }

    public function testAddDatasetIgnoresClientControlledDoiAndCreationTime(): void
    {
        $user = $this->makeUser();
        $this->setCurrentUser($user);

        $dataset = $this->makeDataset(1);
        $dataset->setCreatedAt(new \DateTimeImmutable());
        $this->datasetService
            ->expects($this->once())
            ->method('createDatasetFromData')
            ->with(
                $this->callback(function (array $data): bool {
                    return !array_key_exists('doi', $data)
                        && !array_key_exists('createdAt', $data);
                }),
                1
            )
            ->willReturn($dataset);

        $request = Request::create('/api/addDataset', 'POST', [
            'title' => 'Client supplied values',
            'doi' => '10.9999/arbitrary',
            'createdAt' => '2000-01-01T00:00:00+00:00',
        ]);

        $response = $this->controller->addDataset($request);

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testAddDatasetDecodesKeywordVerificationFlags(): void
    {
        $this->setCurrentUser($this->makeUser());
        $dataset = $this->makeDataset();
        $dataset->setCreatedAt(new \DateTimeImmutable());
        $this->datasetService->expects(self::once())->method('createDatasetFromData')
            ->with(self::callback(static fn (array $data): bool =>
                $data['keywords'] === ['soil', 'custom']
                && $data['earthPortalKeywords'] === ['soil']
            ), 1)->willReturn($dataset);

        $response = $this->controller->addDataset(Request::create('/api/addDataset', 'POST', [
            'keywords' => '["soil","custom"]',
            'earthPortalKeywords' => '["soil"]',
        ]));

        self::assertSame(200, $response->getStatusCode());
    }

    // -----------------------------------------------------------------
    // dbModify
    // -----------------------------------------------------------------

    public function testDbModifyThrowsBadRequestOnInvalidJson(): void
    {
        $request = Request::create('/api/data/db-modify', 'POST', [], [], [], [], '{invalid');

        $this->expectException(BadRequestException::class);
        $this->controller->dbModify($request);
    }

    public function testDbModifyThrowsBadRequestWhenIdMissing(): void
    {
        $request = Request::create('/api/data/db-modify', 'POST', [], [], [], [], json_encode(['key' => 'license', 'value' => 'CC-BY']));

        $this->expectException(BadRequestException::class);
        $this->controller->dbModify($request);
    }

    public function testDbModifyThrowsNotFoundWhenDatasetMissing(): void
    {
        $this->datasetRepository->method('findOneby')->willReturn(null);
        $request = Request::create('/api/data/db-modify', 'POST', [], [], [], [], json_encode(['id' => 1, 'key' => 'license', 'value' => 'CC-BY']));

        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);
        $this->controller->dbModify($request);
    }

    public function testDbModifyThrowsAccessDeniedWhenNotGranted(): void
    {
        $this->datasetRepository->method('findOneby')->willReturn($this->makeDataset());
        $this->setGranted(false);
        $request = Request::create('/api/data/db-modify', 'POST', [], [], [], [], json_encode(['id' => 1, 'key' => 'license', 'value' => 'CC-BY']));

        $this->expectException(\Symfony\Component\Security\Core\Exception\AccessDeniedException::class);
        $this->controller->dbModify($request);
    }

    public function testDbModifyUpdatesLicenseSuccessfully(): void
    {
        $dataset = $this->makeDataset();
        $this->datasetRepository->method('findOneby')->willReturn($dataset);
        $this->setGranted(true);

        $this->datasetService->expects($this->once())->method('updateDataciteVersion')->with($dataset);
        $this->datasetService->expects($this->never())->method('notifySubscribers');

        $request = Request::create('/api/data/db-modify', 'POST', [], [], [], [], json_encode(['id' => 1, 'key' => 'license', 'value' => 'CC-BY']));
        $response = $this->controller->dbModify($request);

        $data = json_decode($response->getContent(), true);
        $this->assertSame('Dataset updated successfully', $data['message']);
        $this->assertSame('CC-BY', $dataset->getMetadata()['license']);
    }

    public function testDbModifySettingAccessTypeOpenNotifiesSubscribers(): void
    {
        $dataset = $this->makeDataset();
        $this->datasetRepository->method('findOneby')->willReturn($dataset);
        $this->setGranted(true);

        $this->datasetService->expects($this->once())->method('notifySubscribers')->with($dataset, true);

        $request = Request::create('/api/data/db-modify', 'POST', [], [], [], [], json_encode(['id' => 1, 'key' => 'accessType', 'value' => 'Open']));
        $this->controller->dbModify($request);

        $this->assertSame('Open', $dataset->getMetadata()['accessType']);
    }

    public function testDbModifyThrowsBadRequestForUnsupportedKey(): void
    {
        $this->datasetRepository->method('findOneby')->willReturn($this->makeDataset());

        $request = Request::create('/api/data/db-modify', 'POST', [], [], [], [], json_encode(['id' => 1, 'key' => 'unsupported', 'value' => 'x']));

        $this->expectException(BadRequestException::class);
        $this->controller->dbModify($request);
    }

    public function testDbModifyThrowsInternalErrorWhenDataciteUpdateFails(): void
    {
        $this->datasetRepository->method('findOneby')->willReturn($this->makeDataset());
        $this->datasetService->method('updateDataciteVersion')->willThrowException(new \RuntimeException('datacite down'));

        $request = Request::create('/api/data/db-modify', 'POST', [], [], [], [], json_encode(['id' => 1, 'key' => 'license', 'value' => 'CC-BY']));

        $this->expectException(InternalErrorException::class);
        $this->controller->dbModify($request);
    }

    // -----------------------------------------------------------------
    // deleteRequest
    // -----------------------------------------------------------------

    public function testDeleteRequestDelegatesToService(): void
    {
        $this->datasetService->expects($this->once())
            ->method('deleteRequest')
            ->with('42', 'please remove', 'user@example.com')
            ->willReturn(json_encode(['status' => 'ok']));

        $request = Request::create('/api/data/delete-request/42', 'POST', [], [], [], [], json_encode(['message' => 'please remove', 'email' => 'user@example.com']));
        $response = $this->controller->deleteRequest($request, '42');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(json_encode(['status' => 'ok']), $response->getContent());
    }

    // -----------------------------------------------------------------
    // delete
    // -----------------------------------------------------------------

    public function testDeleteThrowsNotFoundWhenDatasetMissing(): void
    {
        $this->datasetRepository->method('find')->willReturn(null);

        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);
        $this->controller->delete(Request::create('/api/data/delete/1', 'POST'), '1');
    }

    public function testDeleteThrowsAccessDeniedWhenNotGranted(): void
    {
        $this->datasetRepository->method('find')->willReturn($this->makeDataset());
        $this->setGranted(false);

        $this->expectException(\Symfony\Component\Security\Core\Exception\AccessDeniedException::class);
        $this->controller->delete(Request::create('/api/data/delete/1', 'POST'), '1');
    }

    public function testDeleteReturnsSuccessOnDeletion(): void
    {
        $dataset = $this->makeDataset();
        $this->datasetRepository->method('find')->willReturn($dataset);
        $this->setGranted(true);
        $this->datasetService->expects($this->once())->method('delete')->with($dataset);

        $response = $this->controller->delete(Request::create('/api/data/delete/1', 'POST'), '1');
        $data = json_decode($response->getContent(), true);
        $this->assertSame('Dataset deleted', $data['status']);
    }

    public function testDeleteThrowsInternalErrorWhenServiceFails(): void
    {
        $this->datasetRepository->method('find')->willReturn($this->makeDataset());
        $this->setGranted(true);
        $this->datasetService->method('delete')->willThrowException(new \RuntimeException('boom'));

        $this->expectException(InternalErrorException::class);
        $this->controller->delete(Request::create('/api/data/delete/1', 'POST'), '1');
    }

    // -----------------------------------------------------------------
    // review
    // -----------------------------------------------------------------

    public function testReviewThrowsBadRequestOnInvalidJson(): void
    {
        $repo = $this->createMock(DatasetRepository::class);
        $request = Request::create('/api/data/review/1', 'POST', [], [], [], [], '{invalid');

        $this->expectException(BadRequestException::class);
        $this->controller->review($request, $repo, '1');
    }

    public function testReviewThrowsAccessDeniedWhenNotGranted(): void
    {
        $repo = $this->createMock(DatasetRepository::class);
        $repo->method('findoneBy')->willReturn($this->makeDataset());
        $this->setGranted(false);

        $request = Request::create('/api/data/review/1', 'POST', [], [], [], [], json_encode(['status' => true, 'reviewer' => 'r@example.com', 'message' => 'ok']));

        $this->expectException(\Symfony\Component\Security\Core\Exception\AccessDeniedException::class);
        $this->controller->review($request, $repo, '1');
    }

    public function testReviewReturnsSuccessMessage(): void
    {
        $dataset = $this->makeDataset();
        $repo = $this->createMock(DatasetRepository::class);
        $repo->method('findoneBy')->willReturn($dataset);
        $this->setGranted(true);

        $this->datasetService->expects($this->once())->method('review')->with($dataset, true, 'r@example.com', 'ok');

        $request = Request::create('/api/data/review/1', 'POST', [], [], [], [], json_encode(['status' => true, 'reviewer' => 'r@example.com', 'message' => 'ok']));
        $response = $this->controller->review($request, $repo, '1');

        $data = json_decode($response->getContent(), true);
        $this->assertSame('Dataset reviewed successfully', $data['message']);
    }

    // -----------------------------------------------------------------
    // addAuthor
    // -----------------------------------------------------------------

    public function testAddAuthorThrowsBadRequestWhenDatasetDoiMissing(): void
    {
        $repo = $this->createMock(DatasetRepository::class);
        $userRepo = $this->createMock(UserRepository::class);
        $request = Request::create('/api/data/addAuthor', 'POST', [], [], [], [], json_encode([]));

        $this->expectException(BadRequestException::class);
        $this->controller->addAuthor($request, $repo, $userRepo);
    }

    public function testAddAuthorThrowsNotFoundWhenDatasetMissing(): void
    {
        $repo = $this->createMock(DatasetRepository::class);
        $repo->method('findOneBy')->willReturn(null);
        $userRepo = $this->createMock(UserRepository::class);
        $request = Request::create('/api/data/addAuthor', 'POST', [], [], [], [], json_encode(['datasetDoi' => '10.1234/abcd']));

        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);
        $this->controller->addAuthor($request, $repo, $userRepo);
    }

    public function testAddAuthorAddsUserSuccessfully(): void
    {
        $dataset = $this->makeDataset();
        $repo = $this->createMock(DatasetRepository::class);
        $repo->method('findOneBy')->willReturn($dataset);
        $this->setGranted(true);
        $this->setCurrentUser($this->makeUser(7));

        $userRepo = $this->createMock(UserRepository::class);
        $user = $this->makeUser(7);
        $userRepo->method('find')->with(7)->willReturn($user);

        $this->mailService->expects($this->once())->method('sendAuthorAddedNotification')->with($dataset, $user);

        $request = Request::create(
            '/api/data/addAuthor', 'POST', [], [], [], [],
            json_encode(['datasetDoi' => '10.1234/abcd', 'userId' => 7])  // use the key the controller reads
        );
        $response = $this->controller->addAuthor($request, $repo, $userRepo);

        $data = json_decode($response->getContent(), true);
        $this->assertSame('Author added successfully', $data['message']);
        $this->assertTrue($dataset->getUsers()->contains($user));
    }

    // -----------------------------------------------------------------
    // isAuthor
    // -----------------------------------------------------------------

    public function testIsAuthorThrowsBadRequestWhenParamsMissing(): void
    {
        $repo = $this->createMock(DatasetRepository::class);
        $request = Request::create('/api/data/isAuthor', 'GET');

        $this->expectException(BadRequestException::class);
        $this->controller->isAuthor($request, $repo);
    }

    public function testIsAuthorReturnsTrueWhenUserIsAuthor(): void
    {
        $dataset = $this->makeDataset();
        $user = $this->makeUser(3);
        $dataset->addUser($user);
        $repo = $this->createMock(DatasetRepository::class);
        $repo->method('findOneBy')->willReturn($dataset);

        $request = Request::create('/api/data/isAuthor', 'GET', ['datasetId' => '10.1234/abcd', 'userId' => 3]);
        $response = $this->controller->isAuthor($request, $repo);

        $data = json_decode($response->getContent(), true);
        $this->assertTrue($data['isAuthor']);
    }

    public function testIsAuthorReturnsFalseWhenUserIsNotAuthor(): void
    {
        $dataset = $this->makeDataset();
        $repo = $this->createMock(DatasetRepository::class);
        $repo->method('findOneBy')->willReturn($dataset);

        $request = Request::create('/api/data/isAuthor', 'GET', ['datasetId' => '10.1234/abcd', 'userId' => 99]);
        $response = $this->controller->isAuthor($request, $repo);

        $data = json_decode($response->getContent(), true);
        $this->assertFalse($data['isAuthor']);
    }
}
