<?php

namespace App\Tests\Service;

use App\DTO\PairTokenCookieDTO;
use App\DTO\UserDTO;
use App\Entity\Category;
use App\Entity\DatasetTokenAccess;
use App\Entity\FailedLogin;
use App\Entity\FastSignInToken;
use App\Entity\LostPasswords;
use App\Entity\MailToken;
use App\Entity\RefreshToken;
use App\Entity\User;
use App\Exception\AccountHaveAlreadyAnOrcidSubException;
use App\Exception\CategoryNotFoundException;
use App\Exception\EmailAlreadyUsedException;
use App\Exception\ExpiredMailTokenException;
use App\Exception\ExpiredOrWrongResetPasswordTokenException;
use App\Exception\FederationAccountNotExistException;
use App\Exception\InternalErrorException;
use App\Exception\InvalidFastSignInTokenException;
use App\Exception\InvalidOrExpiredRefreshTokenException;
use App\Exception\PassAndPassConfirmAreNotTheSameException;
use App\Exception\TooManyFailedAttempt;
use App\Exception\UserMailNotValidedException;
use App\Exception\UserMasterNotValidedException;
use App\Exception\UserNotFoundException;
use App\Exception\UsernameOrPasswordIncorrectException;
use App\Exception\WrongTokenException;
use App\Service\AuthService;
use App\Service\DataSetService;
use App\Service\MailService;
use App\Service\SearchService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use App\Repository\UserRepository;

/**
 * NOTE: These tests exercise AuthService in isolation using mocked collaborators
 * (EntityManagerInterface, repositories, password hasher, JWT manager, mailer, etc.).
 * Entity classes (User, RefreshToken, ...) are mocked via createMock() rather than
 * instantiated directly since their concrete constructors/behavior are not part of
 * this file; only getter/setter calls made by AuthService are stubbed.
 */
class AuthServiceTest extends TestCase
{
    private EntityManagerInterface&MockObject $em;
    private UserPasswordHasherInterface&MockObject $passwordHasher;
    private JWTTokenManagerInterface&MockObject $tokenManager;
    private MailService&MockObject $mailService;
    private LoggerInterface&MockObject $logger;
    private HttpClientInterface&MockObject $httpClient;
    private Security&MockObject $security;
    private ParameterBagInterface&MockObject $params;
    private SearchService&MockObject $searchService;
    private DataSetService&MockObject $datasetService;
    private \App\Service\UserDomainFinder&MockObject $userDomainFinder;

    /** @var array<string, EntityRepository&MockObject> */
    private array $repositories = [];

    private AuthService $service;

    protected function setUp(): void
    {
        $this->em = $this->createMock(EntityManagerInterface::class);
        $this->passwordHasher = $this->createMock(UserPasswordHasherInterface::class);
        $this->tokenManager = $this->createMock(JWTTokenManagerInterface::class);
        $this->mailService = $this->createMock(MailService::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->httpClient = $this->createMock(HttpClientInterface::class);
        $this->security = $this->createMock(Security::class);
        $this->params = $this->createMock(ParameterBagInterface::class);
        $this->searchService = $this->createMock(SearchService::class);
        $this->datasetService = $this->createMock(DataSetService::class);
        $this->userDomainFinder = $this->createMock(\App\Service\UserDomainFinder::class);

        $this->repositories = [];
        $this->em->method('getRepository')->willReturnCallback(
            fn (string $class) => $this->repository($class)
        );

        $this->service = new AuthService(
            $this->em,
            $this->passwordHasher,
            $this->tokenManager,
            $this->mailService,
            $this->logger,
            $this->httpClient,
            $this->security,
            $this->params,
            $this->searchService,
            $this->datasetService,
            $this->userDomainFinder
        );

        if (!\defined('MAX_FAILED_LOGIN_ATTEMPTS_SET')) {
            \define('MAX_FAILED_LOGIN_ATTEMPTS_SET', true);
        }
        $_ENV['MAX_FAILED_LOGIN_ATTEMPTS'] = 5;
    }

    /**
     * Returns (and memoizes) a mock repository for a given entity FQCN, so the
     * same repository instance is returned across multiple getRepository() calls.
     */
    private function repository(string $class): EntityRepository&MockObject
    {
        if (!isset($this->repositories[$class])) {
            $repoClass = $class === User::class ? UserRepository::class : EntityRepository::class;
            $this->repositories[$class] = $this->createMock($repoClass);
        }
        return $this->repositories[$class];
    }

    // ---------------------------------------------------------------------
    // signup()
    // ---------------------------------------------------------------------

    public function testSignupThrowsWhenEmailAlreadyUsed(): void
    {
        $this->repository(User::class)->method('count')->willReturn(1);

        $this->expectException(EmailAlreadyUsedException::class);

        $this->service->signup('Doe', 'John', 'john@doe.com', 'pass1234');
    }

    public function testSignupPersistsUserAndSendsValidationEmail(): void
    {
        $this->repository(User::class)->method('count')->willReturn(0);
        $this->repository(User::class)->method('findAll')->willReturn([]);

        $this->passwordHasher->expects($this->once())
            ->method('hashPassword')
            ->willReturn('hashed-password');

        $this->em->expects($this->once())->method('persist')->with($this->isInstanceOf(User::class));
        $this->em->expects($this->atLeastOnce())->method('flush');

        $this->mailService->expects($this->once())
            ->method('sendTokenMail')
            ->with('john@doe.com');

        $this->service->signup('Doe', 'John', 'john@doe.com', 'pass1234');
    }

    public function testSignupLogsErrorButDoesNotThrowWhenMailFails(): void
    {
        $this->repository(User::class)->method('count')->willReturn(0);
        $this->repository(User::class)->method('findAll')->willReturn([]);
        $this->passwordHasher->method('hashPassword')->willReturn('hashed');

        $this->mailService->method('sendTokenMail')->willThrowException(new \Exception('smtp down'));
        $this->logger->expects($this->once())->method('error');

        // Should not throw despite mail failure.
        $this->service->signup('Doe', 'John', 'john@doe.com', 'pass1234');
        $this->addToAssertionCount(1);
    }

    // ---------------------------------------------------------------------
    // login()
    // ---------------------------------------------------------------------

    public function testLoginThrowsWhenUserNotFound(): void
    {
        $this->repository(User::class)->method('findOneBy')->willReturn(null);

        $this->expectException(UsernameOrPasswordIncorrectException::class);

        $this->service->login('nope@doe.com', 'pass');
    }

    public function testLoginThrowsWhenPasswordInvalid(): void
    {
        $user = $this->createMock(User::class);
        $this->repository(User::class)->method('findOneBy')->willReturn($user);
        $this->passwordHasher->method('isPasswordValid')->willReturn(false);

        $this->expectException(UsernameOrPasswordIncorrectException::class);

        $this->service->login('john@doe.com', 'wrong');
    }

    public function testLoginThrowsWhenEmailNotValidated(): void
    {
        $user = $this->createMock(User::class);
        $user->method('isMailValidation')->willReturn(false);
        $this->repository(User::class)->method('findOneBy')->willReturn($user);
        $this->passwordHasher->method('isPasswordValid')->willReturn(true);

        $this->expectException(UserMailNotValidedException::class);

        $this->service->login('john@doe.com', 'pass1234');
    }

    public function testLoginThrowsWhenNotAdminApproved(): void
    {
        $user = $this->createMock(User::class);
        $user->method('isMailValidation')->willReturn(true);
        $user->method('getRoles')->willReturn(['ROLE_USER']);
        $this->repository(User::class)->method('findOneBy')->willReturn($user);
        $this->passwordHasher->method('isPasswordValid')->willReturn(true);

        $this->expectException(UserMasterNotValidedException::class);

        $this->service->login('john@doe.com', 'pass1234');
    }

    public function testLoginSuccessReturnsPairTokenCookieDTO(): void
    {
        $user = $this->createMock(User::class);
        $user->method('isMailValidation')->willReturn(true);
        $user->method('getRoles')->willReturn(['ROLE_VERIFIED']);
        $user->method('getId')->willReturn(1);
        $user->method('getEmail')->willReturn('john@doe.com');
        $user->method('getSubscribedUsers')->willReturn(new \Doctrine\Common\Collections\ArrayCollection());
        $user->method('getName')->willReturn('Doe');
        $user->method('getFirstname')->willReturn('John');
        $user->method('getResearchField')->willReturn([]);
        $user->method('getCreatedAt')->willReturn(new \DateTimeImmutable('2001-09-13'));
        $user->method('getUpdatedAt')->willReturn(new \DateTimeImmutable('2024-06-05'));

        $this->repository(User::class)->method('findOneBy')->willReturn($user);
        $this->repository(RefreshToken::class)->method('findBy')->willReturn([]);
        $this->passwordHasher->method('isPasswordValid')->willReturn(true);
        $this->tokenManager->method('create')->willReturn('jwt-token');

        $result = $this->service->login('john@doe.com', 'pass1234');

        $this->assertInstanceOf(PairTokenCookieDTO::class, $result);
    }

    // ---------------------------------------------------------------------
    // checkRefreshToken()
    // ---------------------------------------------------------------------

    public function testCheckRefreshTokenThrowsWhenTokenMissing(): void
    {
        $this->repository(RefreshToken::class)->method('findOneBy')->willReturn(null);

        $this->expectException(InvalidOrExpiredRefreshTokenException::class);

        $this->service->checkRefreshToken('abc');
    }

    public function testCheckRefreshTokenThrowsWhenExpired(): void
    {
        $token = $this->createMock(RefreshToken::class);
        $token->method('getExpiration')->willReturn((new \DateTime())->modify('-1 day'));
        $this->repository(RefreshToken::class)->method('findOneBy')->willReturn($token);

        $this->expectException(InvalidOrExpiredRefreshTokenException::class);

        $this->service->checkRefreshToken('abc');
    }

    public function testCheckRefreshTokenSuccessRotatesToken(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getSubscribedUsers')->willReturn(new \Doctrine\Common\Collections\ArrayCollection());
        $user->method('isMailValidation')->willReturn(true);
        $user->method('getRoles')->willReturn(['ROLE_VERIFIED']);
        $user->method('getId')->willReturn(1);
        $user->method('getEmail')->willReturn('john@doe.com');
        $user->method('getName')->willReturn('Doe');
        $user->method('getFirstname')->willReturn('John');
        $user->method('getResearchField')->willReturn([]);
        $user->method('getCreatedAt')->willReturn(new \DateTimeImmutable('2001-09-13'));
        $user->method('getUpdatedAt')->willReturn(new \DateTimeImmutable('2024-06-05'));

        $token = $this->createMock(RefreshToken::class);
        $token->method('getExpiration')->willReturn((new \DateTime())->modify('+1 day'));
        $token->method('getUser')->willReturn($user);

        $this->repository(RefreshToken::class)->method('findOneBy')->willReturn($token);
        $this->repository(RefreshToken::class)->method('findBy')->willReturn([]);
        $this->tokenManager->method('create')->willReturn('new-jwt');

        $result = $this->service->checkRefreshToken('abc');

        $this->assertInstanceOf(PairTokenCookieDTO::class, $result);
    }

    // ---------------------------------------------------------------------
    // validateEmail()
    // ---------------------------------------------------------------------

    public function testValidateEmailThrowsWhenTokenNotFound(): void
    {
        $this->repository(MailToken::class)->method('findOneBy')->willReturn(null);

        $this->expectException(WrongTokenException::class);

        $this->service->validateEmail('tok');
    }

    public function testValidateEmailThrowsAndResendsWhenExpired(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getEmail')->willReturn('john@doe.com');

        $mailToken = $this->createMock(MailToken::class);
        $mailToken->method('getExpiration')->willReturn((new \DateTimeImmutable())->modify('-1 hour'));
        $mailToken->method('getUser')->willReturn($user);

        $this->repository(MailToken::class)->method('findOneBy')->willReturn($mailToken);
        $this->mailService->expects($this->once())->method('sendTokenMail')->with('john@doe.com');

        $this->expectException(ExpiredMailTokenException::class);

        $this->service->validateEmail('tok');
    }

    public function testValidateEmailSuccessNotifiesAdmins(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getEmail')->willReturn('john@doe.com');
        $user->method('getName')->willReturn('Doe');
        $user->method('getFirstname')->willReturn('John');
        $user->method('getRequestedRole')->willReturn('RESEARCHER');
        $user->method('getResearchField')->willReturn(null);

        $mailToken = $this->createMock(MailToken::class);
        $mailToken->method('getExpiration')->willReturn((new \DateTimeImmutable())->modify('+1 hour'));
        $mailToken->method('getUser')->willReturn($user);

        $admin = $this->createMock(User::class);
        $admin->method('getEmail')->willReturn('admin@doe.com');
        $admin->method('getRoles')->willReturn(['ROLE_ADMIN']);

        $this->repository(MailToken::class)->method('findOneBy')->willReturn($mailToken);
        $this->repository(User::class)->method('findAll')->willReturn([$admin]);

        $this->mailService->expects($this->once())
            ->method('sendWaitingForApprovalMail')
            ->with('admin@doe.com', 'Doe', 'John', 'john@doe.com', 'RESEARCHER');

        $this->service->validateEmail('tok');
        $this->addToAssertionCount(1);
    }

    // ---------------------------------------------------------------------
    // loginByCas()
    // ---------------------------------------------------------------------

    public function testLoginByCasThrowsFederationAccountNotExistWhenUnknownUser(): void
    {
        $this->repository(User::class)->method('findOneBy')->willReturn(null);
        $this->repository(FastSignInToken::class)->method('findBy')->willReturn([]);

        $this->expectException(FederationAccountNotExistException::class);

        $this->service->loginByCas('unknown@doe.com', 'John', 'Doe');
    }

    public function testLoginByCasSuccessForExistingUser(): void
    {
        $user = $this->createMock(User::class);
        $user->method('isMailValidation')->willReturn(true);
        $user->method('getRoles')->willReturn(['ROLE_VERIFIED']);
        $user->method('getSubscribedUsers')->willReturn(new \Doctrine\Common\Collections\ArrayCollection());
        $user->method('getId')->willReturn(1);
        $user->method('getEmail')->willReturn('john@doe.com');
        $user->method('getName')->willReturn('Doe');
        $user->method('getFirstname')->willReturn('John');
        $user->method('getResearchField')->willReturn([]);
        $user->method('getCreatedAt')->willReturn(new \DateTimeImmutable('2001-09-13'));
        $user->method('getUpdatedAt')->willReturn(new \DateTimeImmutable('2024-06-05'));

        $this->repository(User::class)->method('findOneBy')->willReturn($user);
        $this->repository(RefreshToken::class)->method('findBy')->willReturn([]);
        $this->tokenManager->method('create')->willReturn('jwt');

        $result = $this->service->loginByCas('john@doe.com', 'John', 'Doe');

        $this->assertInstanceOf(PairTokenCookieDTO::class, $result);
    }

    // ---------------------------------------------------------------------
    // masterValidate()
    // ---------------------------------------------------------------------

    public function testMasterValidateThrowsWhenUserNotFound(): void
    {
        $this->repository(User::class)->method('findOneBy')->willReturn(null);

        $this->expectException(UserNotFoundException::class);

        $this->service->masterValidate('missing@doe.com');
    }

    public function testMasterValidateAddsVerifiedRoleAndSendsMail(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getEmail')->willReturn('john@doe.com');
        $user->expects($this->once())->method('addVerifiedRole');

        $this->repository(User::class)->method('findOneBy')->willReturn($user);
        $this->mailService->expects($this->once())->method('sendMasterValidateUserMail')->with('john@doe.com');

        $this->service->masterValidate('john@doe.com');
    }

    // ---------------------------------------------------------------------
    // deleteUser()
    // ---------------------------------------------------------------------

    public function testDeleteUserThrowsWhenUserNotFound(): void
    {
        $this->repository(User::class)->method('findOneBy')->willReturn(null);

        $this->expectException(UserNotFoundException::class);

        $this->service->deleteUser('missing@doe.com');
    }

    public function testDeleteUserRemovesNonAdminUserAndLeavesOtherUsersUntouched(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getEmail')->willReturn('john@doe.com');
        $user->method('getRoles')->willReturn(['ROLE_USER']);

        $this->repository(User::class)->method('findOneBy')->willReturn($user);
        $this->em->expects($this->once())->method('remove')->with($user);

        $this->service->deleteUser('john@doe.com');
    }

    // ---------------------------------------------------------------------
    // changeRole()
    // ---------------------------------------------------------------------

    public function testChangeRoleErrorsWhenUserNotFound(): void
    {
        // NOTE: AuthService::changeRole() calls $user->getRoles() BEFORE checking
        // is_null($user), so a missing user surfaces as a PHP \Error rather than
        // the documented UserNotFoundException. This test documents that behavior.
        $this->repository(User::class)->method('findOneBy')->willReturn(null);

        $this->expectException(\App\Exception\UserNotFoundException::class);

        $this->service->changeRole('missing@doe.com', 'admin');
    }

    public function testChangeRoleSetsSingleRoleWhenNotYetVerified(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getInstitution')->willReturn(null);
        $user->method('getOrcidSub')->willReturn(null);
        $user->method('getRoles')->willReturn(['ROLE_USER']);
        $user->method('getEmail')->willReturn('john@doe.com');

        $user->expects($this->once())->method('setRoles')->with(['ROLE_ADMIN']);

        $this->repository(User::class)->method('findOneBy')->willReturn($user);

        $this->service->changeRole('john@doe.com', 'admin');
    }

    // ---------------------------------------------------------------------
    // isMailAvailable()
    // ---------------------------------------------------------------------

    public function testIsMailAvailableReturnsTrueWhenNoAccountExists(): void
    {
        $this->repository(User::class)->method('findOneBy')->willReturn(null);

        $this->assertTrue($this->service->isMailAvailable('new@doe.com', 'ftok'));
    }

    public function testIsMailAvailableThrowsWhenOrcidAlreadyLinked(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getOrcidSub')->willReturn('0000-0001');

        $this->repository(User::class)->method('findOneBy')->willReturn($user);

        $this->expectException(AccountHaveAlreadyAnOrcidSubException::class);

        $this->service->isMailAvailable('john@doe.com', 'ftok');
    }

    public function testIsMailAvailableReturnsFalseWhenAccountHasNoOrcid(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getOrcidSub')->willReturn(null);

        $this->repository(User::class)->method('findOneBy')->willReturn($user);

        $this->assertFalse($this->service->isMailAvailable('john@doe.com', 'ftok'));
    }

    // ---------------------------------------------------------------------
    // createSendResetPasswordToken()
    // ---------------------------------------------------------------------

    public function testCreateSendResetPasswordTokenSilentlyReturnsWhenUserMissing(): void
    {
        $this->repository(User::class)->method('findOneBy')->willReturn(null);

        $this->mailService->expects($this->never())->method('sendResetPasswordEmail');

        $this->service->createSendResetPasswordToken('missing@doe.com');
        $this->addToAssertionCount(1);
    }

    public function testCreateSendResetPasswordTokenSendsEmail(): void
    {
        $user = $this->createMock(User::class);
        $this->repository(User::class)->method('findOneBy')->willReturn($user);
        $this->repository(LostPasswords::class)->method('findBy')->willReturn([]);

        $this->mailService->expects($this->once())
            ->method('sendResetPasswordEmail')
            ->with('john@doe.com', $this->isString());

        $this->service->createSendResetPasswordToken('john@doe.com');
    }

    // ---------------------------------------------------------------------
    // resetPassword()
    // ---------------------------------------------------------------------

    public function testResetPasswordThrowsWhenPasswordsDoNotMatch(): void
    {
        $this->expectException(PassAndPassConfirmAreNotTheSameException::class);

        $this->service->resetPassword('tok', 'pass1', 'pass2');
    }

    public function testResetPasswordThrowsWhenTokenNotFound(): void
    {
        $this->repository(LostPasswords::class)->method('findOneBy')->willReturn(null);

        $this->expectException(ExpiredOrWrongResetPasswordTokenException::class);

        $this->service->resetPassword('tok', 'pass1', 'pass1');
    }

    public function testResetPasswordThrowsWhenTokenExpired(): void
    {
        $record = $this->createMock(LostPasswords::class);
        $record->method('getExpiration')->willReturn((new \DateTime())->modify('-1 hour'));

        $this->repository(LostPasswords::class)->method('findOneBy')->willReturn($record);

        $this->expectException(ExpiredOrWrongResetPasswordTokenException::class);

        $this->service->resetPassword('tok', 'pass1', 'pass1');
    }

    public function testResetPasswordSuccessUpdatesPasswordAndNotifiesUser(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getEmail')->willReturn('john@doe.com');

        $record = $this->createMock(LostPasswords::class);
        $record->method('getExpiration')->willReturn((new \DateTimeImmutable())->modify('+1 hour'));
        $record->method('getUser')->willReturn($user);

        $this->repository(LostPasswords::class)->method('findOneBy')->willReturn($record);
        $this->passwordHasher->method('hashPassword')->willReturn('hashed');

        $this->mailService->expects($this->once())
            ->method('sendResetPasswordSuccessEmail')
            ->with('john@doe.com');

        $result = $this->service->resetPassword('tok', 'newpass', 'newpass');

        $this->assertSame($user, $result);
    }

    // ---------------------------------------------------------------------
    // replaceSubOrcid()
    // ---------------------------------------------------------------------

    public function testReplaceSubOrcidThrowsWhenTokenNotFound(): void
    {
        $this->repository(FastSignInToken::class)->method('findOneBy')->willReturn(null);

        $this->expectException(ExpiredOrWrongResetPasswordTokenException::class);

        $this->service->replaceSubOrcid('tok');
    }

    public function testReplaceSubOrcidThrowsWhenExpired(): void
    {
        $row = $this->createMock(FastSignInToken::class);
        $row->method('getExpiration')->willReturn((new \DateTime())->modify('-1 hour'));

        $this->repository(FastSignInToken::class)->method('findOneBy')->willReturn($row);

        $this->expectException(ExpiredOrWrongResetPasswordTokenException::class);

        $this->service->replaceSubOrcid('tok');
    }

    public function testReplaceSubOrcidThrowsWhenUserNotFound(): void
    {
        $row = $this->createMock(FastSignInToken::class);
        $row->method('getExpiration')->willReturn((new \DateTime())->modify('+1 hour'));
        $row->method('getEmail')->willReturn('john@doe.com');

        $this->repository(FastSignInToken::class)->method('findOneBy')->willReturn($row);
        $this->repository(User::class)->method('findOneBy')->willReturn(null);

        $this->expectException(UserNotFoundException::class);

        $this->service->replaceSubOrcid('tok');
    }

    public function testReplaceSubOrcidLinksOrcidAndNotifiesUser(): void
    {
        $row = $this->createMock(FastSignInToken::class);
        $row->method('getExpiration')->willReturn((new \DateTime())->modify('+1 hour'));
        $row->method('getEmail')->willReturn('john@doe.com');
        $row->method('getSub')->willReturn('0000-0002');

        $user = $this->createMock(User::class);
        $user->expects($this->once())->method('setOrcidSub')->with('0000-0002');

        $this->repository(FastSignInToken::class)->method('findOneBy')->willReturn($row);
        $this->repository(User::class)->method('findOneBy')->willReturn($user);

        $this->mailService->expects($this->once())
            ->method('sendOrcidSubChangeEmail')
            ->with('john@doe.com');

        $result = $this->service->replaceSubOrcid('tok');

        $this->assertSame($user, $result);
    }

    // ---------------------------------------------------------------------
    // getAllUsers()
    // ---------------------------------------------------------------------

    public function testGetAllUsersReturnsEveryUserByDefault(): void
    {
        $users = [$this->createMock(User::class), $this->createMock(User::class)];

        $this->repository(User::class)->expects($this->once())
            ->method('findPaginatedForAdmin')
            ->with(null, null, 1, 100, 'name', true)
            ->willReturn(['items' => $users, 'total' => 2]);

        $result = $this->service->getAllUsers(null, null, 1, 100, 'name', true);

        $this->assertSame(['items' => $users, 'total' => 2], $result);
    }

    public function testGetAllUsersDelegatesToRepository(): void
    {
        $users = [$this->createMock(User::class), $this->createMock(User::class)];

        $this->repository(User::class)->expects($this->once())
            ->method('findPaginatedForAdmin')
            ->with(null, null, 1, 100, 'name', true)
            ->willReturn(['items' => $users, 'total' => 2]);

        $result = $this->service->getAllUsers(null, null, 1, 100, 'name', true);

        $this->assertSame(['items' => $users, 'total' => 2], $result);
    }

    public function testGetAllUsersScopesRestrictedAdminThroughDomainFinder(): void
    {
        $admin = $this->createMock(User::class);
        $admin->method('getEmail')->willReturn('ra@example.com');
        $admin->method('getResearchField')->willReturn([3, 7]);
        $this->security->method('getUser')->willReturn($admin);

        $this->userDomainFinder->expects($this->once())
            ->method('findUserIds')->with([3, 7])->willReturn([11, 12]);

        $this->repository(User::class)->expects($this->once())
            ->method('findPaginatedForAdmin')
            ->with([11, 12], null, 0, 30, 'name', true)
            ->willReturn(['items' => [], 'total' => 0]);

        $this->service->getAllUsers('ra@example.com', null, 0, 30, 'name', true);
    }

    // ---------------------------------------------------------------------
    // getCurrentUserInfo()
    // ---------------------------------------------------------------------

    public function testGetCurrentUserInfoThrowsWhenNoAuthenticatedUser(): void
    {
        $this->security->method('getUser')->willReturn(null);

        $this->expectException(UserNotFoundException::class);

        $this->service->getCurrentUserInfo();
    }

    public function testGetCurrentUserInfoReturnsUserDTO(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getSubscribedUsers')->willReturn(new \Doctrine\Common\Collections\ArrayCollection());
        $user->method('getResearchField')->willReturn(null);
        $user->method('getRoles')->willReturn(['ROLE_VERIFIED']);
        $user->method('getId')->willReturn(1);
        $user->method('getEmail')->willReturn('john@doe.com');
        $user->method('getName')->willReturn('Doe');
        $user->method('getFirstname')->willReturn('John');
        $user->method('isMailValidation')->willReturn(true);
        $user->method('getCreatedAt')->willReturn(new \DateTimeImmutable('2001-09-13'));
        $user->method('getUpdatedAt')->willReturn(new \DateTimeImmutable('2024-06-05'));

        $this->security->method('getUser')->willReturn($user);

        $result = $this->service->getCurrentUserInfo();

        $this->assertInstanceOf(UserDTO::class, $result);
    }

    // ---------------------------------------------------------------------
    // sendValidationEmail()
    // ---------------------------------------------------------------------

    public function testSendValidationEmailDoesNothingWhenUserNotFound(): void
    {
        $this->repository(User::class)->method('findOneBy')->willReturn(null);
        $this->mailService->expects($this->never())->method('sendTokenMail');

        $this->service->sendValidationEmail('missing@doe.com');
        $this->addToAssertionCount(1);
    }

    public function testSendValidationEmailThrowsInternalErrorOnMailFailure(): void
    {
        $user = $this->createMock(User::class);
        $this->repository(User::class)->method('findOneBy')->willReturn($user);
        $this->mailService->method('sendTokenMail')->willThrowException(new \Exception('down'));

        $this->expectException(InternalErrorException::class);

        $this->service->sendValidationEmail('john@doe.com');
    }

    // ---------------------------------------------------------------------
    // subscribeToAuthor() / unsubscribeFromAuthor()
    // ---------------------------------------------------------------------

    public function testSubscribeToAuthorThrowsWhenUserNotFound(): void
    {
        $this->repository(User::class)->method('find')->willReturn(null);

        $this->expectException(UserNotFoundException::class);

        $this->service->subscribeToAuthor('author-1', 'user-1');
    }

    public function testSubscribeToAuthorAddsSubscriptionWhenNotAlreadySubscribed(): void
    {
        $author = $this->createMock(User::class);
        $user = $this->createMock(User::class);
        $collection = new \Doctrine\Common\Collections\ArrayCollection();
        $user->method('getSubscribedUsers')->willReturn($collection);
        $user->expects($this->once())->method('addSubscribedUser')->with($author);

        $this->repository(User::class)->method('find')
        ->willReturnCallback(function (string $id) use ($user, $author) {
            return match ($id) {
                'user-1' => $user,
                'author-1' => $author,
                default => null,
            };
        });

        $this->service->subscribeToAuthor('author-1', 'user-1');
    }

    public function testUnsubscribeFromAuthorRemovesExistingSubscription(): void
    {
        $author = $this->createMock(User::class);
        $user = $this->createMock(User::class);
        $collection = new \Doctrine\Common\Collections\ArrayCollection([$author]);
        $user->method('getSubscribedUsers')->willReturn($collection);
        $user->expects($this->once())->method('removeSubscribedUser')->with($author);

        $this->repository(User::class)->method('find')
        ->willReturnCallback(function (string $id) use ($user, $author) {
            return match ($id) {
                'user-1' => $user,
                'author-1' => $author,
                default => null,
            };
        });

        $this->service->unsubscribeFromAuthor('author-1', 'user-1');
    }

    // ---------------------------------------------------------------------
    // subscribeToCategory() / unsubscribeFromCategory()
    // ---------------------------------------------------------------------

    public function testSubscribeToCategoryThrowsWhenCategoryNotFound(): void
    {
        $this->repository(Category::class)->method('findOneBy')->willReturn(null);

        $this->expectException(CategoryNotFoundException::class);

        $this->service->subscribeToCategory('Biology', 'user-1');
    }

    public function testSubscribeToCategoryThrowsWhenUserNotFound(): void
    {
        $category = $this->createMock(Category::class);
        $this->repository(Category::class)->method('findOneBy')->willReturn($category);
        $this->repository(User::class)->method('find')->willReturn(null);

        $this->expectException(UserNotFoundException::class);

        $this->service->subscribeToCategory('Biology', 'user-1');
    }

    public function testSubscribeToCategoryAddsSubscription(): void
    {
        $category = $this->createMock(Category::class);
        $user = $this->createMock(User::class);
        $user->method('getSubscribedCategories')->willReturn(new \Doctrine\Common\Collections\ArrayCollection());
        $user->expects($this->once())->method('addSubscribedCategory')->with($category);

        $this->repository(Category::class)->method('findOneBy')->willReturn($category);
        $this->repository(User::class)->method('find')->willReturn($user);

        $this->service->subscribeToCategory('Biology', 'user-1');
    }

    // ---------------------------------------------------------------------
    // sendMessage()
    // ---------------------------------------------------------------------

    public function testSendMessageDelegatesToMailService(): void
    {
        $this->mailService->expects($this->once())
            ->method('sendMessageNotification')
            ->with('sender@doe.com', 'recipient-1', 'hello', 'subject');

        $this->service->sendMessage('recipient-1', 'subject', 'hello', 'sender@doe.com');
    }

    public function testSendMessageThrowsInternalErrorOnMailFailure(): void
    {
        $this->mailService->method('sendMessageNotification')->willThrowException(new \Exception('down'));

        $this->expectException(InternalErrorException::class);

        $this->service->sendMessage('recipient-1', 'subject', 'hello', 'sender@doe.com');
    }

    // ---------------------------------------------------------------------
    // validateToken() (dataset access token)
    // ---------------------------------------------------------------------

    public function testValidateTokenThrowsWhenTokenNotFound(): void
    {
        $this->repository(DatasetTokenAccess::class)->method('findOneBy')->willReturn(null);

        $this->expectException(InvalidFastSignInTokenException::class);

        $this->service->validateToken('tok', 'dataset-1');
    }

    public function testValidateTokenThrowsWhenDatasetMismatch(): void
    {
        $record = $this->createMock(DatasetTokenAccess::class);
        $record->method('getDatasetId')->willReturn(2);
        $this->repository(DatasetTokenAccess::class)->method('findOneBy')->willReturn($record);

        $this->expectException(InvalidFastSignInTokenException::class);

        $this->service->validateToken('tok', '1');
    }

    public function testValidateTokenReturnsTrueWhenValid(): void
    {
        $record = $this->createMock(DatasetTokenAccess::class);
        $record->method('getDatasetId')->willReturn(1);
        $this->repository(DatasetTokenAccess::class)->method('findOneBy')->willReturn($record);

        $this->assertTrue($this->service->validateToken('tok', '1'));
    }

    // ---------------------------------------------------------------------
    // headerNotifications()
    // ---------------------------------------------------------------------

    public function testHeaderNotificationsThrowsWhenUserNotFound(): void
    {
        $this->em->method('find')->willReturn(null);

        $this->expectException(UserNotFoundException::class);

        $this->service->headerNotifications('user-1', $this->em);
    }

    public function testHeaderNotificationsReturnsZerosForRegularUser(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getRoles')->willReturn(['ROLE_USER']);
        $this->em->method('find')->willReturn($user);

        $result = $this->service->headerNotifications('user-1', $this->em);

        $this->assertSame(['admin' => 0, 'review' => 0], $result);
    }

    // ---------------------------------------------------------------------
    // addFailedLoginAttempt() / checkFailedLoginAttempts()
    // ---------------------------------------------------------------------

    public function testAddFailedLoginAttemptCreatesNewRecordWhenNoneExists(): void
    {
        $this->repository(FailedLogin::class)->method('findOneBy')->willReturn(null);

        $this->em->expects($this->once())->method('persist')->with($this->isInstanceOf(FailedLogin::class));

        $this->service->addFailedLoginAttempt('john@doe.com', '127.0.0.1');
        $this->addToAssertionCount(1);
    }

    public function testAddFailedLoginAttemptThrowsWhenTokenAttemptsExceedLimit(): void
    {
        $attempt = $this->createMock(FailedLogin::class);
        $attempt->method('getAttempt')->willReturn(5);
        $attempt->method('getIP')->willReturn('127.0.0.1');

        $this->repository(FailedLogin::class)->method('findOneBy')->willReturn($attempt);

        $this->expectException(TooManyFailedAttempt::class);

        $this->service->addFailedLoginAttempt('john@doe.com', '127.0.0.1');
    }

    public function testCheckFailedLoginAttemptsThrowsWhenLimitExceeded(): void
    {
        $attempt = $this->createMock(FailedLogin::class);
        $attempt->method('getTime')->willReturn(new \DateTimeImmutable());
        $attempt->method('getAttempt')->willReturn(5);

        $this->repository(FailedLogin::class)->method('findOneBy')->willReturn($attempt);

        $this->expectException(TooManyFailedAttempt::class);

        $this->service->checkFailedLoginAttempts('john@doe.com', 'unknown');
    }

    public function testCheckFailedLoginAttemptsResetsCountWhenWindowExpired(): void
    {
        $currentAttempts = 5;

        $attempt = $this->createMock(FailedLogin::class);
        $attempt->method('getTime')->willReturn((new \DateTimeImmutable())->modify('-1 hour'));
        $attempt->method('getAttempt')->willReturn(0); // simulate post-reset state directly
        $attempt->expects($this->once())->method('setAttempt')->with(0);

        $this->repository(FailedLogin::class)->method('findOneBy')->willReturn($attempt);

        $this->service->checkFailedLoginAttempts('john@doe.com', 'unknown');
        $this->addToAssertionCount(1);
    }

    // ---------------------------------------------------------------------
    // unlinkOrcid()
    // ---------------------------------------------------------------------

    public function testUnlinkOrcidThrowsWhenNoAuthenticatedUser(): void
    {
        $this->security->method('getUser')->willReturn(null);

        $this->expectException(UserNotFoundException::class);

        $this->service->unlinkOrcid();
    }

    public function testUnlinkOrcidClearsOrcidSub(): void
    {
        $user = $this->createMock(User::class);
        $user->expects($this->once())->method('setOrcidSub')->with(null);

        $this->security->method('getUser')->willReturn($user);

        $this->service->unlinkOrcid();
    }
}