<?php
namespace App\Service;

use App\DTO\PairTokenCookieDTO;
use App\DTO\UserDTO;
use App\Entity\MailToken;
use App\Entity\RefreshToken;
use App\Entity\FastSignInToken;
use App\Entity\User;
use App\Entity\LostPasswords;
use App\Entity\DatasetTokenAccess;
use App\Entity\Category;
use App\Entity\FailedLogin;
use App\Service\SearchService;
use App\Service\DataSetService;
use App\Exception\EmailAlreadyUsedException;
use App\Exception\EmailIsMissingException;
use App\Exception\DataFieldTooLongException;
use App\Exception\ExpiredMailTokenException;
use App\Exception\InvalidOrExpiredRefreshTokenException;
use App\Exception\InvalidFastSignInTokenException;
use App\Exception\FirstNameIsMissingException;
use App\Exception\NameIsMissingException;
use App\Exception\UserMailNotValidedException;
use App\Exception\UserMasterNotValidedException;
use App\Exception\UsernameOrPasswordIncorrectException;
use App\Exception\WrongTokenException;
use App\Exception\FederationAccountNotExistException;
use App\Exception\UserNotFoundException;
use App\Exception\OrcidSubNotFoundException;
use App\Exception\InvalidOrcidCodeException;
use App\Exception\EmailAlreadyUsedConfirmationMailHasBeenSentException;
use App\Exception\OrcidSubAlreadyAssignedException;
use App\Exception\AccountHaveAlreadyAnOrcidSubException;
use App\Exception\PassAndPassConfirmAreNotTheSameException;
use App\Exception\ExpiredOrWrongResetPasswordTokenException;
use App\Exception\TooManyFailedAttempt;
use App\Exception\InternalErrorException;
use App\Exception\CategoryNotFoundException;
use DateTime;
use DateInterval;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Exception\InvalidTokenException;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * AuthService - Core logic for authentication, authorization, and user account management
 *
 * Authentication Methods:
 * - login()                           : Authenticate user via email/password, return JWT and refresh tokens
 * - loginByCas()                      : Authenticate user via CAS federation service
 * - orcidLogin()                      : Authenticate user via ORCID OAuth2 authorization code
 * - checkRefreshToken()               : Validate refresh token and generate new JWT
 * - addFailedLoginAttempt()           : Track failed login attempts for brute-force protection
 * - checkFailedLoginAttempts()        : Check if failed login attempts exceed allowed limit of 5
 *
 * User Registration Methods:
 * - signup()                          : Create new user account with email, password, institution, and research_field
 * - signupWithOrcid()                 : Create account using ORCID authentication details
 * - signupWithFede()                  : Create account using CAS federation token
 * - validateEmail()                   : Confirm email address via token link
 *
 * Account Linking & Management:
 * - linkOrcid()                       : Link ORCID authentication to existing account
 * - unlinkOrcid()                     : Remove ORCID link from account
 * - replaceSubOrcid()                 : Complete ORCID sub replacement
 * - updateUserInfo()                  : Update user profile (name, firstname, institution, research_field)
 * - getCurrentUserInfo()              : Get current authenticated user profile as DTO
 * - sendValidationEmail()             : Resend validation email to a user
 *
 * Token Management Methods:
 * - createSendResetPasswordToken()    : Generate and send password reset token via email
 *
 * Password Management Methods:
 * - resetPassword()                   : Reset user password using valid reset token
 *
 * Admin Account Management Methods:
 * - masterValidate()                  : Approve pending user account (admin action)
 * - deleteUser()                      : Permanently delete user and notify
 * - changeRole()                      : Modify user role permissions
 * - getAllUsers()                     : Retrieve all users with profile information (admin)
 *
 * User Communication & Subscription Methods:
 * - subscribeToAuthor()               : Subscribe a user to an author's dataset notifications
 * - unsubscribeFromAuthor()           : Unsubscribe a user from an author's notifications
 * - subscribeToCategory()             : Subscribe a user to a category notifications feed
 * - unsubscribeFromCategory()         : Unsubscribe a user from a category notifications feed
 * - sendMessage()                     : Send a contact/support message to a recipient user
 * - sendMessageRequest()              : Send dataset-related request messages by email workflow
 * 
 * Other Public Methods:
 * - headerNotifications()             : Build notification counters for header widgets
 * - searchUsersMinimal()               : Search users by name, first name, or email for compact autocomplete results
 * 
 * Helper Methods:
 * - buildUserDTO()                    : Build a UserDTO from a User entity (with research field labels)
 * - validateToken()                   : Validate a lost-password token and return linked user context
 * - isMailAvailable()                 : Check if email is available for registration
 *
 * Private Methods:
 * - mapResearchFieldIdsToNames()         : Map research field ids to labels for API DTO output
 * - countPendingReviews()                : Count review tasks pending for a reviewer user
 * - countPendingAdminTasks()             : Count pending admin validation tasks
 * - assignRefreshToken()                 : Generate and persist refresh token for user
 * - createFastSignInToken()              : Generate temporary token for quick signup flow
 * - prepareToReplaceSubOrcid()           : Prepare to replace ORCID sub (for account migration)
 * - linkDatasetsByVerifiedOrcid()         : Link datasets to an account after verified ORCID authentication
 * 
 * Features:
 * -  JWT token-based stateless authentication
 * - Refresh token for extending session without re-authentication
 * - CAS federation support for institutional logins
 * - ORCID OAuth2 integration for researcher authentication
 * - Email validation workflow with token verification
 * - Secure password reset with token-based authentication
 * - Role-based access control (USER, RESEARCHER, ADMIN)
 * - Comprehensive validation and exception handling
 * - Audit logging for admin operations
 * - Subscription management for authors and categories
 * - Contact messaging flow between users/support
 *
 * Dependencies:
 * - MailService for sending verification and reset emails
 * - EntityManager for database persistence
 * - Password encoder for secure password hashing
 */
class AuthService
{
    public function __construct(
        private EntityManagerInterface $em,
        private UserPasswordHasherInterface $passwordHasher,
        private JWTTokenManagerInterface $tokenManager,
        private MailService $mailService,
        private LoggerInterface $logger,
        private HttpClientInterface $ci,
        private Security $security,
        private ParameterBagInterface $params,
        private SearchService $searchService,
        private DataSetService $datasetService,
        private UserDomainFinder $userDomainFinder,
    ) {}

     /**
     * @return void
     * @throws EmailAlreadyUsedException If the email is already used
     * @throws InvalidTokenException If the fastSignUp Token does not exist
     * @throws FirstNameIsMissingException If the first name is missing
     * @throws NameIsMissingException If the last name is missing
     * @throws DataFieldTooLongException If any of the fields exceed the maximum length
     * @throws EmailIsMissingException If the email is missing
     */
    public function signup(string $name, string $firstname, string $email, string $password, ?string $requestedRole = null, ?string $orcid_sub = null, ?array $research_field = null)
    {
        $userRepo = $this->em->getRepository(User::class);

        // Check if email is already registered in the system
        if ($userRepo->count(["email" => $email]) > 0) {
            throw new EmailAlreadyUsedException();
        }

        // Create new User entity with provided information
        $user = new User();
        $user->setName(trim($name));
        $user->setFirstname(trim($firstname));
        $user->setEmail(trim($email));
        $user->setOrcidSub($orcid_sub);
        $user->setResearchField($research_field);
        $user->setRequestedRole($requestedRole);

        // Hash the password using Symfony's password hasher (ARGON2 algorithm)
        $hashedPassword = $this->passwordHasher->hashPassword($user, $password);
        $user->setPassword($hashedPassword);
        
        // Email is not yet validated - user must confirm via email link
        $user->setMailValidation(false);

        // Persist user to database
        $this->em->persist($user);
        $this->em->flush();

        // Send email verification link (valid for 30 minutes)
        try {
            $this->mailService->sendTokenMail($email);
        } catch (\Exception $e) {
            $this->logger->error("Error sending verification email to {$email}: {$e->getMessage()}");
        }
    }

    /**
     * Authenticate user via email and password.
     * Verifies credentials, email validation, and admin approval before issuing tokens.
     *
     * @param string $email    User email address
     * @param string $password Plain-text password
     * @return PairTokenCookieDTO JWT access token, refresh cookie, and user info
     * @throws UsernameOrPasswordIncorrectException If credentials are invalid
     * @throws UserMailNotValidedException If email is not verified
     * @throws UserMasterNotValidedException If account is not admin-approved
     */
    public function login(string $email, string $password)
    {
        $userRepo = $this->em->getRepository(User::class);
        /** @var User | null $user */
        $user = $userRepo->findOneBy(["email" => $email]);

        // Check if user exists with this email
        if (is_null($user)) throw new UsernameOrPasswordIncorrectException();

        // Verify password matches the stored hash
        if (!$this->passwordHasher->isPasswordValid($user, $password)) throw new UsernameOrPasswordIncorrectException();

        // Check if user has verified their email
        if (!$user->isMailValidation()) throw new UserMailNotValidedException();
        
        // Check if user has been approved by an admin
        if (!in_array("ROLE_VERIFIED", $user->getRoles())) throw new UserMasterNotValidedException();

        // Create JWT access token
        $token = $this->tokenManager->create($user);
        
        // Create refresh token and set as cookie
        $cookie = $this->assignRefreshToken($user);

        // Return token pair and user info
        return new PairTokenCookieDTO($token, $cookie, $this->buildUserDTO($user));

    }

    /**
     * Generate a new refresh token for the user, persist it to the database, and return it as an HTTP cookie.
     * @param User $user The user for whom to generate the refresh token
     * @return Cookie
     */
    private function assignRefreshToken(User $user)
    {
        // Generate a random 64-byte refresh token
        $token = bin2hex(random_bytes(64));
        
        // Set expiration to 7 days from now
        $expiration = new DateTime();
        $expiration->add(new DateInterval('P7D'));

        // Remove old refresh token
        $tokens = $this->em->getRepository(RefreshToken::class)->findBy(['user' => $user]);
        foreach ($tokens as $t){
            $this->em->remove($t);
        }

        // Create refresh token record in database
        $refreshToken = new RefreshToken();
        $refreshToken->setUser($user);
        $refreshToken->setRefreshToken(hash('sha256',$token));
        $refreshToken->setExpiration($expiration);

        // Persist to database
        $this->em->persist($refreshToken);
        $this->em->flush();

        // Return as HTTP cookie (httpOnly, secure, sameSite)
        return Cookie::create('refresh_token')
            ->withValue($token)
            ->withExpires($expiration)
            ->withHttpOnly(true)
            ->withSecure(true)
            ->withSameSite(Cookie::SAMESITE_LAX);
    }
    
    /**
     * Register a new user account via ORCID fast-signup token.
     * Retrieves ORCID identity from the token and creates a pre-verified user.
     *
     * @param string      $orcidFastSignupToken The fast-signup token issued during ORCID login
     * @param string|null $email                Optional email (falls back to token email)
     * @param string|null $requestedRole        Requested user role
     * @param string|null $firstname            First name (falls back to token value)
     * @param string|null $lastname             Last name (falls back to token value)
     * @param array|null  $research_field       Research fields
     * @throws InvalidFastSignInTokenException If the token is invalid
     * @throws FirstNameIsMissingException If first name is empty
     * @throws NameIsMissingException If last name is empty
     * @throws EmailIsMissingException If no email is available
     */
    public function signupWithOrcid(string $orcidFastSignupToken, ?string $email = null, ?string $requestedRole = null, ?string $firstname = null, ?string $lastname = null, ?array $research_field = null, ?bool $mail_validation = null)
    {
        $tsOrcid = $this->em->getRepository(FastSignInToken::class);

        // Retrieve the ORCID fast signup token record from database
        /** @var FastSignInToken $record */
        $record = $tsOrcid->findOneBy(["token" => $orcidFastSignupToken]);

        // Verify token exists
        if (is_null($record)) throw new InvalidFastSignInTokenException();

        // Extract ORCID identifier and user info from token record
        $orcidSub = $record->getSub();
        $name = ucfirst(strtolower(trim($record->getLastname()))) ?? $lastname;
        $firstname = ucfirst(strtolower(trim($record->getFirstname()))) ?? $firstname;

        if (empty($firstname)) throw new FirstNameIsMissingException();
        if (\strlen($firstname) > 255) throw new DataFieldTooLongException("First name");

        if (empty($name)) throw new NameIsMissingException();
        if (\strlen($name) > 255) throw new DataFieldTooLongException("Last name");
        
        // Use email from request or retrieve from token if not provided
        if (is_null($email)) {
            $email = $record->getEmail();
            if (is_null($email)) throw new EmailIsMissingException();
        }

        // Remove the temporary signup token record
        $this->em->remove($record);
        $this->em->flush();

        // Create new User entity with ORCID information
        $user = new User();
        $user->setName($name);
        $user->setFirstname($firstname);
        $user->setEmail($email);
        $user->setPassword(""); // ORCID users don't have password
        $user->setMailValidation($mail_validation ?? false); // Still needs email verification
        $user->setOrcidSub($orcidSub); // Link ORCID sub to user
        $user->setResearchField($research_field);
        $user->setRequestedRole($requestedRole);

        // Persist user to database
        $this->em->persist($user);
        $this->em->flush();

        // Verify is any dataset should be linked to this user based on thier orcid sub and give him access to it
        if ($orcidSub) {
            $this->linkDatasetsByVerifiedOrcid($user, $orcidSub);
        }

        if ($mail_validation === false || $mail_validation === null) {
            // Send email verification link
            try {
                $this->mailService->sendTokenMail($email);
            } catch (\Exception $e) {
                $this->logger->error("Error sending verification email to {$email}: {$e->getMessage()}");
            }
        }
        
    }

    /**
     * Link datasets to a user based on a verified ORCID.
     *
     * @param User $user The user to link datasets to
     * @param string $orcidSub The ORCID sub to search for
     * @return void
     */
    private function linkDatasetsByVerifiedOrcid(User $user, string $orcidSub): void
    {
        // Build an Elastica query to find datasets where the author ORCID matches the user's ORCID sub
        $datasetsToLink = $this->searchService->findDatasetsByVerifiedOrcid($orcidSub);
        foreach ($datasetsToLink as $datasetEntity) {
            if (!is_object($datasetEntity) || !method_exists($datasetEntity, 'getId')) {
                continue;
            }
            $dataset = $this->em->getRepository(\App\Entity\Dataset::class)->find($datasetEntity->getId());
            if ($dataset && !$dataset->getUsers()->contains($user)) {
                $dataset->addUser($user);
                $this->em->persist($dataset);
            }
        }
        $this->em->flush();
    }

    /**
     * Register a new user account via CAS federation fast-signup token.
     * Retrieves identity from the federation token and creates the user.
     *
     * @param string      $fedeFastSignupToken The fast-signup token issued during CAS login
     * @param string|null $requestedRole       Requested user role
     * @param string|null $firstname           First name (falls back to token value)
     * @param string|null $lastname            Last name (falls back to token value)
     * @param array|null  $research_field      Research fields
     * @throws InvalidFastSignInTokenException If the token is invalid
     * @throws FirstNameIsMissingException If first name is empty
     * @throws NameIsMissingException If last name is empty
     */
    public function signupWithFede(string $fedeFastSignupToken, ?string $requestedRole = null, ?string $firstname = null, ?string $lastname = null, ?array $research_field = null)
    {
        try {
            $tsFede = $this->em->getRepository(FastSignInToken::class);

            // Retrieve the CAS federation token record from database
            /** @var FastSignInToken $record */
            $record = $tsFede->findOneBy(["token" => $fedeFastSignupToken]);

            // Verify token exists
            if (is_null($record)) throw new InvalidFastSignInTokenException();

            $orcidSub = $record->getSub();
            $name = ucfirst(strtolower(trim($record->getLastname()))) ?? $lastname;
            $firstname = ucfirst(strtolower(trim($record->getFirstname()))) ?? $firstname;

            if (empty($firstname)) throw new FirstNameIsMissingException();
            if (\strlen($firstname) > 255) throw new DataFieldTooLongException("First name");

            if (empty($name)) throw new NameIsMissingException();
            if (\strlen($name) > 255) throw new DataFieldTooLongException("Last name");

            $email = $record->getEmail();

            // Remove the temporary federation token record
            $this->em->remove($record);
            $this->em->flush();

            // Create new User entity with federation information
            $user = new User();
            $user->setName($name);
            $user->setFirstname($firstname);
            $user->setEmail($email);
            $user->setPassword(""); // Federation users don't have password
            $user->setMailValidation(true); // Don't need email verification
            $user->setOrcidSub($orcidSub);
            $user->setResearchField($research_field);
            $user->setRequestedRole($requestedRole);

            // Persist user to database
            $this->em->persist($user);
            $this->em->flush();

            // Don't send email verification since federation users are considered verified
            // Instead, send admin notification email directly
            $allUsers = $this->em->getRepository(User::class)->findAll();
            $admins = array_filter($allUsers, function($u) {
                return in_array('ROLE_ADMIN', $u->getRoles());
            });

            foreach ($admins as $admin) {
                try {
                    $this->mailService->sendWaitingForApprovalMail($admin->getEmail(), $user->getName(), $user->getFirstname(), $user->getEmail(), $user->getRequestedRole());
                } catch (\Exception $e) {
                    $this->logger->error("Error sending admin notification to {$admin->getEmail()}: {$e->getMessage()}");
                }
            }

            // Notify director(s) about new user signup. If none found by research field, use provided director.
            $directors = $this->userDomainFinder->findRestrictedAdminEmails($user->getResearchField() ?? []);
            foreach ($directors as $dEmail) {
                if (!in_array($dEmail, array_column($admins, 'email'))) { // Avoid sending duplicate email if director is also an admin
                try {
                    $this->mailService->sendWaitingForApprovalMail($dEmail, $user->getName(), $user->getFirstname(), $user->getEmail(), $user->getRequestedRole());
                } catch (\Exception $e) {
                    $this->logger->error("Error sending director notification to {$dEmail}: {$e->getMessage()}");
                }
                }
            }
        }catch (\Throwable $e) {
            throw $e;
        }
    }

    /**
     * Create a temporary fast sign-in token for ORCID or CAS federation signup.
     * Removes any existing tokens for the same sub or email to prevent duplicates.
     *
     * @param string|null $firstname User first name
     * @param string|null $lastname  User last name
     * @param string|null $sub       ORCID or federation identifier
     * @param string|null $email     User email address
     * @return string The generated token string (128 hex chars)
     */
    private function createFastSignInToken(?string $firstname, ?string $lastname, ?string $sub = null, ?string $email = null)
    {
        // Generate a random 64-byte token for fast authentication
        $token = bin2hex(random_bytes(64));

        $tsFast = $this->em->getRepository(FastSignInToken::class);

        // If ORCID sub provided, remove any existing tokens with same sub
        // (prevents multiple signup attempts from creating duplicate tokens)
        if ($sub) {
            $records = $tsFast->findBy(["sub" => $sub]);
            foreach ($records as $r) {
                // Delete all previous tokens for this sub
                $this->em->remove($r);
            }
            $this->em->flush();
        }

        // If email provided, remove any existing tokens with same email
        // (prevents multiple signup attempts with same email)
        if ($email) {
            // Find all records with this email
            $records = $tsFast->findBy(["email" => $email]);
            foreach ($records as $r) {
                // Delete all previous tokens for this email
                $this->em->remove($r);
            }
            $this->em->flush();
        }

        // Create a new fast sign-in token record
        $record = new FastSignInToken();
        if ($sub) {
            $record->setSub($sub);
        }
        $record->setLastname($lastname);
        $record->setFirstname($firstname);
        $record->setToken($token);
        if ($email) {
            $record->setEmail($email);
        }
        // Persist the token record
        $this->em->persist($record);
        $this->em->flush();

        return $token;
    }

    /**
     * Validate a refresh token and issue a new JWT + rotated refresh token.
     *
     * @param string $refreshToken The refresh token value from the cookie
     * @return PairTokenCookieDTO New access token, refresh cookie, and user info
     * @throws InvalidOrExpiredRefreshTokenException If the token is missing or expired
     */
    public function checkRefreshToken(string $refreshToken)
    {
        // Retrieve the refresh token record from database
        $refreshToken = $this->em->getRepository(RefreshToken::class)->findOneBy(['refreshToken' => hash('sha256',$refreshToken)]);

        // Check that refresh token exists and has not expired
        if (!$refreshToken || $refreshToken->getExpiration() < new \DateTime()) throw new InvalidOrExpiredRefreshTokenException();

        // Create a new access token for the user
        $accessToken = $this->tokenManager->create($refreshToken->getUser());

        // Generate a new refresh token to rotate tokens
        $cookie = $this->assignRefreshToken($refreshToken->getUser());

        $user = $refreshToken->getUser();
            
        // Return new token pair with rotated refresh token
        return new PairTokenCookieDTO($accessToken, $cookie, $this->buildUserDTO($user));
    }

    /**
     * Verify an email validation token and mark the user's email as confirmed.
     * Sends a new verification email if the token has expired.
     *
     * @param string $token The email verification token
     * @throws WrongTokenException If the token does not exist
     * @throws ExpiredMailTokenException If the token has expired
     */
    public function validateEmail(string $token)
    {
        $mailTokenRepo = $this->em->getRepository(MailToken::class);

        // Find the email verification token record
        $mailToken = $mailTokenRepo->findOneBy(["token" => $token]);

        // If the token does not exist or is invalid
        if (is_null($mailToken)) throw new WrongTokenException();

        /** @var MailToken|null $mailToken */
        $expiration = $mailToken->getExpiration();

        // Check if token has expired (valid for 30 minutes)
        if ($expiration < new \DateTimeImmutable()) {
            try {
                // Send a new verification email
                $this->mailService->sendTokenMail($mailToken->getUser()->getEmail());
            } catch (\Exception $e) {
                $this->logger->error("Error sending verification email to {$mailToken->getUser()->getEmail()}: {$e->getMessage()}");
            }
            throw new ExpiredMailTokenException();
        }

        // Mark email as verified in user record
        $user = $mailToken->getUser();
        $user->setMailValidation(true);

        // Remove the token record from database (one-time use)
        $this->em->remove($mailToken);
        $this->em->flush();

        // Notify all admins about new user signup
        $allUsers = $this->em->getRepository(User::class)->findAll();
        $admins = array_filter($allUsers, function($u) {
            return in_array('ROLE_ADMIN', $u->getRoles());
        });

        foreach ($admins as $admin) {
            try {
                $this->mailService->sendWaitingForApprovalMail($admin->getEmail(), $user->getName(), $user->getFirstname(), $user->getEmail(), $user->getRequestedRole());
            } catch (\Exception $e) {
                $this->logger->error("Error sending admin notification to {$admin->getEmail()}: {$e->getMessage()}");
            }
        }

        // Notify director(s) about new user signup. If none found by research field, use provided director.
        $directors = $this->userDomainFinder->findRestrictedAdminEmails($user->getResearchField() ?? []);
        foreach ($directors as $dEmail) {
            if (!in_array($dEmail, array_column($admins, 'email'))) { // Avoid sending duplicate email if director is also an admin
            try {
                $this->mailService->sendWaitingForApprovalMail($dEmail, $user->getName(), $user->getFirstname(), $user->getEmail(), $user->getRequestedRole());
            } catch (\Exception $e) {
                $this->logger->error("Error sending director notification to {$dEmail}: {$e->getMessage()}");
            }
            }
        }
    }

    /**
     * Authenticate user via CAS (Central Authentication Service).
     * If the user exists, returns a JWT token pair.
     * If not, creates a fast-signup token and throws FederationAccountNotExistException.
     *
     * @param string|null $email     CAS-provided email address
     * @param string|null $firstname CAS-provided first name
     * @param string|null $name      CAS-provided last name
     * @return PairTokenCookieDTO JWT access token, refresh cookie, and user info
     * @throws UserMailNotValidedException If email is not verified
     * @throws UserMasterNotValidedException If account is not admin-approved
     * @throws FederationAccountNotExistException If user does not exist in the system
     */
    public function loginByCas(?string $email, ?string $firstname, ?string $name)
    {
        // Check if user already exists in system
        $user = $this->em->getRepository(User::class)->findOneBy(["email" => $email]);
        if ($user) {
            // User exists - check if they can login
            if (!$user->isMailValidation()) throw new UserMailNotValidedException();
            if (!in_array("ROLE_VERIFIED", $user->getRoles())) throw new UserMasterNotValidedException();
            
            // Create JWT access token
            $token = $this->tokenManager->create($user);
            // Create refresh token
            $cookie = $this->assignRefreshToken($user);

            // Return token pair
            return new PairTokenCookieDTO($token, $cookie, $this->buildUserDTO($user));
        } else {
            // User doesn't exist - create signup token for registration
            $token = $this->createFastSignInToken($firstname, $name, null, $email);
            // Return error with signup token to indicate user needs to register
            throw new FederationAccountNotExistException($token, $email , $firstname, $name);
        }
    }

    /**
     * Approves the user and sends a notification email
     * @return void
     * @throws UserNotFoundException If the email does not match any user
     */
    public function masterValidate(string $email)
    {
        $userRepo = $this->em->getRepository(User::class);

        // Find user by email
        /** @var User $user */
        $user = $userRepo->findOneBy(["email" => $email]);

        // Verify user exists
        if (\is_null($user)) throw new UserNotFoundException();

        // Send approval notification email to user
        try {
            $this->mailService->sendMasterValidateUserMail($user->getEmail());
        } catch (\Exception $e) {
            $this->logger->error("Error sending validation email to {$user->getEmail()}: {$e->getMessage()}");
        }

        // Add ROLE_VERIFIED to user roles
        $user->addVerifiedRole();
        $this->em->flush();
    }

    /**
     * Deletes the user and sends a notification email
     * @return void
     * @throws UserNotFoundException If the email does not match any user
     */
    public function deleteUser(string $email)
    {
        $userRepo = $this->em->getRepository(User::class);

        // Find user by email
        /** @var User $user */
        $user = $userRepo->findOneBy(["email" => $email]);

        // Verify user exists
        if (\is_null($user)) throw new UserNotFoundException();

        // Send deletion notification email to user
        try {
            $this->mailService->sendRemovedAccountEmail($user->getEmail());
        } catch (\Exception $e) {
            $this->logger->error("Error sending deletion email to {$user->getEmail()}: {$e->getMessage()}");
        }

        // Delete the user permanently
        $this->em->remove($user);
        $this->em->flush();
    }

    /**
     * Updates user roles
     * @return void
     * @throws UserNotFoundException If the email does not match any user
     */
    public function changeRole(string $email, string $role)
    {
        $userRepo = $this->em->getRepository(User::class);
        $r = "ROLE_" . strtoupper($role);
        $r = str_replace(" ", "_", $r);

        // Find user by email
        /** @var User $user */
        $user = $userRepo->findOneBy(["email" => $email]);

        // Verify user exists
        if (\is_null($user)) throw new UserNotFoundException();

        $role_ini = $user->getRoles();

        $targetRoles = $user->getRoles();
        $actor = $this->security->getUser();
        $actorIsFullAdmin = $actor instanceof User && in_array('ROLE_ADMIN', $actor->getRoles(), true);
        if (!$actorIsFullAdmin && (in_array('ROLE_ADMIN', $targetRoles, true)
            || in_array('ROLE_RESTRICTED_ADMIN', $targetRoles, true))) {
            throw new \Symfony\Component\Security\Core\Exception\AccessDeniedException();
        }

        //Update user roles
        if ($user->getInstitution() === NULL || $user->getOrcidSub() === NULL){ // if user doesn't have an institution or orcid sub, they can't be completed
            //Check if user is already verified / completed
            if (!in_array("ROLE_VERIFIED", $user->getRoles())) {
                $user->setRoles([$r]);
            }
            else if (in_array("ROLE_VERIFIED", $user->getRoles())) {
                //If user is verified, keep ROLE_VERIFIED
                $user->setRoles(["ROLE_VERIFIED", $r]);
            }
        }
        else if ($user->getInstitution() !== NULL && $user->getOrcidSub() !== NULL){ // if they have an institution and orcid sub, we need to set them as completed
            if (!in_array("ROLE_VERIFIED", $user->getRoles())) {
                $user->setRoles(["ROLE_COMPLETED", $r]);
            }
            else if (in_array("ROLE_VERIFIED", $user->getRoles())) {
                //If user is verified, keep ROLE_VERIFIED
                $user->setRoles(["ROLE_VERIFIED", "ROLE_COMPLETED", $r]);
            }
        }

        $this->em->persist($user);
        $this->em->flush();

        try {
            $this->mailService->sendRoleChangedMail($user->getEmail(), $role);
        } catch (\Exception $e) {
            $this->logger->error("Error sending role change email to {$user->getEmail()}: {$e->getMessage()}");
        }
    }

    /**
     * Login via an ORCID authorization code
     * Exchanges OAuth code for ORCID user information
     * Returns JWT if user exists and approved, signup token if new user
     * @throws UserNotFoundException If the email does not match any user
     * @throws UserMailNotValidedException If the user has not verified their email
     * @throws UserMasterNotValidedException If the user has not been approved by an admin
     * @throws OrcidSubNotFoundException Raised to request signup via ORCID
     * @throws InvalidOrcidCodeException If the ORCID code is invalid
     */
    public function orcidLogin(string $code)
    {
        // Step 1: Exchange authorization code for ORCID access token
        $response = $this->ci->request('POST', 'https://' . $this->params->get("orcid_domain") . '/oauth/token', [
            'headers' => [
                'Accept' => 'application/json',
            ],
            'body' => [
                'client_id' => $this->params->get("orcid_id"),
                'client_secret' => $this->params->get("orcid_secret"),
                'grant_type' => 'authorization_code',
                'code' => $code,
            ],
        ]);

        // Verify authorization code is valid
        if ($response->getStatusCode() == 401) throw new InvalidOrcidCodeException();

        $data = $response->toArray();
        // Extract access token from response
        $accessToken = $data['access_token'];

        // Step 2: Use access token to retrieve user information from ORCID
        $response = $this->ci->request('GET', 'https://' . $this->params->get("orcid_domain") . '/oauth/userinfo', [
            'headers' => [
                'Accept' => 'application/json',
                'Authorization' => 'Bearer ' . $accessToken,
            ],
        ]);

        $data = $response->toArray();

        // Extract ORCID user information
        $sub = $data['sub']; // Unique ORCID identifier
        $firstname = $data['given_name'] ?? null;
        $name = $data['family_name'] ?? null;

        // Step 3: Retrieve email address from ORCID public endpoint
        $response = $this->ci->request('GET', 'https://pub.' . $this->params->get("orcid_domain") . '/v3.0/' . $sub . '/email', [
            'headers' => [
                'Accept' => 'application/json',
            ],
        ]);

        $data = $response->toArray();

        // Extract primary email (may not exist for all ORCID accounts)
        $emailArray = $data["email"] ?? [];
        $email = null;

        if (!empty($emailArray)) {
            $email = $emailArray[0]['email'];
        }

        // Step 4: Check if user with this ORCID sub already exists
        $uR = $this->em->getRepository(User::class);
        /** @var User $user */
        $user = $uR->findOneBy(["orcid_sub" => $sub]);

        // If no user with this ORCID sub
        if (is_null($user)) {
            // Create a fast signup token for new ORCID user registration
            $tokenSubOrcid = $this->createFastSignInToken($firstname, $name, $sub, $email);

            // Check if email is already registered with a different ORCID
            if ($email) {
                $user = $uR->findOneBy(["email" => $email]);
                if ($user) {
                    // Email exists - check if can link this ORCID
                    $isAvailable = $this->isMailAvailable($email, $tokenSubOrcid);
                    if (!$isAvailable) {
                        // If email is already used check if there is an orcid sub linked.
                        // If not link the account to the new orcid sub and send a confirmation email to the user.
                        if ($user->getOrcidSub() === null || $user->getOrcidSub() === "") {
                            $user->setOrcidSub($sub);
                            $this->em->persist($user);
                            $this->em->flush();
                            // Check if user has been approved by an admin
                            if (!in_array("ROLE_VERIFIED", $user->getRoles())) throw new UserMasterNotValidedException();
                        } else if ($user->getOrcidSub() !== $sub) {
                            // Email + orcid sub conflict - user must verify via email replacement flow
                            throw new EmailAlreadyUsedConfirmationMailHasBeenSentException();
                        }
                    }
                }
                else{
                    // ORCID not found in system - return signup token
                    throw new OrcidSubNotFoundException($tokenSubOrcid, $email, $firstname, $name, $sub);
                }
            }
            else{
                // ORCID not found in system - return signup token
                throw new OrcidSubNotFoundException($tokenSubOrcid, $email, $firstname, $name, $sub);
            }
        }
        else{
            // User with this ORCID sub exists - verify they can login
            if (!$user->isMailValidation()) throw new UserMailNotValidedException();
            if (!in_array("ROLE_VERIFIED", $user->getRoles())) throw new UserMasterNotValidedException();
        }
        
        // Create JWT access token
        $token = $this->tokenManager->create($user);

        // Create refresh token
        $cookie = $this->assignRefreshToken($user);

        // Return authenticated session
        return new PairTokenCookieDTO($token, $cookie, $this->buildUserDTO($user));
    }

    /**
     * Link ORCID profile to currently authenticated user
     * Exchanges OAuth code for ORCID identifier
     * Prevents linking same ORCID to multiple accounts
     */
    public function linkOrcid(string $code)
    {
        try {
            // Step 1: Exchange authorization code for ORCID access token
            $response = $this->ci->request('POST', 'https://' . $this->params->get("orcid_domain") . '/oauth/token', [
                'headers' => [
                    'Accept' => 'application/json',
                ],
                'body' => [
                    'client_id' => $this->params->get("orcid_id"),
                    'client_secret' => $this->params->get("orcid_secret"),
                    'grant_type' => 'authorization_code',
                    'code' => $code,
                ],
            ]);

            $data = $response->toArray();
            // Extract access token from response
            $accessToken = $data['access_token'] ?? null;

            // Step 2: Use token to get ORCID identifier
            $response = $this->ci->request('GET', 'https://' . $this->params->get("orcid_domain") . '/oauth/userinfo', [
                'headers' => [
                    'Accept' => 'application/json',
                    'Authorization' => 'Bearer ' . $accessToken,
                ],
            ]);

            $data = $response->toArray();

            // Get current authenticated user
            /** @var User $user */
            $user = $this->security->getUser();

            if ($user == \null) {
                throw new UserNotFoundException();
            }

            // Extract ORCID identifier from response
            $sub = $data['sub'];

            // Check if this ORCID is already linked to another account
            $userRepo = $this->em->getRepository(User::class);
            $existingUser = $userRepo->findOneBy(["orcid_sub" => $sub]);
            
            if ($existingUser == null) {
                // ORCID not yet linked - link it to current user
                $user->setOrcidSub($sub);
                $this->em->persist($user);
                $this->em->flush();
            } else {
                // ORCID already linked to another account
                throw new OrcidSubAlreadyAssignedException();
            }
        } catch (\Throwable $e) {
            throw $e->getMessage() === "Token not found in database" ? new InvalidOrcidCodeException() : $e->getMessage();
        }
    }

    /**
     * Unlink ORCID profile from currently authenticated user
     */
    public function unlinkOrcid()
    {
        // Get current authenticated user
        /** @var User $user */
        $user = $this->security->getUser();

        if ($user == \null) {
            throw new UserNotFoundException();
        }
        
        // Remove ORCID association
        $user->setOrcidSub(\null);
        $this->em->persist($user);
        $this->em->flush();
    }

    /**
     * Check if an email is available for ORCID signup.
     * If the email is taken by a user without ORCID, initiates the ORCID replacement flow.
     *
     * @param string $email Email to check
     * @param string $fto   Fast token for ORCID signup
     * @return bool True if available, false if replacement flow was initiated
     * @throws AccountHaveAlreadyAnOrcidSubException If account already has an ORCID linked
     */
    public function isMailAvailable(string $email, string $fto): bool
    {
        // Check if email is already registered
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => $email]);
        if (!$user) {
            // Email is available for signup
            return true;
        }
        
        /** @var User $user */
        // Check if account already has ORCID linked
        if ($user->getOrcidSub()) {
            // Email exists and already has ORCID - cannot link another ORCID
            throw new AccountHaveAlreadyAnOrcidSubException();
        }

        // Email exists but ORCID not linked
        return false;
    }

    /**
     * Prepare to replace an existing user's ORCID sub with a new one.
     * Generates a replacement token and sends a confirmation email.
     *
     * @param string $fastTokenOrcid The fast-signup ORCID token
     * @param string $email          The email of the existing account
     */
    private function prepareToReplaceSubOrcid($fastTokenOrcid, $email)
    {
        // Find the ORCID fast signup token record
        /** @var FastSignInToken $row */
        $row = $this->em->getRepository(FastSignInToken::class)->findOneBy(['token' => $fastTokenOrcid]);

        // Generate a replacement token (valid for 30 minutes)
        $newToken = bin2hex(random_bytes(64));
        $row->setTokenToReplace($newToken);
        $row->setEmail($email);

        // Set expiration to 30 minutes from now
        $expirationDate = new DateTime();
        $expirationDate->add(new DateInterval('PT30M'));
        $row->setExpiration($expirationDate);

        // Persist changes
        $this->em->persist($row);
        $this->em->flush();

        // Send email with ORCID replacement link
        try {
            $this->mailService->sendOrcidTokenToReplace($email, $newToken);
        } catch (\Exception $e) {
            $this->logger->error("Error sending ORCID token replacement email to {$email}: {$e->getMessage()}");
        }
    }

    /**
     * Generate a password reset token and send it to the user via email.
     * Silently returns if the user is not found (security best practice).
     *
     * @param string $email The user's email address
     */
    public function createSendResetPasswordToken(string $email): void
    {
        // Find the user by email (silently fail if user not found for security)
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => $email]);

        if (!$user) {
            return; // Silent return for security (don't reveal if email exists)
        }

        // Remove any existing reset tokens for this user to prevent token accumulation
        $rows = $this->em->getRepository(LostPasswords::class)->findBy(['user' => $user]);
        foreach ($rows as $row) {
            $this->em->remove($row);
        }
        $this->em->flush();

        // Generate a random 64-byte reset token
        $token = bin2hex(random_bytes(64));

        // Set expiration to 30 minutes from now
        $expirationDate = (new DateTimeImmutable())->add(new DateInterval('PT30M'));

        // Store the reset token in database
        $record = new LostPasswords();
        $record->setExpiration($expirationDate);
        $record->setUser($user);
        $record->setToken($token);
        $this->em->persist($record);

        // Persist all changes
        $this->em->flush();

        // Send reset password email with token
        try {
            $this->mailService->sendResetPasswordEmail($email, $token);
        } catch (\Exception $e) {
            $this->logger->error("Error sending password reset email to {$email}: {$e->getMessage()}");
        }
    }

    /**
     * Reset a user's password using a valid reset token.
     * Verifies the token, checks expiration, and sets the new password.
     *
     * @param string $token           The password reset token
     * @param string $password        The new password
     * @param string $passwordConfirm The new password confirmation
     * @return User The updated user entity
     * @throws PassAndPassConfirmAreNotTheSameException If passwords do not match
     * @throws ExpiredOrWrongResetPasswordTokenException If token is invalid or expired
     */
    public function resetPassword(string $token, string $password, string $passwordConfirm): User
    {
        // Verify passwords match
        if ($password !== $passwordConfirm) {
            throw new PassAndPassConfirmAreNotTheSameException();
        }

        // Find the password reset token record
        $record = $this->em->getRepository(LostPasswords::class)->findOneBy(['token' => $token]);

        // Verify token exists
        if (!$record) {
            throw new ExpiredOrWrongResetPasswordTokenException();
        }

        // Check if token has expired (valid for 30 minutes)
        if ($record->getExpiration() < new DateTimeImmutable()) {
            throw new ExpiredOrWrongResetPasswordTokenException();
        }

        // Get the user associated with the token
        $user = $record->getUser();

        // Hash and set the new password
        $hashedPassword = $this->passwordHasher->hashPassword($user, $password);
        $user->setPassword($hashedPassword);

        // Remove the reset token record (one-time use)
        $this->em->remove($record);
        $this->em->flush();

        // Send confirmation email
        try {
            $this->mailService->sendResetPasswordSuccessEmail($user->getEmail());
        } catch (\Exception $e) {
            $this->logger->error("Error sending password reset confirmation email to {$user->getEmail()}: {$e->getMessage()}");
        }

        return $user;
    }

    /**
     * Complete ORCID sub replacement by validating the replacement token.
     * Links the new ORCID sub to the user and sends a confirmation email.
     *
     * @param string $replaceToken The ORCID replacement token from the email link
     * @return User The updated user entity with linked ORCID
     * @throws ExpiredOrWrongResetPasswordTokenException If token is invalid or expired
     * @throws UserNotFoundException If user for the token email is not found
     */
    public function replaceSubOrcid(string $replaceToken)
    {
        // Find the ORCID replacement token record
        /** @var FastSignInToken $row */
        $row = $this->em->getRepository(FastSignInToken::class)->findOneBy(['tokenToReplace' => $replaceToken]);

        // Verify token exists
        if (!$row) {
            throw new ExpiredOrWrongResetPasswordTokenException();
        }

        // Check if token has expired (valid for 30 minutes)
        if ($row->getExpiration() < new DateTimeImmutable()) {
            throw new ExpiredOrWrongResetPasswordTokenException();
        }

        // Get the email from the token record
        $mail = $row->getEmail();

        // Find the user by email
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => $mail]);

        // Verify user exists
        if (!$user) {
            throw new UserNotFoundException();
        }

        // Link the ORCID sub to user account
        $user->setOrcidSub($row->getSub());

        // Remove the replacement token record (one-time use)
        $this->em->remove($row);
        $this->em->flush();

        // Send confirmation email about ORCID linking
        try {
            $this->mailService->sendOrcidSubChangeEmail($mail);
        } catch (\Exception $e) {
            $this->logger->error("Error sending ORCID sub change confirmation email to {$mail}: {$e->getMessage()}");
        }

        return $user;
    }

    /**
     * Retrieve all users from the database
     * Used for admin panel to display and manage all registered users
     * Returns all users regardless of verification or approval status
     * 
     * @param string|null $directorEmail If provided, filters users to those sharing a research field with this admin
     * @param string|null $search Optional search term to filter users by name or email
     * @param int $offset Pagination offset for results
     * @param int $limit Pagination limit for results
     * @param string $sortField Field to sort results by (e.g., name, email, createdAt)
     * @param bool $sortAsc True for ascending order, false for
     * @return array Array of User entities with all their attributes
     */
    public function getAllUsers(?string $directorEmail, ?string $search, int $offset, int $limit, string $sortField, bool $sortAsc): array
    {
        $scopedIds = $directorEmail === null
            ? null
            : $this->userDomainFinder->findUserIds($this->getResearchFieldsByEmail($directorEmail));

        return $this->em->getRepository(User::class)
            ->findPaginatedForAdmin($scopedIds, $search, $offset, $limit, $sortField, $sortAsc);
    }

    /**
     * Research fields (scientific domains) of the admin identified by email, or [] if unknown.
     * Restricted admins only manage users sharing at least one of these fields.
     *
     * @return array<int|string>
     */
    private function getResearchFieldsByEmail(string $email): array
    {
        $current = $this->security->getUser();
        $admin = ($current instanceof User && $current->getEmail() === $email)
            ? $current
            : $this->em->getRepository(User::class)->findOneBy(['email' => $email]);

        return $admin?->getResearchField() ?? [];
    }

    /**
     * Update profile information for the currently authenticated user.
     * Sets name, first name, institution, research field, and ORCID sub.
     * Adjusts role to include ROLE_COMPLETED when institution is provided.
     *
     * @param string      $name           Last name
     * @param string      $firstname      First name
     * @param string|null $institution    Institution name
     * @param array|null  $research_field Research fields
     * @param string|null $orcid_sub      ORCID identifier
     * @return User The updated user entity
     * @throws UserNotFoundException If no user is currently authenticated
     * @throws FirstNameIsMissingException If first name is empty
     * @throws NameIsMissingException If last name is empty
     */
    public function updateUserInfo(string $name, string $firstname,?string $institution = null, ?array $research_field = null, ?string $orcid_sub = null): User
    {
        /** @var User|null $user */
        $user = $this->security->getUser();
        if (!$user) {
            throw new UserNotFoundException();
        }

        if (empty($firstname)) throw new FirstNameIsMissingException();
        if (\strlen($firstname) > 255) throw new DataFieldTooLongException("First name");

        if (empty($name)) throw new NameIsMissingException();
        if (\strlen($name) > 255) throw new DataFieldTooLongException("Last name");

        // Update user information
        $user->setName(ucfirst($name));
        $user->setFirstname(ucfirst($firstname));
        $roles_ini = $user->getRoles();
        $roles_ini = array_diff($roles_ini, ["ROLE_VERIFIED", "ROLE_COMPLETED"]);
        $user->setResearchField($research_field);

        if ($institution && $orcid_sub && $roles_ini!==[]) {
            $user->setInstitution($institution);
            $user->setOrcidSub($orcid_sub);
            $roles = $user->getRoles();
            $roles[] = 'ROLE_COMPLETED';
            $user->setRoles(array_values(array_unique($roles)));
        }
        else if ($institution && $orcid_sub && $roles_ini===[]) {
            $user->setInstitution($institution);
            $user->setOrcidSub($orcid_sub);
        }
        else {
            if($institution === null) $user->setInstitution(null);
            else if($institution !== null) $user->setInstitution($institution);
            if($orcid_sub === null) $user->setOrcidSub(null);
            else if($orcid_sub !== null) $user->setOrcidSub($orcid_sub);
            $user->setRoles(array_diff($user->getRoles(), ["ROLE_COMPLETED"]));
        }

        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    /**
     * Get the profile information of the currently authenticated user as a DTO.
     *
     * @return UserDTO The current user's profile data
     * @throws UserNotFoundException If no user is currently authenticated
     */
    public function getCurrentUserInfo(): UserDTO
    {
        /** @var User|null $user */
        $user = $this->security->getUser();
        if (!$user) {
            throw new UserNotFoundException();
        }

        return $this->buildUserDTO($user);
    }

    /**
     * Build a UserDTO from a User entity, mapping all relevant fields and converting research field IDs to names.
     * 
     * @param User $user The User entity to convert
     * @return UserDTO The resulting UserDTO with mapped fields
     */
    public function buildUserDTO(User $user): UserDTO
    {
        return new UserDTO(
            $user->getId(),
            $user->getEmail(),
            $user->getRoles(),
            $user->isMailValidation(),
            $user->getName(),
            $user->getFirstname(),
            $user->getOrcidSub() ? true : false,
            $user->getOrcidSub(),
            $user->getInstitution(),
            $this->mapResearchFieldIdsToNames($user->getResearchField()),
            $user->getRequestedRole(),
            array_map(static fn ($subscribedUser) => $subscribedUser->getId(), $user->getSubscribedUsers()->getValues()),
            date_format($user->getCreatedAt(),"Y/m/d"),
            date_format($user->getUpdatedAt(),"Y/m/d"),
        );
    }

    /**
     * Map research field IDs to their corresponding names for a given array of research fields.
     *
     * @param ?array $researchField The array of research field IDs to map
     * @return ?array The array of research field names
     */
    private function mapResearchFieldIdsToNames(?array $researchField): ?array
    {
        if ($researchField === null) {
            return null;
        }

        if ($researchField === []) {
            return [];
        }

        $categoryIds = array_values(array_unique(array_map(
            static fn ($value) => (int) $value,
            array_filter($researchField, static fn ($value) => is_numeric($value))
        )));

        if ($categoryIds === []) {
            return $researchField;
        }

        $categories = $this->em->getRepository(Category::class)->findBy(['id' => $categoryIds]);
        $nameById = [];

        foreach ($categories as $category) {
            $nameById[$category->getId()] = $category->getName();
        }

        $mapped = [];
        foreach ($researchField as $field) {
            if (is_numeric($field)) {
                $fieldId = (int) $field;
                if (isset($nameById[$fieldId])) {
                    $mapped[] = $nameById[$fieldId];
                }
            } else {
                $mapped[] = $field;
            }
        }

        return $mapped;
    }

    /**
     * Send a new email validation link to the given email address.
     * Silently succeeds if the user is not found to prevent email enumeration.
     *
     * @param string $email The email address to send the validation link to
     * @throws \Exception If the mailer encounters an error
     */
    public function sendValidationEmail(string $email)
    {
        // Find user by email
        $user = $this->em->getRepository(User::class)->findOneBy(["email" => $email]);


        if($user){
            // Send verification email
            try {
                $this->mailService->sendTokenMail($email);
            } catch (\Exception $e) {
                $this->logger->error("Error sending verification email to {$email}: {$e->getMessage()}");
                throw new InternalErrorException();
            }
        }
        
        // For security, do not reveal if email exists or not
    }

    /**
     * Subscribe the user to updates from a specific author.
     *
     * @param string $authorId The ID of the author to subscribe to
     * @param string $userId The ID of the user subscribing
     * @throws UserNotFoundException If the user is not found
     */
    public function subscribeToAuthor(string $authorId, string $userId)
    {
        $user = $this->em->getRepository(User::class)->find($userId);
        if (!$user) {
            throw new UserNotFoundException();
        }

        $author = $this->em->getRepository(User::class)->find($authorId);
        if (!$author) {
            throw new UserNotFoundException();
        }

        if (!$user->getSubscribedUsers()->contains($author)) {
            $user->addSubscribedUser($author);
            $this->em->persist($user);
            $this->em->flush();
        }

    }

    /**
     * Unsubscribe the user from updates from a specific author.
     *
     * @param string $authorId The ID of the author to unsubscribe from
     * @param string $userId The ID of the user unsubscribing
     * @throws UserNotFoundException If the user is not found
     */
    public function unsubscribeFromAuthor(string $authorId, string $userId)
    {
        $user = $this->em->getRepository(User::class)->find($userId);
        if (!$user) {
            throw new UserNotFoundException();
        }

        $author = $this->em->getRepository(User::class)->find($authorId);
        if ($author && $user->getSubscribedUsers()->contains($author)) {
            $user->removeSubscribedUser($author);
            $this->em->persist($user);
            $this->em->flush();
        }
    }

    /**
     * Subscribe the user to updates from a specific category.
     *
     * @param string $categoryName The ID of the category to subscribe to
     * @param string $userId The ID of the user subscribing
     * @throws UserNotFoundException If the user is not found
     * @throws CategoryNotFoundException If the category is not found
     */
    public function subscribeToCategory(string $categoryName, string $userId)
    {
        
        $category = $this->em->getRepository(Category::class)->findOneBy(["name" => $categoryName]);
        if (!$category) {
            $this->logger->error("Category not found: {$categoryName}");
            throw new CategoryNotFoundException();
        }
        $user = $this->em->getRepository(User::class)->find($userId);
        if (!$user) {
            throw new UserNotFoundException();
        }

        if (!$user->getSubscribedCategories()->contains($category)) {
            $user->addSubscribedCategory($category);
            $this->em->persist($user);
            $this->em->flush();
        }

    }

    /**
     * Unsubscribe the user from updates from a specific category.
     *
     * @param string $categoryId The ID of the category to unsubscribe from
     * @param string $userId The ID of the user unsubscribing
     * @throws UserNotFoundException If the user is not found
     */
    public function unsubscribeFromCategory(string $categoryId, string $userId)
    {
        $user = $this->em->getRepository(User::class)->find($userId);
        if (!$user) {
            throw new UserNotFoundException();
        }

        $category = $this->em->getRepository(Category::class)->find($categoryId);
        if ($category && $user->getSubscribedCategories()->contains($category)) {
            $user->removeSubscribedCategory($category);
            $this->em->persist($user);
            $this->em->flush();
        }
    }

    /**
     * Send a message from one user to another.
     *
     * @param string $senderEmail The ID of the sender
     * @param string $recipientId The ID of the recipient
     * @param string $content The content of the message
     * @throws UserNotFoundException If either the sender or recipient is not found
     * @throws \Exception If the mailer encounters an error
     */
    public function sendMessage(string $recipientId, string $subject, string $content, string $senderEmail)
    {
        try{
            $this->mailService->sendMessageNotification($senderEmail, $recipientId, $content, $subject);
        } catch (\Exception $e) {
            $this->logger->error("Error sending message from {$senderEmail} to {$recipientId}: {$e->getMessage()}");
            throw new InternalErrorException();
        }
    }

    /**
     * Send a message from one user the user that ask a request.
     *
     * @param string $senderEmail The ID of the sender
     * @param string $recipientId The ID of the recipient
     * @param string $content The content of the message
     * @throws UserNotFoundException If either the sender or recipient is not found
     * @throws \Exception If the mailer encounters an error
     */
    public function sendMessageRequest(string $recipientId, string $datasetId, string $content, string $senderEmail, bool $isAccessRequest)
    {
        try{
            $sender = $this->em->getRepository(User::class)->findOneBy(["email" => $senderEmail]);
            if (str_contains($recipientId, '@')){
                $recipientMail = $recipientId;
            }
            else{
                $recipient = $this->em->getRepository(User::class)->find($recipientId);
                $recipientMail = $recipient->getEmail();
            }
            
            $datasetDOI = str_replace(',','/',$datasetId);
            if ($isAccessRequest) {
                $subject = "Message about your access request for dataset with id : " . $datasetDOI;
            }
            else {
                $subject = "Message about your authorship request for dataset with id : " . $datasetDOI;
            }
            $this->mailService->sendResponseMessageRequest($sender->getFirstname() . " " . $sender->getName(), $recipientMail, $content, $subject, $datasetDOI);
        } catch (\Exception $e) {
            $this->logger->error("Error sending message from {$senderEmail} to {$recipientId}: {$e->getMessage()}");
            throw new InternalErrorException();
        }
    }

    /**
     * Validate a dataset access token.
     * 
     * @param string $token The dataset access token to validate
     * @param string $datasetId The id of the dataset supposedly linked to the token
     * @return bool True if the token is valid, otherwise throws an exception
     */
    public function validateToken(string $token, string $datasetId)
    {
        $exist = $this->em->getRepository(DatasetTokenAccess::class)->findOneBy(['token' => hash("sha256",$token)]);
        if (!$exist) {
            throw new InvalidFastSignInTokenException();
        }
        else if ($exist->getDatasetId() != $datasetId){
            throw new InvalidFastSignInTokenException();
        }
        else{
            return true;
        }
    }

    /**
     * Find users and datasets that needs to be dealt with
     *
     * @param string $userId
     * @param EntityManagerInterface $entityManager
     * @return array Array of notifications for the user
     */
    public function headerNotifications(string $userId, EntityManagerInterface $entityManager): array
    {
        $notifications = [];
        // Find user scientific Domain and role
        $user = $entityManager->find(User::class, $userId);
        if (!$user) {
            $this->logger->error("User not found for ID: {$userId}");
            throw new UserNotFoundException();
        }

        $roles = $user->getRoles();

        if (in_array('ROLE_REVIEWER', $roles)) {
            $notifications['admin']=0;
            $notifications['review']=$this->countPendingReviews($userId);
        } elseif (in_array('ROLE_ADMIN', $roles)) {
            $notifications['admin']=$this->countPendingAdminTasks();
            $notifications['review']=$this->countPendingReviews($userId);
        } elseif (in_array('ROLE_RESTRICTED_ADMIN', $roles)) {
            $notifications['admin']=$this->countPendingAdminTasks($user->getResearchField() ?? []);
            $notifications['review']=$this->countPendingReviews($userId);
        }
        else {
            $notifications['admin']=0;
            $notifications['review']=0;
        }

        return $notifications;
    }

    /**
     * Counts the number of pending reviewer tasks for a given scientific domain.
     * 
     * @param string $userId The user ID of the reviewer
     * @return int The number of pending reviewer tasks
     */
    private function countPendingReviews(string $userId): int
    {
        return $this->datasetService->countPendingReviews($userId);
    }

    /**
     * Counts the number of pending admin tasks.
     * Admins see all pending users; restricted admins only those sharing one of their scientific domains
     * (looked up in the Elasticsearch user index).
     *
     * @param array<int|string>|null $domainFields Research fields of the restricted admin, or null if the user is an admin
     * @return int The number of pending admin tasks
     */
    private function countPendingAdminTasks(?array $domainFields = null): int
    {
        if ($domainFields !== null) {
            return $this->userDomainFinder->countPending($domainFields);
        }

        $sql = '
            SELECT COUNT(*) FROM "user" u
            WHERE NOT (
                u.roles::jsonb @> \'["ROLE_RESEARCHER"]\'::jsonb
                OR u.roles::jsonb @> \'["ROLE_REVIEWER"]\'::jsonb
                OR u.roles::jsonb @> \'["ROLE_RESTRICTED_ADMIN"]\'::jsonb
                OR u.roles::jsonb @> \'["ROLE_ADMIN"]\'::jsonb
            )
            OR NOT (u.roles::jsonb @> \'["ROLE_VERIFIED"]\'::jsonb)
        ';

        return (int) $this->em->getConnection()->executeQuery($sql)->fetchOne();
    }

    /**
     * Increment the failed login attempt count for a user identified by their email.
     * Ensure the limit is enforced to prevent brute-force attacks.
     * 
     * @param string $token The email of the user attempting to log in
     * @param string $IP The IP address of the login attempt
     * @return void
     * @throws TooManyFailedAttempt If the IP or token that has failed to login exceeds the allowed limit
     */
    public function addFailedLoginAttempt(?string $token, string $IP): void
    {
        //Find by token
        $attempt = $token !== null && $token !== '' ? $this->em->getRepository(FailedLogin::class)->findOneBy(['token' => $token]) : null;

        if ($attempt) {
            $attempt->setAttempt($attempt->getAttempt() + 1);
            $attempt->setTime(new DateTimeImmutable());
            $this->em->persist($attempt);
            $this->em->flush();

            if ($attempt->getAttempt() >= $_ENV['MAX_FAILED_LOGIN_ATTEMPTS']) {
                throw new TooManyFailedAttempt();
            }
        }

        $attemptIP=null;
        if ($IP != 'unknown') {
            // If IP is the same as the last attempt, do not increment again
            if($attempt && $attempt->getIP() == $IP) return;

            // Find by IP
            $attemptIP = $this->em->getRepository(FailedLogin::class)->findOneBy(['IP' => $IP]);

            if ($attemptIP) {
                $attemptIP->setAttempt($attemptIP->getAttempt() + 1);
                $attemptIP->setTime(new DateTimeImmutable());
                $this->em->persist($attemptIP);
                $this->em->flush();

                if ($attemptIP->getAttempt() >= $_ENV['MAX_FAILED_LOGIN_ATTEMPTS']) {
                    throw new TooManyFailedAttempt();
                }
            }
        }
        

        if (!$attempt && !$attemptIP) {
            $newAttempt = new FailedLogin();
            $newAttempt->setToken($token ?? '');
            $newAttempt->setIP($IP=='unknown' ? null : $IP);
            $newAttempt->setAttempt(1);
            $newAttempt->setTime(new DateTimeImmutable());
            $this->em->persist($newAttempt);
            $this->em->flush();
        }
    }

    /**
     * Check if a user has exceeded the maximum number of failed login attempts based on their token and IP address.
     * 
     * @param string $token The email of the user attempting to log in
     * @param string $IP The IP address of the login attempt
     * @return void
     * @throws TooManyFailedAttempt If the IP or token that has failed to login exceeds the allowed limit
     */
    public function checkFailedLoginAttempts(?string $token, string $IP): void
    {
        // Find by token
        $attempt = $token !== null && $token !== '' ? $this->em->getRepository(FailedLogin::class)->findOneBy(['token' => $token]) : null;

        // If timestamp is older than 30 minutes, reset the attempt count
        if ($attempt && $attempt->getTime() < (new DateTimeImmutable())->sub(new DateInterval('PT30M'))) {
            $attempt->setAttempt(0);
            $this->em->persist($attempt);
            $this->em->flush();
        }

        if ($attempt && $attempt->getAttempt() >= $_ENV['MAX_FAILED_LOGIN_ATTEMPTS']) {
            throw new TooManyFailedAttempt();
        }

        if ($IP != 'unknown') {
            // Find by IP
            $attemptIP = $this->em->getRepository(FailedLogin::class)->findOneBy(['IP' => $IP]);

            // If timestamp is older than 30 minutes, reset the attempt count
            if ($attemptIP && $attemptIP->getTime() < (new DateTimeImmutable())->sub(new DateInterval('PT30M'))) {
                $attemptIP->setAttempt(0);
                $this->em->persist($attemptIP);
                $this->em->flush();
            }

            if ($attemptIP && $attemptIP->getAttempt() >= $_ENV['MAX_FAILED_LOGIN_ATTEMPTS']) {
                throw new TooManyFailedAttempt();
            }
        }
    }

    /**
     * Search for users by name, first name, or email with a limit on the number of results.
     * 
     * @param string $search The search term to match against user name, first name, or email
     * @param int $limit The maximum number of results to return
     * @return array An array of User entities matching the search criteria
     */
    public function searchUsersMinimal(string $search, int $limit): array
    {
        $qb = $this->em->getRepository(User::class)->createQueryBuilder('u')
            ->orderBy('u.name', 'ASC')
            ->setMaxResults($limit);

        if ($search !== '') {
            $qb->andWhere('LOWER(u.name) LIKE :s OR LOWER(u.firstname) LIKE :s OR LOWER(u.email) LIKE :s')
            ->setParameter('s', '%' . mb_strtolower($search) . '%');
        }

        return $qb->getQuery()->getResult();
    }
}
