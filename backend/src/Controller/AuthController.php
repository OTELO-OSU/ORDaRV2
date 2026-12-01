<?php
namespace App\Controller;

use App\Exception\AccountHaveAlreadyAnOrcidSubException;
use App\Exception\DataFieldTooLongException;
use App\Exception\EmailAlreadyUsedConfirmationMailHasBeenSentException;
use App\Exception\EmailBadFormatException;
use App\Exception\EmailIsMissingException;
use App\Exception\ExpiredMailTokenException;
use App\Exception\ExpiredOrWrongResetPasswordTokenException;
use App\Exception\FederationAccountNotExistException;
use App\Exception\FirstNameIsMissingException;
use App\Exception\InvalidOrcidCodeException;
use App\Exception\InvalidOrExpiredRefreshTokenException;
use App\Exception\NameIsMissingException;
use App\Exception\OrcidSubAlreadyAssignedException;
use App\Exception\OrcidSubNotFoundException;
use App\Exception\PassAndPassConfirmAreNotTheSameException;
use App\Exception\PasswordBadFormatException;
use App\Exception\PasswordIsMissingException;
use App\Exception\RoleIsMissingException;
use App\Exception\UserIsMissingException;
use App\Exception\UserMailNotValidedException;
use App\Exception\UserMasterNotValidedException;
use App\Exception\UsernameOrPasswordIncorrectException;
use App\Exception\UserNotAdminException;
use App\Exception\UserNotFoundException;
use App\Exception\WrongTokenException;
use App\Exception\TooManyFailedAttempt;
use App\Exception\BadRequestException;
use App\Exception\InternalErrorException;
use App\Exception\EmailAlreadyUsedException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use App\Service\AuthService;
use App\Service\AltchaService;
use App\Service\RateLimitGuard;
use App\Entity\User;
use App\Entity\RefreshToken;
use App\Security\Voter\UserManagementVoter;
use Exception;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * HTTP endpoints for authentication, account management, subscriptions, and messaging.
 *
 * Authentication and registration:
 * - logout()                 POST /api/logout: revoke the refresh-token cookie.
 * - loginCAS()               GET /api/loginCAS: authenticate from CAS headers.
 * - login()                  POST /api/login: email/password login via Basic auth; returns JWT and refresh cookie.
 * - refresh()                POST /api/refresh: issue a new JWT using the refresh cookie.
 * - signup()                 POST /api/signup: create a local, ORCID, or CAS account.
 * - validateEmail()          GET|PATCH /api/mail/validate/{token}: validate an email address.
 * - orcidValidate()          POST|OPTIONS /api/orcid/login/{code}: complete ORCID login.
 * - sendMailResetPassword()  POST /api/reset-password: request a password-reset email.
 * - resetPassword()          PATCH /api/reset-password: set a password using its reset token.
 * - checkEmail()             POST /api/check-email: check email availability for federated signup.
 * - orcidLinkValidate()      POST /api/orcid/link: complete ORCID account replacement using a token.
 *
 * Account and administration:
 * - masterValidate()         PATCH /api/user/validate: approve a pending account.
 * - finalDelete()            DELETE /api/user: delete a user account.
 * - changeRole()             PATCH /api/user/role: change a user's role.
 * - orcidLink()              PATCH /api/orcid/link/{code}: link ORCID to the current account.
 * - orcidUnlink()            PATCH /api/orcid/unlink: unlink ORCID from the current account.
 * - getAllUsers()            GET /api/admin/users: search and page through manageable users.
 * - getAllUsersWithoutDTO()  GET /api/user/users: return minimal user suggestions (q, limit).
 * - updateUserInfo()         PATCH /api/updateUserInfo: update the current user's profile.
 * - getUserInfo()            GET /api/userInfo: return the current user's profile.
 * - sendValidationMail()     POST /api/sendValidationMail: resend an email-validation link.
 *
 * Subscriptions, notifications, and messages:
 * - subscribeCat()           POST /api/subscription/subscribe/category: subscribe to a category.
 * - unSubscribeCat()         DELETE /api/subscription/unsubscribe/category: remove a category subscription.
 * - subscribeAuthor()        POST /api/subscription/subscribe/author: subscribe to an author.
 * - unSubscribeAuthor()      DELETE /api/subscription/unsubscribe/author: remove an author subscription.
 * - fetchSubscriptions()     GET /api/subscription/fetchSubscriptions: list current-user subscriptions.
 * - fetchSubscribers()       GET /api/subscription/fetchSubscribers: list subscribers to the current user.
 * - sendMessage()            POST /api/message: send a contact message; JSON includes an ALTCHA solution.
 * - sendMessageRequest()     POST /api/message/request: send a dataset request message with ALTCHA.
 * - validateToken()          GET /api/validate-token: validate a token for a dataset.
 * - headerNotifications()    GET /api/headerNotifications: return notification counters for a user.
 *
 * Request field details, authentication, and examples are maintained in the repository README.
 */
class AuthController extends AbstractController
{
    public function __construct(
        private AuthService $authService,
        private ParameterBagInterface $params,
        private EntityManagerInterface $em,
        private RateLimitGuard $rateLimitGuard,
        private RateLimiterFactory $loginIpLimiter,
        private RateLimiterFactory $loginAccountLimiter,
        private RateLimiterFactory $resetPasswordIpLimiter,
        private RateLimiterFactory $resetPasswordAccountLimiter,
        private RateLimiterFactory $signupIpLimiter,
        private RateLimiterFactory $mailValidationIpLimiter,
        private RateLimiterFactory $mailValidationAccountLimiter,
        private RateLimiterFactory $contactMessageIpLimiter,
        private RateLimiterFactory $contactMessageAccountLimiter,
        private AltchaService $altchaService,
        private LoggerInterface $logger
    ) {}


    /**
     * Logout user by invalidating refresh token and clearing cookie
     * 
     * @param Request $request
     * @return Response
     */
    #[Route('/api/logout', methods: ['POST'])]
    public function logout(Request $request): Response
    {
        $refreshToken = $request->cookies->get('refresh_token');
        if ($refreshToken) {
            $tokenEntity = $this->em->getRepository(RefreshToken::class)
                ->findOneBy(['refreshToken' => hash('sha256', $refreshToken)]);
            if ($tokenEntity) {
                $this->em->remove($tokenEntity);
                $this->em->flush();
            }
        }

        $response = $this->json(['message' => 'Logged out']);
        $response->headers->clearCookie('refresh_token', '/', null, true, true, 'lax');
        return $response;
    }

    /**
     * Authenticate user via CAS (Central Authentication Service)
     * Expects headers: mail, givenname, sn provided by CAS server
     * Returns redirect with access token in cookie or error URL
     */
    #[Route('/api/loginCAS', methods: ['GET'])]
    public function loginCAS(Request $request): Response
    {
        try {
            // Extract user information from CAS headers
            $mail = $request->headers->get('mail');
            $firstname = $request->headers->get('givenname');
            $lastname = $request->headers->get('sn');
            
            // Attempt CAS authentication
            $token = $this->authService->loginByCas($mail, $firstname, $lastname);
            // Return successful redirect with token in refresh_token cookie
            $response = new RedirectResponse($this->params->get('frontend_link') . "/callbackCas?status=success");
            $response->headers->setCookie($token->cookie);
            return $response;
        } catch (FederationAccountNotExistException $e) {
            // User does not exist in system - return error URL with email and signup token
            $query = http_build_query([
                'status' => 'error',
                'email' => $e->getData()["email"],
                'token' => $e->getData()["token"],
                'firstname' => $e->getData()["firstname"] ?? null,
                'lastname' => $e->getData()["lastname"] ?? null,
                'missingFields' => !empty($e->getData()["missingFields"]) ? implode(',', $e->getData()["missingFields"]) : null,
            ]);
            return new RedirectResponse($this->params->get('frontend_link') . "/callbackCas?" . $query);
        } catch (UserMailNotValidedException | UserMasterNotValidedException $e) {
            // Browser navigation: redirect to the SPA so it can show a snackbar instead of raw JSON
            return new RedirectResponse($this->params->get('frontend_link') . "/callbackCas?" . http_build_query(['error' => $e->getMessage()]));
        } catch (
            Exception $e
        ) {
            $this->logger->error('Error during CAS login: ' . $e->getMessage() . ' from IP: ' . $request->getClientIp());
            return new RedirectResponse($this->params->get('frontend_link') . "/callbackCas?" . http_build_query(['error' => 'Authentication failed']));
        }
    }

    /**
     * Standard email/password authentication
     * Expects Authorization header: "Basic base64(email:password)"
     * Returns JWT access token + refresh token cookie on success
     */
    #[Route('/api/login', methods: ['POST'])]
    public function login(Request $request): Response
    {
        // Extract Authorization header (must be Basic auth with base64-encoded credentials)
        $authorizationHeader = $request->headers->get('Authorization');
        if (!$authorizationHeader) {
            $this->logger->error('Authorization header is missing in login request from IP: ' . $request->getClientIp());
            throw $this->createAccessDeniedException();
        }

        // Check if it's Basic authentication
        if (strpos($authorizationHeader, 'Basic ') === 0) {
            // Decode base64 credentials
            $base64Credentials = substr($authorizationHeader, 6);
            $decodedCredentials = base64_decode($base64Credentials);
            if (!\str_contains($decodedCredentials, ":")) {
                $this->logger->error('Invalid authorization header encoding in login request from IP: ' . $request->getClientIp());
                throw $this->createAccessDeniedException();
            }
            
            // Extract email and password from decoded credentials
            list($username, $password) = explode(':', $decodedCredentials);
            $data = json_decode($request->getContent(), true) ?? [];
            $deviceToken = $data['token'] ?? null;

            // Quota by IP (many accounts from one source) and by targeted account
            // (credential stuffing spread across IPs), before any password check.
            $this->rateLimitGuard->enforce($this->loginIpLimiter, $request->getClientIp() ?? 'unknown', 'login_ip', 'login', $request);
            $this->rateLimitGuard->enforce($this->loginAccountLimiter, strtolower($username), 'login_account', 'login', $request);

            // Check if the user has exceeded failed login attempts for this account or IP
            try{
                $this->authService->checkFailedLoginAttempts($deviceToken, $request->getClientIp() ?? 'unknown');
            }
            catch (TooManyFailedAttempt $e) {
                $this->logger->error('Too many failed login attempts for account ' . $username . ' from IP: ' . $request->getClientIp());
                throw new InternalErrorException();
            }

            try {
                // Attempt authentication
                $token = $this->authService->login($username, $password);
                // Return JWT token and user info with refresh token cookie
                $response = $this->json(['token' => $token->token, 'user' => \array_merge((array) $token->user)]);
                $response->headers->setCookie($token->cookie);
                return $response;
            } catch (UserMailNotValidedException | UserMasterNotValidedException $e) {
                // User exists but email not verified or not admin-approved
                return $this->json([$e->prefix => $e->getMessage()], $e->getCode() ?: Response::HTTP_INTERNAL_SERVER_ERROR);
            } catch (UsernameOrPasswordIncorrectException $e) {
                // Add one failed login attempt for the targeted account and check if it exceeds the limit
                try{
                    $this->authService->addFailedLoginAttempt($deviceToken, $request->getClientIp() ?? '');
                }
                catch (TooManyFailedAttempt $e) {
                    $this->logger->error('Too many failed login attempts for account ' . $username . ' from IP: ' . $request->getClientIp());
                    throw new InternalErrorException();
                }
                // Invalid email or password
                $this->logger->error('Invalid login attempt for account ' . $username . ' from IP: ' . $request->getClientIp());
                throw new InternalErrorException();
            }
        } else {
            // Not Basic authentication format
            $this->logger->error('Invalid authorization header encoding in login request from IP: ' . $request->getClientIp());
            throw $this->createAccessDeniedException();
        }
    }

    /**
     * Refresh JWT access token using refresh token from cookie
     * Returns new JWT token pair with refreshed cookie
     */
    #[Route('/api/refresh', methods: ['POST'])]
    public function refresh(Request $request): Response
    {
        try {
            // Extract refresh token from cookie
            $refreshToken = $request->cookies->get('refresh_token');
            if (!$refreshToken) {
                $this->logger->error('No refresh token found in request from IP: ' . $request->getClientIp());
                throw $this->createAccessDeniedException();
            }

            // Validate refresh token and create new token pair
            $couple = $this->authService->checkRefreshToken($refreshToken);
            $response = $this->json(['token' => $couple->token, 'user' => \array_merge((array) $couple->user)], 200);
            $response->headers->setCookie($couple->cookie);
            return $response;
        } catch (InvalidOrExpiredRefreshTokenException $e) {
            $this->logger->error('Invalid or expired refresh token from IP: ' . $request->getClientIp());
            throw new InternalErrorException();
        }
    }

    /**
     * Register new user account
     * Supports three signup methods: standard email/password, ORCID federation, or CAS federation
     * Validates all input fields and sends verification email
     * 
     * Expected request body fields:
     * - name (required): User's last name
     * - firstname (required): User's first name  
     * - email (required): Valid email address
     * - password (required): Password (8+ chars, uppercase, lowercase, digit, special char)
     * - password_confirm (required): Password confirmation
     * - role (optional): User role (researcher, admin)
     * - orcid_sub (optional): ORCID sub to link at signup
     * - Institution (optional): institution name
     * - research_field (optional): Field of research/study
     * - orcidFastSignupToken (optional): Token for ORCID-based signup
     * - fedeFastSignupToken (optional): Token for CAS federation signup
     */
    #[Route('/api/signup', methods: ['POST'])]
    public function signup(Request $request): Response
    {
        $this->rateLimitGuard->enforce($this->signupIpLimiter, $request->getClientIp() ?? 'unknown', 'signup_ip', 'signup', $request);

        $userData = json_decode($request->getContent(), true);
        try {
            // Check if signup is via ORCID fast signup token
            if (!empty($userData["orcidFastSignupToken"])) {
                $orcidFastSignupToken = $userData["orcidFastSignupToken"];
                // Email is optional for ORCID signups (retrieved from ORCID profile)
                if (empty($userData["email"])) {
                    $mail = null;
                } else {
                    // remove trailing and leading spaces
                    $mail = trim($userData["email"]);
                }
                $firstname = ucfirst(strtolower(trim($userData["firstname"] ?? null)));
                $lastname = ucfirst(strtolower(trim($userData["name"] ?? null)));
                $requestedRole = $userData["role"] ?? null;
                $research_field = $userData["research_field"] ?? null;
                $mail_validation = false;
                $this->authService->signupWithOrcid($orcidFastSignupToken, $mail, $requestedRole, $firstname, $lastname, $research_field, $mail_validation);
            } 
            // Check if signup is via CAS federation token
            else if (!empty($userData["fedeFastSignupToken"])) {
                $fedeFastSignupToken = $userData["fedeFastSignupToken"];
                $firstname = ucfirst(strtolower(trim($userData["firstname"] ?? null)));
                $lastname = ucfirst(strtolower(trim($userData["name"] ?? null)));
                $requestedRole = $userData["role"] ?? null;
                $research_field = $userData["research_field"] ?? null;
                $this->authService->signupWithFede($fedeFastSignupToken, $requestedRole, $firstname, $lastname, $research_field);
            } 
            // Standard email/password signup
            else {
                // Validate first name
                if (empty($userData["firstname"])) throw new FirstNameIsMissingException();
                if (\strlen($userData["firstname"]) > 255) throw new DataFieldTooLongException("First name");
                
                // Validate last name
                if (empty($userData["name"])) throw new NameIsMissingException();
                if (\strlen($userData["name"]) > 255) throw new DataFieldTooLongException("Last name");
                
                // Validate email
                if (empty($userData["email"])) throw new EmailIsMissingException();
                if (!filter_var($userData["email"], \FILTER_VALIDATE_EMAIL)) throw new EmailBadFormatException();
                
                // Validate password
                if (empty($userData["password"]) || empty($userData["password_confirm"])) throw new PasswordIsMissingException();
                if (\strlen($userData["password"]) > 255) throw new DataFieldTooLongException("Password");
                
                // Check password strength: 8+ chars, uppercase, lowercase, digit, special char
                $pattern = '/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[@!%*?&$])[A-Za-z\d@!%*?&$]{8,}$/';
                if (!preg_match($pattern, $userData["password"])) throw new PasswordBadFormatException();
                
                // Verify passwords match
                if ($userData["password"] !== $userData["password_confirm"]) throw new PassAndPassConfirmAreNotTheSameException();

                // Create user account
                $this->authService->signup(
                    ucfirst(strtolower(trim($userData["name"]))),
                    ucfirst(strtolower(trim($userData["firstname"]))),
                    trim($userData["email"]),
                    trim($userData["password"]),
                    $userData["role"] ?? null,
                    $userData["orcidSub"] ?? $userData["orcid_sub"] ?? null,
                    $userData["research_field"] ?? $userData["fieldOfResearch"] ?? null,
                );
            }
        } catch (Exception $e) {
            if ($e instanceof EmailAlreadyUsedException) {
                // Non-blocking error: email already used, confirmation mail sent
                $this->logger->error('Signup error: ' . $e->getMessage() . ' from IP: ' . $request->getClientIp());
                throw new EmailAlreadyUsedException();
            }
            $this->logger->error('Error during signup: ' . $e->getMessage() . ' from IP: ' . $request->getClientIp());
            throw new InternalErrorException();
        }
        return $this->json(["message" => "A confirmation email has been sent to you!"], Response::HTTP_CREATED);
    }

    /**
     * Admin approves a pending user account
     * Requires admin role and verified email
     * Sends approval notification email to user
     */
    #[Route('/api/user/validate', methods: ['PATCH'])]
    public function masterValidate(Request $request): Response
    {
        $requestData = json_decode($request->getContent(), true);
        try {
            // Extract and validate user email
            if (empty($requestData["email"])) throw new UserIsMissingException();

            $targetUser = $this->em->getRepository(User::class)->findOneBy(['email' => $requestData["email"]]);
            if (!$targetUser) throw new UserNotFoundException();
            if (!$this->isGranted(UserManagementVoter::MANAGE, $targetUser)) {
                $this->logger->error('Unauthorized attempt to validate user ' . $requestData["email"] . ' by user ' . $this->getUser());
                throw $this->createAccessDeniedException();
            }

            // Approve the user account
            $this->authService->masterValidate($requestData["email"]);
        } catch (UserIsMissingException | UserNotFoundException | UserNotAdminException | UserMailNotValidedException | UserMasterNotValidedException $e) {
            $this->logger->error('Error during master validation of user ' . (isset($requestData["email"]) ? $requestData["email"] : 'unknown') . ': ' . $e->getMessage() . ' from IP: ' . $request->getClientIp());
            throw new InternalErrorException();
        }
        return $this->json(["message" => "User has been successfully validated!"], Response::HTTP_OK);
    }

    /**
     * Admin permanently deletes a user account
     * Requires admin role and verified email
     * Sends deletion notification email to user
     */
    #[Route('/api/user', methods: ['DELETE'])]
    public function finalDelete(Request $request): Response
    {
        $requestData = json_decode($request->getContent(), true);
        try {
            // Extract and validate user email
            if (empty($requestData["email"])) throw new UserIsMissingException();

            $targetUser = $this->em->getRepository(User::class)->findOneBy(['email' => $requestData["email"]]);
            if (!$targetUser) throw new UserNotFoundException();
            if (!$this->isGranted(UserManagementVoter::MANAGE, $targetUser)) {
                $this->logger->error('Unauthorized attempt to delete user ' . $requestData["email"] . ' by user ' . $this->getUser());
                throw $this->createAccessDeniedException();
            }

            // Delete the user permanently
            $this->authService->deleteUser($requestData["email"]);
        } catch (UserIsMissingException | UserNotFoundException | UserNotAdminException | UserMailNotValidedException | UserMasterNotValidedException $e) {
            $emailForLog = $requestData['email'] ?? 'unknown';
            $errorMessage = $e->getMessage() ?: 'unknown error';

            $this->logger->error(sprintf(
                'Error during final deletion of user %s: %s from IP: %s',
                $emailForLog,
                $errorMessage,
                $request->getClientIp()
            ));
            throw new InternalErrorException();
        }
        return $this->json(["message" => "User has been permanently deleted"], Response::HTTP_OK);
    }

    /**
     * Admin changes user role (admin or regular user)
     * Requires admin role and verified email
     */
    #[Route('/api/user/role', methods: ['PATCH'])]
    public function changeRole(Request $request): Response
    {
        $requestData = json_decode($request->getContent(), true);

        try {
            // Extract and validate user email
            if (empty($requestData["email"])) throw new UserIsMissingException();
            // Extract and validate role flag
            if (!\array_key_exists("role", $requestData)) throw new RoleIsMissingException();

            $targetUser = $this->em->getRepository(User::class)->findOneBy(['email' => $requestData["email"]]);
            if (!$targetUser) throw new UserNotFoundException();
            if (!$this->isGranted(UserManagementVoter::MANAGE, $targetUser)) {
                $this->logger->error('Unauthorized attempt to change role of user ' . $requestData["email"] . ' by user ' . $this->getUser());
                throw $this->createAccessDeniedException();
            }

            $requestedRole = strtoupper(str_replace(' ', '_', (string) $requestData['role']));
            if ($requestedRole === 'ADMIN' || $requestedRole === 'ROLE_ADMIN') {
                if (!$this->isGranted(UserManagementVoter::ASSIGN_ADMIN_ROLE, $targetUser)) {
                    $this->logger->error('Unauthorized attempt to assign admin role to user ' . $requestData["email"] . ' by user ' . $this->getUser());
                    throw $this->createAccessDeniedException();
                }
            }

            // Update user role
            $this->authService->changeRole($requestData["email"], $requestData["role"]);
        } catch (UserIsMissingException | UserNotFoundException | UserNotAdminException | UserMailNotValidedException | UserMasterNotValidedException | RoleIsMissingException $e) {
            $this->logger->error('Error during role change of user ' . $requestData["email"] . ': ' . $e->getMessage() . ' from IP: ' . $request->getClientIp());
            throw new InternalErrorException();
        }
        return $this->json(["message" => "User roles have been changed!"], Response::HTTP_OK);
    }

    /**
     * Validate user email using token from email link
     * Token must be valid and not expired
     * Notifies admins after successful email validation
     */
    #[Route('/api/mail/validate/{token}', methods: ['PATCH', 'GET'])]
    public function validateEmail(string $token): Response
    {
        try {
            // Validate the email token and mark email as verified
            $this->authService->validateEmail($token);
        } catch (WrongTokenException | ExpiredMailTokenException $e) {
            $this->logger->error('Error during email validation with token ' . $token . ': ' . $e->getMessage());
            throw new InternalErrorException();
        }
        return $this->json(["message" => "Email successfully verified!"], Response::HTTP_OK);
    }

    /**
     * Login/signup via ORCID OAuth authorization code
     * Exchanges code for ORCID access token and retrieves user info
     * Returns JWT access token if user exists, error with signup token if not
     */
    #[Route('/api/orcid/login/{code}', methods: ['POST', 'OPTIONS'])]
    public function orcidValidate(string $code, Request $request): Response
    {
        try {
            // Authenticate with ORCID and get token pair
            $token = $this->authService->orcidLogin($code);
            $response = $this->json(['token' => $token->token, 'user' => \array_merge((array) $token->user)]);
            $response->headers->setCookie($token->cookie);
            return $response;
        } catch (EmailAlreadyUsedConfirmationMailHasBeenSentException $e) {
            // ORCID email already used - non-blocking error
            $this->logger->error('ORCID login error: ' . $e->getMessage() . ' from IP: ' . $request->getClientIp());
            return $this->json(["message" => $e->getMessage(), "blocking" => false], $e->getCode() ?: Response::HTTP_INTERNAL_SERVER_ERROR);
        } catch (AccountHaveAlreadyAnOrcidSubException $e) {
            // ORCID already linked to another account - blocking error
            $this->logger->error('ORCID login error: ' . $e->getMessage() . ' from IP: ' . $request->getClientIp());
            return $this->json(["message" => $e->getMessage(), "blocking" => true], $e->getCode() ?: Response::HTTP_INTERNAL_SERVER_ERROR);
        } catch (UserMailNotValidedException | UserMasterNotValidedException $e) {
            // User exists but email not validated or not admin-approved
            $this->logger->error('ORCID login error: ' . $e->getMessage() . ' from IP: ' . $request->getClientIp());
            return $this->json([$e->prefix => $e->getMessage()], $e->getCode() ?: Response::HTTP_INTERNAL_SERVER_ERROR);
        } catch (OrcidSubNotFoundException $e) {
            // User not found - return signup token with optional email
            $this->logger->error('ORCID login error: ' . $e->getMessage() . ' from IP: ' . $request->getClientIp());
            return $this->json(["error" => $e->getMessage(), "data" => $e->getData()], $e->getCode() ?: Response::HTTP_NOT_FOUND);
        } catch (InvalidOrcidCodeException $e) {
            // ORCID authorization code is invalid or expired
            $this->logger->error('ORCID login error: ' . $e->getMessage() . ' from IP: ' . $request->getClientIp());
            return $this->json(["error" => $e->getMessage()], $e->getCode() ?: Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Link existing user account to ORCID
     * Requires authenticated user
     */
    #[Route('/api/orcid/link/{code}', methods: ['PATCH'])]
    public function orcidLink(string $code): Response
    {
        try {
            // Link ORCID profile to current user
            $this->authService->linkOrcid($code);
            return $this->json(['message' => "Your ORCID account has been successfully linked."]);
        } catch (UserMailNotValidedException | UserMasterNotValidedException | UserNotFoundException | OrcidSubAlreadyAssignedException $e) {
            $this->logger->error('Error during ORCID linking: ' . $e->getMessage() . ' for user ' . $this->getUser());
            return $this->json(["error" => $e->getMessage()], $e->getCode() ?: Response::HTTP_INTERNAL_SERVER_ERROR);
        } catch (OrcidSubNotFoundException $e) {
            $this->logger->error('ORCID sub not found during linking: ' . $e->getMessage() . ' for user ' . $this->getUser());
            return $this->json(["error" => $e->getMessage(), "data" => $e->getData()], $e->getCode() ?: Response::HTTP_NOT_FOUND);
        }
    }

    /**
     * Unlink ORCID profile from current user account
     * Requires authenticated user
     */
    #[Route('/api/orcid/unlink', methods: ['PATCH'])]
    public function orcidUnlink(): Response
    {
        try {
            // Remove ORCID association from user account
            $this->authService->unlinkOrcid();
            return $this->json(['message' => "Your ORCID account has been successfully unlinked."]);
        } catch (UserNotFoundException $e) {
            $this->logger->error('Error during ORCID unlinking: ' . $e->getMessage() . ' for user ' . $this->getUser());
            throw new InternalErrorException();
        }
    }

    /**
     * Request password reset email
     * Validates email format and creates reset token
     */
    #[Route('/api/reset-password', methods: ['POST'])]
    public function sendMailResetPassword(Request $request): Response
    {
        $requestData = json_decode($request->getContent(), true);
        try {
            // Validate email is provided
            if (empty($requestData["email"])) throw new EmailIsMissingException();
            // Validate email format
            if (!\filter_var($requestData["email"], FILTER_VALIDATE_EMAIL)) throw new EmailBadFormatException();

            // Quota by IP and by targeted account: this endpoint sends an email
            $this->rateLimitGuard->enforce($this->resetPasswordIpLimiter, $request->getClientIp() ?? 'unknown', 'reset_password_ip', 'reset-password', $request);
            $this->rateLimitGuard->enforce($this->resetPasswordAccountLimiter, strtolower($requestData["email"]), 'reset_password_account', 'reset-password', $request);

            // Generate and send reset token email (silently succeeds if user doesn't exist)
            $this->authService->createSendResetPasswordToken($requestData["email"]);
        } catch (Exception $e) {
            $code = $e->getCode();
            // Validate HTTP status code range
            if ($code < 100 || $code > 599) {
                $code = Response::HTTP_INTERNAL_SERVER_ERROR;
            }
            $emailForLog = $requestData['email'] ?? 'unknown';
            $errorMessage = $e->getMessage() ?: 'unknown error';

            $this->logger->error(sprintf(
                'Error during password reset request for email %s: %s from IP: %s',
                $emailForLog,
                $errorMessage,
                $request->getClientIp()
            ));            
            throw new InternalErrorException();
        }
        return $this->json(["message" => "A password reset email has been sent!"], Response::HTTP_OK);
    }

    /**
     * Reset password using token from email
     * Validates token and new password, then returns new JWT session
     */
    #[Route('/api/reset-password', methods: ['PATCH'])]
    public function resetPassword(Request $request): Response
    {
        $requestData = json_decode($request->getContent(), true);
        try {
            // Validate passwords are provided and match
            if (empty($requestData["password"]) || empty($requestData["password_confirm"])) {
                throw new PassAndPassConfirmAreNotTheSameException();
            }

            // Validate reset token is provided
            if (empty($requestData["token"])) {
                throw new ExpiredOrWrongResetPasswordTokenException();
            }

            // Validate token and update password
            $user = $this->authService->resetPassword($requestData["token"], $requestData["password"], $requestData["password_confirm"]);
            
            // Login with new password to create session
            $token = $this->authService->login($user->getEmail(), $requestData["password"]);
            $response = $this->json(['message' => "Password reset successfully!", 'token' => $token->token, 'user' => \array_merge((array) $token->user)]);
            $response->headers->setCookie($token->cookie);
            return $response;
        } catch (Exception $e) {
            $code = $e->getCode();
            // Validate HTTP status code range
            if ($code < 100 || $code > 599) {
                $code = Response::HTTP_INTERNAL_SERVER_ERROR;
            }
            $this->logger->error('Error during password reset with token ' . ($requestData["token"] ?? 'N/A') . ': ' . $e->getMessage() . ' from IP: ' . $request->getClientIp());
            throw new InternalErrorException();
        }
        return $this->json(["message" => "Password reset successfully!"], Response::HTTP_OK);
    }

    /**
     * Check if email is available for ORCID signup
     * If email exists, initiates ORCID sub replacement flow
     */
    #[Route('/api/check-email', methods: ['POST'])]
    public function checkEmail(Request $request): Response
    {
        $requestData = json_decode($request->getContent(), true);
        try {
            // Validate email is provided
            if (empty($requestData["email"])) throw new EmailIsMissingException();
            // Validate email format
            if (!\filter_var($requestData["email"], FILTER_VALIDATE_EMAIL)) throw new EmailBadFormatException();

            // ORCID token is required for this operation
            if (empty($requestData["orcidFastSignupToken"])) {
                throw new Exception("ORCID fast signup token is required.", 400);
            }

            // Check email availability
            $isAvailable = $this->authService->isMailAvailable($requestData["email"], $requestData["orcidFastSignupToken"]);
            if (!$isAvailable) {
                // Email exists - ORCID sub replacement flow initiated
                return $this->json(["available" => $isAvailable, "message" => "Account already exists, a verification email has been sent."], 200);
            }
            // Email is available for signup
            return $this->json(["available" => $isAvailable], 200);
        } catch (Exception $e) {
            $this->logger->error('Error during email availability check for email ' . ($requestData["email"] ?? 'N/A') . ': ' . $e->getMessage() . ' from IP: ' . $request->getClientIp());
            throw new InternalErrorException();
        }
    }

    /**
     * Confirm ORCID sub replacement and link ORCID to existing account
     * Uses replacement token sent via email when email already exists
     */
    #[Route('/api/orcid/link', methods: ['POST'])]
    public function orcidLinkValidate(Request $request): Response
    {
        $requestData = json_decode($request->getContent(), true);
        try {
            // ORCID replacement token is required
            if (empty($requestData["token"])) throw new Exception("ORCID fast replace token is required.", 400);

            // Validate token and link ORCID to user
            $this->authService->replaceSubOrcid($requestData["token"]);
        } catch (Exception $e) {
            $code = $e->getCode();
            // Validate HTTP status code range
            if ($code < 100 || $code > 599) {
                $code = Response::HTTP_INTERNAL_SERVER_ERROR;
            }
            $this->logger->error('Error during ORCID link validation: ' . $e->getMessage() . ' from IP: ' . $request->getClientIp());
            throw new InternalErrorException();
        }
        return $this->json(["message" => "Your ORCID account has been successfully linked."], Response::HTTP_OK);
    }

    /**
     * Retrieve all users for admin panel
     * Requires admin role and verified email for access
     * Returns list of all registered users with complete information
     * Useful for admin dashboard to display and manage all user accounts
     * 
     * @param Request $request HTTP request, can include 'all' query parameter to include unvalidated users
     * @return Response JSON response with array of all users or error message
     */
    #[Route('/api/admin/users', methods: ['GET'])]
    public function getAllUsers(Request $request): Response
    {
        try {
            if (!$this->isGranted(UserManagementVoter::LIST)) {
                $this->logger->error('Unauthorized attempt to list all users by user ' . $this->getUser());
                throw $this->createAccessDeniedException();
            }

            $currentUser = $this->getUser();
            $callerEmail = $currentUser instanceof User ? $currentUser->getEmail() : null;
            $callerRoles = $currentUser instanceof User ? $currentUser->getRoles() : [];

            // Never trust client-provided filtering for restricted admins.
            $directorEmail = in_array('ROLE_ADMIN', $callerRoles, true)
                ? ($request->query->get('all') === 'true' ? null : $request->query->get('all'))
                : $callerEmail;

            $page     = max(1, (int) $request->query->get('page', 1));
            $pageSize = min(1000, max(1, (int) $request->query->get('pageSize', 30)));

            $result = $this->authService->getAllUsers(
                $directorEmail,
                $request->query->get('search'),
                ($page - 1) * $pageSize,
                $pageSize,
                $request->query->get('sortField', 'name'),
                filter_var($request->query->get('sortAsc', 'true'), FILTER_VALIDATE_BOOLEAN)
            );

            return $this->json([
                'users'    => array_map(fn($u) => $this->authService->buildUserDTO($u), $result['items']),
                'total'    => $result['total'],
                'page'     => $page,
                'pageSize' => $pageSize,
            ], Response::HTTP_OK);
        } catch (Exception $e) {
            if ($e instanceof AccessDeniedException) {
                $this->logger->error('Access denied in getAllUsers: ' . $e->getMessage() . ' from IP: ' . $request->getClientIp());
                throw $e;
            }

            // Validate HTTP status code range
            $code = $e->getCode();
            if ($code < 100 || $code > 599) {
                $code = Response::HTTP_INTERNAL_SERVER_ERROR;
            }
            // Return error response
            $this->logger->error('Error in getAllUsers: ' . $e->getMessage() . ' with code: ' . $code);
            throw new InternalErrorException();
        }
    }

    /**
     * Retrieve all users with only basic information for new subscription 
     * 
     * @return Response JSON response with array of all users (id, name, firstname) or error message
     */
    #[IsGranted('ROLE_VERIFIED')]
    #[Route('/api/user/users', methods: ['GET'])]
    public function getAllUsersWithoutDTO(Request $request): Response
    {
        try {
            $q = trim((string) $request->query->get('q', ''));
            $limit = min(50, max(1, (int) $request->query->get('limit', 20)));

            $users = $this->authService->searchUsersMinimal($q, $limit);

            $userMinDTOs = array_map(fn($user) => [
                'id' => $user->getId(),
                'name' => $user->getName(),
                'firstname' => $user->getFirstname(),
                'email' => "***@" . explode('@', $user->getEmail())[1],
                'orcid' => $user->getOrcidSub(),
            ], $users);

            return $this->json(['users' => $userMinDTOs], Response::HTTP_OK);
        } catch (Exception $e) {
            $code = $e->getCode();
            if ($code < 100 || $code > 599) {
                $code = Response::HTTP_INTERNAL_SERVER_ERROR;
            }
            $this->logger->error('Error in getAllUsersWithoutDTO: ' . $e->getMessage() . ' with code: ' . $code);
            throw new InternalErrorException();
        }
    }

    /**
     * Update user profile information
     * Requires authentication
     * 
     * Expected request body fields:
     * - name (optional): User's last name
     * - firstname (optional): User's first name
     * - institution (optional): Institution name
     * - research_field (optional): Field of research/study
     */
    #[Route('/api/updateUserInfo', methods:['PATCH'])]
    public function updateUserInfo(Request $request): Response
    {
        $requestData = json_decode($request->getContent(), true);
        try {
            $name = $requestData["name"] ?? null;
            $firstname = $requestData["firstname"] ?? null;
            $institution = $requestData["institution"] ?? null;
            $research_field = $requestData["research_field"] ?? $requestData["fieldOfResearch"] ?? null;
            $orcidSub = $requestData["orcidSub"] ?? $requestData["orcid_sub"] ?? null;

            $user = $this->authService->updateUserInfo($name, $firstname, $institution, $research_field, $orcidSub);
            return $this->json([
                'message' => "User info updated successfully!",
                'user' => \array_merge((array) $this->authService->buildUserDTO($user))
            ], Response::HTTP_OK);
        } catch (Exception $e) {
            $code = $e->getCode();
            if ($code < 100 || $code > 599) {
                $code = Response::HTTP_INTERNAL_SERVER_ERROR;
            }
            $this->logger->error('Error in updateUserInfo: ' . $e->getMessage() . ' with code: ' . $code);
            throw new InternalErrorException();
        }
    }

    /**
     * Retrieve current authenticated user's profile information
     *
     * @return Response JSON response with user DTO
     */
    #[Route('/api/userInfo', methods:['GET'])]
    public function getUserInfo(): Response
    {
        try {
            $userDTO = $this->authService->getCurrentUserInfo();

            return $this->json([
                'user' => \array_merge((array) $userDTO)
            ], Response::HTTP_OK);
        } catch (Exception $e) {
            $code = $e->getCode();
            if ($code < 100 || $code > 599) {
                $code = Response::HTTP_INTERNAL_SERVER_ERROR;
            }
            $this->logger->error('Error in getUserInfo: ' . $e->getMessage() . ' with code: ' . $code);
            throw new InternalErrorException();
        }
    }
    
    /**
     * Resend email validation link to a given email address
     * Silently fails if user not found to prevent email enumeration
     *
     * @param Request $request HTTP request containing the email address
     * @return Response JSON response confirming email was sent or error
     */
    #[Route('api/sendValidationMail', methods: ['POST'])]
    public function sendValidationMail(Request $request): Response
    {
        // check if email is provided        
        $email = json_decode($request->getContent(), true)["email"] ?? null;
        if (empty($email)) {
            $this->logger->error('Email is missing in sendValidationMail request from IP: ' . $request->getClientIp());
            throw new EmailIsMissingException();
        }

        // Quota by IP and by targeted account: this endpoint sends an email
        $this->rateLimitGuard->enforce($this->mailValidationIpLimiter, $request->getClientIp() ?? 'unknown', 'mail_validation_ip', 'sendValidationMail', $request);
        $this->rateLimitGuard->enforce($this->mailValidationAccountLimiter, strtolower($email), 'mail_validation_account', 'sendValidationMail', $request);

        try {
            $this->authService->sendValidationEmail($email);
            return $this->json(["message" => "A validation email has been sent!"], Response::HTTP_OK);
        } catch (EmailIsMissingException | EmailBadFormatException $e) { //silently fail user not found exception to prevent email enumeration
            $this->logger->error('Error in sendValidationMail for email ' . $email . ': ' . $e->getMessage() . ' from IP: ' . $request->getClientIp());
            throw new InternalErrorException();
        }
    }

    /**
    * Subscribe the authenticated user to a category; the JSON body contains `domain`.
     * 
    * @param Request $request HTTP request containing the category domain
     * @return Response JSON response confirming subscription or error message
     */
    #[IsGranted('ROLE_VERIFIED')]
    #[Route('/api/subscription/subscribe/category', methods: ['POST'])]
    public function subscribeCat(Request $request): Response
    {
        $requestData = json_decode($request->getContent(), true);
        $user = $this->getUser();
        $userId = $user instanceof User ? $user->getId() : null;
        try{
            $this->authService->subscribeToCategory($requestData["domain"], $userId);
        } catch (Exception $e) {
            $code = $e->getCode();
            if ($code < 100 || $code > 599) {
                $code = Response::HTTP_INTERNAL_SERVER_ERROR;
            }
            $this->logger->error('Error in subscribeCat for user ID ' . $userId . ' and category ' . ($requestData["domain"] ?? 'N/A') . ': ' . $e->getMessage() . ' with code: ' . $code);
            throw new InternalErrorException();
        }
        return $this->json(["message" => "Subscription added successfully!"], Response::HTTP_OK);
    }

    /**
    * Remove the authenticated user's category subscription; the JSON body contains `CategoryId`.
     * 
    * @param Request $request HTTP request containing the category ID
     * @return Response JSON response confirming unsubscription or error message
     */
    #[IsGranted('ROLE_VERIFIED')]
    #[Route('/api/subscription/unsubscribe/category', methods: ['DELETE'])]
    public function unSubscribeCat(Request $request): Response
    {
        $requestData = json_decode($request->getContent(), true);
        $user = $this->getUser();
        $userId = $user instanceof User ? $user->getId() : null;
        try{
            $this->authService->unsubscribeFromCategory($requestData["CategoryId"], $userId);
        } catch (Exception $e) {
            $code = $e->getCode();
            if ($code < 100 || $code > 599) {
                $code = Response::HTTP_INTERNAL_SERVER_ERROR;
            }
            $this->logger->error('Error in unSubscribeCat for user ID ' . $userId . ' and category ID ' . ($requestData["CategoryId"] ?? 'N/A') . ': ' . $e->getMessage() . ' with code: ' . $code);
            throw new InternalErrorException();
        }
        return $this->json(["message" => "Subscription removed successfully!"], Response::HTTP_OK);
    }

    /**
    * Subscribe the authenticated user to an author; the JSON body contains `authorId`.
     * 
    * @param Request $request HTTP request containing the author ID
     * @return Response JSON response confirming subscription or error message
     */
    #[IsGranted('ROLE_VERIFIED')]
    #[Route('/api/subscription/subscribe/author', methods: ['POST'])]
    public function subscribeAuthor(Request $request): Response
    {
        $requestData = json_decode($request->getContent(), true);
        $user = $this->getUser();
        $userId = $user instanceof User ? $user->getId() : null;
        
        try{
            $this->authService->subscribeToAuthor($requestData["authorId"], $userId);
        } catch (Exception $e) {
            $code = $e->getCode();
            if ($code < 100 || $code > 599) {
                $code = Response::HTTP_INTERNAL_SERVER_ERROR;
            }
            $this->logger->error('Error in subscribeAuthor for user ID ' . $userId . ' and author ID ' . ($requestData["authorId"] ?? 'N/A') . ': ' . $e->getMessage() . ' with code: ' . $code);
            throw new InternalErrorException();
        }
        return $this->json(["message" => "Subscription added successfully!"], Response::HTTP_OK);
    }

    /**
    * Remove the authenticated user's author subscription; the JSON body contains `authorId`.
     * 
    * @param Request $request HTTP request containing the author ID
     * @return Response JSON response confirming unsubscription or error message
     */
    #[IsGranted('ROLE_VERIFIED')]
    #[Route('/api/subscription/unsubscribe/author', methods: ['DELETE'])]
    public function unSubscribeAuthor(Request $request): Response
    {
        $requestData = json_decode($request->getContent(), true);
        $user = $this->getUser();
        $userId = $user instanceof User ? $user->getId() : null;

        try{
            $this->authService->unsubscribeFromAuthor($requestData["authorId"], $userId);
        } catch (Exception $e) {
            $code = $e->getCode();
            if ($code < 100 || $code > 599) {
                $code = Response::HTTP_INTERNAL_SERVER_ERROR;
            }
            $this->logger->error('Error in unSubscribeAuthor for user ID ' . $userId . ' and author ID ' . ($requestData["authorId"] ?? 'N/A') . ': ' . $e->getMessage() . ' with code: ' . $code);
            throw new InternalErrorException();
        }
        return $this->json(["message" => "Subscription removed successfully!"], Response::HTTP_OK);
    }

    /**
    * Fetch subscriptions for the authenticated user.
     *
    * @param Request $request HTTP request; no query parameters or body are used
     * @return Response JSON response containing the subscriptions or error message
     */
    #[IsGranted('ROLE_VERIFIED')]
    #[Route('/api/subscription/fetchSubscriptions', methods: ['GET'])]
    public function fetchSubscriptions(Request $request): Response
    {
        $currentUser = $this->getUser();
        $userId = $currentUser instanceof User ? $currentUser->getId() : null;
        try {
            $user = $this->em->getRepository(User::class)->findOneBy(['id' => $userId]);
            if (!$user) {
                $this->logger->error("User not found for ID: " . $userId);
                throw new UserNotFoundException();
            }

            $subscriptions = ['authors' => [], 'domains' => []];

            foreach ($user->getSubscribedUsers()->toArray() as $author) {
                $subscriptions['authors'][] = [
                    'id' => $author->getId(),
                    'name' => trim($author->getFirstname() . ' ' . $author->getName()),
                ];
            }

            foreach ($user->getSubscribedCategories()->toArray() as $cat) {
                $subscriptions['domains'][] = [
                    'id' => $cat->getId(),
                    'name' => $cat->getName(),
                ];
            }

            return $this->json(["subscriptions" => $subscriptions], Response::HTTP_OK);
        } catch (Exception $e) {
            $code = $e->getCode();
            if ($code < 100 || $code > 599) {
                $code = Response::HTTP_INTERNAL_SERVER_ERROR;
            }
            $this->logger->error('Error in fetchSubscriptions for user ID ' . $userId . ': ' . $e->getMessage() . ' with code: ' . $code);
            throw new InternalErrorException();
        }
    }

    /**
    * Fetch users subscribed to the authenticated user as an author.
     * 
    * @param Request $request HTTP request; no query parameters or body are used
     * @return Response JSON response containing the list of subscribers or error message
     */
    #[IsGranted('ROLE_VERIFIED')]
    #[Route('/api/subscription/fetchSubscribers', methods: ['GET'])]
    public function fetchSubscribers(Request $request): Response
    {
        $currentUser = $this->getUser();
        $id = $currentUser instanceof User ? $currentUser->getId() : null;
        if (!$id) {
            $this->logger->error("User ID is missing in fetchSubscribers request from IP: " . $request->getClientIp());
            throw new BadRequestException();
        }
        try {
            $author = $this->em->getRepository(User::class)->findOneBy(['id' => $id]);
            if (!$author) {
                $this->logger->error("Author not found for ID: " . $id);
                throw new UserNotFoundException();
            }

            // Fetch subscribers strictly from the relation table.
            $rows = $this->em->getConnection()->createQueryBuilder()
                ->select('u.id', 'u.firstname', 'u.name')
                ->from('user_subscriptions', 'us')
                ->innerJoin('us', '"user"', 'u', 'u.id = us.subscriber_id')
                ->where('us.subscribed_user_id = :authorId')
                ->setParameter('authorId', $author->getId())
                ->executeQuery()
                ->fetchAllAssociative();

            $subscribers = array_map(static function (array $row) {
                return [
                    'id' => (int) $row['id'],
                    'name' => trim(($row['firstname'] ?? '') . ' ' . ($row['name'] ?? '')),
                ];
            }, $rows);
        } catch (Exception $e) {
            $code = $e->getCode();
            if ($code < 100 || $code > 599) {
                $code = Response::HTTP_INTERNAL_SERVER_ERROR;
            }
            $this->logger->error('Error in fetchSubscribers for user ID ' . $id . ': ' . $e->getMessage() . ' with code: ' . $code);
            throw new InternalErrorException();
        }
        return $this->json(["subscribers" => $subscribers], Response::HTTP_OK);
    }

    /**
    * Send a message to another user. The JSON body must include a solved ALTCHA payload.
     * 
     * @param Request $request HTTP request containing recipient ID, subject, and content of the message
     * @return Response JSON response confirming message was sent or error message
     */
    #[Route('/api/message', methods: ['POST'])]
    public function sendMessage(Request $request): Response
    {
        $requestData = json_decode($request->getContent(), true);
        $sender = $requestData["userEmail"] ?? $requestData['userId'] ?? ($request->getClientIp() ?? 'unknown');
        $this->rateLimitGuard->enforce($this->contactMessageIpLimiter, $request->getClientIp() ?? 'unknown', 'contact_message_ip', 'message', $request);
        $this->rateLimitGuard->enforce($this->contactMessageAccountLimiter, (string) $sender, 'contact_message_account', 'message', $request);

        // Anti-spam: require a solved ALTCHA proof-of-work challenge before sending any mail
        if (!$this->altchaService->verify($requestData["altcha"] ?? null)) {
            $this->logger->error('Captcha verification failed for message sending from ' . $sender . ' with IP: ' . $request->getClientIp());
            throw new BadRequestException();
        }

        try {
            $this->authService->sendMessage($requestData["authorId"], $requestData["subject"], $requestData["message"], isset($requestData["userEmail"]) ? $requestData["userEmail"] : $requestData['userId']);
        } catch (Exception $e) {
            $code = $e->getCode();
            if ($code < 100 || $code > 599) {             
                $code = Response::HTTP_INTERNAL_SERVER_ERROR;
            }
            $this->logger->error('Error in sendMessage for sender ' . $sender . ' and author ID ' . ($requestData["authorId"] ?? 'N/A') . ': ' . $e->getMessage() . ' with code: ' . $code);
            throw new InternalErrorException();
        }
        return $this->json(["message" => "Message sent successfully!"], Response::HTTP_OK);
    }

    /**
    * Send a message about a dataset request. The JSON body must include a solved ALTCHA payload.
     * 
     * @param Request $request HTTP request containing recipient ID, subject, and content of the message
     * @return Response JSON response confirming message was sent or error message
     */
    #[Route('/api/message/request', methods: ['POST'])]
    public function sendMessageRequest(Request $request): Response
    {
        $requestData = json_decode($request->getContent(), true);
        $sender = $requestData["userEmail"] ?? ($request->getClientIp() ?? 'unknown');
        $this->rateLimitGuard->enforce($this->contactMessageIpLimiter, $request->getClientIp() ?? 'unknown', 'contact_message_ip', 'message/request', $request);
        $this->rateLimitGuard->enforce($this->contactMessageAccountLimiter, (string) $sender, 'contact_message_account', 'message/request', $request);
        // Anti-spam: require a solved ALTCHA proof-of-work challenge before sending any mail
        if (!$this->altchaService->verify($requestData["altcha"] ?? null)) {
            $this->logger->error('Captcha verification failed for message request sending from ' . $sender . ' with IP: ' . $request->getClientIp());
            throw new BadRequestException();
        }
        try {
            $this->authService->sendMessageRequest($requestData["authorId"], $requestData["datasetId"], $requestData["message"], $requestData["userEmail"], $requestData['type'] === 'access_request');
        } catch (Exception $e) {
            $code = $e->getCode();
            if ($code < 100 || $code > 599) {             
                $code = Response::HTTP_INTERNAL_SERVER_ERROR;
            }
            $this->logger->error('Error in sendMessageRequest for sender ' . $sender . ' and author ID ' . ($requestData["authorId"] ?? 'N/A') . ': ' . $e->getMessage() . ' with code: ' . $code);
            throw new InternalErrorException();
        }
        return $this->json(["message" => "Message sent successfully!"], Response::HTTP_OK);
    }

    /**
     * Validate JWT token for authenticated routes
     * Checks if token is valid and not expired
     * 
     * @param Request $request HTTP request containing the Authorization header with the token
     * @return Response JSON response confirming token validity or error message
     */
    #[Route('/api/validate-token', methods: ['GET'])]
    public function validateToken(Request $request): Response
    {
        $token = $request->query->get('token');
        $datasetId = $request->query->get('datasetId');
        try {
            if (!$token) {
                $this->logger->error('validateToken: token parameter is missing.');
                throw new BadRequestException();
            }
            $this->authService->validateToken($token, $datasetId);
            return $this->json(["message" => "Token is valid!"], Response::HTTP_OK);
        } catch (Exception $e) {
            if ($e instanceof BadRequestException) {
                $this->logger->error('validateToken: Bad request - ' . $e->getMessage());
                throw $e; // Re-throw to return 400 Bad Request
            }
            $code = $e->getCode();
            if ($code < 100 || $code > 599) {
                $code = Response::HTTP_INTERNAL_SERVER_ERROR;
            }
            $this->logger->error('Error in validateToken for token ' . $token . ': ' . $e->getMessage() . ' with code: ' . $code);
            throw new InternalErrorException();
        }
    }

    /** 
     * Find users and datasets that needs to be dealt with
     * 
     * @param Request               $request        HTTP request with 'userId' query parameter
     * @param EntityManagerInterface $entityManager Doctrine entity manager
     * @return Response JSON response with users and datasets that needs to be dealt with 
     */
    #[IsGranted('ROLE_VERIFIED')]
    #[Route('/api/headerNotifications', methods: ['GET'])]
    public function headerNotifications(Request $request, EntityManagerInterface $entityManager): Response
    {
        $currentUser = $this->getUser();
        $userId = $currentUser instanceof User ? $currentUser->getId() : null;
        if (!$userId) {
            $this->logger->error('headerNotifications: userId parameter is missing or user is not authenticated.');
            throw $this->createAccessDeniedException();
        }
        $notifications = $this->authService->headerNotifications($userId, $entityManager);
        return $this->json(['reviewNotifications' => $notifications['review'], 'adminNotifications' => $notifications['admin']], Response::HTTP_OK);
    }
}