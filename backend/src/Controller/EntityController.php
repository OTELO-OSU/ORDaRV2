<?php
namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Doctrine\ORM\EntityManagerInterface;
use App\Entity\Entity;
use App\Command\UpdateEntityRorIdsCommand;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Command\Command;
use FOS\ElasticaBundle\Finder\PaginatedFinderInterface;
use App\Service\DataSetService;
use App\Exception\BadRequestException;
use App\Exception\NameAlreadyUsedException;

/**
 * Handles entity administration and lookup endpoints.
 *
 * ROR update workflow (all require ROLE_ADMIN):
 * - searchRorUpdate()      POST /api/ror/update/search: Run the ROR synchronization command.
 * - rorUpdate()            GET /api/ror/update: List entities with pending ROR ID suggestions.
 * - acceptRorUpdate()      POST /api/ror/update/accept: Accept the suggested ROR ID for a JSON `name`.
 * - deleteRorUpdate()      POST /api/ror/update/delete: Reject the suggested ROR ID for a JSON `name`.
 *
 * Entity administration (requires ROLE_ADMIN):
 * - editEntity()   POST /api/entity/edit: Update an entity from JSON fields `id`, `name`, `enName`, `category`, and `employer`; `rorId` and `acronym` are optional.
 * - addEntity()    POST /api/entity/add: Create an entity from JSON fields `name`, `enName`, `category`, and `employer`; `rorId` and `acronym` are optional.
 */
final class EntityController extends AbstractController
{

      public function __construct(
        private EntityManagerInterface $entityManager,
        private UpdateEntityRorIdsCommand $updateEntityRorIdsCommand,
        private PaginatedFinderInterface $finder,
        private DataSetService $datasetService,
        private \Psr\Log\LoggerInterface $logger
    ) {
    }

    #[isGranted('ROLE_ADMIN')]
    #[Route('/api/ror/update/search', methods:['POST'])]
    public function searchRorUpdate(Request $request): Response
    {
        try {
            $input = new ArrayInput([]);
            $output = new BufferedOutput();
            $exitCode = $this->updateEntityRorIdsCommand->run($input, $output);

            if ($exitCode !== Command::SUCCESS) {
                return $this->json('error: command failed - ' . $output->fetch(), 500);
            }
        } catch (\Exception $e) {
            return $this->json('error: ' . $e->getMessage(), 500);
        }
        return $this->json('success');
    }

    /**
     * Find all entities with pending ROR ID updates (suggestion_ROR_id not null and different from ROR_id).
     */
    #[isGranted('ROLE_ADMIN')]
    #[Route('/api/ror/update', methods:['GET'])]
    public function rorUpdate(Request $request): Response
    {
        // Find all entities that have a suggestion_ROR_id that is not null and not empty and different from ROR_id
        $qb = $this->entityManager->getRepository(Entity::class)->createQueryBuilder('e');
        $entities = $qb->where('e.suggestion_ROR_id IS NOT NULL')
                        ->andWhere("e.suggestion_ROR_id != ''")
                        ->andWhere(
                            $qb->expr()->orX(
                                $qb->expr()->isNull('e.ROR_id'),
                                $qb->expr()->neq('e.ROR_id', 'e.suggestion_ROR_id')
                            )
                        )
                        ->getQuery()
                        ->getResult(); 
    
        return $this->json($entities);
    
    }

    /**
     * Accept a ROR ID update for an entity by setting its ROR_id to the suggestion_ROR_id.
     * Expects a 'name' query parameter to identify the entity.
     * 
     * @param Request $request The HTTP request object containing query parameters.
     * @return Response A JSON response indicating success or error.
     */
    #[isGranted('ROLE_ADMIN')]
    #[Route('/api/ror/update/accept', methods:['POST'])]
    public function acceptRorUpdate(Request $request): Response
    {
        try{
            $data = $request->toArray(); // parses JSON body into an array
            $entity = $this->entityManager->getRepository(Entity::class)->findOneBy(['name' => $data['name']]);
            if (!$entity) {
                return $this->json('error: entity not found', 404);
            }
            $entity->setRORId($entity->getSuggestionRORId());
            $this->entityManager->flush();
        } catch (\Exception $e) {
            return $this->json('error: ' . $e->getMessage(), 500);
        }

        // Update datacite for linked dataset to reflect the change
        $boolQuery = new \Elastica\Query\BoolQuery();
        $boolQuery->addShould(new \Elastica\Query\Term(['metadata.auteur.institution' => (string) $entity->getId()]));
        $boolQuery->addShould(new \Elastica\Query\Term(['metadata.publisher' => (string) $entity->getId()]));
        $boolQuery->addShould(new \Elastica\Query\Term(['metadata.fundings' => (string) $entity->getId()]));

        $datasets = $this->finder->find($boolQuery, 10000);

        foreach ($datasets as $dataset) {
            $this->datasetService->updateDataciteVersion($dataset);
        }

        return $this->json('success');
        
    }

    /**
     * Delete a ROR ID update suggestion for an entity by clearing its suggestion_ROR_id.
     * Expects a 'name' query parameter to identify the entity.
     * 
     * @param Request $request The HTTP request object containing query parameters.
     * @return Response A JSON response indicating success or error.
     */
    #[isGranted('ROLE_ADMIN')]
    #[Route('/api/ror/update/delete', methods:['POST'])]
    public function deleteRorUpdate(Request $request): Response
    {
        try{
            $data = $request->toArray(); // parses JSON body into an array
            $entity = $this->entityManager->getRepository(Entity::class)->findOneBy(['name' => $data['name']]);
            if (!$entity) {
                return $this->json('error: entity not found', 404);
            }
            $rejectedROR = $entity->getRejectedROR() ?? [];
            $rejectedROR[] = $entity->getSuggestionRORId();
            $entity->setRejectedROR($rejectedROR);
            $entity->setSuggestionRORId('');
            
            $this->entityManager->flush();
        } catch (\Exception $e) {
            return $this->json('error: ' . $e->getMessage(), 500);
        }
        return $this->json('success');
        
    }

    /**
     * Edit an existing entity's name (admin only).
     * 
     * @param Request $request The HTTP request containing 'id' and 'name' parameters
     * @param EntityManagerInterface $entityManager Doctrine entity manager for DB operations
     * @return Response JSON response indicating success or error
     */
    #[IsGranted('ROLE_ADMIN')]
    #[Route('/api/entity/edit', methods: ['POST'])]
    public function editEntity(Request $request, EntityManagerInterface $entityManager): Response
    {        
        $data = json_decode($request->getContent(), true);
        $entityId = $data['id'] ?? null;
        $newName = $data['name'] ?? null;
        $newEnName = $data['enName'] ?? null;
        $newRorId = $data['rorId'] ?? null;
        $newAcronym = $data['acronym'] ?? null;
        $newCategoryId = $data['category'] ?? null;
        $newEmployerStat = $data['employer'] ?? null;
        if (!$entityId || !$newName || !$newEnName || !$newCategoryId || $newEmployerStat === null) {
            $this->logger->error('Missing parameters for entity edit', ['data' => $data]);
            throw new BadRequestException();
        }
        $Entity = $entityManager->getRepository('App\Entity\Entity')->find($entityId);
        if (!$Entity) {
            $this->logger->error('Entity not found for editEntity endpoint from IP: ' . $request->getClientIp());
            throw $this->createNotFoundException();
        }
        $entityCategoryRepository = $entityManager->getRepository('App\Entity\UniCategory');
        $category = $entityCategoryRepository->find($newCategoryId);
        if(!$category) {
            $this->logger->error('Category not found for addEntity endpoint from IP: ' . $request->getClientIp());
            throw $this->createNotFoundException();
        }
        $Entity->setName($newName);
        $Entity->setEnName($newEnName);
        $Entity->setRorId($newRorId);
        $Entity->setAcronym($newAcronym);
        $Entity->setCategory($category);
        $Entity->setEmployer($newEmployerStat);
        $entityManager->flush();
        return $this->json(['message' => 'Entity updated successfully'], Response::HTTP_OK);
    }

    /**
     * Add a new entity to the database (admin only).
     * 
     * @param Request $request The HTTP request containing 'name' parameter
     * @param EntityManagerInterface $entityManager Doctrine entity manager for DB operations
     * @return Response JSON response indicating success or error
     */
    #[IsGranted('ROLE_ADMIN')]
    #[Route('/api/entity/add', methods: ['POST'])]
    public function addEntity(Request $request, EntityManagerInterface $entityManager): Response
    {        
        $data = json_decode($request->getContent(), true);
        $name = $data['name'] ?? null;
        $enName = $data['enName'] ?? null;
        $rorId = $data['rorId'] ?? null; // Optional ROR ID for the entity
        $acronym = $data['acronym'] ?? null; // Optional acronym for the entity
        $categoryId = $data['category'] ?? null;
        $employer = $data['employer'] ?? null;
        if (!$name || !$categoryId || $employer === null || !$enName) {
            $this->logger->error('Missing name parameter for addEntity endpoint from IP: ' . $request->getClientIp());
            throw new BadRequestException();
        }
        $existingEntity = $entityManager->getRepository('App\Entity\Entity')->findOneBy(['name' => $name]);
        $existingEnEntity = $entityManager->getRepository('App\Entity\Entity')->findOneBy(['en_name' => $enName]);
        if ($rorId) {
            $existingRorEntity = $entityManager->getRepository('App\Entity\Entity')->findOneBy(['ROR_id' => $rorId]);
            if ($existingRorEntity) {
                $this->logger->error('Entity with this ROR ID already exists for addEntity endpoint from IP: ' . $request->getClientIp());
                return $this->json(['error' => 'An entity with this ROR ID already exists.'], Response::HTTP_CONFLICT);
            }
        }
        if ($existingEntity) {
            $this->logger->error('Entity with this name already exists for addEntity endpoint from IP: ' . $request->getClientIp());
            throw new NameAlreadyUsedException();
        }
        if ($existingEnEntity) {
            $this->logger->error('Entity with this English name already exists for addEntity endpoint from IP: ' . $request->getClientIp());
            throw new NameAlreadyUsedException();
        }
        $entity = new \App\Entity\Entity();
        $entity->setName($name);
        $entityCategoryRepository = $entityManager->getRepository('App\Entity\UniCategory');
        $category = $entityCategoryRepository->find($categoryId);
        if(!$category) {
            $this->logger->error('Category not found for addEntity endpoint from IP: ' . $request->getClientIp());
            throw $this->createNotFoundException();
        }
       $entity->setEnName($enName);
        if ($rorId) $entity->setRorId($rorId);
        if ($acronym) $entity->setAcronym($acronym);
        $entity->setCategory($category);
        $entity->setEmployer($employer);
        $entityManager->persist($entity);
        try{
            $entityManager->flush();
            return $this->json(['message' => 'Entity added successfully', 'entity' => ['id' => $entity->getId(), 'name' => $entity->getName()]], Response::HTTP_CREATED);
        } catch (\Exception $e) {
            if ($e instanceof \Doctrine\DBAL\Exception\UniqueConstraintViolationException) {
                $this->logger->error('Unique constraint violation while adding entity: ' . $e->getMessage() . ' from IP: ' . $request->getClientIp());
                return $this->json(['error' => 'An entity with this name already exists.'], Response::HTTP_CONFLICT);
            }
            $this->logger->error('Error adding entity: ' . $e->getMessage() . ' from IP: ' . $request->getClientIp());
            return $this->json(['error' => 'An error occurred while adding the entity.'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }
}