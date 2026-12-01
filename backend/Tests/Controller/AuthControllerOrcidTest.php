<?php

namespace App\Tests\Controller;

use App\Controller\AuthController;
use App\Exception\AccountHaveAlreadyAnOrcidSubException;
use App\Exception\EmailAlreadyUsedConfirmationMailHasBeenSentException;
use App\Exception\ExpiredMailTokenException;
use App\Exception\InternalErrorException;
use App\Exception\InvalidOrcidCodeException;
use App\Exception\OrcidSubAlreadyAssignedException;
use App\Exception\OrcidSubNotFoundException;
use App\Exception\UserNotFoundException;
use App\Exception\WrongTokenException;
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
class AuthControllerOrcidTest extends ControllerTestCase
{
    private AuthService&\PHPUnit\Framework\MockObject\MockObject $authService;
    private AuthController $controller;

    protected function setUp(): void
    {
        $this->authService = $this->createMock(AuthService::class);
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
            $this->createMock(RateLimitGuard::class),
            $limiter, $limiter, $limiter, $limiter, $limiter,
            $limiter, $limiter, $limiter, $limiter,
            $this->createMock(AltchaService::class),
            $this->createMock(LoggerInterface::class)
        );
        $this->bootstrapController($this->controller);
    }

    private function jsonRequest(array $body, string $method = 'POST'): Request
    {
        return Request::create('/', $method, [], [], [], [], json_encode($body));
    }

    private function makeException(string $class, string $message = 'error', int $code = 0, array $props = []): \Throwable
    {
        try {
            $e = new $class($message, $code);
        } catch (\Throwable) {
            $e = new $class();
        }
        foreach ($props as $name => $value) {
            $this->setProperty($e, $name, $value);
        }
        return $e;
    }

    // ---------------------------------------------------------------
    // orcidValidate()
    // ---------------------------------------------------------------

    public function testOrcidValidateReturnsTokenOnSuccess(): void
    {
        $cookie = Cookie::create('refresh_token', 'abc');
        $tokenPair = (object) ['token' => 'jwt', 'user' => ['id' => 1], 'cookie' => $cookie];
        $this->authService->method('orcidLogin')->with('auth-code')->willReturn($tokenPair);

        $response = $this->controller->orcidValidate('auth-code', Request::create('/api/orcid/login/auth-code', 'POST'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('jwt', $this->decode($response)['token']);
    }

    public function testOrcidValidateReturnsNonBlockingErrorWhenEmailAlreadyUsed(): void
    {
        $exception = $this->makeException(EmailAlreadyUsedConfirmationMailHasBeenSentException::class, 'already used', 409);
        $this->authService->method('orcidLogin')->willThrowException($exception);

        $response = $this->controller->orcidValidate('code', Request::create('/api/orcid/login/code', 'POST'));

        self::assertSame(409, $response->getStatusCode());
        $body = $this->decode($response);
        self::assertFalse($body['blocking']);
    }

    public function testOrcidValidateReturnsBlockingErrorWhenOrcidAlreadyLinked(): void
    {
        $exception = $this->makeException(AccountHaveAlreadyAnOrcidSubException::class, 'already linked', 409);
        $this->authService->method('orcidLogin')->willThrowException($exception);

        $response = $this->controller->orcidValidate('code', Request::create('/api/orcid/login/code', 'POST'));

        self::assertSame(409, $response->getStatusCode());
        self::assertTrue($this->decode($response)['blocking']);
    }

    public function testOrcidValidateReturnsSignupDataWhenSubNotFound(): void
    {
        $exception = $this->makeException(OrcidSubNotFoundException::class, 'not found', 404);
        $this->setProperty($exception, 'data', ['orcidFastSignupToken' => 'token-xyz']);
        $this->authService->method('orcidLogin')->willThrowException($exception);

        $response = $this->controller->orcidValidate('code', Request::create('/api/orcid/login/code', 'POST'));

        self::assertSame(404, $response->getStatusCode());
    }

    public function testOrcidValidateReturnsErrorOnInvalidCode(): void
    {
        $exception = $this->makeException(InvalidOrcidCodeException::class, 'bad code', 400);
        $this->authService->method('orcidLogin')->willThrowException($exception);

        $response = $this->controller->orcidValidate('code', Request::create('/api/orcid/login/code', 'POST'));

        self::assertSame(401, $response->getStatusCode());
    }

    // ---------------------------------------------------------------
    // orcidLink()
    // ---------------------------------------------------------------

    public function testOrcidLinkSucceeds(): void
    {
        $this->authService->expects(self::once())->method('linkOrcid')->with('code');
        $response = $this->controller->orcidLink('code');

        self::assertSame(200, $response->getStatusCode());
    }

    public function testOrcidLinkReturnsErrorWhenSubAlreadyAssigned(): void
    {
        $exception = $this->makeException(OrcidSubAlreadyAssignedException::class, 'taken', 409);
        $this->authService->method('linkOrcid')->willThrowException($exception);

        $response = $this->controller->orcidLink('code');

        self::assertSame(409, $response->getStatusCode());
    }

    public function testOrcidLinkReturnsSignupDataWhenSubNotFound(): void
    {
        $exception = $this->makeException(OrcidSubNotFoundException::class, 'not found', 404);
        $this->authService->method('linkOrcid')->willThrowException($exception);

        $response = $this->controller->orcidLink('code');

        self::assertSame(404, $response->getStatusCode());
    }

    // ---------------------------------------------------------------
    // orcidUnlink()
    // ---------------------------------------------------------------

    public function testOrcidUnlinkSucceeds(): void
    {
        $this->authService->expects(self::once())->method('unlinkOrcid');
        $response = $this->controller->orcidUnlink();

        self::assertSame(200, $response->getStatusCode());
    }

    public function testOrcidUnlinkThrowsInternalErrorWhenUserNotFound(): void
    {
        $this->authService->method('unlinkOrcid')->willThrowException(new UserNotFoundException());
        $this->expectException(InternalErrorException::class);
        $this->controller->orcidUnlink();
    }

    // ---------------------------------------------------------------
    // orcidLinkValidate()
    // ---------------------------------------------------------------

    public function testOrcidLinkValidateThrowsInternalErrorWhenTokenMissing(): void
    {
        $this->expectException(InternalErrorException::class);
        $this->controller->orcidLinkValidate($this->jsonRequest([]));
    }

    public function testOrcidLinkValidateSucceeds(): void
    {
        $this->authService->expects(self::once())->method('replaceSubOrcid')->with('replace-token');
        $response = $this->controller->orcidLinkValidate($this->jsonRequest(['token' => 'replace-token']));

        self::assertSame(200, $response->getStatusCode());
    }

    // ---------------------------------------------------------------
    // checkEmail()
    // ---------------------------------------------------------------

    public function testCheckEmailThrowsInternalErrorWhenEmailMissing(): void
    {
        $this->expectException(InternalErrorException::class);
        $this->controller->checkEmail($this->jsonRequest(['orcidFastSignupToken' => 't']));
    }

    public function testCheckEmailThrowsInternalErrorWhenEmailBadFormat(): void
    {
        $this->expectException(InternalErrorException::class);
        $this->controller->checkEmail($this->jsonRequest(['email' => 'not-an-email', 'orcidFastSignupToken' => 't']));
    }

    public function testCheckEmailThrowsInternalErrorWhenTokenMissing(): void
    {
        $this->expectException(InternalErrorException::class);
        $this->controller->checkEmail($this->jsonRequest(['email' => 'a@b.com']));
    }

    public function testCheckEmailReturnsAvailableTrue(): void
    {
        $this->authService->method('isMailAvailable')->with('a@b.com', 'tok')->willReturn(true);

        $response = $this->controller->checkEmail($this->jsonRequest(['email' => 'a@b.com', 'orcidFastSignupToken' => 'tok']));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['available' => true], $this->decode($response));
    }

    public function testCheckEmailReturnsAvailableFalseWithMessage(): void
    {
        $this->authService->method('isMailAvailable')->willReturn(false);

        $response = $this->controller->checkEmail($this->jsonRequest(['email' => 'a@b.com', 'orcidFastSignupToken' => 'tok']));

        $body = $this->decode($response);
        self::assertFalse($body['available']);
        self::assertArrayHasKey('message', $body);
    }

    // ---------------------------------------------------------------
    // validateEmail()
    // ---------------------------------------------------------------

    public function testValidateEmailSucceeds(): void
    {
        $this->authService->expects(self::once())->method('validateEmail')->with('tok123');
        $response = $this->controller->validateEmail('tok123');

        self::assertSame(200, $response->getStatusCode());
    }

    public function testValidateEmailThrowsInternalErrorOnExpiredToken(): void
    {
        $this->authService->method('validateEmail')->willThrowException(new ExpiredMailTokenException());
        $this->expectException(InternalErrorException::class);
        $this->controller->validateEmail('expired-token');
    }

    public function testValidateEmailThrowsInternalErrorOnWrongToken(): void
    {
        $this->authService->method('validateEmail')->willThrowException(new WrongTokenException());
        $this->expectException(InternalErrorException::class);
        $this->controller->validateEmail('wrong-token');
    }
}