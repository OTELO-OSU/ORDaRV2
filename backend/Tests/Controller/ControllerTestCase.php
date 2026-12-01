<?php

namespace App\Tests\Controller;

use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Base test case for Symfony controllers extending AbstractController.
 *
 * AbstractController::json(), ::getUser() and ::isGranted() all read from the
 * internal service container. In a plain unit test that container is never
 * injected, so calling those helpers throws. This base class wires up a
 * minimal container with just the services those helpers need, without
 * requiring the full Symfony kernel to be booted.
 */
abstract class ControllerTestCase extends TestCase
{
    protected ?UserInterface $currentUser = null;
    protected bool $isGrantedResult = true;
    /** @var array<string, bool> attribute => granted */
    protected array $isGrantedMap = [];

    /**
     * Wires a minimal service container onto the controller so that
     * $this->json() / $this->getUser() / $this->isGranted() work.
     */
    protected function bootstrapController(AbstractController $controller): void
    {
        $container = new Container();

        $token = $this->createMock(TokenInterface::class);
        $token->method('getUser')->willReturnCallback(fn () => $this->currentUser);

        $tokenStorage = $this->createMock(TokenStorageInterface::class);
        $tokenStorage->method('getToken')->willReturnCallback(fn () => $this->currentUser ? $token : null);
        $container->set('security.token_storage', $tokenStorage);

        $authChecker = $this->createMock(AuthorizationCheckerInterface::class);
        $authChecker->method('isGranted')->willReturnCallback(
            function (string $attribute) {
                return $this->isGrantedMap[$attribute] ?? $this->isGrantedResult;
            }
        );
        $container->set('security.authorization_checker', $authChecker);

        $controller->setContainer($container);
    }

    protected function setAuthenticatedUser(?UserInterface $user): void
    {
        $this->currentUser = $user;
    }

    protected function grant(string $attribute, bool $granted): void
    {
        $this->isGrantedMap[$attribute] = $granted;
    }

    /**
     * Sets a private/protected/uninitialized property on an object via reflection.
     * Used mainly to populate custom exception classes whose exact constructor
     * signature isn't known from the controller alone.
     */
    protected function setProperty(object $object, string $property, mixed $value): void
    {
        $ref = new \ReflectionObject($object);
        if (!$ref->hasProperty($property)) {
            return;
        }
        $prop = $ref->getProperty($property);
        $prop->setValue($object, $value);
    }

    /**
     * Decodes a JsonResponse body back into an array for assertions.
     */
    protected function decode(\Symfony\Component\HttpFoundation\Response $response): mixed
    {
        return json_decode($response->getContent(), true);
    }
}