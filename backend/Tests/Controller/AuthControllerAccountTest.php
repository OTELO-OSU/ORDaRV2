<?php
namespace App\Tests\Controller;

use App\Controller\AuthController;
use App\Entity\User;
use App\DTO\UserDTO;
use App\Exception\BadRequestException;
use App\Exception\EmailIsMissingException;
use App\Exception\InternalErrorException;
use App\Service\AltchaService;
use App\Service\AuthService;
use App\Service\RateLimitGuard;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * @covers \App\Controller\AuthController
 */
class AuthControllerAccountTest extends ControllerTestCase
{
    private AuthService&\PHPUnit\Framework\MockObject\MockObject $authService;
    private RateLimitGuard&\PHPUnit\Framework\MockObject\MockObject $rateLimitGuard;
    private LoggerInterface&\PHPUnit\Framework\MockObject\MockObject $logger;
    private AuthController $controller;

    protected function setUp(): void
    {
        $this->authService = $this->createMock(AuthService::class);
        $this->rateLimitGuard = $this->createMock(RateLimitGuard::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        // RateLimiterFactory is a real instance, not a mock.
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
            $this->createMock(EntityManagerInterface::class),
            $this->rateLimitGuard,
            $limiter, $limiter, $limiter, $limiter, $limiter,
            $limiter, $limiter, $limiter, $limiter,
            $this->createMock(AltchaService::class),
            $this->logger
        );
        $this->bootstrapController($this->controller);
    }

    private function jsonRequest(array $body, string $method = 'POST'): Request
    {
        return Request::create('/', $method, [], [], [], [], json_encode($body));
    }

    // ---------------------------------------------------------------
    // sendMailResetPassword()
    // ---------------------------------------------------------------

    public function testSendMailResetPasswordThrowsInternalErrorWhenEmailMissing(): void
    {
        $this->expectException(InternalErrorException::class);
        $this->controller->sendMailResetPassword($this->jsonRequest([]));
    }

    public function testSendMailResetPasswordThrowsInternalErrorOnBadFormat(): void
    {
        $this->expectException(InternalErrorException::class);
        $this->controller->sendMailResetPassword($this->jsonRequest(['email' => 'not-an-email']));
    }

    public function testSendMailResetPasswordSucceeds(): void
    {
        $this->rateLimitGuard->expects(self::exactly(2))->method('enforce');
        $this->authService->expects(self::once())->method('createSendResetPasswordToken')->with('a@b.com');

        $response = $this->controller->sendMailResetPassword($this->jsonRequest(['email' => 'a@b.com']));

        self::assertSame(200, $response->getStatusCode());
    }

    // ---------------------------------------------------------------
    // resetPassword()
    // ---------------------------------------------------------------

    public function testResetPasswordThrowsInternalErrorWhenPasswordsMissing(): void
    {
        $this->expectException(InternalErrorException::class);
        $this->controller->resetPassword($this->jsonRequest(['token' => 'tok']));
    }

    public function testResetPasswordThrowsInternalErrorWhenTokenMissing(): void
    {
        $this->expectException(InternalErrorException::class);
        $this->controller->resetPassword($this->jsonRequest([
            'password' => 'Str0ng!Pass',
            'password_confirm' => 'Str0ng!Pass',
        ]));
    }

    public function testResetPasswordLogsUserInAfterSuccessfulReset(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getEmail')->willReturn('a@b.com');
        $this->authService->method('resetPassword')->with('tok', 'Str0ng!Pass', 'Str0ng!Pass')->willReturn($user);

        $cookie = Cookie::create('refresh_token', 'abc');
        $tokenPair = (object) ['token' => 'jwt', 'user' => ['id' => 1], 'cookie' => $cookie];
        $this->authService->method('login')->with('a@b.com', 'Str0ng!Pass')->willReturn($tokenPair);

        $response = $this->controller->resetPassword($this->jsonRequest([
            'token' => 'tok',
            'password' => 'Str0ng!Pass',
            'password_confirm' => 'Str0ng!Pass',
        ]));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('jwt', $this->decode($response)['token']);
    }

    // ---------------------------------------------------------------
    // updateUserInfo()
    // ---------------------------------------------------------------

    public function testUpdateUserInfoSucceeds(): void
    {
        $user = $this->createMock(User::class);
        $this->authService->method('updateUserInfo')
            ->with('Doe', 'Jane', '1', [1,2], null)
            ->willReturn($user);
        $dto = new UserDTO(
            1,                  // id
            'jane@doe.com',     // email
            ['ROLE_USER'],      // roles
            true,               // isMailValidation
            'Doe',              // name
            'Jane',             // firstname
            false,              // hasOrcid
            null,               // orcidSub
            1,                  // institution
            [1,2],              // research field names
            null,               // requestedRole
            [],                  // subscribedUserIds
            '2001/09/13',        // createdAt
            '2024/06/05'         // updatedAt
        );
        $this->authService->method('buildUserDTO')->with($user)->willReturn($dto);

        $response = $this->controller->updateUserInfo($this->jsonRequest([
            'name' => 'Doe',
            'firstname' => 'Jane',
            'institution' => 1,
            'research_field' => [1,2],
        ], 'PATCH'));

        self::assertSame(200, $response->getStatusCode());
    }

    public function testUpdateUserInfoThrowsInternalErrorOnFailure(): void
    {
        $this->authService->method('updateUserInfo')->willThrowException(new \RuntimeException('fail'));
        $this->expectException(InternalErrorException::class);

        $this->controller->updateUserInfo($this->jsonRequest([
            'name' => 'Doe',
            'firstname' => 'Jane',
        ], 'PATCH'));
    }

    // ---------------------------------------------------------------
    // getUserInfo()
    // ---------------------------------------------------------------

    public function testGetUserInfoReturnsCurrentUserDTO(): void
    {
        $dto = new UserDTO(
            1,                  // id
            'email',            // email
            ['ROLE_USER'],      // roles
            true,               // isMailValidation
            'Doe',              // name
            'Jane',             // firstname
            false,              // hasOrcid
            null,               // orcidSub
            1,                  // institution
            [1,2],              // research field names
            null,               // requestedRole
            [],                  // subscribedUserIds
            '2001/09/13',        // createdAt
            '2024/06/05'         // updatedAt
        );
        $this->authService->method('getCurrentUserInfo')->willReturn($dto);

        $response = $this->controller->getUserInfo();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(1, $this->decode($response)['user']['id']);
    }

    public function testGetUserInfoThrowsInternalErrorOnFailure(): void
    {
        $this->authService->method('getCurrentUserInfo')->willThrowException(new \RuntimeException('fail'));
        $this->expectException(InternalErrorException::class);
        $this->controller->getUserInfo();
    }

    // ---------------------------------------------------------------
    // sendValidationMail()
    // ---------------------------------------------------------------

    public function testSendValidationMailThrowsWhenEmailMissing(): void
    {
        $this->expectException(EmailIsMissingException::class);
        $this->controller->sendValidationMail($this->jsonRequest([]));
    }

    public function testSendValidationMailSucceeds(): void
    {
        $this->rateLimitGuard->expects(self::exactly(2))->method('enforce');
        $this->authService->expects(self::once())->method('sendValidationEmail')->with('a@b.com');

        $response = $this->controller->sendValidationMail($this->jsonRequest(['email' => 'a@b.com']));

        self::assertSame(200, $response->getStatusCode());
    }

    // ---------------------------------------------------------------
    // validateToken()
    // ---------------------------------------------------------------

    public function testValidateTokenThrowsBadRequestWhenTokenMissing(): void
    {
        $this->expectException(BadRequestException::class);
        $this->controller->validateToken(Request::create('/api/validate-token'));
    }

    public function testValidateTokenSucceeds(): void
    {
        $this->authService->expects(self::once())->method('validateToken')->with('tok', 'doi:10.1234/abc');

        $response = $this->controller->validateToken(Request::create('/api/validate-token?token=tok&datasetId=doi:10.1234/abc'));

        self::assertSame(200, $response->getStatusCode());
    }

    public function testValidateTokenThrowsInternalErrorOnFailure(): void
    {
        $this->authService->method('validateToken')->willThrowException(new \RuntimeException('bad token'));
        $this->expectException(InternalErrorException::class);

        $this->controller->validateToken(
            Request::create('/api/validate-token?token=bad&datasetId=dataset-1')
        );
    }
}