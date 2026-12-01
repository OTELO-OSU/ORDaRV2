<?php

namespace App\Tests\Controller;

use App\Controller\AuthController;
use App\Entity\User;
use App\Entity\Category;
use App\Exception\BadRequestException;
use App\Exception\InternalErrorException;
use App\Service\AltchaService;
use App\Service\AuthService;
use App\Service\RateLimitGuard;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder as DbalQueryBuilder;
use Doctrine\DBAL\Result;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * @covers \App\Controller\AuthController
 */
class AuthControllerSubscriptionMessagingTest extends ControllerTestCase
{
    private AuthService&\PHPUnit\Framework\MockObject\MockObject $authService;
    private EntityManagerInterface&\PHPUnit\Framework\MockObject\MockObject $em;
    private RateLimitGuard&\PHPUnit\Framework\MockObject\MockObject $rateLimitGuard;
    private AltchaService&\PHPUnit\Framework\MockObject\MockObject $altchaService;
    private AuthController $controller;

    protected function setUp(): void
    {
        $this->authService = $this->createMock(AuthService::class);
        $this->em = $this->createMock(EntityManagerInterface::class);
        $this->rateLimitGuard = $this->createMock(RateLimitGuard::class);
        $this->altchaService = $this->createMock(AltchaService::class);
        $limiter = new RateLimiterFactory(
            [
                'id' => 'search_ip',
                'policy' => 'fixed_window',
                'limit' => 100,
                'interval' => '1 minute',
            ],
            new InMemoryStorage()
        );

        $this->controller = new AuthController(
            $this->authService,
            $this->createMock(ParameterBagInterface::class),
            $this->em,
            $this->rateLimitGuard,
            $limiter, $limiter, $limiter, $limiter, $limiter,
            $limiter, $limiter, $limiter, $limiter,
            $this->altchaService,
            $this->createMock(LoggerInterface::class)
        );
        $this->bootstrapController($this->controller);
    }

    private function jsonRequest(array $body, string $method = 'POST'): Request
    {
        return Request::create('/', $method, [], [], [], [], json_encode($body));
    }

    private function authenticatedUser(int $id = 1): User&\PHPUnit\Framework\MockObject\MockObject
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);
        $this->setAuthenticatedUser($user);
        return $user;
    }

    // ---------------------------------------------------------------
    // subscribeCat() / unSubscribeCat()
    // ---------------------------------------------------------------

    public function testSubscribeCatSucceeds(): void
    {
        $this->authenticatedUser(5);
        $this->authService->expects(self::once())->method('subscribeToCategory')->with('cs.AI', 5);

        $response = $this->controller->subscribeCat($this->jsonRequest(['domain' => 'cs.AI']));

        self::assertSame(200, $response->getStatusCode());
    }

    public function testSubscribeCatThrowsInternalErrorOnFailure(): void
    {
        $this->authenticatedUser();
        $this->authService->method('subscribeToCategory')->willThrowException(new \RuntimeException('fail'));

        $this->expectException(InternalErrorException::class);
        $this->controller->subscribeCat($this->jsonRequest(['domain' => 'cs.AI']));
    }

    public function testUnSubscribeCatSucceeds(): void
    {
        $this->authenticatedUser(5);
        $this->authService->expects(self::once())->method('unsubscribeFromCategory')->with(3, 5);

        $response = $this->controller->unSubscribeCat($this->jsonRequest(['CategoryId' => 3], 'DELETE'));

        self::assertSame(200, $response->getStatusCode());
    }

    // ---------------------------------------------------------------
    // subscribeAuthor() / unSubscribeAuthor()
    // ---------------------------------------------------------------

    public function testSubscribeAuthorSucceeds(): void
    {
        $this->authenticatedUser(5);
        $this->authService->expects(self::once())->method('subscribeToAuthor')->with(42, 5);

        $response = $this->controller->subscribeAuthor($this->jsonRequest(['authorId' => 42]));

        self::assertSame(200, $response->getStatusCode());
    }

    public function testUnSubscribeAuthorSucceeds(): void
    {
        $this->authenticatedUser(5);
        $this->authService->expects(self::once())->method('unsubscribeFromAuthor')->with(42, 5);

        $response = $this->controller->unSubscribeAuthor($this->jsonRequest(['authorId' => 42], 'DELETE'));

        self::assertSame(200, $response->getStatusCode());
    }

    public function testUnSubscribeAuthorThrowsInternalErrorOnFailure(): void
    {
        $this->authenticatedUser();
        $this->authService->method('unsubscribeFromAuthor')->willThrowException(new \RuntimeException('fail'));

        $this->expectException(InternalErrorException::class);
        $this->controller->unSubscribeAuthor($this->jsonRequest(['authorId' => 42], 'DELETE'));
    }

    // ---------------------------------------------------------------
    // fetchSubscriptions()
    // ---------------------------------------------------------------

    public function testFetchSubscriptionsReturnsAuthorsAndDomains(): void
    {
        $me = $this->authenticatedUser(5);

        $author = $this->createMock(User::class);
        $author->method('getId')->willReturn(9);
        $author->method('getFirstname')->willReturn('Jane');
        $author->method('getName')->willReturn('Doe');

        $category = $this->createMock(Category::class);
        $category->method('getId')->willReturn(3);
        $category->method('getName')->willReturn('cs.AI');

        $subscribedUsers = new ArrayCollection([$author]);
        $subscribedCategories = new ArrayCollection([$category]);

        $me->method('getSubscribedUsers')->willReturn($subscribedUsers);
        $me->method('getSubscribedCategories')->willReturn($subscribedCategories);

        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findOneBy')->with(['id' => 5])->willReturn($me);
        $this->em->method('getRepository')->with(User::class)->willReturn($repository);

        $response = $this->controller->fetchSubscriptions(Request::create('/api/subscription/fetchSubscriptions'));

        self::assertSame(200, $response->getStatusCode());
        $body = $this->decode($response)['subscriptions'];
        self::assertSame(9, $body['authors'][0]['id']);
        self::assertSame('Jane Doe', $body['authors'][0]['name']);
        self::assertSame('cs.AI', $body['domains'][0]['name']);
    }

    public function testFetchSubscriptionsThrowsInternalErrorWhenUserNotFound(): void
    {
        $this->authenticatedUser(5);
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findOneBy')->willReturn(null);
        $this->em->method('getRepository')->willReturn($repository);

        $this->expectException(InternalErrorException::class);
        $this->controller->fetchSubscriptions(Request::create('/api/subscription/fetchSubscriptions'));
    }

    // ---------------------------------------------------------------
    // fetchSubscribers()
    // ---------------------------------------------------------------

    public function testFetchSubscribersThrowsBadRequestWhenUnauthenticated(): void
    {
        $this->setAuthenticatedUser(null);
        $this->expectException(BadRequestException::class);
        $this->controller->fetchSubscribers(Request::create('/api/subscription/fetchSubscribers'));
    }

    public function testFetchSubscribersThrowsInternalErrorWhenAuthorNotFound(): void
    {
        $this->authenticatedUser(5);
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findOneBy')->willReturn(null);
        $this->em->method('getRepository')->with(User::class)->willReturn($repository);

        $this->expectException(InternalErrorException::class);
        $this->controller->fetchSubscribers(Request::create('/api/subscription/fetchSubscribers'));
    }

    public function testFetchSubscribersReturnsSubscriberList(): void
    {
        $me = $this->authenticatedUser(5);
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findOneBy')->with(['id' => 5])->willReturn($me);
        $this->em->method('getRepository')->with(User::class)->willReturn($repository);

        $result = $this->createMock(Result::class);
        $result->method('fetchAllAssociative')->willReturn([
            ['id' => 11, 'firstname' => 'Jane', 'name' => 'Doe'],
        ]);

        $qb = $this->createMock(DbalQueryBuilder::class);
        $qb->method('select')->willReturnSelf();
        $qb->method('from')->willReturnSelf();
        $qb->method('innerJoin')->willReturnSelf();
        $qb->method('where')->willReturnSelf();
        $qb->method('setParameter')->willReturnSelf();
        $qb->method('executeQuery')->willReturn($result);

        $connection = $this->createMock(Connection::class);
        $connection->method('createQueryBuilder')->willReturn($qb);
        $this->em->method('getConnection')->willReturn($connection);

        $response = $this->controller->fetchSubscribers(Request::create('/api/subscription/fetchSubscribers'));

        self::assertSame(200, $response->getStatusCode());
        $subscribers = $this->decode($response)['subscribers'];
        self::assertSame(11, $subscribers[0]['id']);
        self::assertSame('Jane Doe', $subscribers[0]['name']);
    }

    // ---------------------------------------------------------------
    // sendMessage()
    // ---------------------------------------------------------------

    public function testSendMessageThrowsBadRequestWhenCaptchaFails(): void
    {
        $this->altchaService->method('verify')->willReturn(false);

        $this->expectException(BadRequestException::class);
        $this->controller->sendMessage($this->jsonRequest([
            'authorId' => 1, 'subject' => 'Hi', 'message' => 'hello', 'userEmail' => 'a@b.com',
        ]));
    }

    public function testSendMessageSucceeds(): void
    {
        $this->altchaService->method('verify')->willReturn(true);
        $this->authService->expects(self::once())
            ->method('sendMessage')
            ->with(1, 'Hi', 'hello', 'a@b.com');

        $response = $this->controller->sendMessage($this->jsonRequest([
            'authorId' => 1, 'subject' => 'Hi', 'message' => 'hello', 'userEmail' => 'a@b.com', 'altcha' => 'proof',
        ]));

        self::assertSame(200, $response->getStatusCode());
    }

    public function testSendMessageThrowsInternalErrorOnFailure(): void
    {
        $this->altchaService->method('verify')->willReturn(true);
        $this->authService->method('sendMessage')->willThrowException(new \RuntimeException('smtp down'));

        $this->expectException(InternalErrorException::class);
        $this->controller->sendMessage($this->jsonRequest([
            'authorId' => 1, 'subject' => 'Hi', 'message' => 'hello', 'userEmail' => 'a@b.com',
        ]));
    }

    // ---------------------------------------------------------------
    // sendMessageRequest()
    // ---------------------------------------------------------------

    public function testSendMessageRequestThrowsBadRequestWhenCaptchaFails(): void
    {
        $this->altchaService->method('verify')->willReturn(false);

        $this->expectException(BadRequestException::class);
        $this->controller->sendMessageRequest($this->jsonRequest([
            'authorId' => 1, 'datasetId' => 'doi:1', 'message' => 'hi', 'userEmail' => 'a@b.com', 'type' => 'access_request',
        ]));
    }

    public function testSendMessageRequestSucceeds(): void
    {
        $this->altchaService->method('verify')->willReturn(true);
        $this->authService->expects(self::once())
            ->method('sendMessageRequest')
            ->with(1, 'doi:1', 'hi', 'a@b.com', true);

        $response = $this->controller->sendMessageRequest($this->jsonRequest([
            'authorId' => 1, 'datasetId' => 'doi:1', 'message' => 'hi', 'userEmail' => 'a@b.com',
            'type' => 'access_request', 'altcha' => 'proof',
        ]));

        self::assertSame(200, $response->getStatusCode());
    }

    public function testSendMessageRequestPassesFalseForAuthorshipRequestType(): void
    {
        $this->altchaService->method('verify')->willReturn(true);
        $this->authService->expects(self::once())
            ->method('sendMessageRequest')
            ->with(1, 'doi:1', 'hi', 'a@b.com', false);

        $this->controller->sendMessageRequest($this->jsonRequest([
            'authorId' => 1, 'datasetId' => 'doi:1', 'message' => 'hi', 'userEmail' => 'a@b.com',
            'type' => 'authorship_request', 'altcha' => 'proof',
        ]));
    }

    // ---------------------------------------------------------------
    // headerNotifications()
    // ---------------------------------------------------------------

    public function testHeaderNotificationsThrowsAccessDeniedWhenUnauthenticated(): void
    {
        $this->setAuthenticatedUser(null);
        $this->expectException(AccessDeniedException::class);
        $this->controller->headerNotifications(Request::create('/api/headerNotifications'), $this->em);
    }

    public function testHeaderNotificationsReturnsCounters(): void
    {
        $this->authenticatedUser(5);
        $this->authService->method('headerNotifications')->with(5, $this->em)->willReturn([
            'review' => 2, 'admin' => 1,
        ]);

        $response = $this->controller->headerNotifications(Request::create('/api/headerNotifications'), $this->em);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['reviewNotifications' => 2, 'adminNotifications' => 1], $this->decode($response));
    }
}