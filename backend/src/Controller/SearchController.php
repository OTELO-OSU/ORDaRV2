<?php
namespace App\Controller;

use App\Entity\User;
use App\Entity\Dataset;
use App\Security\Voter\DatasetVoter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\HttpFoundation\Request;
use Psr\Log\LoggerInterface;
use App\Service\SearchService;
use App\Service\AutocompletionService;
use App\Service\EarthPortalAnnotatorService;
use App\Service\RateLimitGuard;
use App\Repository\CategoryRepository;
use App\Repository\EntityRepository;
use App\Exception\InternalErrorException;
use App\Exception\BadRequestException;
use App\Exception\NameAlreadyUsedException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use App\Repository\DatasetTokenAccessRepository;

/**
 * SearchController - Handles all search-related HTTP requests
 *
 * Search & Autocomplete Methods:
 * - index()                       : GET  /                                       - Render home page with available categories                        - request:{/}
 * - apiSearch()                   : GET  /api/semantic-search                    - Perform semantic (KNN) search with optional filters and facets    - request:{q,?facets['key'], ?startdate, ?endDate, ?startSampleDate, ?endSampleDate} // key in facets can be any field in the facet_fields in config services.yaml
 * - apiCategorySearch()           : GET  /api/category-search/{category}         - Category-based search with facets/date filters                    - request:{q,?facets['key'], ?startdate, ?endDate, ?startSampleDate, ?endSampleDate} // key in facets can be any field in the facet_fields in config services.yaml
 * - mapSearch()                   : GET  /api/data/mapSearch                     - Geo-spatial search with optional text and facet filters           - request:{q,?facets['key'], ?startdate, ?endDate, ?startSampleDate, ?endSampleDate, ?geoText, minLat maxLat, minLng maxLng} // key in facets can be any field in the facet_fields in config services.yaml
 * - apiAutocompletion()           : GET  /api/autocompletion                     - Provide autocomplete suggestions                                  - request:{q, limit} // limit for the number of results returned
 * - apiUsersAutocompletion()      : GET  /api/autocompletion/users               - Provide user autocomplete suggestions                             - request:{q, limit}
 * - keywordAnnotatorSuggestions() : GET  /api/autocompletion/annotator-keywords  - EarthPortal annotator keyword suggestions                         - request:{title, subtitle, description, limit}
 * - keywordSuggestions()          : GET  /api/autocompletion/search-keywords     - Provide keyword suggestions using earthPortal api                 - request:{keyword, limit, datasetID}
 * - keywordCheck()                : GET  /api/autocompletion/keyword-check       - Check if a keyword is valid                                       - request:{keyword, limit, id} // dataset id
 * 
 * Dataset Lookup Methods:
 * - search()                      : GET  /api/data/search                  - Return datasets for the authenticated user                         - request:{}
 * - searchById()                  : GET  /api/data/searchById              - Lookup dataset by id                                              - request:{datasetId}
 * - searchDuplicate()             : GET  /api/data/searchDuplicate         - Detect duplicates by title/filename                               - request:{title} or {filename}
 * - searchVersioning()            : GET  /api/data/searchVersioning        - Get version history for a dataset                                 - request:{datasetId}
 * - searchSimilarDocuments()      : GET  /api/data/searchSimilarDocuments  - Find similar datasets via vector similarity                       - request:{datasetId}
 * - findRelatedToUser()           : GET  /api/data/findRelatedToUser       - Find datasets related to a user                                   - request:{userId}
 *
 * Entity, Category & Author Lookup Methods:
 * - searchByName()                : GET  /api/authors/searchByName         - Find authors by title or author name                              - request:{name}
 * - getInfoFromId()               : GET  /api/authors/getInfoFromId        - Get author profile and associated datasets by author ID           - request:{id}
 * - getList()                     : GET  /api/entity/list                  - Get entity list by type (users, categories, etc.)                 - request:{employer} // employer = 0/1/all for institutions only, funders only, all
 * - getAffiliationName()          : GET  /api/entity/name                  - Get affiliation name from entity id                               - request:{id}
 * - getUniCategory()              : GET  /api/entity/categories            - Get entity categories from database                               - request:{/}
 * - editCategory()                : POST /api/category/edit                - Edit an existing category                                         - request:{id, name} // name = new scientific domain name
 * - addCategory()                 : POST /api/category/add                 - Add a new category                                                - request:{name}
 * - allCategories()               : GET  /api/category/all                 - Return all available categories as JSON list                      - request:{/}
 * - allEntities()                 : GET  /api/entity/all                   - Return all available entities as JSON list                        - request:{/}
 * - getLinkedCategories()         : GET  /api/category/linked              - Return only categories linked to existing datasets                - request:{/}
 * - allEntityCategories()         : GET  /api/entity/allCategories         - Return all available entity categories as JSON list               - request:{/}
 * 
 * Private Methods:
 * - extractDateRange()            : Parse date range parameters from request query string
 * - extractSampleDateRange()      : Parse sample date range parameters from request
 *
 * Features:
 * - Semantic search using KNN with embeddings from external service
 * - Category-based search with category hierarchy support
 * - Faceted filtering on metadata fields (auteurs, institution, access_type, category)
 * - Date range filtering on dataset modification dates and sample dates
 * - Dynamic category list fetched from database
 * - Autocomplete suggestions based on document titles and descriptions
 * - Author profile lookup with associated datasets
 *
 * Data Processing:
 * - Normalizes query parameters and facet filters from the request
 * - Converts free-text query to embeddings via SearchService
 * - Builds and forwards filter/date ranges to SearchService::semanticSearch and categorySearch
 * - Aggregates facet options and computes date/sample-date ranges from results
 * - Formats and returns JSON responses for UI consumption
 *
 * External Dependencies:
 * - SearchService: executes semantic/category searches and post-processing
 * - AutocompletionService: provides phrase-prefix suggestions
 * - CategoryRepository: supplies category lists for the UI
 * - EntityManagerInterface: direct DB queries used by admin/util endpoints
 */
final class SearchController extends AbstractController
{
    /** Metadata fields available for filtering and API response */
    private array $metadataKeys = ['auteurs', 'institution', 'access_type', 'sample_type'];

    public function __construct(
        private SearchService $searchService,
        private AutocompletionService $autocompletionService,
        private CategoryRepository $categoryRepository,
        private EntityRepository $entityRepository,
        private RateLimitGuard $rateLimitGuard,
        private RateLimiterFactory $searchIpLimiter,
        private LoggerInterface $logger,
    ) {
        }

    /**
     * Renders the home page with available categories.
     *
     * @return Response The rendered search interface
     */
    #[Route('/', name: 'home')]
    public function index(): Response
    {
        $categories = array_map(
            fn($category) => $category->getName(),
            $this->categoryRepository->findAll()
        );

        return $this->render('search/index.html.twig', [
            'categories' => $categories,
        ]);
    }

    /**
     * Performs semantic (vector-based KNN) search on documents.
     *
     * Query parameters:
     *   - q: Search query text (converted to embeddings for similarity search)
     *   - facets[field]: Optional facet filters (category, auteurs, institution, access_type)
     *
     * @param Request $request The HTTP request containing search query and filters
     * @return Response JSON response with results and facet aggregations
     */
    #[Route('/api/semantic-search', name: 'api_semantic_search', methods: ['GET'])]
    public function apiSearch(Request $request): Response
    {
        $this->rateLimitGuard->enforce($this->searchIpLimiter, $request->getClientIp() ?? 'unknown', 'search_ip', 'semantic-search', $request);

        $queryText = $request->query->get('q', '');
        $facets = $request->query->all()['facets'] ?? [];
        $filters = is_array($facets) ? $facets : [];
        $dateRange = $this->extractDateRange($request);
        $sampleDateRange = $this->extractSampleDateRange($request);
        $page = (int) $request->query->get('page', 1);
        $pageSize = (int) $request->query->get('pageSize', 30);
        $sortField = $request->query->get('sortField', 'relevance');
        $sortAsc = filter_var($request->query->get('sortAsc', 'true'), FILTER_VALIDATE_BOOLEAN);

        $mapPointsOnly = filter_var($request->query->get('mapPoints', 'false'), FILTER_VALIDATE_BOOLEAN);
        $searchData = $this->searchService->semanticSearch($queryText, $filters, $dateRange, $sampleDateRange, $page, $pageSize, $sortField, $sortAsc, [], $mapPointsOnly);

        if ($mapPointsOnly) {
            return $this->json(['points' => $searchData['points'] ?? [], 'total' => $searchData['total'] ?? 0]);
        }

        $categories = array_map(fn($category) => $category->getName(), $this->categoryRepository->findAll());

        return $this->json([
            'results' => $searchData['results'],
            'queryText' => $queryText,
            'categories' => $categories,
            'metadataKeys' => $this->metadataKeys,
            'facetOptions' => $searchData['facetOptions'],
            'dateRange' => $searchData['dateRange'],
            'sampleDateRange' => $searchData['sampleDateRange'],
            'total' => $searchData['total'] ?? null,
            'page' => $searchData['page'] ?? $page,
            'pageSize' => $searchData['pageSize'] ?? $pageSize,
        ]);
    }

    /**
     * Searches documents by category with optional facet filtering.
     *
     * Route parameters:
     *   - category: The document category to filter by (e.g., 'semantique', 'tests')
     *
     * Query parameters:
     *   - facets[field]: Optional additional facet filters
     *
     * @param Request $request The HTTP request containing additional filters
     * @param string $category The document category to search within
     * @return Response JSON response with results and facet aggregations
     */
    #[Route('/api/category-search/{category}', name: 'api_category_search', methods: ['GET'])]
    public function apiCategorySearch(Request $request, string $category): Response
    {
        $this->rateLimitGuard->enforce($this->searchIpLimiter, $request->getClientIp() ?? 'unknown', 'search_ip', 'category-search', $request);

        $facets = $request->query->all()['facets'] ?? [];
        $filters = is_array($facets) ? $facets : [];
        $dateRange = $this->extractDateRange($request);
        $sampleDateRange = $this->extractSampleDateRange($request);
        $page = (int) $request->query->get('page', 1);
        $pageSize = (int) $request->query->get('pageSize', 30);
        $sortField = $request->query->get('sortField', 'relevance');
        $sortAsc = filter_var($request->query->get('sortAsc', 'true'), FILTER_VALIDATE_BOOLEAN);

        $mapPointsOnly = filter_var($request->query->get('mapPoints', 'false'), FILTER_VALIDATE_BOOLEAN);
        $searchData = $this->searchService->categorySearch($category, $filters, $dateRange, $sampleDateRange, $page, $pageSize, $sortField, $sortAsc, $mapPointsOnly);

        if ($mapPointsOnly) {
            return $this->json(['points' => $searchData['points'] ?? [], 'total' => $searchData['total'] ?? 0]);
        }

        $categories = array_map(fn($category) => $category->getName(), $this->categoryRepository->findAll());

        return $this->json([
            'results' => $searchData['results'],
            'category' => $category,
            'categories' => $categories,
            'metadataKeys' => $this->metadataKeys,
            'facetOptions' => $searchData['facetOptions'],
            'dateRange' => $searchData['dateRange'],
            'sampleDateRange' => $searchData['sampleDateRange'],
            'total' => $searchData['total'] ?? null,
            'page' => $searchData['page'] ?? $page,
            'pageSize' => $searchData['pageSize'] ?? $pageSize,
        ]);
    }

    /**
     * Provides autocomplete suggestions based on partial query text.
     *
     * Searches document titles and descriptions using phrase prefix matching
     * to suggest relevant documents as the user types.
     *
     * Query parameters:
    *   - q: Partial search query text (minimum 3 characters)
     *   - limit: Maximum number of suggestions (optional, default: 5)
     *
     * @param Request $request The HTTP request containing the query text
     * @return Response JSON response with suggestions array
     */
    #[Route('/api/autocompletion', name: 'api_autocompletion', methods: ['GET'])]
    public function apiAutocompletion(Request $request): Response
    {
        $queryText = $request->query->get('q', '');
        $limit = (int) $request->query->get('limit', 5);

        // Get suggestions from the autocompletion service
        $suggestions = $this->autocompletionService->getSuggestions($queryText, $limit);

        return $this->json([
            'queryText' => $queryText,
            'suggestions' => $suggestions,
        ]);
    }

    /**
     * Provides autocomplete users suggestions based on partial query text.
     * 
     * Searches user names, emails and orcid sub using phrase prefix matching to suggest relevant users as the user types.
     *
     * @param Request $request The HTTP request containing the query text
     * @return Response JSON response with suggestions array
     */
    #[Route('/api/autocompletion/users', name: 'api_autocompletion_users', methods: ['GET'])]
    public function apiUsersAutocompletion(Request $request): Response
    {
        $queryText = $request->query->get('q', '');
        $limit = (int) $request->query->get('limit', 5);

        // Get suggestions from the autocompletion service
        $suggestions = $this->autocompletionService->getUsersSuggestions($queryText, $limit);

        return $this->json([
            'queryText' => $queryText,
            'suggestions' => $suggestions,
        ]);
    }

    /**
     * Provides EarthPortal annotator keyword suggestions from metadata text.
     *
     * Query parameters:
     *   - title: Dataset title text
     *   - subtitle: Dataset subtitle text
     *   - description: Dataset description text
     *   - limit: Maximum number of suggestions (optional, default: 10)
     */
   #[Route('/api/autocompletion/annotator-keywords', name: 'autocompletion_annotator_keywords', methods: ['GET'])]
    public function keywordAnnotatorSuggestions(Request $request, EarthPortalAnnotatorService $earthPortal): Response
    {
        $title = trim((string) $request->query->get('title', ''));
        $subtitle = trim((string) $request->query->get('subtitle', ''));
        $description = trim((string) $request->query->get('description', ''));
        $limit = (int) $request->query->get('limit', 10);

        $contextText = trim(implode(' ', array_filter([$title, $subtitle, $description])));

        $contextSuggestions = [];
        if ($contextText !== '') {
            try {
                $contextSuggestions = $earthPortal->getKeywordSuggestions($contextText, $limit);
            } catch (\RuntimeException $e) {
                // don't fail the whole request if context annotation fails
            }
        }

        return $this->json(['suggestions' => $contextSuggestions]);
    }

    /**
     * Provides EarthPortal search keyword suggestions from metadata text.
     *
     * Query parameters:
     *   - keywords: Dataset typed in keywords
     *   - id: Dataset ID
     *   - limit: Maximum number of suggestions (optional, default: 10)
     * 
     * @param Request $request The HTTP request containing the query text
     * @param EarthPortalAnnotatorService $earthPortal The service to fetch keyword suggestions
     * @return Response JSON response with suggestions array
     */
   #[Route('/api/autocompletion/search-keywords', name: 'autocompletion_search_keywords', methods: ['GET'])]
    public function keywordSuggestions(Request $request, EarthPortalAnnotatorService $earthPortal): Response
    {
        $typedKeyword = trim((string) $request->query->get('keyword', ''));
        $datasetID = trim((string) $request->query->get('datasetID', ''));
        $limit = (int) $request->query->get('limit', 10);

        $typedSuggestions = [];
        if ($typedKeyword !== '') {
            try {
                $typedSuggestions = $earthPortal->searchKeywords($typedKeyword, $limit);
            } catch (\RuntimeException $e) {
                // same here
            }
        }

        // suggest keywords from other dataset
        $otherSuggestions = $this->searchService->getSimilarKeywords($typedKeyword, $limit, $datasetID);

        return $this->json(['suggestions' => array_merge($typedSuggestions, $otherSuggestions)]);
    }

    #[Route('/api/autocompletion/keyword-check', name: 'autocompletion_keyword_check', methods: ['GET'])]
    public function keywordCheck(Request $request,EarthPortalAnnotatorService $earthPortal,): Response
    {
        $keyword = trim((string) $request->query->get('keyword', ''));
        $datasetID = trim((string) $request->query->get('id', ''));
        if ($keyword === '') {
            return $this->json(['exactMatch' => false, 'closestMatch' => null, 'score' => 0, 'fromEarthPortal' => false, 'edpApproved' => false]);
        }

        $edpApproved = $earthPortal->hasExactKeyword($keyword);
        $suggestions = [];
        if (!$edpApproved) {
            try {
                $suggestions = $earthPortal->getKeywordSuggestions($keyword, 20);
            } catch (\RuntimeException $e) {
                $this->logger->error('Error fetching keyword suggestions from EarthPortal', ['exception' => $e]);
                throw new InternalErrorException();
            }
        }

        $suggestions = array_merge($suggestions, $this->searchService->getSimilarKeywords($keyword, 20, $datasetID));

        $best = null;
        $bestScore = $edpApproved ? 1.0 : 0.0;
        $exact = $edpApproved;

        foreach ($suggestions as $candidate) {
            if (mb_strtolower($candidate) === mb_strtolower($keyword)) {
                $exact = true;
                $best = $candidate;
                $bestScore = 1.0;
                break;
            }
            similar_text(mb_strtolower($candidate), mb_strtolower($keyword), $percent);
            $score = $percent / 100;
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $candidate;
            }
        }

        return $this->json([
            'exactMatch'   => $exact,
            'closestMatch' => $exact ? null : $best,
            'score'        => round($bestScore, 2),
            'fromEarthPortal' => $edpApproved,
            'edpApproved'  => $edpApproved,
        ]);
    }

    /**
     * Extracts and normalizes the date range from request query parameters.
     *
     * Supports multiple parameter formats for flexibility:
     *   - Nested: dateRange[firstDate], dateRange[lastDate]
     *   - Top-level: firstDate, lastDate, startDate, endDate, start, end
     *
     * Normalizes values to either epoch milliseconds (numeric) or ISO strings.
     * Restores '+' in ISO dates if converted to space by URL parsing.
     *
     * @param Request $request The HTTP request containing date parameters
     * @return array Normalized date range ['gte' => value, 'lte' => value] or empty
     */
    private function extractDateRange(Request $request): array
    {
        // Parse dates from nested or top-level parameters
        $dateRangeParams = $request->query->all()['dateRange'] ?? [];
        $firstDate = $dateRangeParams['firstDate']
            ?? $request->query->get('firstDate', $request->query->get('startDate', $request->query->get('start')));
        $lastDate = $dateRangeParams['lastDate']
            ?? $request->query->get('lastDate', $request->query->get('endDate', $request->query->get('end')));

        // Normalize date value (epoch millis or ISO with '+' restoration)
        $normalizeDate = static function ($value) {
            if ($value === null || $value === '') {
                return null;
            }
            if (is_numeric($value)) {
                return (int) $value;
            }
            $s = (string) $value;
            // Restore '+' that may have been converted to space by URL parser
            if (strpos($s, ' ') !== false && strpos($s, '+') === false) {
                $s = str_replace(' ', '+', $s);
            }
            return $s;
        };

        // Build date range filter
        $dateRange = [];
        $normStart = $normalizeDate($firstDate);
        $normEnd = $normalizeDate($lastDate);
        if ($normStart !== null) {
            $dateRange['gte'] = $normStart;
        }
        if ($normEnd !== null) {
            $dateRange['lte'] = $normEnd;
        }

        return $dateRange;
    }

    /**
     * Extracts and normalizes sample date range from request query parameters.
     *
     * Supports nested sampleDateRange[firstDate]/sampleDateRange[lastDate]
     * or flat startSampleDate/endSampleDate parameters.
     *
     * @param Request $request The HTTP request containing sample date parameters
     * @return array Normalized sample date range ['gte' => value, 'lte' => value] or empty
     */
    private function extractSampleDateRange(Request $request): array
    {
        // Parse dates from nested or top-level parameters
        $sampleDateRangeParams = $request->query->all()['sampleDateRange'] ?? [];
        $firstDate = $sampleDateRangeParams['firstDate']
            ?? $request->query->get('firstSampleDate', $request->query->get('startSampleDate'));
        $lastDate = $sampleDateRangeParams['lastDate']
            ?? $request->query->get('lastSampleDate', $request->query->get('endSampleDate'));

        // Normalize date value (epoch millis or ISO with '+' restoration)
        $normalizeDate = static function ($value) {
            if ($value === null || $value === '') {
                return null;
            }
            if (is_numeric($value)) {
                return (int) $value;
            }
            $s = (string) $value;
            // Restore '+' that may have been converted to space by URL parser
            if (strpos($s, ' ') !== false && strpos($s, '+') === false) {
                $s = str_replace(' ', '+', $s);
            }
            return $s;
        };

        // Build sample date range filter
        $sampleDateRange = [];
        $normStart = $normalizeDate($firstDate);
        $normEnd = $normalizeDate($lastDate);
        if ($normStart !== null) {
            $sampleDateRange['gte'] = $normStart;
        }
        if ($normEnd !== null) {
            $sampleDateRange['lte'] = $normEnd;
        }

        return $sampleDateRange;
    }

    /**
     * Return all available dataset categories as a JSON list.
     *
     * @return Response JSON response with categories array
     */
    #[Route('/api/category/all', methods: ['GET'])]
    public function allCategories(): Response
    {
        $categories = $this->categoryRepository->findAll();

        $categories = array_map(
            fn($category) => ['name' => $category->getName(), 'id' => $category->getId()],
            $categories
        );

        // Sort categories alphabetically by name
        usort($categories, fn($a, $b) => strcmp(strtolower($a['name']), strtolower($b['name'])));

        return $this->json([
            'categories' => $categories,
        ]);
    }
    /**
     * Return all available dataset categories as a JSON list.
     *
     * @return Response JSON response with categories array
     */
    #[IsGranted('ROLE_ADMIN')]
    #[Route('/api/entity/all', methods: ['GET'])]
    public function allEntities(): Response
    {
        $entities = $this->entityRepository->findAll();

        $entities = array_map(
            fn($entity) => 
            [
            'name' => $entity->getName(), 
            'id' => $entity->getId(), 
            'rorId' => $entity->getRorId(), 
            'category' => [
                'name' => $entity->getCategory() ? $entity->getCategory()->getName() : null,
                'id' => $entity->getCategory() ? $entity->getCategory()->getId() : null,
            ], 
            'employer' => $entity->isEmployer(),
            'enName' => $entity->getEnName(),
            'acronym' => $entity->getAcronym(),
            ],
            $entities
        );

        // Sort entities alphabetically by name
        usort($entities, fn($a, $b) => strcmp(strtolower($a['name']), strtolower($b['name'])));

        return $this->json([
            'entities' => $entities,
        ]);
    }

    /**
     * Return all available dataset categories as a JSON list.
     *
     * @return Response JSON response with categories array
     */
    #[IsGranted('ROLE_ADMIN')]
    #[Route('/api/entity/allCategories', methods: ['GET'])]
    public function allEntityCategories(EntityManagerInterface $em): Response
    {
        $entityCategoryRepository = $em->getRepository('App\Entity\UniCategory');
        $categories = $entityCategoryRepository->findAll();

        $categories = array_map(
            fn($entity) => 
            [
            'name' => $entity->getName(), 
            'id' => $entity->getId(),
            ],
            $categories
        );

        // Sort categories alphabetically by name
        usort($categories, fn($a, $b) => strcmp(strtolower($a['name']), strtolower($b['name'])));

        return $this->json([
            'categories' => $categories,
        ]);
    }

    /**
     * return all categories that are linked to datasets sorted by the number of datasets linked to them in descending order
     * 
     * @return Response JSON response with categories array
     */
    #[Route('/api/category/linked', methods: ['GET'])]
    public function getLinkedCategories(): Response
    {
        $categories = $this->categoryRepository->findLinkedCategories();

        $categories = array_map(
            fn($category) => [
                'name' => $category->getName(), 
                'id' => $category->getId(), 
                'count' => count(array_filter($category->getDatasets()->toArray(), fn($dataset) => $dataset->getVersion() != 'v0')),
            ], 
            $categories
        );

        return $this->json([
            'categories' => $categories,
        ]);
    }

    /**
     * Edit an existing category's name (admin only).
     * 
     * @param Request $request The HTTP request containing 'id' and 'name' parameters
     * @param EntityManagerInterface $entityManager Doctrine entity manager for DB operations
     * @return Response JSON response indicating success or error
     */
    #[IsGranted('ROLE_ADMIN')]
    #[Route('/api/category/edit', methods: ['POST'])]
    public function editCategory(Request $request, EntityManagerInterface $entityManager): Response
    {        
        $data = json_decode($request->getContent(), true);
        $categoryId = $data['id'] ?? null;
        $newName = $data['name'] ?? null;
        if (!$categoryId || !$newName) {
            $this->logger->error('Missing parameters for category edit', ['data' => $data]);
            throw new BadRequestException();
        }
        $category = $entityManager->getRepository('App\Entity\Category')->find($categoryId);
        if (!$category) {
            $this->logger->error('Category not found for editCategory endpoint from IP: ' . $request->getClientIp());
            throw $this->createNotFoundException();
        }
        $category->setName($newName);
        $entityManager->flush();
        return $this->json(['message' => 'Category updated successfully'], Response::HTTP_OK);
    }

    /**
     * Add a new category to the database (admin only).
     * 
     * @param Request $request The HTTP request containing 'name' parameter
     * @param EntityManagerInterface $entityManager Doctrine entity manager for DB operations
     * @return Response JSON response indicating success or error
     */
    #[IsGranted('ROLE_ADMIN')]
    #[Route('/api/category/add', methods: ['POST'])]
    public function addCategory(Request $request, EntityManagerInterface $entityManager): Response
    {        
        $data = json_decode($request->getContent(), true);
        $name = $data['name'] ?? null;
        if (!$name) {
            $this->logger->error('Missing name parameter for addCategory endpoint from IP: ' . $request->getClientIp());
            throw new BadRequestException();
        }
        $existingCategory = $entityManager->getRepository('App\Entity\Category')->findOneBy(['name' => $name]);
        if ($existingCategory) {
            $this->logger->error('Category with this name already exists for addCategory endpoint from IP: ' . $request->getClientIp());
            throw new NameAlreadyUsedException();
        }
        $category = new \App\Entity\Category();
        $category->setName($name);
        try{
            $entityManager->persist($category);
            $entityManager->flush();
        } catch (\Exception $e) {
            $this->logger->error('Error occurred while adding category: ' . $e->getMessage());
            throw new \Exception('Error occurred while adding category');
        }
        return $this->json(['message' => 'Category added successfully', 'category' => ['id' => $category->getId(), 'name' => $category->getName()]], Response::HTTP_CREATED);
    }

    /**
     * Return all datasets belonging to a specific user.
     *
     * @param Request                $request       HTTP request with 'userId' query parameter
     * @param EntityManagerInterface $entityManager Doctrine entity manager
     * @return Response JSON response with the user's datasets or error
     */
    #[IsGranted('ROLE_VERIFIED')]
    #[Route('/api/data/search', methods: ['GET'])]
    public function search(Request $request, EntityManagerInterface $entityManager, DatasetTokenAccessRepository $tokenAccessRepo): Response
    {
        $currentUser = $this->getUser();
        if (!$currentUser instanceof User || $currentUser->getId() === null) {
            $this->logger->error('Authenticated user is required for search endpoint from IP: ' . $request->getClientIp());
            throw $this->createAccessDeniedException();
        }
        $userId = $currentUser->getId();
        
        // Find all datasets where the user is in the users relationship
        $qb = $entityManager->createQueryBuilder();
        $qb->select('d')
           ->from('App\Entity\Dataset', 'd')
           ->join('d.users', 'u')
           ->where('u.id = :userId')
           ->setParameter('userId', $userId);
        
        $results = $qb->getQuery()->getResult();

        if (empty($results)) {
            return $this->json(['message' => 'No datasets found.'], Response::HTTP_NOT_FOUND);
        }

        // Step 1: Collect all emails and dataset IDs to minimize queries
        $allEmails = [];
        $allDatasetIds = [];
        foreach ($results as $dataset) {
            $allDatasetIds[] = (int) $dataset->getId();
            $metadata = $dataset->getMetadata();
            foreach ($metadata['auteur'] ?? [] as $auteur) {
                if (!empty($auteur['email'])) {
                    $allEmails[] = $auteur['email'];
                }
            }
        }

        // Step 2: Fetch all user IDs for the collected emails and all token access entries for the dataset IDs
        $emailToIdMap = $this->searchService->getIdsFromMails($allEmails);
        $tokensByDatasetId = $tokenAccessRepo->findByDatasetIds($allDatasetIds);

        // step 3: Format the results with authors and shared status
        $formattedResults = array_map(function ($dataset) use ($emailToIdMap, $tokensByDatasetId) {
            $datasetId = (int) $dataset->getId();
            $tokens = $tokensByDatasetId[$datasetId] ?? [];
            $isShared = $dataset->getAccessList() !== null || count($tokens) > 0;
            $metadata = $dataset->getMetadata();

            $auteurs = array_map(function ($auteur) use ($emailToIdMap) {
                $email = $auteur['email'] ?? '';
                return [
                    'firstname'   => $auteur['firstname'] ?? null,
                    'lastname'    => $auteur['lastname'] ?? null,
                    'institution' => $auteur['institution'] ?? null,
                    'orcid'       => $auteur['orcid'] ?? null,
                    'id'          => $emailToIdMap[$email] ?? null,
                ];
            }, $metadata['auteur'] ?? []);

            return [
                'id'            => $dataset->getId(),
                'title'         => $metadata['title'] ?? null,
                'createdAt'     => $dataset->getCreatedAt()?->format('Y-m-d H:i:s'),
                'doi'           => $dataset->getDOI(),
                'categories'    => array_map(fn($cat) => $cat->getName(), $dataset->getCategories()->toArray()),
                'sampleDate'    => $metadata['sampleDate'] ?? null,
                'samplePeriods' => $metadata['samplePeriods'] ?? null,
                'authors'       => $auteurs,
                'institutions'  => array_column($auteurs, 'institution'),
                'description'   => $metadata['description'] ?? null,
                'reviewed'      => $dataset->isReviewed(),
                'accessType'    => $metadata['accessType'] ?? null,
                'shared'        => $isShared,
            ];
        }, $results);

        return $this->json(['results' => $formattedResults], Response::HTTP_OK);
    }

    /**
     * Look up a single dataset by its database ID.
     *
     * @param Request                $request       HTTP request with 'datasetId' query parameter
     * @param EntityManagerInterface $entityManager Doctrine entity manager
     * @return Response JSON response with the dataset details or error
     */
    #[Route('/api/data/searchById', methods: ['GET'])]
    #[IsGranted('ROLE_VERIFIED')]
    public function searchById(Request $request, EntityManagerInterface $entityManager): Response
    {
        $datasetId = $request->query->get('datasetId');
        
        if (!$datasetId) {
            $this->logger->error('Missing datasetId parameter for searchById endpoint from IP: ' . $request->getClientIp());
            throw new BadRequestException();
        }
        $datasetEntity = $entityManager->find(Dataset::class, $datasetId);
        if (!$datasetEntity) {
            $this->logger->error('Dataset not found for searchById endpoint from IP: ' . $request->getClientIp() . ', datasetId: ' . $datasetId);
            throw $this->createNotFoundException();
        }

        $userPermitted = $this->isGranted(DatasetVoter::VIEW, $datasetEntity);
        
        // Find dataset by ID
        $dataset = $this->searchService->searchById($datasetId, $entityManager, $userPermitted, $request->query->get('metadataLoad')? : false);

        if (!$dataset) {
            $this->logger->error('Dataset not found in searchService for searchById endpoint from IP: ' . $request->getClientIp() . ', datasetId: ' . $datasetId);
            throw $this->createNotFoundException();
        }

        return $this->json(['result' => $dataset], Response::HTTP_OK);
    }

    /**
     * Detect duplicate datasets by title and/or filename.
     *
     * @param Request $request HTTP request with 'title' and/or 'filename' query parameters
     * @return Response JSON response with duplicate dataset matches
     */
    #[Route('/api/data/searchDuplicate', methods: ['GET'])]
    #[IsGranted('ROLE_VERIFIED')]
    public function searchDuplicate(Request $request): Response
    {
        if (!$request->query->has('title') && !$request->query->has('filename')) {
            $this->logger->error('Missing title and filename parameters for searchDuplicate endpoint from IP: ' . $request->getClientIp());
            throw new BadRequestException();
        }
        $result = $this->searchService->searchDuplicate($request);
        
        return $this->json($result, Response::HTTP_OK);
    }

    /**
     * Retrieve the version history of a dataset.
     *
     * @param Request                $request       HTTP request with 'datasetId' query parameter
     * @param EntityManagerInterface $entityManager Doctrine entity manager
     * @return Response JSON response with version history entries
     */
    #[Route('/api/data/searchVersioning', methods: ['GET'])]
    public function searchVersioning(Request $request, EntityManagerInterface $entityManager): Response
    {
        $datasetId = $request->query->get('datasetId');
        if (!$datasetId) {
            $this->logger->error('Missing datasetId parameter for searchVersioning endpoint from IP: ' . $request->getClientIp());
            throw new BadRequestException();
        }

        $datasetEntity = $entityManager->find(Dataset::class, $datasetId)
            ?? $entityManager->getRepository(\App\Entity\DatasetVersioning::class)->findOneBy(['originalId' => $datasetId]);
        if (!$datasetEntity) {
            $this->logger->error('Dataset not found for searchVersioning endpoint from IP: ' . $request->getClientIp() . ', datasetId: ' . $datasetId);
            throw $this->createNotFoundException();
        }

        $userPermitted = $this->isGranted(DatasetVoter::VIEW, $datasetEntity);

        $result = $this->searchService->searchVersioning($datasetId, $entityManager, $userPermitted);
        return $this->json($result, Response::HTTP_OK);
    }

    /**
     * Find datasets similar to a given dataset using semantic search.
     *
     * @param Request                $request       HTTP request with 'datasetId' query parameter
     * @param EntityManagerInterface $entityManager Doctrine entity manager
     * @return Response JSON response with up to 5 similar datasets
     */
    #[Route('/api/data/searchSimilarDocuments', methods: ['GET'])]
    public function searchSimilarDocuments(Request $request, EntityManagerInterface $entityManager): Response
    {
        $datasetId = $request->query->get('datasetId');
        if (!$datasetId) {
            $this->logger->error('Missing datasetId parameter for searchSimilarDocuments endpoint from IP: ' . $request->getClientIp());
            throw new BadRequestException();
        }
        $results = $this->searchService->searchSimilarDocuments($datasetId, $entityManager);
        return $this->json($results, Response::HTTP_OK);
    }

    /**
     * Return a list of entities (institutions), optionally filtered by employer status.
     *
     * @param Request                $request       HTTP request with optional 'employer' query parameter (0 or 1)
     * @param EntityManagerInterface $entityManager Doctrine entity manager
     * @return Response JSON response with the entity list
     */
    #[Route('/api/entity/list', methods: ['GET'])]
    public function getList(Request $request,  EntityManagerInterface $entityManager): Response
    { 
        // find list of all the entity in the table from the db

        $employer = $request->query->get('employer');


        if ($employer == 1) {
            $list = $entityManager->getRepository('App\\Entity\\Entity')->findBy(['employer' => true]);
        }
        else if ($employer == 0) {
            $list = $entityManager->getRepository('App\\Entity\\Entity')->findBy(['employer' => false]);
        }
        else {
            $list = $entityManager->getRepository('App\\Entity\\Entity')->findAll();
        }

        //return entity's name and category
        return $this->json(['list' => $list], Response::HTTP_OK);

    }

    /**
     * Get the affiliation name for a given entity ID.
     *
     * @param Request                $request       HTTP request with 'id' query parameter
     * @param EntityManagerInterface $entityManager Doctrine entity manager
     * @return Response JSON response with the affiliation name
     */
    #[Route('api/entity/name', methods:['GET'])]
    public function getAffiliationName(Request $request, EntityManagerInterface $entityManager): Response
    {
        $affiliationName = $this->searchService->findAffiliationName(intval($request->query->get('id')), $entityManager);
        $ROR = $this->searchService->findROR(intval($request->query->get('id')), $entityManager);

        // return the affiliation name
        return $this->json(['affiliationName' => $affiliationName, 'ROR' => $ROR], Response::HTTP_OK);
    }

    /**
     * Return all university/institution categories.
     *
     * @param Request                $request       HTTP request (unused)
     * @param EntityManagerInterface $entityManager Doctrine entity manager
     * @return Response JSON response with the category list
     */
    #[Route('api/entity/categories', methods:['GET'])]
    public function getUniCategory(Request $request, EntityManagerInterface $entityManager): Response
    {
        // Find the category of the entity using the id of the request
        $entity = $entityManager->getRepository('App\\Entity\\UniCategory')->findAll();
        
        return $this->json(['category' => $entity], Response::HTTP_OK);
    }

    /**
     * Get detailed information about an author by their ID, including associated datasets.
     * 
     * @param Request               $request        HTTP request
     * @param EntityManagerInterface $entityManager Doctrine entity manager
     * @return Response JSON response with the author's informations and associated datasets
     */
    #[Route('/api/authors/getInfoFromId', methods: ['GET'])]
    public function getInfoFromId(Request $request, EntityManagerInterface $entityManager): Response
    {
        $authorId = $request->query->get('id');
        if (!$authorId) {
            $this->logger->error('Missing authorId parameter for getInfoFromId endpoint from IP: ' . $request->getClientIp());
            throw new BadRequestException();
        }

        $response = $this->searchService->findAuthorInfo($authorId, $entityManager);

        return $this->json(['author' => $response['author'], 'datasets' => $response['datasets']], Response::HTTP_OK);
    }

    /**
     * Search for authors by name, returning matching author profiles.
     * 
     * @param Request               $request        HTTP request with 'name' query parameter
     * @param EntityManagerInterface $entityManager Doctrine entity manager
     * @return Response JSON response with matching author profiles
     */
    #[Route('api/authors/searchByName', methods: ['GET'])]
    public function searchByName(Request $request, EntityManagerInterface $entityManager): Response
    {
        $name = $request->query->get('name');
        if (!$name) {
            $this->logger->error('Missing name parameter for searchByName endpoint from IP: ' . $request->getClientIp());
            throw new BadRequestException();
        }

        $filters = [
            'domain' => $request->query->get('domain'),
            'institution' => $request->query->get('institution'),
        ];
        $sortField = $request->query->get('sortField', 'relevance');
        $sortAsc = filter_var($request->query->get('sortAsc', 'true'), FILTER_VALIDATE_BOOLEAN);
        $page = (int) $request->query->get('page', 1);
        $pageSize = (int) $request->query->get('pageSize', 30);

        $result = $this->searchService->searchByName($name, $entityManager, $filters, $sortField, $sortAsc, $page, $pageSize);

        return $this->json([
            'authors' => $result['results'],
            'facetOptions' => $result['facetOptions'],
            'total' => $result['total'],
            'page' => $result['page'],
            'pageSize' => $result['pageSize'],
        ], Response::HTTP_OK);
    }

    /**
     * Find datasets related to a specific user, excluding datasets they are already associated with them.
     * 
     * @param Request               $request        HTTP request with 'userId' query parameter
     * @param EntityManagerInterface $entityManager Doctrine entity manager
     * @return Response JSON response with related datasets for the user
     */
    #[IsGranted('ROLE_VERIFIED')]
    #[Route('/api/data/findRelatedToUser', methods: ['GET'])]
    public function findRelatedToUser(Request $request, EntityManagerInterface $entityManager): Response
    {
        $curretUser = $this->getUser();
        if (!$curretUser instanceof User || $curretUser->getId() === null) {
            $this->logger->error('Authenticated user is required for findRelatedToUser endpoint from IP: ' . $request->getClientIp());
            throw $this->createAccessDeniedException();
        }
        $userId = $curretUser instanceof User ? $curretUser->getId() : null;
        if (!$userId) {
            throw new BadRequestException();
        }

        $page     = max(1, (int) $request->query->get('page', 1));
        $pageSize = min(100, max(1, (int) $request->query->get('pageSize', 30)));

        $result = $this->searchService->findRelatedToUser(
            $userId,
            $entityManager,
            $page,
            $pageSize,
            $request->query->get('sortField', 'relevance'),
            filter_var($request->query->get('sortAsc', 'true'), FILTER_VALIDATE_BOOLEAN)
        );

        return $this->json([
            'datasets' => $result['results'],
            'total'    => $result['total'],
            'page'     => $result['page'],
            'pageSize' => $result['pageSize'],
        ], Response::HTTP_OK);
    }

    /**
     * search dataset using 4 points with longitude and latitude
     * must support facets and AND operator that start a classic apisearch
     * 
     * @param Request               $request        HTTP request with 'q' query parameter and optional facet filters
     * @param EntityManagerInterface $entityManager Doctrine entity manager
     * @return Response JSON response with search results matching the geospatial query and filters
     */
    #[Route('/api/data/mapSearch', methods: ['GET'])]
    public function mapSearch(Request $request, EntityManagerInterface $entityManager): Response
    {
        $this->rateLimitGuard->enforce($this->searchIpLimiter, $request->getClientIp() ?? 'unknown', 'search_ip', 'mapSearch', $request);

        $query = $request->query->all();
        $geoQuery = [
            'minLat' => $query['minLat'] ?? null,
            'maxLat' => $query['maxLat'] ?? null,
            'minLng' => $query['minLng'] ?? null,
            'maxLng' => $query['maxLng'] ?? null,
        ];
        $geoTextQuery = $query['geoText'] ?? null;

        if (
            (!isset($geoQuery['minLat'], $geoQuery['maxLat'], $geoQuery['minLng'], $geoQuery['maxLng'])
            || !is_numeric($geoQuery['minLat'])
            || !is_numeric($geoQuery['maxLat'])
            || !is_numeric($geoQuery['minLng'])
            || !is_numeric($geoQuery['maxLng']))
            && !$geoTextQuery
        ) {
            $this->logger->error('Invalid geo payload for mapSearch endpoint from IP: ' . $request->getClientIp());
            throw new BadRequestException();
        }

        // The query is a text that should trasnlated to coordinates (ex: france becomes 4 points that surround the hexagon)
        if ($geoTextQuery) {
            $geoQuery = $this->searchService->translateGeoTextQuery($geoTextQuery);
            if (!$geoQuery) {
                $this->logger->error('Unable to translate text query to geo coordinates for mapSearch endpoint from IP: ' . $request->getClientIp());
                throw new InternalErrorException();
            }
        } 

        $page = (int) $request->query->get('page', 1);
        $pageSize = (int) $request->query->get('pageSize', 30);
        $sortField = $request->query->get('sortField', 'relevance');
        $sortAsc = filter_var($request->query->get('sortAsc', 'true'), FILTER_VALIDATE_BOOLEAN);

        $textQuery = $query['q'] ?? null;
        $facets = $query['facets'] ?? [];
        $filters = is_array($facets) ? $facets : [];
        $dateRange = $this->extractDateRange($request);
        $sampleDateRange = $this->extractSampleDateRange($request);
        $mapPointsOnly = filter_var($request->query->get('mapPoints', 'false'), FILTER_VALIDATE_BOOLEAN);
        $searchData = $this->searchService->mapSearch($geoQuery, $textQuery, $filters, $dateRange, $sampleDateRange, $entityManager, $page, $pageSize, $sortField, $sortAsc, $mapPointsOnly);

        if ($mapPointsOnly) {
            return $this->json(['points' => $searchData['points'] ?? [], 'total' => $searchData['total'] ?? 0]);
        }

        $categories = array_map(fn($category) => $category->getName(), $this->categoryRepository->findAll());


        // Build response with translated geo coordinates if a text query was provided
        $response = [
            'results' => $searchData['results'] ?? [],
            'queryText' => $textQuery,
            'categories' => $categories,
            'metadataKeys' => $this->metadataKeys,
            'facetOptions' => $searchData['facetOptions'] ?? [],
            'dateRange' => $searchData['dateRange'] ?? [],
            'sampleDateRange' => $searchData['sampleDateRange'] ?? [],
            'total' => $searchData['total'] ?? null,
            'page' => $searchData['page'] ?? $page,
            'pageSize' => $searchData['pageSize'] ?? $pageSize,
        ];

        // Include the translated coordinates if the query came from text
        if ($geoTextQuery) {
            $response['geoQuery'] = [
                'minLat' => $geoQuery['minLat'] ?? null,
                'maxLat' => $geoQuery['maxLat'] ?? null,
                'minLng' => $geoQuery['minLng'] ?? null,
                'maxLng' => $geoQuery['maxLng'] ?? null,
            ];
            if (isset($geoQuery['geometry'])) {
                $response['geoQuery']['geometry'] = $geoQuery['geometry'];
            }
        }

        return $this->json($response, Response::HTTP_OK);
    }

    /**
     * Given an ORCID, return the corresponding HAL ID and author ID if available.
     * If multiple authors match the ORCID, disambiguate by first and last name if provided.
     */
    #[Route('/api/authors/getHalIdFromOrcid', methods: ['GET'])]
    public function getHalIdFromOrcid(Request $request): Response
    {
        $orcid = (string) $request->query->get('orcid', '');

        // Strict format check, which also keeps anything else out of the Solr query
        if (!preg_match('/^\d{4}-\d{4}-\d{4}-\d{3}[\dX]$/', $orcid)) {
            $this->logger->error('Invalid ORCID format for getHalIdFromOrcid from IP: ' . $request->getClientIp());
            throw new BadRequestException();
        }

        $url = 'https://api.archives-ouvertes.fr/ref/author/?' . http_build_query([
            'q'    => 'text:"' . $orcid . '"',
            'fl'   => 'idHal_s,person_i',
            'wt'   => 'json',
            'rows' => 20,
        ]);

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_HTTPHEADER     => ['Accept: application/json'],
        ]);
        $body   = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        $data = is_string($body) ? json_decode($body, true) : null;

        if ($status !== 200 || !is_array($data) || !isset($data['response']['docs'])) {
            $this->logger->error("HAL ref API failed for ORCID $orcid, status $status, body: " . substr((string) $body, 0, 200));
            throw new InternalErrorException();
        }

        // Distinct identifiers across all returned author forms
        $idHals  = [];
        $persons = [];
        foreach ($data['response']['docs'] as $doc) {
            if (!empty($doc['idHal_s']))  { $idHals[$doc['idHal_s']] = true; }
            if (!empty($doc['person_i'])) { $persons[$doc['person_i']] = true; }
        }

        if (count($idHals) === 0 && count($persons) === 0) {
            $this->logger->warning("No HAL author found for ORCID $orcid");
            throw $this->createNotFoundException();
        }

        // Several different people behind one ORCID: do not guess
        if (count($idHals) > 1 || count($persons) > 1) {
            $this->logger->warning("Ambiguous HAL author for ORCID $orcid");
            throw new \Exception('ambiguous');
        }

        return $this->json([
            'authId' => array_key_first($persons),  // null if absent
        ]);
    }
}