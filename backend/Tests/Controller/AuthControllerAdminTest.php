<?php

namespace App\Tests\Controller;

use App\Controller\AuthController;
use App\Entity\User;
use App\Exception\InternalErrorException;
use App\Security\Voter\UserManagementVoter;
use App\Service\AltchaService;
use App\Service\AuthService;
use App\Service\RateLimitGuard;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * @covers \App\Controller\AuthController
 */
class AuthControllerAdminTest extends ControllerTestCase
{
    private AuthService&\PHPUnit\Framework\MockObject\MockObject $authService;
    private EntityManagerInterface&\PHPUnit\Framework\MockObject\MockObject $em;
    private AuthController $controller;

    protected function setUp(): void
    {
        $this->authService = $this->createMock(AuthService::class);
        $this->em = $this->createMock(EntityManagerInterface::class);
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
            $this->createMock(RateLimitGuard::class),
            $limiter, $limiter, $limiter, $limiter, $limiter,
            $limiter, $limiter, $limiter, $limiter,
            $this->createMock(AltchaService::class),
            $this->createMock(LoggerInterface::class)
        );
        $this->bootstrapController($this->controller);
    }

    private function jsonRequest(array $body, string $method = 'PATCH'): Request
    {
        return Request::create('/', $method, [], [], [], [], json_encode($body));
    }

    private function repositoryReturning(?User $user): EntityRepository
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findOneBy')->willReturn($user);
        $this->em->method('getRepository')->with(User::class)->willReturn($repository);
        return $repository;
    }

    // ---------------------------------------------------------------
    // masterValidate()
    // ---------------------------------------------------------------

    public function testMasterValidateThrowsInternalErrorWhenEmailMissing(): void
    {
        $this->expectException(InternalErrorException::class);
        $this->controller->masterValidate($this->jsonRequest([]));
    }

    public function testMasterValidateThrowsInternalErrorWhenUserNotFound(): void
    {
        $this->repositoryReturning(null);
        $this->expectException(InternalErrorException::class);
        $this->controller->masterValidate($this->jsonRequest(['email' => 'ghost@example.com']));
    }

    public function testMasterValidateThrowsAccessDeniedWhenNotAuthorized(): void
    {
        $target = $this->createMock(User::class);
        $this->repositoryReturning($target);
        $this->grant(UserManagementVoter::MANAGE, false);

        $this->expectException(AccessDeniedException::class);
        $this->controller->masterValidate($this->jsonRequest(['email' => 'target@example.com']));
    }

    public function testMasterValidateSucceeds(): void
    {
        $target = $this->createMock(User::class);
        $this->repositoryReturning($target);
        $this->grant(UserManagementVoter::MANAGE, true);
        $this->authService->expects(self::once())->method('masterValidate')->with('target@example.com');

        $response = $this->controller->masterValidate($this->jsonRequest(['email' => 'target@example.com']));

        self::assertSame(200, $response->getStatusCode());
    }

    // ---------------------------------------------------------------
    // finalDelete()
    // ---------------------------------------------------------------

    public function testFinalDeleteThrowsInternalErrorWhenEmailMissing(): void
    {
        $this->expectException(InternalErrorException::class);
        $this->controller->finalDelete($this->jsonRequest([], 'DELETE'));
    }

    public function testFinalDeleteThrowsAccessDeniedWhenNotAuthorized(): void
    {
        $target = $this->createMock(User::class);
        $this->repositoryReturning($target);
        $this->grant(UserManagementVoter::MANAGE, false);

        $this->expectException(AccessDeniedException::class);
        $this->controller->finalDelete($this->jsonRequest(['email' => 'target@example.com'], 'DELETE'));
    }

    public function testFinalDeleteSucceeds(): void
    {
        $target = $this->createMock(User::class);
        $this->repositoryReturning($target);
        $this->grant(UserManagementVoter::MANAGE, true);
        $this->authService->expects(self::once())->method('deleteUser')->with('target@example.com');

        $response = $this->controller->finalDelete($this->jsonRequest(['email' => 'target@example.com'], 'DELETE'));

        self::assertSame(200, $response->getStatusCode());
    }

    // ---------------------------------------------------------------
    // changeRole()
    // ---------------------------------------------------------------

    public function testChangeRoleThrowsInternalErrorWhenRoleMissing(): void
    {
        $this->expectException(InternalErrorException::class);
        $this->controller->changeRole($this->jsonRequest(['email' => 'target@example.com']));
    }

    public function testChangeRoleThrowsAccessDeniedWhenNotAuthorizedToManage(): void
    {
        $target = $this->createMock(User::class);
        $this->repositoryReturning($target);
        $this->grant(UserManagementVoter::MANAGE, false);

        $this->expectException(AccessDeniedException::class);
        $this->controller->changeRole($this->jsonRequest(['email' => 'target@example.com', 'role' => 'researcher']));
    }

    public function testChangeRoleThrowsAccessDeniedWhenAssigningAdminWithoutPermission(): void
    {
        $target = $this->createMock(User::class);
        $this->repositoryReturning($target);
        $this->grant(UserManagementVoter::MANAGE, true);
        $this->grant(UserManagementVoter::ASSIGN_ADMIN_ROLE, false);

        $this->expectException(AccessDeniedException::class);
        $this->controller->changeRole($this->jsonRequest(['email' => 'target@example.com', 'role' => 'admin']));
    }

    public function testChangeRoleSucceedsForNonAdminRole(): void
    {
        $target = $this->createMock(User::class);
        $this->repositoryReturning($target);
        $this->grant(UserManagementVoter::MANAGE, true);
        $this->authService->expects(self::once())->method('changeRole')->with('target@example.com', 'researcher');

        $response = $this->controller->changeRole($this->jsonRequest(['email' => 'target@example.com', 'role' => 'researcher']));

        self::assertSame(200, $response->getStatusCode());
    }

    public function testChangeRoleSucceedsForAdminRoleWhenAuthorized(): void
    {
        $target = $this->createMock(User::class);
        $this->repositoryReturning($target);
        $this->grant(UserManagementVoter::MANAGE, true);
        $this->grant(UserManagementVoter::ASSIGN_ADMIN_ROLE, true);
        $this->authService->expects(self::once())->method('changeRole')->with('target@example.com', 'admin');

        $response = $this->controller->changeRole($this->jsonRequest(['email' => 'target@example.com', 'role' => 'admin']));

        self::assertSame(200, $response->getStatusCode());
    }

    // ---------------------------------------------------------------
    // getAllUsers()
    // ---------------------------------------------------------------

    public function testGetAllUsersThrowsAccessDeniedWhenNotAuthorized(): void
    {
        $this->grant(UserManagementVoter::LIST, false);
        $this->expectException(AccessDeniedException::class);
        $this->controller->getAllUsers(Request::create('/api/admin/users?all=true'));
    }

    public function testGetAllUsersReturnsAllForFullAdmin(): void
    {
        $admin = $this->createMock(User::class);
        $admin->method('getEmail')->willReturn('admin@example.com');
        $admin->method('getRoles')->willReturn(['ROLE_ADMIN']);
        $this->setAuthenticatedUser($admin);
        $this->grant(UserManagementVoter::LIST, true);

        $this->authService->expects(self::once())
            ->method('getAllUsers')
            ->with(null, null, 0, 30, 'name', true)
            ->willReturn(['items' => [], 'total' => 0]);

        $response = $this->controller->getAllUsers(Request::create('/api/admin/users?all=true'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            ['users' => [], 'total' => 0, 'page' => 1, 'pageSize' => 30],
            $this->decode($response)
        );
    }

    public function testGetAllUsersIgnoresClientFilterForRestrictedAdmin(): void
    {
        $restrictedAdmin = $this->createMock(User::class);
        $restrictedAdmin->method('getEmail')->willReturn('restricted@example.com');
        $restrictedAdmin->method('getRoles')->willReturn(['ROLE_RESTRICTED_ADMIN']);
        $this->setAuthenticatedUser($restrictedAdmin);
        $this->grant(UserManagementVoter::LIST, true);

        $this->authService->expects(self::once())
            ->method('getAllUsers')
            ->with('restricted@example.com', null, 0, 30, 'name', true)
            ->willReturn(['items' => [], 'total' => 0]);

        $response = $this->controller->getAllUsers(Request::create('/api/admin/users?all=true'));

        self::assertSame(200, $response->getStatusCode());
    }

    // ---------------------------------------------------------------
    // getAllUsersWithoutDTO()
    // ---------------------------------------------------------------

    public function testGetAllUsersWithoutDTOMasksEmails(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(7);
        $user->method('getName')->willReturn('Doe');
        $user->method('getFirstname')->willReturn('Jane');
        $user->method('getEmail')->willReturn('jane.doe@example.com');
        $user->method('getOrcidSub')->willReturn('0000-0001-2345-6789');

        $this->authService->expects($this->once())
            ->method('searchUsersMinimal')
            ->with('', 20)
            ->willReturn([$user]);

        $response = $this->controller->getAllUsersWithoutDTO(Request::create('/api/user/users', 'GET'));

        self::assertSame(200, $response->getStatusCode());
        $body = $this->decode($response);
        self::assertSame('***@example.com', $body['users'][0]['email']);
        self::assertSame('Jane', $body['users'][0]['firstname']);
    }

    public function testGetAllUsersWithoutDTOThrowsInternalErrorOnFailure(): void
    {
        $this->authService->method('searchUsersMinimal')->willThrowException(new \RuntimeException('db error'));

        $this->expectException(InternalErrorException::class);
        $this->controller->getAllUsersWithoutDTO(Request::create('/api/user/users', 'GET'));
    }
}