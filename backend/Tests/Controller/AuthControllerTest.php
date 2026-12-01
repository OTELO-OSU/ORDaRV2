<?php

namespace App\Tests\Controller;

use App\Controller\AuthController;
use App\Entity\RefreshToken;
use App\Exception\EmailAlreadyUsedException;
use App\Exception\FederationAccountNotExistException;
use App\Exception\InternalErrorException;
use App\Exception\InvalidOrExpiredRefreshTokenException;
use App\Exception\TooManyFailedAttempt;
use App\Exception\UserMailNotValidedException;
use App\Exception\UsernameOrPasswordIncorrectException;
use App\Service\AltchaService;
use App\Service\AuthService;
use App\Service\RateLimitGuard;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * @covers \App\Controller\AuthController
 *
 * Notes on assumptions made without access to the rest of the codebase:
 *  - Custom App\Exception\* classes are assumed to extend \Exception with the
 *    standard (string $message = '', int $code = 0) constructor. Exceptions
 *    that the controller reads a `prefix` property off of
 *    (UserMailNotValidedException, UserMasterNotValidedException) have that
 *    property populated via reflection in makeException(), since its exact
 *    visibility/constructor signature isn't known from the controller alone.
 *  - RateLimiterFactory is treated as mockable; if your installed Symfony
 *    version marks it `final`, replace those mocks with real instances built
 *    from Symfony\Component\RateLimiter\Storage\InMemoryStorage.
 */
class AuthControllerTest extends ControllerTestCase
{
    private AuthService&\PHPUnit\Framework\MockObject\MockObject $authService;
    private ParameterBagInterface&\PHPUnit\Framework\MockObject\MockObject $params;
    private EntityManagerInterface&\PHPUnit\Framework\MockObject\MockObject $em;
    private RateLimitGuard&\PHPUnit\Framework\MockObject\MockObject $rateLimitGuard;
    private AltchaService&\PHPUnit\Framework\MockObject\MockObject $altchaService;
    private LoggerInterface&\PHPUnit\Framework\MockObject\MockObject $logger;
    private AuthController $controller;

    protected function setUp(): void
    {
        $this->authService = $this->createMock(AuthService::class);
        $this->params = $this->createMock(ParameterBagInterface::class);
        $this->em = $this->createMock(EntityManagerInterface::class);
        $this->rateLimitGuard = $this->createMock(RateLimitGuard::class);
        $this->altchaService = $this->createMock(AltchaService::class);
        $this->logger = $this->createMock(LoggerInterface::class);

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
            $this->params,
            $this->em,
            $this->rateLimitGuard,
            $limiter, // loginIpLimiter
            $limiter, // loginAccountLimiter
            $limiter, // resetPasswordIpLimiter
            $limiter, // resetPasswordAccountLimiter
            $limiter, // signupIpLimiter
            $limiter, // mailValidationIpLimiter
            $limiter, // mailValidationAccountLimiter
            $limiter, // contactMessageIpLimiter
            $limiter, // contactMessageAccountLimiter
            $this->altchaService,
            $this->logger
        );
        $this->bootstrapController($this->controller);
    }

    /**
     * Builds a custom App\Exception\* instance without depending on its exact
     * constructor signature, optionally populating extra properties (e.g. `prefix`).
     */
    private function makeException(string $class, string $message = 'error', int $code = 0, array $props = []): \Throwable
    {
        try {
            /** @var \Throwable $e */
            $e = new $class($message, $code);
        } catch (\Throwable) {
            $e = new $class();
        }
        foreach ($props as $name => $value) {
            $this->setProperty($e, $name, $value);
        }
        return $e;
    }

    private function jsonRequest(array $body, string $method = 'POST'): Request
    {
        return Request::create('/', $method, [], [], [], [], json_encode($body));
    }

    // ---------------------------------------------------------------
    // logout()
    // ---------------------------------------------------------------

    public function testLogoutRemovesRefreshTokenAndClearsCookie(): void
    {
        $tokenEntity = $this->createMock(RefreshToken::class);
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findOneBy')->willReturn($tokenEntity);
        $this->em->method('getRepository')->with(RefreshToken::class)->willReturn($repository);
        $this->em->expects(self::once())->method('remove')->with($tokenEntity);
        $this->em->expects(self::once())->method('flush');

        $request = Request::create('/api/logout', 'POST');
        $request->cookies->set('refresh_token', 'raw-token-value');

        $response = $this->controller->logout($request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['message' => 'Logged out'], $this->decode($response));
    }

    public function testLogoutWithoutCookieStillSucceeds(): void
    {
        $this->em->expects(self::never())->method('remove');

        $response = $this->controller->logout(Request::create('/api/logout', 'POST'));

        self::assertSame(200, $response->getStatusCode());
    }

    // ---------------------------------------------------------------
    // loginCAS()
    // ---------------------------------------------------------------

    public function testLoginCASRedirectsWithCookieOnSuccess(): void
    {
        $cookie = Cookie::create('refresh_token', 'abc');
        $tokenPair = (object) ['cookie' => $cookie];
        $this->authService->method('loginByCas')->with('a@b.com', 'Jane', 'Doe')->willReturn($tokenPair);
        $this->params->method('get')->with('frontend_link')->willReturn('https://frontend.example');

        $request = Request::create('/api/loginCAS', 'GET');
        $request->headers->set('mail', 'a@b.com');
        $request->headers->set('givenname', 'Jane');
        $request->headers->set('sn', 'Doe');

        $response = $this->controller->loginCAS($request);

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('https://frontend.example/callbackCas?status=success', $response->getTargetUrl());
    }

    public function testLoginCASRedirectsWithSignupTokenWhenAccountMissing(): void
    {
        $exception = $this->makeException(FederationAccountNotExistException::class);
        // FederationAccountNotExistException exposes structured data via getData().
        $this->setDataOnException($exception, [
            'email' => 'new@user.com',
            'token' => 'signup-token',
            'firstname' => 'New',
            'lastname' => 'User',
            'missingFields' => ['research_field'],
        ]);
        $this->authService->method('loginByCas')->willThrowException($exception);
        $this->params->method('get')->willReturn('https://frontend.example');

        $response = $this->controller->loginCAS(Request::create('/api/loginCAS', 'GET'));

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertStringContainsString('status=error', $response->getTargetUrl());
        self::assertStringContainsString('email=new%40user.com', $response->getTargetUrl());
    }

    public function testLoginCASRedirectsWithErrorOnUnexpectedException(): void
    {
        $this->authService->method('loginByCas')->willThrowException(new \RuntimeException('CAS down'));
        $this->params->method('get')->willReturn('https://frontend.example');

        $response = $this->controller->loginCAS(Request::create('/api/loginCAS', 'GET'));

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertStringContainsString('callbackCas?error=', $response->getTargetUrl());
    }

    public function testLoginCASRedirectsWithErrorWhenAccountPending(): void
    {
        $this->authService->method('loginByCas')->willThrowException(new \App\Exception\UserMasterNotValidedException());
        $this->params->method('get')->willReturn('https://frontend.example');

        $response = $this->controller->loginCAS(Request::create('/api/loginCAS', 'GET'));

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertStringContainsString('pending+approval', $response->getTargetUrl());
    }

    /** Sets a getData()-style payload on exceptions built via mocks/reflection. */
    private function setDataOnException(\Throwable $e, array $data): void
    {
        $this->setProperty($e, 'data', $data);
    }

    // ---------------------------------------------------------------
    // login()
    // ---------------------------------------------------------------

    public function testLoginThrowsAccessDeniedWhenAuthorizationHeaderMissing(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->controller->login(Request::create('/api/login', 'POST'));
    }

    public function testLoginThrowsAccessDeniedForNonBasicScheme(): void
    {
        $request = Request::create('/api/login', 'POST');
        $request->headers->set('Authorization', 'Bearer sometoken');

        $this->expectException(AccessDeniedException::class);
        $this->controller->login($request);
    }

    public function testLoginThrowsAccessDeniedWhenCredentialsMalformed(): void
    {
        $request = Request::create('/api/login', 'POST');
        $request->headers->set('Authorization', 'Basic ' . base64_encode('no-colon-here'));

        $this->expectException(AccessDeniedException::class);
        $this->controller->login($request);
    }

    public function testLoginReturnsTokenOnSuccess(): void
    {
        $this->authService->method('checkFailedLoginAttempts');
        $cookie = Cookie::create('refresh_token', 'abc');
        $tokenPair = (object) ['token' => 'jwt-123', 'user' => ['id' => 1, 'email' => 'a@b.com'], 'cookie' => $cookie];
        $this->authService->method('login')->with('a@b.com', 'secret')->willReturn($tokenPair);

        $request = Request::create('/api/login', 'POST', [], [], [], [], json_encode(['token' => 'device-1']));
        $request->headers->set('Authorization', 'Basic ' . base64_encode('a@b.com:secret'));

        $response = $this->controller->login($request);

        self::assertSame(200, $response->getStatusCode());
        $body = $this->decode($response);
        self::assertSame('jwt-123', $body['token']);
        self::assertTrue($response->headers->getCookies() !== []);
    }

    public function testLoginReturnsErrorPayloadWhenEmailNotValidated(): void
    {
        $exception = $this->makeException(UserMailNotValidedException::class, 'not validated', 403, ['prefix' => 'email']);
        $this->authService->method('login')->willThrowException($exception);

        $request = Request::create(
            '/api/login',
            'POST',
            [],
            [],
            [],
            [],
            json_encode(['token' => 'device-1'])
        );
        $request->headers->set('Authorization', 'Basic ' . base64_encode('a@b.com:secret'));

        $response = $this->controller->login($request);

        self::assertSame(403, $response->getStatusCode());
        self::assertSame(['email' => 'You must verify your email! A verification email has been sent to you!'], $this->decode($response));
    }

    public function testLoginThrowsInternalErrorOnBadCredentials(): void
    {
        $this->authService->method('login')->willThrowException(new UsernameOrPasswordIncorrectException());
        $this->authService->method('addFailedLoginAttempt');

        $request = Request::create(
            '/api/login',
            'POST',
            [],
            [],
            [],
            [],
            json_encode(['token' => 'device-1'])
        );
        $request->headers->set('Authorization', 'Basic ' . base64_encode('a@b.com:wrong'));

        $this->expectException(InternalErrorException::class);
        $this->controller->login($request);
    }

    public function testLoginThrowsInternalErrorWhenTooManyFailedAttemptsBeforeCheck(): void
    {
        $this->authService->method('checkFailedLoginAttempts')->willThrowException(new TooManyFailedAttempt());

        $request = Request::create(
            '/api/login',
            'POST',
            [],
            [],
            [],
            [],
            json_encode(['token' => 'device-1'])
        );        $request->headers->set('Authorization', 'Basic ' . base64_encode('a@b.com:secret'));

        $this->expectException(InternalErrorException::class);
        $this->controller->login($request);
    }

    // ---------------------------------------------------------------
    // refresh()
    // ---------------------------------------------------------------

    public function testRefreshThrowsAccessDeniedWithoutCookie(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->controller->refresh(Request::create('/api/refresh', 'POST'));
    }

    public function testRefreshReturnsNewTokenPair(): void
    {
        $cookie = Cookie::create('refresh_token', 'new-refresh');
        $couple = (object) ['token' => 'jwt-new', 'user' => ['id' => 1], 'cookie' => $cookie];
        $this->authService->method('checkRefreshToken')->with('old-refresh')->willReturn($couple);

        $request = Request::create(
            '/api/refresh',
            'POST',
            [],
            [],
            [],
            [],
            json_encode(['token' => 'device-1'])
        );        $request->cookies->set('refresh_token', 'old-refresh');

        $response = $this->controller->refresh($request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('jwt-new', $this->decode($response)['token']);
    }

    public function testRefreshThrowsInternalErrorOnInvalidToken(): void
    {
        $this->authService->method('checkRefreshToken')->willThrowException(new InvalidOrExpiredRefreshTokenException());

        $request = Request::create('/api/refresh', 'POST');
        $request->cookies->set('refresh_token', 'expired');

        $this->expectException(InternalErrorException::class);
        $this->controller->refresh($request);
    }

    // ---------------------------------------------------------------
    // signup()
    // ---------------------------------------------------------------

    public function testSignupCreatesAccountAndReturns201(): void
    {
        $this->authService->expects(self::once())->method('signup')->with(
            'Doe',
            'Jane',
            'jane@example.com',
            'Str0ng!Pass',
            null,
            null,
            null
        );

        $response = $this->controller->signup($this->jsonRequest([
            'firstname' => 'jane',
            'name' => 'doe',
            'email' => 'jane@example.com',
            'password' => 'Str0ng!Pass',
            'password_confirm' => 'Str0ng!Pass',
        ]));

        self::assertSame(201, $response->getStatusCode());
    }

    public function testSignupThrowsInternalErrorWhenFirstNameMissing(): void
    {
        $this->expectException(InternalErrorException::class);
        $this->controller->signup($this->jsonRequest([
            'name' => 'doe',
            'email' => 'jane@example.com',
            'password' => 'Str0ng!Pass',
            'password_confirm' => 'Str0ng!Pass',
        ]));
    }

    public function testSignupThrowsInternalErrorWhenPasswordTooWeak(): void
    {
        $this->expectException(InternalErrorException::class);
        $this->controller->signup($this->jsonRequest([
            'firstname' => 'jane',
            'name' => 'doe',
            'email' => 'jane@example.com',
            'password' => 'weak',
            'password_confirm' => 'weak',
        ]));
    }

    public function testSignupThrowsInternalErrorWhenPasswordsDoNotMatch(): void
    {
        $this->expectException(InternalErrorException::class);
        $this->controller->signup($this->jsonRequest([
            'firstname' => 'jane',
            'name' => 'doe',
            'email' => 'jane@example.com',
            'password' => 'Str0ng!Pass',
            'password_confirm' => 'Different1!',
        ]));
    }

    public function testSignupRethrowsEmailAlreadyUsedException(): void
    {
        $this->authService->method('signup')->willThrowException(new EmailAlreadyUsedException());

        $this->expectException(EmailAlreadyUsedException::class);
        $this->controller->signup($this->jsonRequest([
            'firstname' => 'jane',
            'name' => 'doe',
            'email' => 'jane@example.com',
            'password' => 'Str0ng!Pass',
            'password_confirm' => 'Str0ng!Pass',
        ]));
    }

    public function testSignupWithOrcidTokenDelegatesToAuthService(): void
    {
        $this->authService->expects(self::once())
            ->method('signupWithOrcid')
            ->with('orcid-token', 'jane@example.com', 'researcher', 'Jane', 'Doe', [1,2], false);

        $response = $this->controller->signup($this->jsonRequest([
            'orcidFastSignupToken' => 'orcid-token',
            'email' => 'jane@example.com',
            'firstname' => 'jane',
            'name' => 'doe',
            'role' => 'researcher',
            'research_field' => [1,2],
            'emailValidated' => true,
        ]));

        self::assertSame(201, $response->getStatusCode());
    }

    public function testSignupWithFedeTokenDelegatesToAuthService(): void
    {
        $this->authService->expects(self::once())
            ->method('signupWithFede')
            ->with('fede-token', 'researcher', 'Jane', 'Doe', [1,2]);

        $response = $this->controller->signup($this->jsonRequest([
            'fedeFastSignupToken' => 'fede-token',
            'firstname' => 'jane',
            'name' => 'doe',
            'role' => 'researcher',
            'research_field' => [1,2],
        ]));

        self::assertSame(201, $response->getStatusCode());
    }
}