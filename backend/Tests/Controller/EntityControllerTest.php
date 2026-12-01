<?php

namespace App\Tests\Controller;

use App\Command\UpdateEntityRorIdsCommand;
use App\Controller\EntityController;
use App\Entity\Entity;
use App\Entity\Dataset;
use App\Service\DataSetService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use FOS\ElasticaBundle\Finder\PaginatedFinderInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use APP\Exception\BadRequestException;

/**
 * @covers \App\Controller\EntityController
 */
class EntityControllerTest extends ControllerTestCase
{
    private EntityManagerInterface&\PHPUnit\Framework\MockObject\MockObject $entityManager;
    private UpdateEntityRorIdsCommand&\PHPUnit\Framework\MockObject\MockObject $command;
    private PaginatedFinderInterface&\PHPUnit\Framework\MockObject\MockObject $finder;
    private DataSetService&\PHPUnit\Framework\MockObject\MockObject $datasetService;
    private \Psr\Log\LoggerInterface&\PHPUnit\Framework\MockObject\MockObject $logger;
    private EntityController $controller;

    protected function setUp(): void
    {
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $this->command = $this->createMock(UpdateEntityRorIdsCommand::class);
        $this->finder = $this->createMock(PaginatedFinderInterface::class);
        $this->datasetService = $this->createMock(DataSetService::class);
        $this->logger = $this->createMock(\Psr\Log\LoggerInterface::class);

        $this->controller = new EntityController(
            $this->entityManager,
            $this->command,
            $this->finder,
            $this->datasetService,
            $this->logger
        );
        $this->bootstrapController($this->controller);
        $this->grant('ROLE_ADMIN', true);
    }

    // ---------------------------------------------------------------
    // searchRorUpdate()
    // ---------------------------------------------------------------

    public function testSearchRorUpdateReturnsSuccessWhenCommandSucceeds(): void
    {
        $this->command->method('run')->willReturn(Command::SUCCESS);

        $response = $this->controller->searchRorUpdate(new Request());

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('success', $this->decode($response));
    }

    public function testSearchRorUpdateReturns500WhenCommandFails(): void
    {
        $this->command->method('run')->willReturn(Command::FAILURE);

        $response = $this->controller->searchRorUpdate(new Request());

        self::assertSame(500, $response->getStatusCode());
        self::assertStringContainsString('error: command failed', $this->decode($response));
    }

    public function testSearchRorUpdateReturns500OnException(): void
    {
        $this->command->method('run')->willThrowException(new \RuntimeException('boom'));

        $response = $this->controller->searchRorUpdate(new Request());

        self::assertSame(500, $response->getStatusCode());
        self::assertStringContainsString('error: boom', $this->decode($response));
    }

    // ---------------------------------------------------------------
    // rorUpdate()
    // ---------------------------------------------------------------

    public function testRorUpdateReturnsPendingEntities(): void
    {
        $expected = [$this->createMock(Entity::class)];

        $query = $this->createMock(Query::class);
        $query->method('getResult')->willReturn($expected);

        $qb = $this->createMock(QueryBuilder::class);
        $qb->method('where')->willReturnSelf();
        $qb->method('andWhere')->willReturnSelf();
        $qb->method('expr')->willReturn(new \Doctrine\ORM\Query\Expr());
        $qb->method('getQuery')->willReturn($query);

        $repository = $this->createMock(EntityRepository::class);
        $repository->method('createQueryBuilder')->with('e')->willReturn($qb);

        $this->entityManager->method('getRepository')->with(Entity::class)->willReturn($repository);

        $response = $this->controller->rorUpdate(new Request());

        self::assertSame(200, $response->getStatusCode());
    }

    // ---------------------------------------------------------------
    // acceptRorUpdate()
    // ---------------------------------------------------------------

    public function testAcceptRorUpdateReturns404WhenEntityNotFound(): void
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findOneBy')->with(['name' => 'Unknown Org'])->willReturn(null);
        $this->entityManager->method('getRepository')->with(Entity::class)->willReturn($repository);

        $this->finder->expects(self::never())->method('find');

        $request = Request::create('/api/ror/update/accept', 'POST', [], [], [], [], json_encode(['name' => 'Unknown Org']));
        $response = $this->controller->acceptRorUpdate($request);

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('error: entity not found', $this->decode($response));
    }

    public function testAcceptRorUpdateSetsRorIdAndUpdatesLinkedDatasets(): void
    {
        $entity = $this->createMock(Entity::class);
        $entity->method('getId')->willReturn(42);
        $entity->method('getSuggestionRORId')->willReturn('https://ror.org/new-id');
        $entity->expects(self::once())->method('setRORId')->with('https://ror.org/new-id');

        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findOneBy')->with(['name' => 'Acme University'])->willReturn($entity);
        $this->entityManager->method('getRepository')->with(Entity::class)->willReturn($repository);
        $this->entityManager->expects(self::once())->method('flush');

        $dataset1 = $this->createMock(Dataset::class);
        $dataset2 = $this->createMock(Dataset::class);
        $this->finder->expects(self::once())->method('find')->willReturn([$dataset1, $dataset2]);

        $this->datasetService->expects(self::exactly(2))
            ->method('updateDataciteVersion')
            ->with(self::logicalOr($dataset1, $dataset2));

        $request = Request::create('/api/ror/update/accept', 'POST', [], [], [], [], json_encode(['name' => 'Acme University']));
        $response = $this->controller->acceptRorUpdate($request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('success', $this->decode($response));
    }

    public function testAcceptRorUpdateReturns500OnPersistenceException(): void
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findOneBy')->willThrowException(new \RuntimeException('db down'));
        $this->entityManager->method('getRepository')->willReturn($repository);

        $request = Request::create('/api/ror/update/accept', 'POST', [], [], [], [], json_encode(['name' => 'Acme University']));
        $response = $this->controller->acceptRorUpdate($request);

        self::assertSame(500, $response->getStatusCode());
        self::assertStringContainsString('error: db down', $this->decode($response));
    }

    // ---------------------------------------------------------------
    // deleteRorUpdate()
    // ---------------------------------------------------------------

    public function testDeleteRorUpdateReturns404WhenEntityNotFound(): void
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findOneBy')->willReturn(null);
        $this->entityManager->method('getRepository')->willReturn($repository);

        $request = Request::create('/api/ror/update/delete', 'POST', [], [], [], [], json_encode(['name' => 'Unknown']));
        $response = $this->controller->deleteRorUpdate($request);

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('error: entity not found', $this->decode($response));
    }

    public function testDeleteRorUpdateAppendsRejectionAndClearsSuggestion(): void
    {
        $entity = $this->createMock(Entity::class);
        $entity->method('getRejectedROR')->willReturn(['https://ror.org/old-rejected']);
        $entity->method('getSuggestionRORId')->willReturn('https://ror.org/rejected-now');
        $entity->expects(self::once())
            ->method('setRejectedROR')
            ->with(['https://ror.org/old-rejected', 'https://ror.org/rejected-now']);
        $entity->expects(self::once())->method('setSuggestionRORId')->with('');

        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findOneBy')->with(['name' => 'Acme University'])->willReturn($entity);
        $this->entityManager->method('getRepository')->willReturn($repository);
        $this->entityManager->expects(self::once())->method('flush');

        $request = Request::create('/api/ror/update/delete', 'POST', [], [], [], [], json_encode(['name' => 'Acme University']));
        $response = $this->controller->deleteRorUpdate($request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('success', $this->decode($response));
    }

    public function testDeleteRorUpdateHandlesNullRejectedRorList(): void
    {
        $entity = $this->createMock(Entity::class);
        $entity->method('getRejectedROR')->willReturn(null);
        $entity->method('getSuggestionRORId')->willReturn('https://ror.org/first-rejection');
        $entity->expects(self::once())
            ->method('setRejectedROR')
            ->with(['https://ror.org/first-rejection']);

        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findOneBy')->willReturn($entity);
        $this->entityManager->method('getRepository')->willReturn($repository);

        $request = Request::create('/api/ror/update/delete', 'POST', [], [], [], [], json_encode(['name' => 'Acme University']));
        $response = $this->controller->deleteRorUpdate($request);

        self::assertSame(200, $response->getStatusCode());
    }

    public function testDeleteRorUpdateReturns500OnException(): void
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findOneBy')->willThrowException(new \RuntimeException('db down'));
        $this->entityManager->method('getRepository')->willReturn($repository);

        $request = Request::create('/api/ror/update/delete', 'POST', [], [], [], [], json_encode(['name' => 'Acme University']));
        $response = $this->controller->deleteRorUpdate($request);

        self::assertSame(500, $response->getStatusCode());
    }


    // ---------------------------------------------------------------
    // editEntity()
    // ---------------------------------------------------------------

    public function testEditEntityReturns404WhenEntityNotFound(): void
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('find')->willReturn(null);
        $this->entityManager->method('getRepository')->willReturn($repository);

        $request = Request::create('/api/entity/edit', 'POST', [], [], [], [], json_encode([
                'id' => 999,
                'name' => 'New Name', 
                'enName' => 'New English Name',
                'rorId' => 'https://ror.org/new-id', 
                'acronym' => 'NU',
                'category' => 1,
                'employer' => true
        ]));
        self::expectException(NotFoundHttpException::class);
        $this->controller->editEntity($request, $this->entityManager);
    }

    public function testEditEntityUpdatesEntityAndFlushes(): void
    {
        $entity = $this->createMock(Entity::class);
        $entity->expects(self::once())->method('setName')->with('New Name');

        $category = $this->createMock(\App\Entity\UniCategory::class);

        $entityRepository = $this->createMock(EntityRepository::class);
        $entityRepository->method('find')->with(999)->willReturn($entity);

        $categoryRepository = $this->createMock(EntityRepository::class);
        $categoryRepository->method('find')->with(1)->willReturn($category);

        $this->entityManager->method('getRepository')->willReturnMap([
            ['App\Entity\Entity', $entityRepository],
            ['App\Entity\UniCategory', $categoryRepository],
        ]);
        $this->entityManager->expects(self::once())->method('flush');

        $request = Request::create('/api/entity/edit', 'POST', [], [], [], [], json_encode([
            'name' => 'New Name', 'id' => 999, 'enName' => 'New English Name',
            'rorId' => 'https://ror.org/new-id', 'acronym' => 'NU',
            'category' => 1, 'employer' => true,
        ]));
        $response = $this->controller->editEntity($request, $this->entityManager);

        self::assertSame(200, $response->getStatusCode());
    }

    public function testEditEntityReturns400WhenNoNameProvided(): void
    {
        $request = Request::create('/api/entity/edit', 'POST', [], [], [], [], json_encode([]));
        self::ExpectException(BadRequestException::class);
        $this->controller->editEntity($request, $this->entityManager);
    }

    // ---------------------------------------------------------------
    // AddEntity()
    // ---------------------------------------------------------------

    public function testAddEntityCreatesNewEntityAndFlushes(): void
    {
        $category = $this->createMock(\App\Entity\UniCategory::class);

        $entityRepository = $this->createMock(EntityRepository::class);
        $entityRepository->method('findOneBy')->willReturn(null); // no name clash

        $categoryRepository = $this->createMock(EntityRepository::class);
        $categoryRepository->method('find')->with(1)->willReturn($category);

        $this->entityManager->method('getRepository')->willReturnMap([
            ['App\Entity\Entity', $entityRepository],
            ['App\Entity\UniCategory', $categoryRepository],
        ]);
        $this->entityManager->expects(self::once())->method('persist');
        $this->entityManager->expects(self::once())->method('flush');

        $request = Request::create('/api/entity/add', 'POST', [], [], [], [], json_encode([
            'name' => 'New Entity', 'enName' => 'New English Name',
            'rorId' => 'https://ror.org/new-id', 'acronym' => 'NU',
            'category' => 1, 'employer' => true,
        ]));
        $response = $this->controller->addEntity($request, $this->entityManager);

        self::assertSame(201, $response->getStatusCode());
    }

    public function testAddEntityReturns400WhenNoNameProvided(): void
    {
        $request = Request::create('/api/entity/add', 'POST', [], [], [], [], json_encode([]));
        self::expectException(BadRequestException::class);
        $this->controller->addEntity($request, $this->entityManager);
    }

    public function testAddEntityReturnsConflictWhenNameAlreadyUsed(): void
    {
        $entity = $this->createMock(\App\Entity\Entity::class);
        $category = $this->createMock(\App\Entity\UniCategory::class);

        $entityRepository = $this->createMock(EntityRepository::class);
        $entityRepository->method('findOneBy')->willReturnCallback(
            function (array $criteria) use ($entity) {
                // Only the 'name' lookup should find a conflicting entity.
                if (array_key_exists('name', $criteria)) {
                    return $entity;
                }
                return null; // en_name and ROR_id lookups find nothing
            }
        );

        $categoryRepository = $this->createMock(EntityRepository::class);
        $categoryRepository->method('find')->with(1)->willReturn($category);

        $this->entityManager->method('getRepository')->willReturnMap([
            ['App\Entity\Entity', $entityRepository],
            ['App\Entity\UniCategory', $categoryRepository],
        ]);
        $this->entityManager->expects(self::never())->method('persist');
        $this->entityManager->expects(self::never())->method('flush');

        $request = Request::create('/api/entity/add', 'POST', [], [], [], [], json_encode([
            'name' => 'New Entity', 'enName' => 'New English Name',
            'rorId' => 'https://ror.org/new-id', 'acronym' => 'NU',
            'category' => 1, 'employer' => true,
        ]));

        $this->expectException(\App\Exception\NameAlreadyUsedException::class);
        $this->controller->addEntity($request, $this->entityManager);
    }

}