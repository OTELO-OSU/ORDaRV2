<?php

namespace App\Tests\Controller;

use App\Controller\SearchController;
use App\Entity\Category;
use App\Repository\CategoryRepository;
use App\Repository\EntityRepository;
use App\Service\AutocompletionService;
use App\Service\EarthPortalAnnotatorService;
use App\Service\RateLimitGuard;
use App\Service\SearchService;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use PHPUnit\Framework\MockObject\MockObject;

class SearchControllerTest extends TestCase
{
    private SearchService&MockObject $searchService;
    private AutocompletionService&MockObject $autocompletionService;
    private CategoryRepository&MockObject $categoryRepository;
    private EntityRepository&MockObject $entityRepository;
    private RateLimitGuard&MockObject $rateLimitGuard;
    private LoggerInterface&MockObject $logger;
    private RateLimiterFactory $searchIpLimiter;
    private SearchController $controller;

    protected function setUp(): void
    {
        $this->searchService = $this->createMock(SearchService::class);
        $this->autocompletionService = $this->createMock(AutocompletionService::class);
        $this->categoryRepository = $this->createMock(CategoryRepository::class);
        $this->rateLimitGuard = $this->createMock(RateLimitGuard::class);
        $this->entityRepository = $this->createMock(EntityRepository::class);

        // RateLimiterFactory is a real instance, not a mock.
        $this->searchIpLimiter = new RateLimiterFactory(
            [
                'id' => 'search_ip',
                'policy' => 'fixed_window',
                'limit' => 100,
                'interval' => '1 minute',
            ],
            new InMemoryStorage()
        );

        $this->logger = $this->createMock(LoggerInterface::class);

        $this->controller = new SearchController(
            $this->searchService,
            $this->autocompletionService,
            $this->categoryRepository,
            $this->entityRepository,
            $this->rateLimitGuard,
            $this->searchIpLimiter,
            $this->logger,
        );

        // AbstractController::json() checks $this->container->has('serializer')
        $this->controller->setContainer(
            $this->createMock(ContainerInterface::class)
        );
    }

    private function makeCategory(string $name, int $id = 1): Category
    {
        $category = new Category();
        $category->setName($name);

        $ref = new \ReflectionProperty(Category::class, 'id');
        $ref->setValue($category, $id);

        return $category;
    }

    // -----------------------------------------------------------------
    // apiSearch
    // -----------------------------------------------------------------

    public function testApiSearchReturnsResultsAndCategories(): void
    {
        $this->categoryRepository->method('findAll')->willReturn([
            $this->makeCategory('Geology', 1),
            $this->makeCategory('Biology', 2),
        ]);

        $this->searchService
            ->expects($this->once())
            ->method('semanticSearch')
            ->with('erosion', [], [], [])
            ->willReturn([
                'results' => [['id' => 1, 'title' => 'Soil study']],
                'facetOptions' => ['category' => []],
                'dateRange' => [
                    'firstDate' => null,
                    'lastDate' => null,
                ],
                'sampleDateRange' => [
                    'firstDate' => null,
                    'lastDate' => null,
                ],
            ]);

        $request = Request::create(
            '/api/semantic-search',
            'GET',
            ['q' => 'erosion']
        );

        $response = $this->controller->apiSearch($request);

        $this->assertSame(200, $response->getStatusCode());

        $data = json_decode($response->getContent(), true);

        $this->assertSame('erosion', $data['queryText']);
        $this->assertSame(['Geology', 'Biology'], $data['categories']);
        $this->assertCount(1, $data['results']);
    }

    public function testApiSearchPassesFacetFiltersAndDateRangeToService(): void
    {
        $this->categoryRepository->method('findAll')->willReturn([]);

        $this->searchService
            ->expects($this->once())
            ->method('semanticSearch')
            ->with(
                'water',
                ['access_type' => 'Open'],
                [
                    'gte' => '2024-01-01',
                    'lte' => '2024-12-31',
                ],
                []
            )
            ->willReturn([
                'results' => [],
                'facetOptions' => [],
                'dateRange' => [],
                'sampleDateRange' => [],
            ]);

        $request = Request::create(
            '/api/semantic-search',
            'GET',
            [
                'q' => 'water',
                'facets' => ['access_type' => 'Open'],
                'startDate' => '2024-01-01',
                'endDate' => '2024-12-31',
            ]
        );

        $this->controller->apiSearch($request);
    }

    public function testApiSearchEnforcesRateLimit(): void
    {
        $this->categoryRepository
            ->method('findAll')
            ->willReturn([]);

        $this->searchService
            ->method('semanticSearch')
            ->willReturn([
                'results' => [],
                'facetOptions' => [],
                'dateRange' => [],
                'sampleDateRange' => [],
            ]);

        // RateLimiterFactory is real, so there is no
        // expects()/method() configuration on $this->searchIpLimiter.
        //
        // RateLimitGuard is still a mock, so it can still be verified.
        $this->rateLimitGuard
            ->expects($this->once())
            ->method('enforce')
            ->with(
                $this->searchIpLimiter,
                '203.0.113.5',
                'search_ip',
                'semantic-search',
                $this->isInstanceOf(Request::class)
            );

        $request = Request::create(
            '/api/semantic-search',
            'GET',
            ['q' => 'x']
        );

        $request->server->set('REMOTE_ADDR', '203.0.113.5');

        $this->controller->apiSearch($request);
    }

    // -----------------------------------------------------------------
    // apiCategorySearch
    // -----------------------------------------------------------------

    public function testApiCategorySearchReturnsResultsForCategory(): void
    {
        $this->categoryRepository
            ->method('findAll')
            ->willReturn([
                $this->makeCategory('Geology'),
            ]);

        $this->searchService
            ->expects($this->once())
            ->method('categorySearch')
            ->with('Geology', [], [], [])
            ->willReturn([
                'results' => [['id' => 5]],
                'facetOptions' => [],
                'dateRange' => [],
                'sampleDateRange' => [],
            ]);

        $request = Request::create(
            '/api/category-search/Geology',
            'GET'
        );

        $response = $this->controller->apiCategorySearch(
            $request,
            'Geology'
        );

        $data = json_decode($response->getContent(), true);

        $this->assertSame('Geology', $data['category']);
        $this->assertCount(1, $data['results']);
    }

    // -----------------------------------------------------------------
    // apiAutocompletion / apiUsersAutocompletion
    // -----------------------------------------------------------------

    public function testApiAutocompletionReturnsSuggestions(): void
    {
        $this->autocompletionService
            ->expects($this->once())
            ->method('getSuggestions')
            ->with('soi', 5)
            ->willReturn([
                'soil',
                'soil erosion',
            ]);

        $request = Request::create(
            '/api/autocompletion',
            'GET',
            ['q' => 'soi']
        );

        $response = $this->controller->apiAutocompletion($request);

        $data = json_decode($response->getContent(), true);

        $this->assertSame(
            ['soil', 'soil erosion'],
            $data['suggestions']
        );
    }

    public function testApiAutocompletionUsesDefaultLimitWhenNotProvided(): void
    {
        $this->autocompletionService
            ->expects($this->once())
            ->method('getSuggestions')
            ->with('a', 5);

        $request = Request::create(
            '/api/autocompletion',
            'GET',
            ['q' => 'a']
        );

        $this->controller->apiAutocompletion($request);
    }

    public function testApiUsersAutocompletionReturnsSuggestions(): void
    {
        $this->autocompletionService
            ->expects($this->once())
            ->method('getUsersSuggestions')
            ->with('jan', 10)
            ->willReturn([
                ['id' => 1, 'name' => 'Jane Doe'],
            ]);

        $request = Request::create(
            '/api/autocompletion/users',
            'GET',
            [
                'q' => 'jan',
                'limit' => 10,
            ]
        );

        $response = $this->controller->apiUsersAutocompletion($request);

        $data = json_decode($response->getContent(), true);

        $this->assertCount(1, $data['suggestions']);
    }

    // -----------------------------------------------------------------
    // keywordAnnotatorSuggestions
    // -----------------------------------------------------------------

    public function testKeywordAnnotatorSuggestionsReturnsEmptyWhenNoContextText(): void
    {
        $earthPortal = $this->createMock(
            EarthPortalAnnotatorService::class
        );

        $earthPortal
            ->expects($this->never())
            ->method('getKeywordSuggestions');

        $request = Request::create(
            '/api/autocompletion/annotator-keywords',
            'GET'
        );

        $response = $this->controller->keywordAnnotatorSuggestions(
            $request,
            $earthPortal
        );

        $data = json_decode($response->getContent(), true);

        $this->assertSame([], $data['suggestions']);
    }

    public function testKeywordAnnotatorSuggestionsCombinesTitleSubtitleDescription(): void
    {
        $earthPortal = $this->createMock(
            EarthPortalAnnotatorService::class
        );

        $earthPortal
            ->expects($this->once())
            ->method('getKeywordSuggestions')
            ->with(
                'Soil study Regional survey Detailed measurements',
                10
            )
            ->willReturn([
                'soil',
                'erosion',
            ]);

        $request = Request::create(
            '/api/autocompletion/annotator-keywords',
            'GET',
            [
                'title' => 'Soil study',
                'subtitle' => 'Regional survey',
                'description' => 'Detailed measurements',
            ]
        );

        $response = $this->controller->keywordAnnotatorSuggestions(
            $request,
            $earthPortal
        );

        $data = json_decode($response->getContent(), true);

        $this->assertSame(
            ['soil', 'erosion'],
            $data['suggestions']
        );
    }

    public function testKeywordAnnotatorSuggestionsSwallowsRuntimeException(): void
    {
        $earthPortal = $this->createMock(
            EarthPortalAnnotatorService::class
        );

        $earthPortal
            ->method('getKeywordSuggestions')
            ->willThrowException(
                new \RuntimeException('EarthPortal down')
            );

        $request = Request::create(
            '/api/autocompletion/annotator-keywords',
            'GET',
            ['title' => 'X']
        );

        $response = $this->controller->keywordAnnotatorSuggestions(
            $request,
            $earthPortal
        );

        $data = json_decode($response->getContent(), true);

        $this->assertSame([], $data['suggestions']);
        $this->assertSame(200, $response->getStatusCode());
    }

    // -----------------------------------------------------------------
    // keywordSuggestions
    // -----------------------------------------------------------------

    public function testKeywordSuggestionsMergesTypedAndSimilarSuggestions(): void
    {
        $earthPortal = $this->createMock(
            EarthPortalAnnotatorService::class
        );

        $earthPortal
            ->method('searchKeywords')
            ->with('eros', 10)
            ->willReturn([
                'erosion',
                'erosive',
            ]);

        $this->searchService
            ->method('getSimilarKeywords')
            ->with('eros', 10, '42')
            ->willReturn([
                'erode',
            ]);

        $request = Request::create(
            '/api/autocompletion/search-keywords',
            'GET',
            [
                'keyword' => 'eros',
                'datasetID' => '42',
            ]
        );

        $response = $this->controller->keywordSuggestions(
            $request,
            $earthPortal
        );

        $data = json_decode($response->getContent(), true);

        $this->assertSame(
            ['erosion', 'erosive', 'erode'],
            $data['suggestions']
        );
    }

    public function testKeywordSuggestionsSkipsEarthPortalWhenKeywordEmpty(): void
    {
        $earthPortal = $this->createMock(
            EarthPortalAnnotatorService::class
        );

        $earthPortal
            ->expects($this->never())
            ->method('searchKeywords');

        $this->searchService
            ->method('getSimilarKeywords')
            ->willReturn([]);

        $request = Request::create(
            '/api/autocompletion/search-keywords',
            'GET',
            ['keyword' => '  ']
        );

        $this->controller->keywordSuggestions(
            $request,
            $earthPortal
        );
    }

    // -----------------------------------------------------------------
    // keywordCheck
    // -----------------------------------------------------------------

    public function testKeywordCheckReturnsFalseForEmptyKeyword(): void
    {
        $earthPortal = $this->createMock(
            EarthPortalAnnotatorService::class
        );

        $earthPortal
            ->expects($this->never())
            ->method('getKeywordSuggestions');

        $request = Request::create(
            '/api/autocompletion/keyword-check',
            'GET',
            ['keyword' => '']
        );

        $response = $this->controller->keywordCheck(
            $request,
            $earthPortal
        );

        $data = json_decode($response->getContent(), true);

        $this->assertFalse($data['exactMatch']);
        $this->assertNull($data['closestMatch']);
        $this->assertSame(0, $data['score']);
    }

    public function testKeywordCheckDetectsExactMatchCaseInsensitive(): void
    {
        $earthPortal = $this->createMock(
            EarthPortalAnnotatorService::class
        );

        $earthPortal
            ->method('getKeywordSuggestions')
            ->willReturn([
                'Soil',
                'Water',
            ]);

        $this->searchService
            ->method('getSimilarKeywords')
            ->willReturn([]);

        $request = Request::create(
            '/api/autocompletion/keyword-check',
            'GET',
            ['keyword' => 'soil']
        );

        $response = $this->controller->keywordCheck(
            $request,
            $earthPortal
        );

        $data = json_decode($response->getContent(), true);

        $this->assertTrue($data['exactMatch']);
        $this->assertNull($data['closestMatch']);
        $this->assertSame(1, $data['score']);
    }

    public function testKeywordCheckReturnsClosestMatchWhenNoExactMatch(): void
    {
        $earthPortal = $this->createMock(
            EarthPortalAnnotatorService::class
        );

        $earthPortal
            ->method('getKeywordSuggestions')
            ->willReturn([
                'Erosion',
            ]);

        $this->searchService
            ->method('getSimilarKeywords')
            ->willReturn([]);

        $request = Request::create(
            '/api/autocompletion/keyword-check',
            'GET',
            ['keyword' => 'erossion']
        );

        $response = $this->controller->keywordCheck(
            $request,
            $earthPortal
        );

        $data = json_decode($response->getContent(), true);

        $this->assertFalse($data['exactMatch']);
        $this->assertSame('Erosion', $data['closestMatch']);
        $this->assertGreaterThan(0.5, $data['score']);
    }

    public function testKeywordFromAnotherDatasetIsNotEarthPortalVerified(): void
    {
        $earthPortal = $this->createMock(EarthPortalAnnotatorService::class);
        $earthPortal->method('getKeywordSuggestions')->willReturn([]);
        $earthPortal->method('hasExactKeyword')->willReturn(false);
        $this->searchService->method('getSimilarKeywords')->willReturn(['water']);

        $response = $this->controller->keywordCheck(
            Request::create('/api/autocompletion/keyword-check', 'GET', ['keyword' => 'water']),
            $earthPortal
        );
        $data = json_decode($response->getContent(), true);

        self::assertTrue($data['exactMatch']);
        self::assertFalse($data['edpApproved']);
        self::assertFalse($data['fromEarthPortal']);
        self::assertArrayNotHasKey('uri', $data);
    }

    public function testKeywordWithEarthPortalExactMatchIsVerified(): void
    {
        $earthPortal = $this->createMock(EarthPortalAnnotatorService::class);
        $earthPortal->method('getKeywordSuggestions')->willReturn([]);
        $earthPortal->method('hasExactKeyword')->willReturn(true);
        $this->searchService->method('getSimilarKeywords')->willReturn([]);

        $response = $this->controller->keywordCheck(
            Request::create('/api/autocompletion/keyword-check', 'GET', ['keyword' => 'water']),
            $earthPortal
        );
        $data = json_decode($response->getContent(), true);

        self::assertTrue($data['edpApproved']);
        self::assertTrue($data['fromEarthPortal']);
        self::assertTrue($data['exactMatch']);
        self::assertSame(1, $data['score']);
    }

    public function testKeywordCheckThrowsInternalErrorOnEarthPortalFailure(): void
    {
        $earthPortal = $this->createMock(
            EarthPortalAnnotatorService::class
        );

        $earthPortal
            ->method('getKeywordSuggestions')
            ->willThrowException(
                new \RuntimeException('down')
            );

        $request = Request::create(
            '/api/autocompletion/keyword-check',
            'GET',
            ['keyword' => 'soil']
        );

        $this->expectException(
            \App\Exception\InternalErrorException::class
        );

        $this->controller->keywordCheck(
            $request,
            $earthPortal
        );
    }

    // -----------------------------------------------------------------
    // allCategories / getLinkedCategories
    // -----------------------------------------------------------------

    public function testAllCategoriesReturnsSortedAlphabetically(): void
    {
        $this->categoryRepository
            ->method('findAll')
            ->willReturn([
                $this->makeCategory('Zoology', 3),
                $this->makeCategory('Biology', 1),
                $this->makeCategory('Astronomy', 2),
            ]);

        $response = $this->controller->allCategories();

        $data = json_decode($response->getContent(), true);

        $names = array_column($data['categories'], 'name');

        $this->assertSame(
            ['Astronomy', 'Biology', 'Zoology'],
            $names
        );
    }

    // -----------------------------------------------------------------
    // extractDateRange / extractSampleDateRange
    // -----------------------------------------------------------------

    private function callExtractDateRange(Request $request): array
    {
        $method = new \ReflectionMethod(
            SearchController::class,
            'extractDateRange'
        );

        return $method->invoke(
            $this->controller,
            $request
        );
    }

    private function callExtractSampleDateRange(Request $request): array
    {
        $method = new \ReflectionMethod(
            SearchController::class,
            'extractSampleDateRange'
        );

        return $method->invoke(
            $this->controller,
            $request
        );
    }

    public function testExtractDateRangeReadsNestedParams(): void
    {
        $request = Request::create(
            '/',
            'GET',
            [
                'dateRange' => [
                    'firstDate' => '2024-01-01',
                    'lastDate' => '2024-06-01',
                ],
            ]
        );

        $this->assertSame(
            [
                'gte' => '2024-01-01',
                'lte' => '2024-06-01',
            ],
            $this->callExtractDateRange($request)
        );
    }

    public function testExtractDateRangeFallsBackToFlatParams(): void
    {
        $request = Request::create(
            '/',
            'GET',
            [
                'startDate' => '2024-01-01',
                'endDate' => '2024-06-01',
            ]
        );

        $this->assertSame(
            [
                'gte' => '2024-01-01',
                'lte' => '2024-06-01',
            ],
            $this->callExtractDateRange($request)
        );
    }

    public function testExtractDateRangeReturnsEmptyWhenNoParams(): void
    {
        $request = Request::create('/', 'GET');

        $this->assertSame(
            [],
            $this->callExtractDateRange($request)
        );
    }

    public function testExtractDateRangeHandlesNumericEpochMillis(): void
    {
        $request = Request::create(
            '/',
            'GET',
            [
                'start' => '1700000000000',
                'end' => '1710000000000',
            ]
        );

        $this->assertSame(
            [
                'gte' => 1700000000000,
                'lte' => 1710000000000,
            ],
            $this->callExtractDateRange($request)
        );
    }

    public function testExtractDateRangeRestoresPlusSignInIsoDates(): void
    {
        // URL parsing can turn '+' into a space;
        // the controller should restore it.
        $request = Request::create(
            '/',
            'GET',
            [
                'start' => '2024-01-01T00:00:00 02:00',
            ]
        );

        $result = $this->callExtractDateRange($request);

        $this->assertSame(
            '2024-01-01T00:00:00+02:00',
            $result['gte']
        );
    }

    public function testExtractSampleDateRangeReadsFlatParams(): void
    {
        $request = Request::create(
            '/',
            'GET',
            [
                'startSampleDate' => '2020-01-01',
                'endSampleDate' => '2020-12-31',
            ]
        );

        $this->assertSame(
            [
                'gte' => '2020-01-01',
                'lte' => '2020-12-31',
            ],
            $this->callExtractSampleDateRange($request)
        );
    }

    // -----------------------------------------------------------------
    // mapSearch
    // -----------------------------------------------------------------

    public function testMapSearchRejectsInvalidGeoPayloadWithoutGeoText(): void
    {
        $this->expectException(
            \App\Exception\BadRequestException::class
        );

        $request = Request::create(
            '/api/data/mapSearch',
            'GET',
            ['q' => 'x']
        );

        $em = $this->createMock(
            \Doctrine\ORM\EntityManagerInterface::class
        );

        $this->controller->mapSearch(
            $request,
            $em
        );
    }

    public function testMapSearchAcceptsValidBoundingBox(): void
    {
        $this->categoryRepository
            ->method('findAll')
            ->willReturn([]);

        $this->searchService
            ->expects($this->once())
            ->method('mapSearch')
            ->willReturn([
                'results' => [],
                'facetOptions' => [],
                'dateRange' => [],
                'sampleDateRange' => [],
            ]);

        $request = Request::create(
            '/api/data/mapSearch',
            'GET',
            [
                'minLat' => 41.0,
                'maxLat' => 51.0,
                'minLng' => -5.0,
                'maxLng' => 9.0,
            ]
        );

        $em = $this->createMock(
            \Doctrine\ORM\EntityManagerInterface::class
        );

        $response = $this->controller->mapSearch(
            $request,
            $em
        );

        $this->assertSame(
            200,
            $response->getStatusCode()
        );
    }

    public function testMapSearchThrowsInternalErrorWhenGeoTextTranslationFails(): void
    {
        $this->searchService
            ->method('translateGeoTextQuery')
            ->willReturn(null);

        $request = Request::create(
            '/api/data/mapSearch',
            'GET',
            ['geoText' => 'Atlantis']
        );

        $em = $this->createMock(
            \Doctrine\ORM\EntityManagerInterface::class
        );

        $this->expectException(
            \App\Exception\InternalErrorException::class
        );

        $this->controller->mapSearch(
            $request,
            $em
        );
    }

    public function testMapSearchIncludesTranslatedGeoQueryInResponse(): void
    {
        $this->categoryRepository
            ->method('findAll')
            ->willReturn([]);

        $this->searchService
            ->method('translateGeoTextQuery')
            ->willReturn([
                'minLat' => 41.0,
                'maxLat' => 51.0,
                'minLng' => -5.0,
                'maxLng' => 9.0,
            ]);

        $this->searchService
            ->method('mapSearch')
            ->willReturn([
                'results' => [],
                'facetOptions' => [],
                'dateRange' => [],
                'sampleDateRange' => [],
            ]);

        $request = Request::create(
            '/api/data/mapSearch',
            'GET',
            ['geoText' => 'France']
        );

        $em = $this->createMock(
            \Doctrine\ORM\EntityManagerInterface::class
        );

        $response = $this->controller->mapSearch(
            $request,
            $em
        );

        $data = json_decode(
            $response->getContent(),
            true
        );

        $this->assertArrayHasKey(
            'geoQuery',
            $data
        );

        $this->assertSame(
            41,
            $data['geoQuery']['minLat']
        );
    }
}