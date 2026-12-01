<?php

namespace App\Tests\Controller;

use App\Entity\Entity;
use App\Entity\UniCategory;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Functional tests for EntityController security (ROLE_ADMIN enforcement).
 *
 * These go through the real HTTP kernel so the #[IsGranted('ROLE_ADMIN')]
 * listener actually runs, unlike the unit tests in EntityControllerTest.
 */
class EntityControllerAccessTest extends WebTestCase
{
    private \Symfony\Bundle\FrameworkBundle\KernelBrowser $client;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);

        // Start a transaction that wraps the whole test.
        $this->entityManager->getConnection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        $connection = $this->entityManager->getConnection();
        if ($connection->isTransactionActive()) {
            $connection->rollBack();
        }

        // Doctrine can close the EntityManager after certain errors (e.g. a
        // caught ORM exception mid-test); if that happened, replace it so
        // the next test gets a fresh, usable EM from the container.
        if (!$this->entityManager->isOpen()) {
            static::getContainer()->set(
                EntityManagerInterface::class,
                $this->entityManager = static::getContainer()->get('doctrine')->resetManager()
            );
        }

        parent::tearDown();
    }

    private function createUser(bool $isAdmin): User
    {
        $user = new User();
        $user->setEmail(($isAdmin ? 'admin' : 'user') . '-' . uniqid() . '@example.test');
        $user->setRoles($isAdmin ? ['ROLE_ADMIN'] : ['ROLE_USER']);
        $user->setPassword('irrelevant-for-this-test');
        $user->setMailValidation(true);
        $user->setName('Test');
        $user->setFirstname('User');
        $user->setResearchField([1,2]);
        $user->setInstitution(1);


        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $user;
    }

    private function createCategory(): UniCategory
    {
        $category = new UniCategory();
        $category->setName('Test Category');

        $this->entityManager->persist($category);
        $this->entityManager->flush();

        return $category;
    }

    // ---------------------------------------------------------------
    // editEntity() — security
    // ---------------------------------------------------------------

    public function testEditEntityReturns403WhenUserNotAdmin(): void
    {
        $user = $this->createUser(isAdmin: false);
        $category = $this->createCategory();

        $entity = new Entity();
        $entity->setName('Original Name');
        $entity->setEnName('Original English Name');
        $entity->setCategory($category);
        $entity->setEmployer(true);
        $this->entityManager->persist($entity);
        $this->entityManager->flush();

        $this->client->loginUser($user);

        $this->client->request(
            'POST',
            '/api/entity/edit',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode([
                'id' => $entity->getId(),
                'name' => 'New Name',
                'enName' => 'New English Name',
                'rorId' => 'https://ror.org/new-id',
                'acronym' => 'NU',
                'category' => $category->getId(),
                'employer' => true,
            ])
        );

        self::assertSame(403, $this->client->getResponse()->getStatusCode());

        // Confirm nothing was actually changed.
        $this->entityManager->refresh($entity);
        self::assertSame('Original Name', $entity->getName());
    }

    public function testEditEntitySucceedsWhenUserIsAdmin(): void
    {
        $admin = $this->createUser(isAdmin: true);
        $category = $this->createCategory();

        $entity = new Entity();
        $entity->setName('Original Name');
        $entity->setEnName('Original English Name');
        $entity->setCategory($category);
        $entity->setEmployer(true);
        $this->entityManager->persist($entity);
        $this->entityManager->flush();

        $this->client->loginUser($admin);

        $this->client->request(
            'POST',
            '/api/entity/edit',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode([
                'id' => $entity->getId(),
                'name' => 'New Name',
                'enName' => 'New English Name',
                'rorId' => 'https://ror.org/new-id',
                'acronym' => 'NU',
                'category' => $category->getId(),
                'employer' => true,
            ])
        );

        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        $this->entityManager->refresh($entity);
        self::assertSame('New Name', $entity->getName());
    }

    public function testEditEntityReturns401WhenAnonymous(): void
    {
        $category = $this->createCategory();

        $entity = new Entity();
        $entity->setName('Original Name');
        $entity->setEnName('Original English Name');
        $entity->setCategory($category);
        $entity->setEmployer(true);
        $this->entityManager->persist($entity);
        $this->entityManager->flush();

        // No loginUser() call — unauthenticated request.
        $this->client->request(
            'POST',
            '/api/entity/edit',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode([
                'id' => $entity->getId(),
                'name' => 'New Name',
                'enName' => 'New English Name',
                'category' => $category->getId(),
                'employer' => true,
            ])
        );

        self::assertSame(401, $this->client->getResponse()->getStatusCode());
    }

    // ---------------------------------------------------------------
    // addEntity() — security
    // ---------------------------------------------------------------

    public function testAddEntityReturns403WhenUserNotAdmin(): void
    {
        $user = $this->createUser(isAdmin: false);
        $category = $this->createCategory();

        $this->client->loginUser($user);

        $this->client->request(
            'POST',
            '/api/entity/add',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode([
                'name' => 'New Entity',
                'enName' => 'New English Name',
                'rorId' => 'https://ror.org/new-id',
                'acronym' => 'NU',
                'category' => $category->getId(),
                'employer' => true,
            ])
        );

        self::assertSame(403, $this->client->getResponse()->getStatusCode());

        $created = $this->entityManager->getRepository(Entity::class)
            ->findOneBy(['name' => 'New Entity']);
        self::assertNull($created);
    }

    public function testAddEntitySucceedsWhenUserIsAdmin(): void
    {
        $admin = $this->createUser(isAdmin: true);
        $category = $this->createCategory();

        $this->client->loginUser($admin);

        $this->client->request(
            'POST',
            '/api/entity/add',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode([
                'name' => 'New Entity',
                'enName' => 'New English Name',
                'rorId' => 'https://ror.org/new-id',
                'acronym' => 'NU',
                'category' => $category->getId(),
                'employer' => true,
            ])
        );

        self::assertSame(201, $this->client->getResponse()->getStatusCode());

        $created = $this->entityManager->getRepository(Entity::class)
            ->findOneBy(['name' => 'New Entity']);
        self::assertNotNull($created);
    }
}