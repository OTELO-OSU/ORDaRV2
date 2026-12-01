<?php
namespace App\Service;

use Symfony\Contracts\HttpClient\HttpClientInterface;
use FOS\ElasticaBundle\Finder\PaginatedFinderInterface;
use Psr\Log\LoggerInterface;
use Doctrine\ORM\EntityManagerInterface;
use App\Repository\UserRepository;
use App\Exception\InternalErrorException;
use App\Exception\UserNotFoundException;
use App\Entity\DatasetVersioning;

/**
 * SearchService - Unified logic for semantic and category-based document search
 *
 * Search Methods:
 * - categorySearch()                      : Execute category-based search with additional facet and date range filters
 * - semanticSearch()                       : Execute KNN vector similarity search with faceted filtering
 * - mapSearch()                            : Run geo-spatial search with optional semantic text constraints
 * - getSimilarKeywords()                   : Retrieve similar keywords for a given term using Elasticsearch fuzzy search
 *
 * Dataset Lookup Methods:
 * - findDatasetsByVerifiedOrcid()            : Find datasets linked to a verified ORCID subject
 * - findByDoi()                            : Retrieve a dataset by its DOI identifier
 * - searchById()                           : Retrieve a single dataset by id (with optional EM lookup)
 * - searchDuplicate()                      : Run duplicate detection/search utility for datasets
 * - searchVersioning()                     : Get version history for a given dataset
 * - searchSimilarDocuments()               : Find similar datasets using vector similarity
 * - searchByName()                         : Search authors by name, with domain/institution filters, sort and pagination
 * - findRelatedToUser()                    : Find datasets related to a specific user (by email/name match)
 *
 * Entity, Category & Author Lookup Methods:
 * - findRor()                              : Look up ROR identifier for an institution by id
 * - findAffiliationName()                  : Look up affiliation name from ROR id
 * - findAuthorInfo()                       : Retrieve author details and associated datasets
 * - getIdsFromMails()                      : Retrieve user IDs from a list of email addresses
 *
 * Public helpers Methods:
 * - translateGeoTextQuery()                : Translate a geo-oriented text query to map polygons/coordinates
 * - convertPointToWGS84()                  : Convert a single lat/lon point to WGS84 (Greenwich) if needed
 * 
 * Private helpers Methods:
 * - resolveUploadDir()                     : Resolve the base upload directory for dataset files
 * - formatResultPage()                     : Format a page of entities for search response (with author enrichment)
 * - normalizePagination()                  : Normalize page/pageSize inputs within allowed bounds
 * - fetchEntitiesByIds()                   : Fetch full entity objects for a list of IDs, preserving order
 * - applyPostFilters()                     : Apply auteurs/sampleDateRange/file_type post-filters to a result set
 * - stripInternalFields()                  : Remove internal-only fields (keywords, doc, sample_type) before response
 * - extractEarliestSampleTimestamp()       : Compute earliest usable sample timestamp for sort keys
 * - normalizeSortField()                   : Restrict a client-provided sort field to the allowed whitelist
 * - resolveEmailIdMap()                    : Resolve a list of emails to their corresponding user IDs
 * - formatAuteurs()                        : Format raw author metadata, resolving emails to user IDs
 * - collectAuteurEmailsFromItems()         : Collect all unique author emails from a list of dataset entities
 * - addFilterConditionToBoolQuery()        : Add a filter condition to an Elastica BoolQuery
 * - buildElasticaQueryFromCondition()      : Build an Elastica query from a filter condition
 * - buildFlexibleFacetCondition()          : Build a facet filter condition for Elasticsearch
 * - buildInstitutionFacetCondition()       : Build an institution facet filter condition for Elasticsearch
 * - resolveFacetKeywordField()             : Resolve facet name to Elasticsearch keyword field path
 * - shouldSplitScalarCsvValue()            : Determine whether a scalar value should be split into CSV array
 * - escapeQueryStringReservedCharacters()  : Escape/normalize reserved characters in query string for Elasticsearch
 * - addLiteralTitleBoosts()                : Add additional boosting for exact title/subtitle matches in term search
 * - searchIdsByExpression()                : Recursively evaluate query expressions and combine ID sets
 * - isFullyQuotedExpression()              : Detect whether an expression is a single quoted phrase
 * - normalizeImplicitAndAroundQuotes()     : Rewrite glued quote syntax (e.g. a"b") to explicit AND
 * - extractInlineAuthorFilter()            : Parse inline author(...) / auhor(...) filters from query text
 * - stripOuterParentheses()                : Remove redundant outer parentheses for grouped expressions
 * - isFullyWrappedByParentheses()          : Validate full-expression outer parenthesis wrapping
 * - detectTopLevelOperator()               : Find AND/OR/MINUS operators outside quotes and parentheses
 * - searchHybridForSide()                  : Execute term-first hybrid search (regular then semantic)
 * - extractSemanticText()                  : Keep semantic terms while removing quoted/excluded fragments
 * - normalizeFilterValues()                : Convert filter values to array format
 * - buildFacetCounts()                     : Aggregate and count distinct values for facet options
 * - buildSimpleFacetCounts()               : Build value=>count facet options for flat/array-valued author fields
 * - filterResultsByAuteurs()               : Post-process results to filter by author names (AND logic)
 * - filterResultsByFileType()              : Post-process results to filter by file extension/type (AND logic)
 * - extractDateRange()                     : Extract min/max updatedAt dates from result set
 * - extractSampleDateRange()               : Extract sample date min/max from results
 * - filterResultsBySampleDateRange()       : Post-filter results by sample date ranges
 * - normalizeDate()                        : Normalize various date formats to ISO/epoch_millis
 * - getEmbedding()                         : Call embedding service for vector representation of text
 * - executeKnnSearch()                     : Run KNN query with optional filters against Elasticsearch
 * - executeRegularTermSearch()             : Run regular Elasticsearch query_string search with filters
 * - executeFilterOnlySearch()              : Run filter-only search when semantic vector is not required
 * - mergeUniqueIds()                       : Merge ordered ID lists while preserving uniqueness
 * - intersectIds()                         : Keep IDs present in both lists
 * - subtractIds()                          : Remove right-side IDs from left-side IDs
 * - buildGeoFilterCondition()              : Build a raw ES geo_shape/geo_polygon filter condition from a geo query
 * - extractGeoPointsFromMapQuery()         : Extract polygon/point coordinates from strict min/max bounds payload
 * - findPointsMean()                       : Compute centroid point from sampled coordinates (with CRS conversion)
 * - normalizeCoordinateSystemLabel()       : Normalize a free-text coordinate system label (trim/uppercase/collapse)
 * - resolveCanonicalCoordinateSystem()     : Resolve a coordinate system label to a canonical internal key
 * - getEllipsoidParams()                   : Return ellipsoid parameters (semi-major axis, eccentricity) by name
 * - getCoordinateSystemDefinition()        : Return projection/datum definition for a canonical coordinate system
 * - lccInverse()                           : Lambert Conformal Conic inverse projection (Snyder)
 * - utmInverse()                           : Transverse Mercator (UTM) inverse projection (Snyder)
 * - geodeticToGeocentric()                 : Convert geodetic lat/lon on an ellipsoid to geocentric X/Y/Z
 * - geocentricToGeodetic()                 : Convert geocentric X/Y/Z to geodetic lat/lon on WGS84 (iterative)
 * - runNativeAggregations()                : Run native Elasticsearch aggregations for facets and counts
 * - fetchFacetDataByIds()                  : Fetch facet data for a list of IDs using Elasticsearch terms aggregation
 * - sortFacetRows()                        : Sort facet rows by sort field / order
 * - paginateFromIds()                      : Paginate a list of IDs and return the corresponding entities
 * - executeScrollingIdSearch()             : Gets all IDs matching a BoolQuery, using ES scroll/search_after to page through the results
 * - formatRelatedPage()                    : Format a page of entities for related-to-user search response (with author enrichment)
 *
 * Features:
 * - Semantic Search: Converts query text to embeddings via external service and uses Elasticsearch executeKnnSearch
 * - Search Operators: Supports AND, OR, MINUS, exact phrase (""), wildcard (*), and grouped subexpressions with parentheses
 * - Operator Semantics: OR merges left/right results, AND keeps intersection, MINUS subtracts right expression from left
 * - Inline Author Filter: Supports author(a,b,...) and auhor(a,b,...) in query text as OR author post-filters
 * - Hybrid Ranking: Regular term-search results are returned first, then semantic results (sorted by score desc)
 * - Category Search: Filters by category as primary condition and supports additional facet filters
 * - Author Search: Fuzzy/prefix name matching with domain/institution facets, sorting, and pagination
 * - Faceted Filtering: Supports filtering by category, auteurs, institution, access_type, file_type and custom facet mappings
 * - Date Range Filtering: Supports filtering by updatedAt and sampleDate with gte/lte
 * - Facet Aggregation: Returns counts of values for each facet field across results
 * - Sorting: Supports sorting by relevance, title, date, or sampleDate (ascending/descending)
 * - Post-processing: Author, file-type, and sample-date based filtering performed after initial query when needed
 * - Duplicate detection and per-id lookup utilities
 * - Version history retrieval for dataset lineage
 * - Similar dataset discovery via vector similarity search
 * - Author profile and related datasets retrieval
 * - ROR institution lookup and affiliation name resolution
 * - Geo-spatial Search: Bounding-box or GeoJSON polygon/multipolygon filtering via geo_shape/geo_polygon queries
 * - Coordinate System Conversion: Converts sampling points in NTF/ED50/RGF93/UTM systems to WGS84 for map display
 * - Robust error handling and optional min-score threshold for semantic matches
 *
 * Data Processing:
 * - Converts free-text query to embedding vector using the configured embedding service
 * - Builds KNN + filter queries combining term/terms/range clauses for ES
 * - Normalizes filter values and date inputs, formatting ranges to epoch_millis when required
 * - Aggregates facet counts from result set and computes date ranges
 * - Applies post-filters (authors, file type, sample date ranges) when metadata fields are formatted as strings
 * - Performs ellipsoid/datum/projection math to convert legacy French coordinate systems to WGS84
 *
 * Elasticsearch Integration:
 * - KNN (k-nearest neighbors) search on metadata_vector field
 * - terms query for array fields (e.g. metadata.category)
 * - term query for single-value fields
 * - range query for date filtering (epoch_millis/ISO handling)
 * - bool query combining multiple filter conditions
 * - geo_shape / geo_polygon query for map-based search
 * - fuzzy query for similar-keyword suggestions
 *
 * Configuration (from services.yaml):
 * - facet_fields: list of facets to aggregate (e.g. ['category','auteurs','institution','access_type'])
 * - facet_field_map: maps facet names to ES field paths
 * - SEMANTIC_MIN_SCORE: optional min score threshold for KNN results
 * - embeddingUrl: external embedding service endpoint (configurable)
 * - uploadDir: base directory where uploaded dataset files are stored on disk
 * - maxIdCollectionSize / defaultPageSize / maxPageSize: pagination and result-set size limits
 */
class SearchService
{

    /** HTTP client for calling embedding service */
    private HttpClientInterface $httpClient;

    /** Elasticsearch finder for executing queries */
    private PaginatedFinderInterface $finder;
    private PaginatedFinderInterface $userFinder;

    private PaginatedFinderInterface $versionFinder;

    /** Fields to include in facet aggregations */
    private array $facetFields;

    /** Maps facet names to Elasticsearch field paths */
    private array $facetFieldMap;

    /** Minimum score threshold; results below this are filtered out (from SEMANTIC_MIN_SCORE env) */
    private ?float $defaultMinScore;

    private LoggerInterface $logger;

    private UserRepository $userRepository;

    private EmbeddingTokenService $embeddingTokenService;

    private \Elastica\Client $client;

    private int $maxIdCollectionSize;
    private int $defaultPageSize;
    private int $maxPageSize;

    private int $knnK;
    private int $knnNumCandidates;

    /** Embedding service endpoint. Falls back to $_ENV['EMBEDDING_URL'] if not injected. */
    private string $embeddingUrl;

    /** Base directory for uploaded dataset files. Falls back to $_ENV['UPLOAD_DIR'] if not injected. */
    private string $uploadDir;

    private const DUPLICATE_MAX_RESULTS = 25;

    /**
     * Initializes the unified search service.
     *
     * @param HttpClientInterface $httpClient HTTP client for embedding API
     * @param PaginatedFinderInterface $finder Elasticsearch finder
     * @param LoggerInterface $logger Logger for error/debugging
     * @param array $facetFields List of facet field names
     * @param array $facetFieldMap Mapping from facet names to ES field paths
     * @param float|null $defaultMinScore Optional minimum score threshold (env: SEMANTIC_MIN_SCORE)
     */
    public function __construct(
        HttpClientInterface $httpClient,
        PaginatedFinderInterface $finder,
        PaginatedFinderInterface $userFinder,
        array $facetFields,
        array $facetFieldMap,
        LoggerInterface $logger,
        PaginatedFinderInterface $versionFinder,
        UserRepository $userRepository,
        \Elastica\Client $client,
        int $maxIdCollectionSize = 2000,
        int $defaultPageSize = 30,
        int $maxPageSize = 1000,
        ?float $defaultMinScore = null,
        int $knnK = 100,
        int $knnNumCandidates = 1000,
        ?EmbeddingTokenService $embeddingTokenService = null,
    ) {
        $this->maxIdCollectionSize = $maxIdCollectionSize;
        $this->defaultPageSize = $defaultPageSize;
        $this->maxPageSize = $maxPageSize;
        $this->httpClient = $httpClient;
        $this->finder = $finder;
        $this->userFinder = $userFinder;
        $this->versionFinder = $versionFinder;
        $this->facetFields = $facetFields;
        $this->facetFieldMap = $facetFieldMap;
        $this->logger = $logger;
        $this->defaultMinScore = $defaultMinScore;
        $this->userRepository = $userRepository;
        $this->knnK = $knnK;
        $this->knnNumCandidates = $knnNumCandidates;
        $this->client = $client;
        $this->embeddingTokenService = $embeddingTokenService;
        $this->embeddingUrl = $_ENV['EMBEDDING_URL'];
        $this->uploadDir =$_ENV['UPLOAD_DIR'];
    }

    /**
     * Format entity page for search results (with author enrichment and email->id resolution).
     * Used by both semantic and category search so that authors are consistently sanitized
     * (no raw emails leaked to the client) across every result type.
     */
    private function formatResultPage(array $entities): array
    {
        $emailIdMap = $this->resolveEmailIdMap($this->collectAuteurEmailsFromItems($entities));

        $data = [];
        foreach ($entities as $item) {
            $categoryNames = array_map(fn($cat) => $cat->getName(), $item->getCategories()->toArray());
            $metadata = $item->getMetadata();
            $auteurs = $this->formatAuteurs($metadata['auteur'] ?? [], $emailIdMap);
            $institutions = array_column($auteurs, 'institution');
            $data[] = [
                'id' => $item->getId(),
                'category' => $categoryNames,
                'title' => $metadata['title'] ?? null,
                'description' => $metadata['description'] ?? null,
                'auteurs' => $auteurs,
                'institution' => $institutions,
                'access_type' => $metadata['accessType'] ?? $metadata['access_type'] ?? null,
                'sampleDate' => $metadata['sampleDate'] ?? null,
                'samplePeriods' => $metadata['samplePeriods'] ?? null,
                'doi' => $item->getDOI() ?? null,
                'version' => $item->getVersion() ?? null,
                'date' => $item->getUpdatedAt() ?? null,
                'doc' => $item->getDoc() ?? null,
                'keywords' => $metadata['keywords'] ?? null,
                'sample_type' => $metadata['sampleType'] ?? null,
            ];
        }

        return $data;
    }

    /**
     * Find datasets by a verified ORCID.
     *
     * @param string $orcidSub The ORCID sub to search for
     * @return array The found datasets
     */
    public function findDatasetsByVerifiedOrcid(string $orcidSub): array
    {
        // Build an Elastica query to find datasets where the author ORCID matches the user's ORCID sub
        $boolQuery = new \Elastica\Query\BoolQuery();
        $boolQuery->addFilter(new \Elastica\Query\Term(['metadata.auteur.orcid' => $orcidSub]));
        $boolQuery->addMustNot(new \Elastica\Query\Term(['version' => 'v0']));
        $datasetsToLink = $this->finder->find($boolQuery);
        return $datasetsToLink;
    }

    /**
     * Normalizes pagination parameters, ensuring page >= 1 and pageSize within allowed bounds.
     *
     * @return array{page:int,pageSize:int}
     */
    private function normalizePagination(int $page, int $pageSize): array
    {
        return [
            'page' => max(1, $page),
            'pageSize' => max(1, min($this->maxPageSize, $pageSize ?: $this->defaultPageSize)),
        ];
    }

    /**
     * Builds the empty/error response shape shared by every search method, so callers
     * always receive the same set of keys regardless of which branch produced the result.
     *
     * @param int $page
     * @param int $pageSize
     * @param bool $error Whether this response represents a failure (vs. a legitimate empty result)
     * @return array
     */
    private function emptySearchResponse(int $page, int $pageSize, bool $error = false): array
    {
        $response = [
            'results' => [],
            'facetOptions' => [],
            'dateRange' => ['firstDate' => null, 'lastDate' => null],
            'sampleDateRange' => ['firstDate' => null, 'lastDate' => null],
            'total' => 0,
            'page' => $page,
            'pageSize' => $pageSize,
        ];
        if ($error) {
            $response['error'] = true;
        }
        return $response;
    }

    /**
     * Get the full entity objects for a list of IDs, preserving the order of the input IDs.
     *
     * @param array $ids
     * @return array Entity objects corresponding to the input IDs, in the same order
     */
    private function fetchEntitiesByIds(array $ids): array
    {
        if (empty($ids)) {
            return [];
        }

        $idBool = new \Elastica\Query\BoolQuery();
        $idBool->addFilter(new \Elastica\Query\Terms('id', $ids));
        $entities = $this->finder->find(new \Elastica\Query($idBool), count($ids));

        $entityMap = [];
        foreach ($entities as $ent) {
            if (is_object($ent) && method_exists($ent, 'getId')) {
                $entityMap[(string) $ent->getId()] = $ent;
            }
        }

        $ordered = [];
        foreach ($ids as $id) {
            if (isset($entityMap[(string) $id])) {
                $ordered[] = $entityMap[(string) $id];
            }
        }

        return $ordered;
    }

    /**
     * Apply post-filters to a dataset result set, returning a subset of items that match the criteria.
     *
     * @param array $data Items containing facet fields (id, category, auteurs, institution, access_type, sample_type, doc, date, sampleDate, samplePeriods)
     * @param array $postFilters
     * @return array filtered items
     */
    private function applyPostFilters(array $data, array $postFilters): array
    {
        if (!empty($postFilters['auteurs'])) {
            $data = $this->filterResultsByAuteurs($data, $postFilters['auteurs']);
        }
        if (!empty($postFilters['sampleDateRange'])) {
            $data = $this->filterResultsBySampleDateRange($data, $postFilters['sampleDateRange']);
        }
        if (!empty($postFilters['file_type'])) {
            $data = $this->filterResultsByFileType($data, $postFilters['file_type']);
        }
        return $data;
    }

    /**
     * Deletes internal fields from the data array that are not needed in the final response
     */
    private function stripInternalFields(array $data): array
    {
        return array_map(function ($item) {
            unset($item['keywords']);
            unset($item['doc']);
            unset($item['sample_type']);
            return $item;
        }, $data);
    }

    /**
     * Earliest usable sample timestamp across sampleDate and samplePeriods, used
     * as the sort key for the 'sampleDate' sort field.
     */
    private function extractEarliestSampleTimestamp(array $metadata): int
    {
        $timestamps = [];

        if (!empty($metadata['sampleDate'])) {
            $dates = is_array($metadata['sampleDate']) ? $metadata['sampleDate'] : [$metadata['sampleDate']];
            foreach ($dates as $d) {
                try {
                    $timestamps[] = (new \DateTime((string) $d))->getTimestamp();
                } catch (\Exception $e) {}
            }
        }

        if (!empty($metadata['samplePeriods']) && is_array($metadata['samplePeriods'])) {
            foreach ($metadata['samplePeriods'] as $period) {
                if (!empty($period['start'])) {
                    try {
                        $timestamps[] = (new \DateTime((string) $period['start']))->getTimestamp();
                    } catch (\Exception $e) {}
                }
            }
        }

        return $timestamps ? min($timestamps) : 0;
    }

    /**
     * Restricts a client-provided sort field to the whitelist, defaulting to
     * 'relevance' for anything unrecognized.
     */
    private function normalizeSortField(?string $sortField): string
    {
        $allowed = ['relevance', 'title', 'date', 'sampleDate'];
        return in_array($sortField, $allowed, true) ? $sortField : 'relevance';
    }

    /**
     * Resolves a list of emails to their corresponding user IDs in the database, returning a map of email => user ID.
     *
     * @param array $emails
     * @return array<string,int> Map email => user ID
     */
    private function resolveEmailIdMap(array $emails): array
    {
        $emails = array_values(array_unique(array_filter(
            $emails,
            static fn($e) => is_string($e) && $e !== ''
        )));

        if (empty($emails)) {
            return [];
        }

        $users = $this->userRepository->findBy(['email' => $emails]);

        $map = [];
        foreach ($users as $user) {
            $map[$user->getEmail()] = $user->getId();
        }

        return $map;
    }

    /**
     * 
     * Formats raw author metadata into structured author data, resolving emails to user IDs using the provided emailIdMap.
     *
     * @param array $rawAuteurs
     * @param array<string,int> $emailIdMap
     * @return array
     */
    private function formatAuteurs(array $rawAuteurs, array $emailIdMap): array
    {
        return array_map(static function ($auteur) use ($emailIdMap) {
            $email = $auteur['email'] ?? '';
            return [
                'firstname'   => $auteur['firstname'] ?? null,
                'lastname'    => $auteur['lastname'] ?? null,
                'institution' => $auteur['institution'] ?? null,
                'orcid'       => $auteur['orcid'] ?? null,
                'id'          => $emailIdMap[$email] ?? null,
            ];
        }, $rawAuteurs);
    }

    /**
     * Collect all author emails from a list of dataset entities, returning a unique list of emails.
     *
     * @param iterable $items object exposing getMetadata()
     * @return array
     */
    private function collectAuteurEmailsFromItems(iterable $items): array
    {
        $emails = [];
        foreach ($items as $item) {
            $metadata = $item->getMetadata();
            foreach ($metadata['auteur'] ?? [] as $auteur) {
                if (!empty($auteur['email'])) {
                    $emails[] = $auteur['email'];
                }
            }
        }
        return $emails;
    }

    /**
     * Find a dataset by DOI using Elasticsearch.
     * Returns the first matching dataset entity or null.
     *
     * @param string $doi
     * @return mixed|null
     */
    public function findByDoi(string $doi)
    {
        try {
            $boolQuery = new \Elastica\Query\BoolQuery();
            $should = new \Elastica\Query\Term(['doi' => $doi]);
            $boolQuery->addShould($should);
            $boolQuery->setMinimumShouldMatch(1);

            $query = new \Elastica\Query($boolQuery);
            $query->setSize(1);
            $results = $this->finder->find($query, 1);

            if (!empty($results)) {
                return $results[0];
            }
            else{
                $query->addSort(['version' => ['order' => 'desc']]);
                $results = $this->versionFinder->find($query, 1);
                if (!empty($results)) {
                    return $results[0];
                }
                else {
                    return 'Dataset with DOI ' . $doi . ' not found';
                }
                
            }
        } catch (\Throwable $e) {
            $this->logger->error('findByDoi failed: ' . $e->getMessage(), ['exception' => $e]);
            throw new \Exception('Dataset with DOI ' . $doi . ' not found');
        }
    }

    /**
     * Performs semantic search on query text with optional facet filtering.
     *
     * Supports search operators:
     *   - AND: term1 AND term2 — intersects results for each term (both must match)
     *   - OR:  term1 OR term2  — unions results for each term (either can match)
     *   - MINUS: term1 MINUS term2 — subtracts results matching term2 from term1
     *   - "":  "exact phrase"  — matches literally across all metadata (not via semantic vector)
     *   - * :  * matches all documents (ignoring semantic search, but still applying filters)
     *
     * Process:
     *   1. Parses query to extract operators, exact phrases, exclusions, and semantic parts
     *   2. Converts each semantic part to vector embeddings via embedding service
     *   3. Executes KNN queries and combines results based on operator (AND=intersect, OR=union)
     *   4. Excludes results matching the MINUS side
     *   5. Applies facet, date range, and sample date post-filters
     *   6. Aggregates facet counts from final result set
     *
     * @param string $queryText The search query text (may contain AND, OR, MINUS, "..." operators)
     * @param array $filters Optional facet filters (key => value pairs)
     * @param array $dateRange Optional date range filter ['gte' => ISO date, 'lte' => ISO date]
     * @param array $sampleDateRange Optional sample date range filter ['gte' => ISO date, 'lte' => ISO date]
     * @param int $page The page number to retrieve
     * @param int $pageSize The number of results per page
     * @param string $sortField The field to sort by
     * @param bool $sortAsc Whether to sort in ascending order
     * @param array $extraFilterConditions Additional filter conditions
     * @return array ['results' => [...], 'facetOptions' => [...], 'dateRange' => [...], 'sampleDateRange' => [...]]
     */
    public function semanticSearch(string $queryText,array $filters = [],array $dateRange = [],array $sampleDateRange = [],int $page = 1,int $pageSize = 30, string $sortField = 'relevance', bool $sortAsc = true,array $extraFilterConditions = [], bool $mapPointsOnly = false): array 
    {
        ['page' => $page, 'pageSize' => $pageSize] = $this->normalizePagination($page, $pageSize);

        try {
            $filterConditions = $extraFilterConditions;
            $postFilters = [];
    
            foreach ($filters as $key => $value) {
                if (!array_key_exists($key, $this->facetFieldMap)
                    && !in_array($key, ['institution', 'auteurs', 'file_type'], true)) {
                    continue;
                }
                if ($key === 'auteurs') {
                    $postFilters['auteurs'] = $this->normalizeFilterValues($value);
                    continue;
                }
                if ($key === 'file_type') {
                    $postFilters['file_type'] = $this->normalizeFilterValues($value);
                    continue;
                }
                $values = $this->normalizeFilterValues($value);
                if (!$values) {
                    continue;
                }
                if ($key === 'institution') {
                    foreach ($values as $val) {
                        $filterConditions[] = $this->buildInstitutionFacetCondition([(string) $val]);
                    }
                    continue;
                }
                $field = $this->facetFieldMap[$key] ?? $key;
                foreach ($values as $val) {
                    $filterConditions[] = $this->buildFlexibleFacetCondition($field, [(string) $val], false);
                }
            }
            if (!empty($dateRange)) {
                $filterConditions[] = ['range' => ['updatedAt' => $dateRange]];
            }
            if (!empty($sampleDateRange)) {
                $postFilters['sampleDateRange'] = $sampleDateRange;
            }
    
            $queryText = trim($queryText);

            // An odd number of quotes cannot be parsed into complete phrases and will
            // throw a query_string parse error further down. Strip all quotes rather
            // than let the whole search fail.
            if (substr_count($queryText, '"') % 2 !== 0) {
                $queryText = str_replace('"', '', $queryText);
            }

            $inlineAuthorFilter = $this->extractInlineAuthorFilter($queryText);
            $queryText = $inlineAuthorFilter['query'];
            if (!empty($inlineAuthorFilter['authors'])) {
                $existingAuteurFilters = $postFilters['auteurs'] ?? [];
                $postFilters['auteurs'] = array_values(array_unique(array_merge(
                    $existingAuteurFilters,
                    $inlineAuthorFilter['authors']
                )));
            }
    
            $ids = [];
            if ($queryText === '*') {
                $ids = $this->executeFilterOnlySearch($filterConditions);
            } elseif ($queryText !== '') {
                $ids = $this->searchIdsByExpression($queryText, $filterConditions);
            } elseif (!empty($postFilters['auteurs'])) {
                $ids = $this->executeFilterOnlySearch($filterConditions);
            }
    
            // Limit the number of IDs to avoid excessive memory usage and performance issues
            $ids = array_slice($ids, 0, $this->maxIdCollectionSize);
    
            $hasPhpOnlyPostFilters = !empty($postFilters['auteurs']) || !empty($postFilters['file_type']) || !empty($postFilters['sampleDateRange']);
            $nativeAggregations = (!$hasPhpOnlyPostFilters && !empty($ids))
                ? $this->runNativeAggregations([['terms' => ['id' => $ids]]])
                : null;
    
            return $this->paginateFromIds(
                $ids,
                $postFilters,
                $page,
                $pageSize,
                fn(array $pageEntities) => $this->formatResultPage($pageEntities),
                $this->normalizeSortField($sortField),
                $sortAsc,
                $nativeAggregations
           ,
                $mapPointsOnly
            );
        } catch (\Throwable $e) {
            $this->logger->error('Semantic search failed: ' . $e->getMessage(), ['exception' => $e]);
            return $this->emptySearchResponse($page, $pageSize, true);
        }
    }

    /**
     * Recursively evaluates a query expression and returns matching dataset IDs.
     *
     * Operators are resolved at top-level (outside quotes), enabling nested cases
     * such as: a AND "b", a AND (b OR c) represented without parentheses as
     * chained operators handled recursively.
     *
     * @param string $expression
     * @param array $filterConditions
     * @return array
     */
    private function searchIdsByExpression(string $expression, array $filterConditions): array
    {
        $expression = trim($expression);
        if ($expression === '') {
            return [];
        }
        if (mb_strlen($expression) > 512
            || preg_match_all('/\b(?:AND|OR|MINUS)\b/', $expression) > 8) {
            return [];
        }

        // Drop dangling leading/trailing operators (e.g. "metal AND" or "AND metal")
        // which would otherwise be treated as an empty operand and fall through to
        // an unhelpful hybrid search on the literal word "AND"/"OR"/"MINUS".
        $expression = preg_replace('/^(\s*(AND|OR)\s+)+/', '', $expression) ?? $expression;
        $expression = preg_replace('/(\s+(AND|OR)\s*)+$/', '', $expression) ?? $expression;
        $expression = trim($expression);
        if ($expression === '') {
            return [];
        }

        $expression = $this->normalizeImplicitAndAroundQuotes($expression);
        $expression = $this->stripOuterParentheses($expression);

        if ($expression === '*') {
            return $this->executeFilterOnlySearch($filterConditions);
        }

        // A fully quoted expression must run as regular term search only.
        if ($this->isFullyQuotedExpression($expression)) {
            return $this->executeRegularTermSearch($expression, $filterConditions);
        }

        $operatorInfo = $this->detectTopLevelOperator($expression);

        // Support unary exclusion syntax like "MINUS test" as "* MINUS test".
        if ($operatorInfo['operator'] === 'MINUS' && $operatorInfo['left'] === '' && $operatorInfo['right'] !== '') {
            $operatorInfo['left'] = '*';
        }

        if ($operatorInfo['operator'] === null || $operatorInfo['left'] === '' || $operatorInfo['right'] === '') {
            return $this->searchHybridForSide($expression, $filterConditions);
        }

        // If OR is found, restart the function for each side
        if ($operatorInfo['operator'] === 'OR') {
            $leftIds = $this->searchIdsByExpression($operatorInfo['left'], $filterConditions);
            $rightIds = $this->searchIdsByExpression($operatorInfo['right'], $filterConditions);
            // Requested behavior: OR returns concatenated left/right lists.
            return $this->mergeUniqueIds($leftIds, $rightIds);
        }

        // If AND is found, restart the function for each side
        if ($operatorInfo['operator'] === 'AND') {
            $leftIds = $this->searchIdsByExpression($operatorInfo['left'], $filterConditions);
            $rightIds = $this->searchIdsByExpression($operatorInfo['right'], $filterConditions);
            // Requested behavior: AND returns only datasets present in both lists.
            return $this->intersectIds($leftIds, $rightIds);
        }

        // If MINUS is found, restart the function for each side
        if ($operatorInfo['operator'] === 'MINUS') {
            $leftIds = $this->searchIdsByExpression($operatorInfo['left'], $filterConditions);
            // Exclude all results that match the right-side expression (hybrid).
            $rightIds = $this->searchIdsByExpression($operatorInfo['right'], $filterConditions);
            return $this->subtractIds($leftIds, $rightIds);
        }

        return $this->searchHybridForSide($expression, $filterConditions);
    }

    /**
     * Checks whether an expression is entirely wrapped in one pair of quotes.
     *
     * @param string $expression
     * @return bool
     */
    private function isFullyQuotedExpression(string $expression): bool
    {
        $expression = trim($expression);
        return (bool) preg_match('/^"[^"]+"$/', $expression);
    }

    /**
     * Converts glued quote syntax into explicit AND expressions.
     * Examples:
     * - a"b" => a AND "b"
     * - "a"b => "a" AND b
     * - a"b"c => a AND "b" AND c
     * - "a" AND "b" => unchanged (real quoted phrases are never merged into one)
     *
     * @param string $expression
     * @return string
     */
    private function normalizeImplicitAndAroundQuotes(string $expression): string
    {
        // Odd indexes = complete quoted phrases, even indexes = text between them.
        $parts = preg_split('/("[^"]*")/', $expression, -1, PREG_SPLIT_DELIM_CAPTURE);

        $out = '';
        foreach ($parts as $i => $part) {
            if ($i % 2 === 1) {
                // Phrase glued to a preceding word: a"b" => a AND "b"
                if ($out !== '' && preg_match('/[[:alnum:]_*]$/', $out)) {
                    $out .= ' AND ';
                }
            } elseif ($i > 0 && $part !== '' && preg_match('/^[[:alnum:]_*]/', $part)) {
                // Word glued to a preceding phrase: "a"b => "a" AND b
                $out .= ' AND ';
            }
            $out .= $part;
        }

        return trim((string) preg_replace('/\s+/', ' ', $out));
    }

    /**
     * Extracts inline author filters from query text.
     *
     * Supported syntaxes:
     * - author(b, c)
     * - auhor(b, c)  (kept for typo tolerance)
     *
     * @param string $queryText
     * @return array{query: string, authors: array}
     */
    private function extractInlineAuthorFilter(string $queryText): array
    {
        $authors = [];

        $cleanQuery = preg_replace_callback('/\b(?:author|auhor)\s*\(([^)]*)\)/i', function ($matches) use (&$authors) {
            $rawList = $matches[1] ?? '';
            $parts = preg_split('/\s*,\s*/', trim($rawList));
            if (!is_array($parts)) {
                return ' ';
            }

            foreach ($parts as $part) {
                $candidate = trim($part);
                if ($candidate === '') {
                    continue;
                }
                // Strip optional surrounding single/double quotes.
                $candidate = preg_replace('/^("|\')(.+)(\1)$/', '$2', $candidate) ?? $candidate;
                if ($candidate !== '') {
                    $authors[] = $candidate;
                }
            }

            return ' ';
        }, $queryText) ?? $queryText;

        return [
            'query' => trim((string) preg_replace('/\s+/', ' ', $cleanQuery)),
            'authors' => array_values(array_unique($authors)),
        ];
    }

    /**
     * Removes one or more fully wrapping outer parenthesis pairs.
     *
     * Examples:
     * - (a MINUS b) => a MINUS b
     * - ((a AND b)) => a AND b
     * - a AND (b MINUS c) => unchanged
     *
     * @param string $expression
     * @return string
     */
    private function stripOuterParentheses(string $expression): string
    {
        $expr = trim($expression);

        while ($this->isFullyWrappedByParentheses($expr)) {
            $expr = trim(substr($expr, 1, -1));
        }

        return $expr;
    }

    /**
     * Checks whether the full expression is wrapped by one matching pair of outer parentheses.
     *
     * @param string $expression
     * @return bool
     */
    private function isFullyWrappedByParentheses(string $expression): bool
    {
        $expression = trim($expression);
        $length = strlen($expression);

        if ($length < 2 || $expression[0] !== '(' || $expression[$length - 1] !== ')') {
            return false;
        }

        $depth = 0;
        $inQuotes = false;

        for ($i = 0; $i < $length; $i++) {
            $char = $expression[$i];

            if ($char === '"') {
                $inQuotes = !$inQuotes;
                continue;
            }

            if ($inQuotes) {
                continue;
            }

            if ($char === '(') {
                $depth++;
            } elseif ($char === ')') {
                $depth--;
                // If outer pair closes before the final char, expression is not fully wrapped.
                if ($depth === 0 && $i < $length - 1) {
                    return false;
                }
                if ($depth < 0) {
                    return false;
                }
            }
        }

        return $depth === 0;
    }

    /**
     * Detects the first top-level operator outside quotes.
     * Supported operators: AND, OR, MINUS (keyword only).
     *
     * @param string $queryText
     * @return array{operator: ?string, left: string, right: string}
     */
    private function detectTopLevelOperator(string $queryText): array
    {
        $length = strlen($queryText);
        $inQuotes = false;
        $parenthesisDepth = 0;
        $topLevelAndPositions = [];
        $topLevelOrPositions = [];
        $topLevelMinusPositions = [];

        for ($i = 0; $i < $length; $i++) {
            $char = $queryText[$i];
            if ($char === '"') {
                $inQuotes = !$inQuotes;
                continue;
            }

            if ($inQuotes) {
                continue;
            }

            if ($char === '(') {
                $parenthesisDepth++;
                continue;
            }

            if ($char === ')') {
                $parenthesisDepth = max(0, $parenthesisDepth - 1);
                continue;
            }

            if ($parenthesisDepth > 0) {
                continue;
            }

            if (substr($queryText, $i, 3) === 'AND') {
                $prev = $i > 0 ? $queryText[$i - 1] : ' ';
                $next = $i + 3 < $length ? $queryText[$i + 3] : ' ';
                if (ctype_space($prev) && ctype_space($next)) {
                    $topLevelAndPositions[] = $i;
                }
            }

            if (substr($queryText, $i, 2) === 'OR') {
                $prev = $i > 0 ? $queryText[$i - 1] : ' ';
                $next = $i + 2 < $length ? $queryText[$i + 2] : ' ';
                if (ctype_space($prev) && ctype_space($next)) {
                    $topLevelOrPositions[] = $i;
                }
            }

            if (substr($queryText, $i, 5) === 'MINUS') {
                $prev = $i > 0 ? $queryText[$i - 1] : ' ';
                $next = $i + 5 < $length ? $queryText[$i + 5] : ' ';
                if (ctype_space($prev) && ctype_space($next)) {
                    $topLevelMinusPositions[] = $i;
                }
            }

        }

        // Pick the outermost operator for recursive decomposition.
        // Priority: OR, then AND, then MINUS keyword.
        $operators = [
            'OR'    => $topLevelOrPositions,
            'AND'   => $topLevelAndPositions,
            'MINUS' => $topLevelMinusPositions,
        ];
        foreach ($operators as $op => $positions) {
            if (!empty($positions)) {
                $pos = $positions[0];
                return [
                    'operator' => $op,
                    'left'  => trim(substr($queryText, 0, $pos)),
                    'right' => trim(substr($queryText, $pos + strlen($op))),
                ];
            }
        }

        return [
            'operator' => null,
            'left' => trim($queryText),
            'right' => '',
        ];
    }

    /**
     * Executes hybrid (semantic + regular term) search for one query side.
     * Quoted content contributes only to regular term search, not semantic.
     *
     * @param string $sideText
     * @param array $filterConditions
     * @return array
     */
    private function searchHybridForSide(string $sideText, array $filterConditions): array
    {
        $sideText = mb_strtolower(trim($sideText));
        if ($sideText === '') {
            return [];
        }

        $semanticIds = [];
        $semanticText = $this->extractSemanticText($sideText);
        if ($semanticText !== '') {
            $queryVector = $this->getEmbedding($semanticText);
            $semanticIds = $this->executeKnnSearch($queryVector, $filterConditions);
        }

        $regularIds = $this->executeRegularTermSearch($sideText, $filterConditions);

        // Requested behavior: term-search results first, then semantic results.
        return $this->mergeUniqueIds($regularIds, $semanticIds);
    }

    /**
     * Removes quoted phrases from text to build the semantic-only part.
     *
     * Case-sensitive on purpose: AND/OR/MINUS are only treated as operators when
     * uppercase (see detectTopLevelOperator), so stripping a case-insensitive match
     * here would also remove legitimate lowercase words like "and", "or" — including
     * non-English words such as French "or" (gold).
     *
     * @param string $text
     * @return string
     */
    private function extractSemanticText(string $text): string
    {
        $withoutQuotes = preg_replace('/"[^"]*"/', ' ', $text) ?? $text;
        $withoutOperators = preg_replace('/\b(AND|OR|MINUS)\b|\*/', ' ', $withoutQuotes) ?? $withoutQuotes;
        return trim((string) preg_replace('/\s+/', ' ', $withoutOperators));
    }

    /**
     * Executes regular term search using Elasticsearch built-in query_string operators.
     *
     * @param string $queryText
     * @param array $filterConditions
     * @return array
     */
    private function executeRegularTermSearch(string $queryText, array $filterConditions): array
    {
        $queryText = mb_strtolower(trim($queryText));
        if ($queryText === '') {
            return [];
        }

        $rawQueryText = $queryText;
        $queryText = $this->escapeQueryStringReservedCharacters($queryText);
        if ($queryText === '') {
            return [];
        }

        $boolQuery = new \Elastica\Query\BoolQuery();
        foreach ($filterConditions as $condition) {
            $this->addFilterConditionToBoolQuery($boolQuery, $condition);
        }

        $boolQuery->addMustNot(new \Elastica\Query\Term(['version' => 'v0']));

        $queryString = new \Elastica\Query\QueryString($queryText);
        $queryString->setFields([
            'title_text^4',
            'subtitle_text^3',
            'description_text^2',
            'keywords_text^3',
            'methodology_keywords_text^2',
            'methodology_acronyms_text^2',
            'sample_type_text^2',
            'sampling_points_text^2',
            'additional_fields_text^2',
            'category_text^2',
            'doi',
        ]);
        $queryString->setDefaultOperator('AND');
        if (mb_strlen($queryText) >= 3 && preg_match('/^[\p{L}\p{N}]+$/u', $queryText) === 1) {
            $boolQuery->addShould($queryString);
            $boolQuery->addShould(new \Elastica\Query\Wildcard('title_text', '*' . $queryText . '*'));

            $fuzzyTitleMatch = new \Elastica\Query\MatchQuery();
            $fuzzyTitleMatch->setFieldQuery('title_text', $queryText);
            $fuzzyTitleMatch->setFieldFuzziness('title_text', \Elastica\Query\MatchQuery::FUZZINESS_AUTO);
            $boolQuery->addShould($fuzzyTitleMatch);
            $boolQuery->setMinimumShouldMatch(1);
        } else {
            $boolQuery->addMust($queryString);
        }
        $this->addLiteralTitleBoosts($boolQuery, $rawQueryText);

        try {
            return $this->executeScrollingIdSearch(
                $boolQuery,
                [['_score' => 'desc'], ['id' => ['order' => 'asc']]]
            );
        } catch (\Throwable $e) {
            // A malformed query_string (e.g. leftover reserved syntax) should degrade to
            // "no term matches" rather than aborting the whole search request.
            $this->logger->warning('query_string search failed, degrading to empty result: ' . $e->getMessage(), [
                'query' => $rawQueryText,
            ]);
            return [];
        }
    }

    /**
     * Adds boosted phrase clauses so exact/literal title matches rank first.
     *
     * @param \Elastica\Query\BoolQuery $boolQuery
     * @param string $rawQueryText
     * @return void
     */
    private function addLiteralTitleBoosts(\Elastica\Query\BoolQuery $boolQuery, string $rawQueryText): void
    {
        $literal = trim($rawQueryText);
        if ($literal === '') {
            return;
        }

        if (strlen($literal) >= 2 && $literal[0] === '"' && $literal[strlen($literal) - 1] === '"') {
            $literal = substr($literal, 1, -1);
        }

        $literal = trim((string) preg_replace('/\s+/', ' ', $literal));
        if ($literal === '') {
            return;
        }

        $titlePhrase = new \Elastica\Query\MatchPhrase();
        $titlePhrase->setFieldQuery('title_text', $literal);
        $titlePhrase->setFieldBoost('title_text', 20.0);
        $boolQuery->addShould($titlePhrase);

        $subtitlePhrase = new \Elastica\Query\MatchPhrase();
        $subtitlePhrase->setFieldQuery('subtitle_text', $literal);
        $subtitlePhrase->setFieldBoost('subtitle_text', 12.0);
        $boolQuery->addShould($subtitlePhrase);
    }

    /**
     * Normalizes query_string input so it matches how the standard Elasticsearch
     * analyzer tokenizes documents at index time.
     *
     * Characters like / : ! ( ) [ ] + - etc. are stripped by the analyzer during
     * indexing, so escaping them in a query (e.g. \/) would look for a literal
     * character that was never indexed — causing a miss.
     * Instead, we replace them with spaces, mirroring the analyzer's behavior.
     *
     * Preserved intentionally:
     *   - "  (phrase delimiters, e.g. "exact phrase")
     *   - *  (wildcard suffix, e.g. climat*)
     *   - AND / OR keywords (handled at a higher level)
     *
     * A bare backslash is also stripped: query_string treats it as an escape
     * character, and a stray/trailing backslash otherwise throws a parse error.
     *
     * @param string $queryText
     * @return string
     */
    private function escapeQueryStringReservedCharacters(string $queryText): string
    {
        // Replace punctuation that the standard analyzer strips (plus a bare
        // backslash, which query_string treats as an escape char) with spaces.
        // " and * are kept because query_string uses them for phrases and wildcards.
        $normalized = preg_replace('/[+\-=!(){}\[\]^~?:\/<>|&\\\\]/', ' ', $queryText) ?? $queryText;

        return trim((string) preg_replace('/\s+/', ' ', $normalized));
    }

    /**
     * Merges two ID arrays while preserving order and uniqueness.
     *
     * @param array $first
     * @param array $second
     * @return array
     */
    private function mergeUniqueIds(array $first, array $second): array
    {
        $merged = [];
        $seen = [];

        foreach ([$first, $second] as $set) {
            foreach ($set as $id) {
                $key = (string) $id;
                if (!isset($seen[$key])) {
                    $seen[$key] = true;
                    $merged[] = $id;
                }
            }
        }

        return $merged;
    }

    /**
     * Returns IDs present in both lists, preserving left-list order.
     *
     * @param array $left
     * @param array $right
     * @return array
     */
    private function intersectIds(array $left, array $right): array
    {
        $rightLookup = [];
        foreach ($right as $id) {
            $rightLookup[(string) $id] = true;
        }

        $out = [];
        foreach ($left as $id) {
            if (isset($rightLookup[(string) $id])) {
                $out[] = $id;
            }
        }

        return $out;
    }

    /**
     * Returns IDs from left list excluding IDs in right list.
     *
     * @param array $left
     * @param array $right
     * @return array
     */
    private function subtractIds(array $left, array $right): array
    {
        $rightLookup = [];
        foreach ($right as $id) {
            $rightLookup[(string) $id] = true;
        }

        return array_values(array_filter($left, static function ($id) use ($rightLookup) {
            return !isset($rightLookup[(string) $id]);
        }));
    }

    /**
     * Searches documents by category with optional facet and date range filtering.
     *
     * Process:
     *  1. Validates category input and normalizes pagination parameters
     *  2. Builds filter conditions for category and additional facets
     *  3. Executes Elasticsearch query to retrieve matching document IDs
     *  4. Aggregates results and computes facet counts
     *
     * @param string $category The document category to filter by
     * @param array $filters Optional additional facet filters (key => value pairs)
     * @param array $dateRange Optional date range filter ['gte' => value, 'lte' => value]
     * @param array $sampleDateRange Optional sample date range filter ['gte' => value, 'lte' => value]
     * @param int $page The page number to retrieve
     * @param int $pageSize The number of results per page
     * @param string $sortField The field to sort by
     * @param bool $sortAsc Whether to sort in ascending order
     * @return array ['results' => [...], 'facetOptions' => [...], 'dateRange' => [...]]
     */
    public function categorySearch(string $category,array $filters = [],array $dateRange = [],array $sampleDateRange = [],int $page = 1,int $pageSize = 30, string $sortField = 'relevance', bool $sortAsc = true, bool $mapPointsOnly = false): array 
    {
        ['page' => $page, 'pageSize' => $pageSize] = $this->normalizePagination($page, $pageSize);

        if (!$category) {
            return $this->emptySearchResponse($page, $pageSize);
        }

        try {
            $filterConditions = [$this->buildFlexibleFacetCondition('category', [$category], true)];
            $postFilters = [];

            foreach ($filters as $key => $value) {
                if ($key === 'auteurs') {
                    $postFilters['auteurs'] = $this->normalizeFilterValues($value);
                    continue;
                }
                if ($key === 'file_type') {
                    $postFilters['file_type'] = $this->normalizeFilterValues($value);
                    continue;
                }
                $values = $this->normalizeFilterValues($value);
                if (!$values) {
                    continue;
                }
                if ($key === 'institution') {
                    foreach ($values as $val) {
                        $filterConditions[] = $this->buildInstitutionFacetCondition([(string) $val]);
                    }
                    continue;
                }
                $field = $this->facetFieldMap[$key] ?? $key;
                foreach ($values as $val) {
                    $filterConditions[] = $this->buildFlexibleFacetCondition($field, [(string) $val], false);
                }
            }

            if (!empty($dateRange)) {
                $filterConditions[] = ['range' => ['updatedAt' => $dateRange]];
            }
            if (!empty($sampleDateRange)) {
                $postFilters['sampleDateRange'] = $sampleDateRange;
            }

            $hasPhpOnlyPostFilters = !empty($postFilters['auteurs']) || !empty($postFilters['file_type']) || !empty($postFilters['sampleDateRange']);
            $nativeAggregations = $hasPhpOnlyPostFilters ? null : $this->runNativeAggregations($filterConditions);

            $boolQuery = new \Elastica\Query\BoolQuery();
            foreach ($filterConditions as $condition) {
                $this->addFilterConditionToBoolQuery($boolQuery, $condition);
            }
            $boolQuery->addMustNot(new \Elastica\Query\Term(['version' => 'v0']));

            // Only IDs are needed here — no _source payload, no Doctrine hydration at this stage.
            $query = new \Elastica\Query($boolQuery);
            $query->setSize($this->maxIdCollectionSize);
            $query->setSource(false);
            $query->setSort([['id' => ['order' => 'asc']]]);
            $index = $this->client->getIndex('data');
            $response = $index->search($query->toArray());
            $ids = array_map(fn($h) => $h->getId(), $response->getResults());

            return $this->paginateFromIds(
                $ids,
                $postFilters,
                $page,
                $pageSize,
                fn(array $pageEntities) => $this->formatResultPage($pageEntities),
                $this->normalizeSortField($sortField),
                $sortAsc,
                $nativeAggregations
           ,
                $mapPointsOnly
            );
        } catch (\Throwable $e) {
            $this->logger->error('Category search failed: ' . $e->getMessage(), ['exception' => $e]);
            return $this->emptySearchResponse($page, $pageSize, true);
        }
    }

    /**
     * Filters results by sample date range (metadata.sampleDate).
     *
     * Sample dates can be a single string or an array of strings in the flattened
     * metadata field. This method performs post-filtering on retrieved results.
     *
     * @param array $results Results to filter
     * @param array $sampleDateRange Date range with 'gte' and/or 'lte' values
     * @return array Filtered results
     */
    private function filterResultsBySampleDateRange(array $results, array $sampleDateRange): array
    {
        if (empty($sampleDateRange)) {
            return $results;
        }

        $filterStart = isset($sampleDateRange['gte']) ? $this->normalizeDate($sampleDateRange['gte']) : null;
        $filterEnd = isset($sampleDateRange['lte']) ? $this->normalizeDate($sampleDateRange['lte']) : null;

        // Ranges overlap when: resultEnd >= filterStart AND resultStart <= filterEnd.
        // For a single date (start === end === $d), this reduces to filterStart <= d <= filterEnd.
        $overlaps = function (string $start, string $end) use ($filterStart, $filterEnd): bool {
            $startCheck = ($filterStart === null || $end >= $filterStart);
            $endCheck = ($filterEnd === null || $start <= $filterEnd);
            return $startCheck && $endCheck;
        };

        return array_values(array_filter($results, function ($result) use ($overlaps) {
            $hasSampleInfo = false;

            // sampleDate can be a single string or an array of strings.
            $sampleDates = $result['sampleDate'] ?? null;
            if ($sampleDates !== null && $sampleDates !== '') {
                $sampleDates = is_array($sampleDates) ? $sampleDates : [$sampleDates];
                foreach ($sampleDates as $date) {
                    if ($date === null || $date === '') {
                        continue;
                    }
                    $d = $this->normalizeDate($date);
                    if ($d === '') {
                        continue;
                    }
                    $hasSampleInfo = true;
                    if ($overlaps($d, $d)) {
                        return true;
                    }
                }
            }

            // samplePeriods: array of {start, end}
            if (!empty($result['samplePeriods']) && is_array($result['samplePeriods'])) {
                foreach ($result['samplePeriods'] as $period) {
                    $start = !empty($period['start']) ? $this->normalizeDate($period['start']) : '';
                    $end = !empty($period['end']) ? $this->normalizeDate($period['end']) : '';
                    if ($start === '' && $end === '') {
                        continue;
                    }
                    $hasSampleInfo = true;
                    // Fall back to the other bound when only one side is known.
                    $effectiveStart = $start !== '' ? $start : $end;
                    $effectiveEnd = $end !== '' ? $end : $start;
                    if ($overlaps($effectiveStart, $effectiveEnd)) {
                        return true;
                    }
                }
            }

            // No sample date information at all, or none of it overlaps the range.
            return false;
        }));
    }

    /**
     * Normalizes a date value to YYYY-MM-DD format for comparison.
     *
     * @param mixed $dateValue Date string, timestamp, or DateTime object
     * @return string Date in YYYY-MM-DD format
     */
    private function normalizeDate($dateValue): string
    {
        if ($dateValue instanceof \DateTimeInterface) {
            return $dateValue->format('Y-m-d');
        }

        // If already in YYYY-MM-DD format, return as-is
        if (is_string($dateValue) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateValue)) {
            return $dateValue;
        }

        // Year-only or year-month strings: complete to a full date rather than
        // letting DateTime's string parser misinterpret e.g. "2020" as a time (20:20).
        if (is_string($dateValue) && preg_match('/^\d{4}$/', $dateValue)) {
            return $dateValue . '-01-01';
        }
        if (is_string($dateValue) && preg_match('/^\d{4}-\d{2}$/', $dateValue)) {
            return $dateValue . '-01';
        }

        // Numeric epoch (seconds or milliseconds). Require enough digits so a bare
        // year like 2020 isn't mistaken for a Unix timestamp.
        if (is_numeric($dateValue) && strlen((string) (int) $dateValue) >= 9) {
            $timestamp = (int) $dateValue;
            if ($timestamp > 10000000000) {
                $timestamp = (int) ($timestamp / 1000);
            }
            return gmdate('Y-m-d', $timestamp);
        }

        // Try to parse as date string
        try {
            $date = new \DateTime((string) $dateValue);
            return $date->format('Y-m-d');
        } catch (\Exception $e) {
            return '';
        }
    }

    /**
     * Extracts the first and last dates from search results.
     *
     * Finds the minimum (earliest) and maximum (latest) dates across all results.
     *
     * @param array $results Search results containing date values
     * @return array An associative array with 'firstDate' and 'lastDate' (ISO 8601 format) or null if no dates
     */
    private function extractDateRange(array $results): array
    {
        $dates = [];
        
        foreach ($results as $result) {
            if (isset($result['date']) && $result['date'] !== null) {
                if ($result['date'] instanceof \DateTimeInterface) {
                    $dates[] = $result['date'];
                } else {
                    try {
                        $dates[] = new \DateTime((string)$result['date']);
                    } catch (\Exception $e) {
                        // Skip invalid dates
                    }
                }
            }
        }

        if (empty($dates)) {
            return [
                'firstDate' => null,
                'lastDate' => null,
            ];
        }

        usort($dates, fn($a, $b) => $a <=> $b);
        
        return [
            'firstDate' => $dates[0]->format('c'), // ISO 8601 format
            'lastDate' => $dates[count($dates) - 1]->format('c'),
        ];
    }

    /**
     * Extracts the first and last sample dates from search results.
     *
     * Finds the minimum (earliest) and maximum (latest) sample dates across all results.
     * Handles sampleDate field from dataset metadata.
     *
     * @param array $results Search results containing sampleDate values
     * @return array An associative array with 'firstDate' and 'lastDate' (ISO 8601 format) or null if no dates
     */
    private function extractSampleDateRange(array $results): array
    {
        $dates = [];
        foreach ($results as $result) {
            // Handle sampleDate as array
            if (isset($result['sampleDate']) && is_array($result['sampleDate'])) {
                foreach ($result['sampleDate'] as $date) {
                    if ($date !== null && $date !== '') {
                        try {
                            $dates[] = new \DateTime((string)$date);
                        } catch (\Exception $e) {
                            // Skip invalid dates
                        }
                    }
                }
            } elseif (isset($result['sampleDate']) && $result['sampleDate'] !== null && $result['sampleDate'] !== '') {
                // Handle single sampleDate (if not array)
                try {
                    $dates[] = new \DateTime((string)$result['sampleDate']);
                } catch (\Exception $e) {
                    // Skip invalid dates
                }
            }

            // Handle samplePeriods as array of objects with start/end
            if (isset($result['samplePeriods']) && is_array($result['samplePeriods'])) {
                foreach ($result['samplePeriods'] as $period) {
                    if (isset($period['start']) && $period['start'] !== null && $period['start'] !== '') {
                        try {
                            $dates[] = new \DateTime((string)$period['start']);
                        } catch (\Exception $e) {}
                    }
                    if (isset($period['end']) && $period['end'] !== null && $period['end'] !== '') {
                        try {
                            $dates[] = new \DateTime((string)$period['end']);
                        } catch (\Exception $e) {}
                    }
                }
            }
        }

        if (empty($dates)) {
            return [
                'firstDate' => null,
                'lastDate' => null,
            ];
        }

        usort($dates, fn($a, $b) => $a <=> $b);
        return [
            'firstDate' => $dates[0]->format('c'), // ISO 8601 format
            'lastDate' => $dates[count($dates) - 1]->format('c'),
        ];
    }

    /**
     * Aggregates facet counts from search results.
     *
     * Counts occurrences of each facet value across all results,
     * then formats as array of ['value' => X, 'count' => N].
     * excludes specified fields from counting if provided.
     *
     * @param array $results Search results containing facet values
     * @param array $excludeFields Optional list of facet fields to exclude from counting
     * @return array Facet counts grouped by field name
     */
    private function buildFacetCounts(array $results, array $excludeFields = []): array
    {
        $facetCounts = [];
        foreach ($this->facetFields as $field) {
            if (in_array($field, $excludeFields, true)) {
                continue;
            }
            $facetCounts[$field] = [];
        }
        foreach ($results as $result) {
            foreach ($this->facetFields as $field) {
                if (in_array($field, $excludeFields, true)) {
                    continue;
                }
                // Skip if facet field is not present in this result
                if (!isset($result[$field]) && $field !== 'file_type' && !isset($result['metadata'][$field])) {
                    continue;
                }
                // Special handling for file_type facet to count unique file extensions across datasets
                if ($field === 'file_type') {
                    $docEntries = $result['doc'] ?? [];
                    if (!empty($docEntries)) {
                        $seenExtensions = [];
                        foreach ($docEntries as $doc) {
                            $type = strtolower(pathinfo($doc['original'] ?? '', PATHINFO_EXTENSION));
                            if ($type === '' || isset($seenExtensions[$type])) {
                                continue;
                            }
                            $seenExtensions[$type] = true;
                            $facetCounts[$field][$type] = ($facetCounts[$field][$type] ?? 0) + 1;
                        }
                    }
                    continue;
                } else {
                    $fieldValue = $result[$field] ?? $result['metadata'][$field] ?? null;
                    if ($fieldValue === null) {
                        continue;
                    }
                    $values = is_array($fieldValue) ? $fieldValue : [$fieldValue];
                    foreach ($values as $value) {
                        if (is_array($value)) {
                            if ($field === 'auteurs') {
                                $firstname = $value['firstname'] ?? '';
                                $lastname = $value['lastname'] ?? '';
                                $fullName = trim($firstname . ' ' . $lastname);
                                $value = $fullName;
                            } elseif (array_key_exists('value', $value)) {
                                $value = $value['value'];
                            } else {
                                continue;
                            }
                        }
                        if ($value === null || $value === '') {
                            continue;
                        }
                        $key = is_scalar($value) ? (string) $value : null;
                        if ($key === null) {
                            continue;
                        }
                        $facetCounts[$field][$key] = ($facetCounts[$field][$key] ?? 0) + 1;
                    }
                }
            }
        }
    
        foreach ($facetCounts as $field => &$counts) {
            ksort($counts);
            $counts = array_map(
                static fn($value, int $count) => ['value' => $value, 'count' => $count],
                array_keys($counts),
                $counts
            );
        }
    
        return $facetCounts;
    }

    /**
     * Normalizes filter values to a consistent array format.
     *
     * Handles:
     *   - Null or empty strings (returns empty array)
     *   - Single scalar values (returns as single-element array)
     *   - Arrays with nested 'value' key (extracts the value)
     *   - Removes duplicates and maintains unique values
     *
     * @param mixed $value The filter value to normalize
     * @return array Normalized values as array
     */
    private function normalizeFilterValues(mixed $value): array
    {
        if ($value === null) {
            return [];
        }

        $isInputArray = is_array($value);

        if (!$isInputArray) {
            if ($value === '') {
                return [];
            }
            $value = [(string) $value];
        }

        $normalized = [];
        foreach ($value as $v) {
            if (is_array($v) && array_key_exists('value', $v)) {
                $v = $v['value'];
            }
            if ($v === null || $v === '') {
                continue;
            }

            $v = (string) $v;
            $parts = [$v];
            if (!$isInputArray && $this->shouldSplitScalarCsvValue($v)) {
                $parts = str_getcsv($v, ',', '"', '\\');
            }

            foreach ($parts as $part) {
                $part = trim((string) $part);
                if ($part === '') {
                    continue;
                }
                if (strlen($part) >= 2) {
                    $first = $part[0];
                    $last = $part[strlen($part) - 1];
                    if (($first === '"' && $last === '"') || ($first === '\'' && $last === '\'')) {
                        $part = substr($part, 1, -1);
                    }
                }
                if ($part === '') {
                    continue;
                }
                $normalized[] = $part;
            }
        }

        return array_values(array_unique($normalized));
    }

    /**
     * Determines whether a scalar filter value should be treated as CSV.
     *
     * We only split simple token lists (e.g. "csv,txt"). Human-readable facet
     * labels that contain commas, spaces, or parentheses must remain intact.
     */
    private function shouldSplitScalarCsvValue(string $value): bool
    {
        if (!str_contains($value, ',')) {
            return false;
        }

        $parts = str_getcsv($value, ',', '"', '\\');
        if (count($parts) < 2) {
            return false;
        }

        foreach ($parts as $part) {
            $part = trim((string) $part);
            if ($part === '') {
                return false;
            }

            // Accept only simple tokens for CSV splitting.
            if (!preg_match('/^[A-Za-z0-9._-]+$/', $part)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Returns a keyword-field candidate for exact facet matching.
     * 
     * @param string $field The original field name
     * @return string The field name with '.keyword' suffix if not already present
     */
    private function resolveFacetKeywordField(string $field): string
    {
        return str_ends_with($field, '.keyword') ? $field : $field . '.keyword';
    }

    /**
     * Builds a resilient facet condition that can match both analyzed and keyword mappings.
     *
     * @param string $field
     * @param array $values
     * @param bool $isArrayField
     * @return array
     */
    private function buildFlexibleFacetCondition(string $field, array $values, bool $isArrayField): array
    {
        $keywordField = $this->resolveFacetKeywordField($field);

        if ($isArrayField) {
            $should = [
                ['terms' => [$field => $values]],
            ];

            if ($keywordField !== $field) {
                $should[] = ['terms' => [$keywordField => $values]];
            }

            foreach ($values as $value) {
                $should[] = ['match_phrase' => [$field => (string) $value]];
            }

            return [
                'bool' => [
                    'should' => $should,
                    'minimum_should_match' => 1,
                ],
            ];
        }

        $value = (string) ($values[0] ?? '');

        return [
            'bool' => [
                'should' => [
                    ['term' => [$field => $value]],
                    ['term' => [$keywordField => $value]],
                    ['match_phrase' => [$field => $value]],
                ],
                'minimum_should_match' => 1,
            ],
        ];
    }

    /**
     * Builds institution facet condition against known author institution key variants.
     */
    private function buildInstitutionFacetCondition(array $values): array
    {
        $fields = [
            'metadata.auteur.institution',
        ];

        $should = [];
        foreach ($fields as $field) {
            $should[] = $this->buildFlexibleFacetCondition($field, $values, true);
        }

        return [
            'bool' => [
                'should' => $should,
                'minimum_should_match' => 1,
            ],
        ];
    }

    /**
     * Converts an internal filter condition array into an Elastica query object.
     *
     * @param array $condition
     * @return \Elastica\Query\AbstractQuery|null
     */
    private function buildElasticaQueryFromCondition(array $condition): ?\Elastica\Query\AbstractQuery
    {
        if (isset($condition['term'])) {
            return new \Elastica\Query\Term($condition['term']);
        }

        if (isset($condition['terms'])) {
            $field = array_key_first($condition['terms']);
            return new \Elastica\Query\Terms($field, $condition['terms'][$field]);
        }

        if (isset($condition['range'])) {
            $field = array_key_first($condition['range']);
            $rangeSpec = $condition['range'][$field];
            if ((isset($rangeSpec['gte']) && is_numeric($rangeSpec['gte'])) || (isset($rangeSpec['lte']) && is_numeric($rangeSpec['lte']))) {
                $rangeSpec['format'] = 'epoch_millis';
            }
            return new \Elastica\Query\Range($field, $rangeSpec);
        }

        if (isset($condition['match_phrase'])) {
            $field = array_key_first($condition['match_phrase']);
            $value = (string) ($condition['match_phrase'][$field] ?? '');
            $matchPhrase = new \Elastica\Query\MatchPhrase();
            $matchPhrase->setFieldQuery($field, $value);
            return $matchPhrase;
        }

        if (isset($condition['bool']) && is_array($condition['bool'])) {
            $boolSpec = $condition['bool'];
            $boolQuery = new \Elastica\Query\BoolQuery();

            foreach ($boolSpec['filter'] ?? [] as $subCondition) {
                $subQuery = $this->buildElasticaQueryFromCondition((array) $subCondition);
                if ($subQuery !== null) {
                    $boolQuery->addFilter($subQuery);
                }
            }

            foreach ($boolSpec['should'] ?? [] as $subCondition) {
                $subQuery = $this->buildElasticaQueryFromCondition((array) $subCondition);
                if ($subQuery !== null) {
                    $boolQuery->addShould($subQuery);
                }
            }

            foreach ($boolSpec['must'] ?? [] as $subCondition) {
                $subQuery = $this->buildElasticaQueryFromCondition((array) $subCondition);
                if ($subQuery !== null) {
                    $boolQuery->addMust($subQuery);
                }
            }

            foreach ($boolSpec['must_not'] ?? [] as $subCondition) {
                $subQuery = $this->buildElasticaQueryFromCondition((array) $subCondition);
                if ($subQuery !== null) {
                    $boolQuery->addMustNot($subQuery);
                }
            }

            if (isset($boolSpec['minimum_should_match'])) {
                $boolQuery->setMinimumShouldMatch((int) $boolSpec['minimum_should_match']);
            }

            return $boolQuery;
        }

        if (isset($condition['geo_shape'])) {
            $field = array_key_first($condition['geo_shape']);
            $spec = $condition['geo_shape'][$field];
            $geoShapeQuery = new \Elastica\Query\GeoShapeProvided(
                $field,
                $spec['shape']['coordinates'],
                $spec['shape']['type']
            );
            $geoShapeQuery->setRelation(\Elastica\Query\AbstractGeoShape::RELATION_INTERSECT);
            return $geoShapeQuery;
        }

        if (isset($condition['geo_polygon'])) {
            $field = array_key_first($condition['geo_polygon']);
            $points = $condition['geo_polygon'][$field]['points'] ?? [];
            return new \Elastica\Query\GeoPolygon($field, $points);
        }

        return null;
    }

    /**
     * Adds one normalized filter condition into a bool query as filter context.
     *
     * @param \Elastica\Query\BoolQuery $boolQuery
     * @param array $condition
     * @return void
     */
    private function addFilterConditionToBoolQuery(\Elastica\Query\BoolQuery $boolQuery, array $condition): void
    {
        $query = $this->buildElasticaQueryFromCondition($condition);
        if ($query !== null) {
            $boolQuery->addFilter($query);
        }
    }

    /**
     * Filters results by auteurs facet values (AND logic).
     *
     * When multiple author values are selected, a dataset must match ALL of them.
     * Matches against "Firstname Lastname" or email when authors are arrays.
     *
     * @param array $data Search results
     * @param array $auteurFilters Filter values (all must match)
     * @return array Filtered results
     */
    private function filterResultsByAuteurs(array $data, array $auteurFilters): array
    {
        if (!$auteurFilters) {
            return $data;
        }

        return array_values(array_filter($data, static function ($item) use ($auteurFilters) {
            $auteurs = $item['auteurs'] ?? null;
            if ($auteurs === null) {
                return false;
            }

            $values = is_array($auteurs) ? $auteurs : [$auteurs];
            $candidates = [];

            foreach ($values as $value) {
                if (is_array($value)) {
                    $firstname = $value['firstname'] ?? '';
                    $lastname = $value['lastname'] ?? '';
                    $email = $value['email'] ?? '';
                    $fullName = trim($firstname . ' ' . $lastname);
                    if ($fullName !== '') {
                        $candidates[] = $fullName;
                    }
                    if ($email !== '') {
                        $candidates[] = $email;
                    }
                } elseif (is_scalar($value)) {
                    $candidates[] = (string) $value;
                }
            }

            if (!$candidates) {
                return false;
            }

            $candidatesLower = array_map('mb_strtolower', $candidates);
            
            // AND logic: ALL filter values must match
            foreach ($auteurFilters as $filterValue) {
                if (!in_array(mb_strtolower($filterValue), $candidatesLower, true)) {
                    return false;
                }
            }

            return true;
        }));
    }

    /**
     * Filters results to only keep those containing doc files
     * with ALL of the given file types.
     *
     * When multiple types are specified, a dataset must have at least one file
     * for EACH requested type (AND logic across types).
     *
     * @param array $results    Search results (each must have a 'doc' key)
     * @param array $fileTypes  List of extensions all must be present (e.g. ['csv', 'txt'])
     * @return array Filtered results
     */
    private function filterResultsByFileType(array $results, array $fileTypes): array
    {
        return array_values(array_filter($results, function ($result) use ($fileTypes) {
            $docEntries = $result['doc'] ?? [];
            if (empty($docEntries)) {
                return false;
            }

            $normalizedTypes = array_map('strtolower', $fileTypes);
            $foundTypes = [];

            // Collect all extensions present in this dataset's files
            foreach ($docEntries as $doc) {
                $ext = strtolower(pathinfo($doc['original'] ?? '', PATHINFO_EXTENSION));
                if ($ext !== '' && in_array($ext, $normalizedTypes, true)) {
                    $foundTypes[$ext] = true;
                }
            }

            // Only return true if ALL requested types are present (AND logic)
            return count($foundTypes) === count($normalizedTypes);
        }));
    }

    /**
     * Resolves the base upload directory to use for file path lookups.
     */
    private function resolveUploadDir(): string
    {
        return rtrim((string) ($this->uploadDir ?? ''), '/');
    }

    /**
     * Retrieve a single dataset by its database ID.
     * Enriches the result with download URLs and file sizes for stored documents.
     *
     * @param string|int             $datasetId     The dataset database ID
     * @param EntityManagerInterface $entityManager Doctrine entity manager
     * @param bool                   $userPermitted Whether the requesting user is allowed to view full restricted content
     * @param bool                   $metadataLoad  Whether to load full metadata (default: false)
     * @return array Formatted dataset array with metadata, files, and categories
     * @throws \Exception If the dataset does not exist, or the user lacks permission to view it
     */
    public function searchById($datasetId, EntityManagerInterface $entityManager, bool $userPermitted, $metadataLoad = false): array
    {
        // Find dataset by ID
        $dataset = $entityManager->find('App\Entity\Dataset', $datasetId);
        if (!$dataset) {
            throw new \Exception('Dataset not found for ID: ' . $datasetId, 404);
        }

        // Format dataset result to avoid circular references
        $docEntries = $dataset->getDoc() ?? [];
        $uploadDir = $this->resolveUploadDir();

        // Build download URL path for each saved file (client can request the download endpoint)
        $enrichedDocs = [];
        foreach ($docEntries as $entry) {
            $enriched = $entry;
            if (!empty($entry['saved'])) {
                $savedName = $entry['saved'];
                $enriched['download_url'] = rawurlencode($savedName);

                $path = $uploadDir . '/' . $dataset->getDoi() . '/' . $savedName;
                // Include file size when available on disk
                if (is_file($path) && is_readable($path)) {
                    $enriched['size'] = filesize($path);
                } else {
                    $enriched['missing_file'] = true;
                }
            }
            $enrichedDocs[] = $enriched;
        }

        if ($userPermitted) {
            $formattedResult = [
                'id' => $dataset->getId(),
                'metadata' => $dataset->getMetadata(),
                'createdAt' => $dataset->getCreatedAt()?->format('Y-m-d H:i:s'),
                'updatedAt' => $dataset->getUpdatedAt()?->format('Y-m-d H:i:s'),
                'doi' => $dataset->getDOI(),
                'version'=> $dataset->getVersion(),
                'categories' => array_map(fn($cat) => $cat->getName(), $dataset->getCategories()->toArray()),
                'doc' => $enrichedDocs,
            ];
        }
        else{
            if ($metadataLoad === false || $metadataLoad === "false") {
                throw new \Exception('User does not have permission to view this dataset.',403);
            }
            else{
                $metadata = $dataset->getMetadata();

                $emailIdMap = $this->resolveEmailIdMap(array_column($metadata['auteur'] ?? [], 'email'));
                $metadata['auteur'] = $this->formatAuteurs($metadata['auteur'] ?? [], $emailIdMap);
                if (isset($metadata['contributors']) && is_array($metadata['contributors'])) {
                    $metadata['contributors'] = $this->formatAuteurs($metadata['contributors'], []);
                }

                $formattedResult = [
                    'id' => $dataset->getId(),
                    'metadata' => $metadata,
                    'createdAt' => $dataset->getCreatedAt()?->format('Y-m-d H:i:s'),
                    'updatedAt' => $dataset->getUpdatedAt()?->format('Y-m-d H:i:s'),
                    'doi' => $dataset->getDOI(),
                    'version'=> $dataset->getVersion(),
                    'categories' => array_map(fn($cat) => $cat->getName(), $dataset->getCategories()->toArray()),
                ];
            }
        }
        return $formattedResult;
    }

    /**
     * Retrieves user IDs from a list of email addresses using the UserRepository.
     *
     * @param string[] $emails
     * @return array<string, int> Map email => id
     */
    public function getIdsFromMails(array $emails): array
    {
        $emails = array_values(array_unique(array_filter(
            $emails,
            static fn($e) => is_string($e) && $e !== ''
        )));

        return $this->userRepository->findIdsByEmails($emails);
    }

    /**
     * Search for duplicate datasets by title and/or filename using Elasticsearch.
     * Excludes draft versions (v0) from results.
     *
     * @param mixed $request HTTP request with 'title' and/or 'filename' query parameters
     * @return array Array with 'duplicates' key containing matching dataset info
     */
    public function searchDuplicate($request)
    {
        $title = $request->query->get('title');
        $filename = $request->query->get('filename');

        $boolQuery = new \Elastica\Query\BoolQuery();
        $hasShould = false;
        $duplicates = [];
        $total = 0;

        if ($title) {
            $boolQuery->addShould(new \Elastica\Query\Term(['metadata.title' => $title]));
            $hasShould = true;
        }

        if ($filename) {
            $boolQuery->addShould(new \Elastica\Query\Term(['doc.original' => $filename]));
            $hasShould = true;
        }

        if ($hasShould) {
            $boolQuery->setMinimumShouldMatch(1);
            if (!$request->query->getBoolean('includeDrafts')) {
                $boolQuery->addMustNot(new \Elastica\Query\Term(['version' => 'v0'])); // ignore drafts
            }

            $query = new \Elastica\Query($boolQuery);
            $query->setSize(self::DUPLICATE_MAX_RESULTS);
            $query->setTrackTotalHits(true);
            $query->setSource(['includes' => ['id', 'doi', 'metadata.title', 'doc']]);

            $response = $this->client->getIndex('data')->search($query->toArray());

            foreach ($response->getResults() as $hit) {
                $source = $hit->getSource();
                $duplicates[] = [
                    'id'    => $source['id'] ?? $hit->getId(),
                    'title' => $source['metadata']['title'] ?? null,
                    'doc'   => $source['doc'] ?? [],
                    'doi'   => $source['doi'] ?? null,
                ];
            }

            $total = $response->getTotalHits();
        }

        return [
            'duplicates' => $duplicates,
            'total'      => $total,
            'truncated'  => $total > count($duplicates),
        ];
    }

    /**
     * Retrieve the full version history chain for a dataset.
     * Walks backward through DatasetVersioning records from newest to oldest,
     * then forward to find any newer versions, and finally appends the current
     * dataset-table row if it isn't already the given dataset.
     *
     * @param string                 $datasetId     The current dataset ID
     * @param EntityManagerInterface $entityManager Doctrine entity manager
     * @param bool                   $userPermitted Whether the requesting user is allowed to view full restricted content
     * @return array Array with 'versions' key containing version history entries
     */
    public function searchVersioning($datasetId, EntityManagerInterface $entityManager, bool $userPermitted)
    {
        $repository = $entityManager->getRepository('App\Entity\DatasetVersioning');
        $versions = [];

        $current = $repository->findOneBy(['newerVersionId' => $datasetId]);
        if ($current !== null) {
            $versions[] = $current;

            // Walk backward through version history until reaching the original version (v0) or no more versions
            while (end($versions)->getVersion() !== 'v0') {
                $newId = end($versions)->getOriginalId();
                $newVersion = $repository->findOneBy(['newerVersionId' => $newId]);
                if ($newVersion === null) {
                    break;
                }
                $versions[] = $newVersion;
            }
        }

        // Walk forward through version history from the given dataset to find newer versions
        $currentVersion = $repository->findOneBy(['originalId' => $datasetId]);
        while ($currentVersion) {
            // Make the array chronological from oldest to newest by adding newer versions to the start of the array
            array_unshift($versions, $currentVersion);
            $currentVersion = $repository->findOneBy(['originalId' => $currentVersion->getNewerVersionId()]);
        }

        if (!empty($versions)) {
            // Get the last version which is in the dataset table
            $latestVersion = $entityManager->getRepository('App\Entity\Dataset')->find($versions[0]->getNewerVersionId());
            // Only add the dataset if it is not the same as the given dataset (in case the given dataset is already the latest version)
            if ($latestVersion && (string) $latestVersion->getId() !== (string) $datasetId) {
                array_unshift($versions, $latestVersion);
            }
        } else {
            // No DatasetVersioning rows at all: the dataset has no recorded history,
            // so its own row is the only "version" to report.
            $onlyVersion = $entityManager->getRepository('App\Entity\Dataset')->find($datasetId);
            if ($onlyVersion) {
                $versions[] = $onlyVersion;
            }
        }

        $uploadDir = $this->resolveUploadDir();

        // Map entity objects to plain arrays to avoid circular-reference serialization
        $emailIdMap = $this->resolveEmailIdMap($this->collectAuteurEmailsFromItems($versions));
        $versions_array = array_map(function($v) use ($userPermitted, $emailIdMap, $uploadDir) {
            // Build enriched doc entries with download URLs and file sizes for each version
            $enrichedDocs = [];
            foreach ($v->getDoc() ?? [] as $entry) {
                $enriched = $entry;
                if (!empty($entry['saved'])) {
                    $savedName = $entry['saved'];
                    $enriched['download_url'] = rawurlencode($savedName);

                    $path = $uploadDir . '/' . $v->getDOI() . '/' . $savedName;
                    // Include file size when available on disk
                    if (is_file($path) && is_readable($path)) {
                        $enriched['size'] = filesize($path);
                    } else {
                        $enriched['missing_file'] = true;
                    }
                }
                $enrichedDocs[] = $enriched;
            }

            $metadata = $v->getMetadata();
            // Use the enriched docs (with download_url/size) rather than the raw ones.
            $docs = $enrichedDocs;
            $metadata['auteur'] = $this->formatAuteurs($metadata['auteur'] ?? [], $emailIdMap);
            if (isset($metadata['contributors']) && is_array($metadata['contributors'])) {
                $metadata['contributors'] = $this->formatAuteurs($metadata['contributors'], []);
            }

            $accessType = $metadata['accessType'] ?? $metadata['access_type'] ?? null;
            if ($accessType !== 'Open' && !$userPermitted) {
                $docs = null;
            }

            $stats = $v->getViewStat();
            $downloadCount = $stats ? ($stats->getDownloadCount() ?? []) : [];
            $viewCount = $stats ? ($stats->getViewCount() ?? 0) : 0;

            $isVersioningEntity = $v instanceof DatasetVersioning;

            return [
                'id' => $v->getId(),
                'originalId' => $isVersioningEntity ? $v->getOriginalId() : $v->getId(),
                'newerVersionId' => $isVersioningEntity ? $v->getNewerVersionId() : null,
                'version' => $v->getVersion(),
                'versionedAt' => $isVersioningEntity ? $v->getVersionedAt()?->format('Y-m-d H:i:s') : null,
                'date' => $v->getCreatedAt()?->format('Y-m-d H:i:s'),
                'updatedAt' => $v->getUpdatedAt()?->format('Y-m-d H:i:s'),
                'metadata' => $metadata,
                'doc' => $docs,
                'DOI' => $v->getDOI(),
                'views' => $viewCount,
                'downloads' => $downloadCount,
                'reviewed' => $v->isReviewed(),
                // use the convenience getter that returns category names
                'categories' => method_exists($v, 'getCategory') ? $v->getCategory() : array_map(fn($c) => $c->getName(), $v->getCategories()->toArray()),
            ];
        }, $versions);

        return [
            'versions' => $versions_array,
        ];
    }

    /**
     * Find up to 5 datasets semantically similar to a given dataset.
     * Uses the dataset's own metadata as a KNN query directly (bypassing the
     * text query parser, since raw metadata can contain characters like quotes,
     * parentheses, or "author(" that would otherwise be misparsed as operators)
     * and excludes itself from results.
     *
     * @param string                 $datasetId     The reference dataset ID
     * @param EntityManagerInterface $entityManager Doctrine entity manager
     * @return array Array of similar dataset result entries (max 5)
     */
    public function searchSimilarDocuments(string $datasetId, EntityManagerInterface $entityManager)
    {
        $dataset = $entityManager->find('App\Entity\Dataset', $datasetId)
            ?? $entityManager->getRepository('App\Entity\DatasetVersioning')->findOneBy(['originalId' => $datasetId]);
        if (!$dataset) {
            $this->logger->error('Dataset not found for ID: ' . $datasetId);
            throw new InternalErrorException();
        }

        $metadata = $dataset->getMetadata();

        try {
            $parts = [];
            foreach (['title', 'subtitle', 'description', 'category', 'sampleType', 'methodologyKeywords'] as $key) {
                $v = $metadata[$key] ?? null;
                if (is_array($v)) {
                    $v = implode(' ', array_filter($v, 'is_scalar'));
                }
                if (!is_scalar($v) || $v === '') {
                    continue;
                }
                // mb_substr avoids splitting a UTF-8 multibyte character mid-sequence,
                // which would otherwise corrupt the embedding request payload.
                $parts[] = $key === 'description' ? mb_substr((string) $v, 0, 1000) : (string) $v;
            }

            $ids = $this->executeKnnSearch($this->getEmbedding(implode(' ', $parts)), []);
            $ids = array_values(array_filter($ids, fn($id) => (string) $id !== (string) $datasetId));
            $ids = array_slice($ids, 0, 5);

            return $this->stripInternalFields($this->formatResultPage($this->fetchEntitiesByIds($ids)));
        } catch (\Throwable $e) {
            $this->logger->error('Semantic search failed for similar documents: ' . $e->getMessage(), ['exception' => $e]);
            return [];
        }
    }

    /**
     * Find the ROR (Research Organization Registry) identifier for an entity.
     *
     * @param int                    $id            The entity database ID
     * @param EntityManagerInterface $entityManager Doctrine entity manager
     * @return string|null The ROR identifier or null if not found
     * @throws \RuntimeException If the entity is not found
     */
    public function findRor(int $id, EntityManagerInterface $entityManager)
    {
        $entity = $entityManager->getRepository('App\\Entity\\Entity')->find($id);
        if (!$entity) {
            $this->logger->error('Entity not found for ID: ' . $id);
            throw new InternalErrorException();
        }

        // Find the ror of the entity using the id of the request
        return $entity->getRORId();
    }

    /**
     * Find the display name of an institution/affiliation entity by its ID.
     *
     * @param int                    $id            The entity database ID
     * @param EntityManagerInterface $entityManager Doctrine entity manager
     * @return string The entity name
     * @throws \RuntimeException If the entity is not found
     */
    public function findAffiliationName(int $id, EntityManagerInterface $entityManager)
    {
        $entity = $entityManager->getRepository('App\\Entity\\Entity')->find($id);
        if (!$entity) {
            $this->logger->error('Entity not found for ID: ' . $id);
            throw new InternalErrorException();
        }

        // Find the affiliation name of the entity using the id of the request
        return $entity->getName();
    }

    /**
     * Calls the embedding service to convert text into a vector.
     *
     * @param string $text Text to embed
     * @return array The embedding vector (array of floats)
     * @throws \RuntimeException If the embedding service call fails
     */
    private function getEmbedding(string $text): array
    {
        if (empty($this->embeddingUrl)) {
            $this->logger->error('Embedding service URL is not configured (embeddingUrl / EMBEDDING_URL).');
            throw new InternalErrorException();
        }

        try {
            $response = $this->httpClient->request('POST', $this->embeddingUrl, [
                'headers' => ['Authorization' => 'Bearer ' . $this->embeddingTokenService->issue('search')],
                'json' => ['text' => $text],
                'timeout' => 30,
            ]);
            return $response->toArray()['embedding'];
        } catch (\Throwable $e) {
            $this->logger->error('Failed to get embedding from service: ' . $e->getMessage(), ['exception' => $e]);
            throw new InternalErrorException();
        }
    }

    /**
     * Executes a KNN search against Elasticsearch and returns ordered hit IDs.
     *
     * Builds the KNN query with filter conditions, executes it, applies min-score
     * threshold, filters out drafts, and returns the matching document IDs in
     * relevance order.
     *
     * @param array $queryVector The embedding vector for the query
     * @param array $filterConditions Elasticsearch filter conditions (term/terms/range)
     * @return array Ordered array of document IDs
     */
    private function executeKnnSearch(array $queryVector, array $filterConditions): array
    {
        $knn = [
            'knn' => [
                'field' => 'metadata_vector',
                'query_vector' => $queryVector,
                'k' => $this->knnK,
                'num_candidates' => $this->knnNumCandidates,
            ],
        ];

        // Attach filters + draft exclusion
        if (!empty($filterConditions)) {
            $knn['knn']['filter'] = [
                'bool' => [
                    'filter' => $filterConditions,
                    'must_not' => [['term' => ['version' => 'v0']]],
                ],
            ];
        } else {
            $knn['knn']['filter'] = [
                'bool' => [
                    'must_not' => [['term' => ['version' => 'v0']]],
                ],
            ];
        }

        $query = new \Elastica\Query($knn);

        // Apply post_filter for facet conditions on hybrid results
        if (!empty($filterConditions)) {
            $boolQuery = new \Elastica\Query\BoolQuery();
            foreach ($filterConditions as $condition) {
                $this->addFilterConditionToBoolQuery($boolQuery, $condition);
            }
            $boolQuery->addMustNot(new \Elastica\Query\Term(['version' => 'v0']));
            $query->setPostFilter($boolQuery);
        }

        $index = $this->client->getIndex('data');
        $query->setSize($this->knnK);
        $query->setSource(['includes' => ['version']]);
        $response = $index->search($query->toArray());
        $hits = $response->getResults();

        // Filter by min score
        if ($this->defaultMinScore !== null) {
            $hits = array_values(array_filter($hits, function ($hit) {
                try {
                    $score = $hit->getScore();
                } catch (\Throwable $e) {
                    return false;
                }
                return $score !== null && $score >= $this->defaultMinScore;
            }));
        }

        // Filter drafts that may have slipped through
        $hits = array_values(array_filter($hits, function ($hit) {
            try {
                return ($hit->getSource()['version'] ?? null) !== 'v0';
            } catch (\Throwable $e) {
                return false;
            }
        }));

        // Keep semantic hits ordered by descending score.
        usort($hits, static function ($a, $b) {
            $scoreA = $a->getScore();
            $scoreB = $b->getScore();
            if ($scoreA === $scoreB) {
                return 0;
            }
            return $scoreA > $scoreB ? -1 : 1;
        });

        return array_map(fn($h) => $h->getId(), $hits);
    }

    /**
     * Executes a filter-only search (no KNN) for queries with only exact phrases.
     *
     * Returns all non-draft document IDs matching the given filter conditions.
     *
     * @param array $filterConditions Elasticsearch filter conditions
     * @return array Array of document IDs
     */
    private function executeFilterOnlySearch(array $filterConditions): array
    {
        $boolQuery = new \Elastica\Query\BoolQuery();
        $boolQuery->addMustNot(new \Elastica\Query\Term(['version' => 'v0']));

        foreach ($filterConditions as $condition) {
            $this->addFilterConditionToBoolQuery($boolQuery, $condition);
        }

        return $this->executeScrollingIdSearch($boolQuery);
    }

    /**
     * Get detailed informations about an author and their associated datasets by their ID.
     * 
     * @param string $authorId The author database ID
     * @param EntityManagerInterface $entityManager Doctrine entity manager
     * @return array Associative array with author details and datasets
     * @throws \RuntimeException If the author is not found
     */
    public function findAuthorInfo(string $authorId, EntityManagerInterface $entityManager): array
    {
        $author = $entityManager->getRepository('App\\Entity\\User')->find($authorId);
        if (!$author) {
            $this->logger->error('Author not found for ID: ' . $authorId);
            throw new UserNotFoundException();
        }

        // Find all datasets where the user is in the users relationship
        $qb = $entityManager->createQueryBuilder();
        $qb->select('d')
           ->from('App\Entity\Dataset', 'd')
           ->join('d.users', 'u')
           ->where('u.id = :userId')
           ->setParameter('userId', $authorId);
        
        $datasets = $qb->getQuery()->getResult();
        
        // remove drafts
        $datasets = array_filter($datasets, static function($dataset) {
            return $dataset->getVersion() !== 'v0';
        });

        // Map dataset entities to plain arrays to avoid circular-reference during serialization
        $emailIdMap = $this->resolveEmailIdMap($this->collectAuteurEmailsFromItems($datasets));
        $datasetData = [];
        foreach ($datasets as $item) {
            $metadata = $item->getMetadata();
            $categoryNames = array_map(fn($cat) => $cat->getName(), $item->getCategories()->toArray());
            $datasetData[] = [
                'id' => $item->getId(),
                'title' => $metadata['title'] ?? null,
                'description' => $metadata['description'] ?? null,
                'authors' => $this->formatAuteurs($metadata['auteur'] ?? [], $emailIdMap),
                'category' => $categoryNames,
                'access_type' => $metadata['accessType'] ?? $metadata['access_type'] ?? null,
                'sampleDate' => $metadata['sampleDate'] ?? null,
                'samplePeriods' => $metadata['samplePeriods'] ?? null,
                'DOI' => $item->getDOI() ?? null,
                'createdAt' => $item->getCreatedAt() ?? null,
            ];
        }

        // Change the research field to send a name instead of an id
        $research_field = $author->getResearchField();  
        if (isset($research_field) && is_array($research_field)) {
            foreach ($research_field as $key => $fieldId) {
                $category = $entityManager->getRepository('App\\Entity\\Category')->find($fieldId);
                if ($category) {
                    $research_field[$key] = $category->getName();
                }
            }
        }

        return [
            'author' => [
                'id' => $author->getId(),
                'firstname' => $author->getFirstname(),
                'name' => $author->getname(),
                'affiliation' => $author->getInstitution() ? $this->findAffiliationName($author->getInstitution(), $entityManager) : "-",
                'affiliationROR' => $author->getInstitution() ? $this->findRor($author->getInstitution(), $entityManager) : "-",
                'orcid' => $author->getOrcidSub(),
                'research_field' => $research_field,
                'reviewerBool' => in_array('ROLE_REVIEWER', $author->getRoles()),
            ],
            'datasets' => $datasetData,
        ];
    }

    /**
     * Search for authors by name (first/last/full name), with domain/institution
     * filtering, sorting and pagination — mirrors the dataset search pipeline
     * (categorySearch/semanticSearch) for consistency.
     *
     * KNOWN LIMITATION (not fixed here): findAuthorInfo() is called for every
     * matched author, not just the current page, because domain/institution
     * facet counts need to be computed over the whole candidate set and that
     * data (affiliation name, research field) only exists via findAuthorInfo's
     * Doctrine lookups. This is an N+1 query pattern for large result sets.
     * A proper fix would denormalize institution/research-field onto the
     * Elasticsearch author document so facets can be aggregated natively —
     * that's a mapping/indexing change outside the scope of this file.
     *
     * @param string $name
     * @param EntityManagerInterface $entityManager
     * @param array $filters ['domain' => string|null, 'institution' => string|null]
     * @param string $sortField 'relevance'|'lastname'|'firstname'
     * @param bool $sortAsc
     * @param int $page
     * @param int $pageSize
     * @return array ['results'=>[...], 'facetOptions'=>['domain'=>[...],'institution'=>[...]], 'total'=>int, 'page'=>int, 'pageSize'=>int]
     */
    public function searchByName(string $name, EntityManagerInterface $entityManager, array $filters = [], string $sortField = 'relevance', bool $sortAsc = true, int $page = 1, int $pageSize = 30): array 
    {
        ['page' => $page, 'pageSize' => $pageSize] = $this->normalizePagination($page, $pageSize);

        $names = preg_split('/\s+/', trim($name));
        $matches = [];
        foreach ($names as $token) {
            if ($token === '') {
                continue;
            }

            $boolQuery = new \Elastica\Query\BoolQuery();

            // typing errors resistence
            $fuzzyMatch = new \Elastica\Query\MultiMatch();
            $fuzzyMatch->setQuery($token);
            $fuzzyMatch->setFields(['firstname', 'name']);
            $fuzzyMatch->setFuzziness('AUTO');
            $boolQuery->addShould($fuzzyMatch);

            // Partial prefix match
            $prefixMatch = new \Elastica\Query\MultiMatch();
            $prefixMatch->setQuery($token);
            $prefixMatch->setFields(['firstname', 'name']);
            $prefixMatch->setType(\Elastica\Query\MultiMatch::TYPE_PHRASE_PREFIX);
            $boolQuery->addShould($prefixMatch);

            $boolQuery->setMinimumShouldMatch(1);

            $authors = $this->userFinder->find(new \Elastica\Query($boolQuery), 100);
            foreach ($authors as $author) {
                $matches[] = $author;
            }
        }

        $occurrences = [];
        foreach ($matches as $author) {
            $occurrences[$author->getId()] = ($occurrences[$author->getId()] ?? 0) + 1;
        }

        $seen = [];
        $rankedAuthors = [];
        foreach ($matches as $author) {
            $id = $author->getId();
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $rankedAuthors[] = $author;
        }
        usort($rankedAuthors, fn($a, $b) => $occurrences[$b->getId()] <=> $occurrences[$a->getId()]);

        // --- Full author info (see KNOWN LIMITATION above) ---
        $authorData = array_map(function ($author) use ($entityManager) {
            $info = $this->findAuthorInfo($author->getId(), $entityManager);
            return [
                'id' => $info['author']['id'],
                'firstname' => $info['author']['firstname'],
                'name' => $info['author']['name'],
                'orcid' => $info['author']['orcid'],
                'institution' => $info['author']['affiliation'],
                'institutionROR' => $info['author']['affiliationROR'],
                'scientific_field' => $info['author']['research_field'],
                'dataset_count' => count($info['datasets']),
            ];
        }, $rankedAuthors);

        // --- Facets over the full matching set, before filtering ---
        $facetOptions = [
            'domain' => $this->buildSimpleFacetCounts($authorData, 'scientific_field'),
            'institution' => $this->buildSimpleFacetCounts($authorData, 'institution'),
        ];

        // --- Domain / institution filters ---
        $domainFilter = $filters['domain'] ?? null;
        $institutionFilter = $filters['institution'] ?? null;

        if ($domainFilter) {
            $authorData = array_values(array_filter($authorData, function ($a) use ($domainFilter) {
                $fields = is_array($a['scientific_field']) ? $a['scientific_field'] : [$a['scientific_field']];
                return in_array($domainFilter, $fields, true);
            }));
        }
        if ($institutionFilter) {
            $authorData = array_values(array_filter($authorData, fn($a) => $a['institution'] === $institutionFilter));
        }

        // --- Sort ---
        $sortFieldMap = ['lastname' => 'name', 'firstname' => 'firstname'];
        if ($sortField !== 'relevance' && isset($sortFieldMap[$sortField])) {
            $internalField = $sortFieldMap[$sortField];
            usort($authorData, function ($a, $b) use ($internalField, $sortAsc) {
                $valA = mb_strtolower((string) ($a[$internalField] ?? ''));
                $valB = mb_strtolower((string) ($b[$internalField] ?? ''));
                $cmp = $valA <=> $valB;
                return $sortAsc ? $cmp : -$cmp;
            });
        } elseif ($sortField === 'relevance' && !$sortAsc) {
            $authorData = array_reverse($authorData);
        }

        // --- Pagination ---
        $total = count($authorData);
        $offset = ($page - 1) * $pageSize;
        $pageResults = array_slice($authorData, $offset, $pageSize);

        return [
            'results' => $pageResults,
            'facetOptions' => $facetOptions,
            'total' => $total,
            'page' => $page,
            'pageSize' => $pageSize,
        ];
    }

    /**
     * Builds value=>count facet options for a flat or array-valued field across
     * a set of associative arrays (used for author domain/institution facets).
     */
    private function buildSimpleFacetCounts(array $items, string $field): array
    {
        $counts = [];
        foreach ($items as $item) {
            $value = $item[$field] ?? null;
            $values = is_array($value) ? $value : [$value];
            foreach ($values as $v) {
                if ($v === null || $v === '') {
                    continue;
                }
                $counts[$v] = ($counts[$v] ?? 0) + 1;
            }
        }
        ksort($counts);
        return array_map(
            static fn($value, $count) => ['value' => $value, 'count' => $count],
            array_keys($counts),
            $counts
        );
    }

    /**
     * Find datasets related to a user based on their email and name.
     * 
     * @param string $userId The user database ID
     * @param EntityManagerInterface $entityManager Doctrine entity manager
     * @param int $page The page number for pagination
     * @param int $pageSize The number of results per page
     * @param string $sortField The field to sort by ('relevance', 'title', 'date')
     * @param bool $sortAsc Whether to sort in ascending order
     * @return array Array of related datasets with their details
     * @throws \RuntimeException If the user is not found
     */
    public function findRelatedToUser(string $userId, EntityManagerInterface $entityManager, int $page = 1, int $pageSize = 30, string $sortField = 'relevance', bool $sortAsc = true): array
    {
        $user = $entityManager->getRepository('App\\Entity\\User')->find($userId);
        if (!$user) {
            $this->logger->error('User not found for ID: ' . $userId);
            throw new UserNotFoundException();
        }

        ['page' => $page, 'pageSize' => $pageSize] = $this->normalizePagination($page, $pageSize);
        $email = $user->getEmail();
        $firstname = $user->getFirstname();
        $name = $user->getName();

        $boolQuery = new \Elastica\Query\BoolQuery();

        if ($email) {
            $boolQuery->addShould(new \Elastica\Query\Term(['metadata.auteur.email' => $email]));
        }

        if ($firstname && $name) {
            $auteurNameBool = new \Elastica\Query\BoolQuery();
            $auteurNameBool->addMust(new \Elastica\Query\Term(['metadata.auteur.firstname' => $firstname]));
            $auteurNameBool->addMust(new \Elastica\Query\Term(['metadata.auteur.lastname' => $name]));
            $boolQuery->addShould($auteurNameBool);
        }

        // Exclude drafts (version = v0)
        $boolQuery->addMustNot(new \Elastica\Query\Term(['version' => 'v0']));

        $linkedIds = $entityManager->createQueryBuilder()
            ->select('d.id')->from('App\Entity\Dataset', 'd')
            ->join('d.users', 'u')->where('u.id = :uid')->setParameter('uid', $userId)
            ->getQuery()->getSingleColumnResult();

        if ($linkedIds) {
            $boolQuery->addMustNot(new \Elastica\Query\Terms('id', $linkedIds));
        }

        $ids = $this->executeScrollingIdSearch($boolQuery);
        $ids = array_slice($ids, 0, $this->maxIdCollectionSize);

        return $this->paginateFromIds(
            $ids, [], $page, $pageSize,
            fn(array $pageEntities) => $this->formatRelatedPage($pageEntities),
            in_array($sortField, ['title', 'date'], true) ? $sortField : 'relevance',
            $sortAsc
        );
    }

    /**
     * Performs a map search based on strict geographic bounds and textual query.
     *
     * Required geo payload format:
     * - ['minLat' => float, 'maxLat' => float, 'minLng' => float, 'maxLng' => float]
     *
     * @param array $geoQuery Geographic bounding box payload
     * @param string $textQuery The textual query string for semantic search
     * @param array $filters Array of filters to apply (e.g., ['category' => ['climate', 'oceanography'], 'sampleType' => ['water']])
     * @param array $dateRange Array containing the date range for filtering
     * @param array $sampleDateRange Array containing the sample date range for filtering
     * @param EntityManagerInterface $_entityManager Kept for backward compatibility with existing controller wiring
     * @param int $page The page number to retrieve
     * @param int $pageSize The number of results per page
     * @param string $sortField The field to sort by
     * @param bool $sortAsc Whether to sort in ascending order
     * @return array Array of search results matching the geographic and textual criteria with applied filters
     */
    public function mapSearch( array $geoQuery, ?string $textQuery, array $filters, array $dateRange, array $sampleDateRange, EntityManagerInterface $_entityManager, int $page = 1, int $pageSize = 30, string $sortField = 'relevance', bool $sortAsc = true, bool $mapPointsOnly = false): array 
    {
        ['page' => $page, 'pageSize' => $pageSize] = $this->normalizePagination($page, $pageSize);

        $geoCondition = $this->buildGeoFilterCondition($geoQuery);
        if ($geoCondition === null) {
            return $this->emptySearchResponse($page, $pageSize);
        }

        $effectiveQuery = is_string($textQuery) && trim($textQuery) !== '' ? trim($textQuery) : '*';

        return $this->semanticSearch(
            $effectiveQuery,
            $filters,
            $dateRange,
            $sampleDateRange,
            $page,
            $pageSize,
            $sortField,
            $sortAsc,
            [$geoCondition],
            $mapPointsOnly
        );
    }

    /**
     * Construit une condition de filtre ES brute (geo_shape ou geo_polygon), au même
     * format DSL que les conditions term/terms/range déjà utilisées ailleurs — donc
     * directement réutilisable à la fois dans le filtre KNN (tableau brut fusionné
     * dans la requête) et via buildElasticaQueryFromCondition() pour la recherche
     * par terme / filter-only / post_filter.
     *
     * @param array $geoQuery
     * @return array|null
     */
    private function buildGeoFilterCondition(array $geoQuery): ?array
    {
        if (isset($geoQuery['geometry']) && is_array($geoQuery['geometry'])) {
            $geometry = $geoQuery['geometry'];
            $geojsonType = strtolower($geometry['type'] ?? '');
            $coordinates = $geometry['coordinates'] ?? null;

            if ($coordinates === null || !in_array($geojsonType, ['polygon', 'multipolygon'], true)) {
                return null;
            }

            return [
                'geo_shape' => [
                    'sampling_points_geo' => [
                        'shape' => [
                            'type' => $geojsonType,
                            'coordinates' => $coordinates,
                        ],
                        'relation' => 'intersects',
                    ],
                ],
            ];
        }

        $polygonPoints = $this->extractGeoPointsFromMapQuery($geoQuery);
        if (count($polygonPoints) !== 4) {
            return null;
        }

        return [
            'geo_polygon' => [
                'sampling_points_geo' => [
                    'points' => $polygonPoints,
                ],
            ],
        ];
    }

    /**
     * Extracts polygon points from strict min/max bounds payload.
     *
     * @param array $geoQuery
     * @return array<int, array{lat: float, lon: float}>
     */
    private function extractGeoPointsFromMapQuery(array $geoQuery): array
    {
        if (
            !isset($geoQuery['minLat'], $geoQuery['maxLat'], $geoQuery['minLng'], $geoQuery['maxLng'])
            || !is_numeric($geoQuery['minLat'])
            || !is_numeric($geoQuery['maxLat'])
            || !is_numeric($geoQuery['minLng'])
            || !is_numeric($geoQuery['maxLng'])
        ) {
            return [];
        }

        $minLat = (float) $geoQuery['minLat'];
        $maxLat = (float) $geoQuery['maxLat'];
        $minLng = (float) $geoQuery['minLng'];
        $maxLng = (float) $geoQuery['maxLng'];

        // Reject inverted bounds.
        if ($minLat > $maxLat || $minLng > $maxLng) {
            return [];
        }

        // Rectangle corners ordered clockwise.
        return [
            ['lat' => $maxLat, 'lon' => $minLng], // top-left
            ['lat' => $maxLat, 'lon' => $maxLng], // top-right
            ['lat' => $minLat, 'lon' => $maxLng], // bottom-right
            ['lat' => $minLat, 'lon' => $minLng], // bottom-left
        ];
    }

    /**
     * Translates a free-text place name into a geographic bounding box AND the actual
     * GeoJSON polygon from the Nominatim geocoding API.
     *
     * The returned array contains:
     *   - minLat, maxLat, minLng, maxLng  (bounding box, used as fallback)
     *   - geometry (GeoJSON geometry object with 'type' and 'coordinates')
     *
     * The geometry is used by mapSearch() to perform a strict point-in-polygon test via
     * Elasticsearch's geo_shape query, avoiding false positives from the bounding box alone
     * (e.g. a point in Spain would match a France bounding box but not a France polygon).
     *
     * A polygon_threshold is applied to reduce coordinate count and keep the query payload small.
     *
     * @param string $text Place name to geocode (e.g. "France", "Paris")
     * @return array{minLat: float, maxLat: float, minLng: float, maxLng: float, geometry: array}|null
     */
    public function translateGeoTextQuery(string $text): ?array
    {
        $text = trim($text);
        if ($text === '') {
            return null;
        }

        // Use GeoJSON format so we get the actual polygon geometry in a single request.
        $url = 'https://nominatim.openstreetmap.org/search?'
            . http_build_query([
                'q'                 => $text,
                'format'            => 'geojson',
                'limit'             => 1,
                'polygon_geojson'   => 1,
                // Simplify the polygon to avoid sending enormous payloads to Elasticsearch.
                // 0.005 keeps shapes accurate at country / region level.
                'polygon_threshold' => '0.005',
            ]);

        // Nominatim's usage policy requires a real, identifying User-Agent (and/or a
        // Referer). Replace the contact details below with your project's own before
        // deploying — a generic/absent UA risks the IP being rate-limited or blocked.
        $context = stream_context_create([
            'http' => [
                'method'        => 'GET',
                'header'        => "User-Agent: ORDARv2 (+https://beta-ordar.otelo.univ-lorraine.fr/; contact: otelo-si@univ-lorraine.fr)\r\n",
                'timeout'       => 5,
                'ignore_errors' => true,
            ],
        ]);

        $raw = @file_get_contents($url, false, $context);
        if ($raw === false) {
            return null;
        }

        $data = json_decode($raw, true);
        $feature = $data['features'][0] ?? null;
        if (!is_array($feature)) {
            return null;
        }

        // Extract bounding box ([minLng, minLat, maxLng, maxLat] in GeoJSON bbox)
        $bb = $feature['bbox'] ?? null;
        if (!is_array($bb) || count($bb) < 4) {
            return null;
        }

        $result = [
            'minLat' => (float) $bb[1],
            'maxLat' => (float) $bb[3],
            'minLng' => (float) $bb[0],
            'maxLng' => (float) $bb[2],
        ];

        // Attach the GeoJSON geometry when it is a polygon or multipolygon so that
        // mapSearch() can use a precise point-in-polygon test instead of a bounding box.
        $geometry = $feature['geometry'] ?? null;
        if (
            is_array($geometry)
            && in_array(strtolower($geometry['type'] ?? ''), ['polygon', 'multipolygon'], true)
            && !empty($geometry['coordinates'])
        ) {
            $result['geometry'] = $geometry;
        }

        return $result;
    }

    /**
     * Normalizes a coordinate system label the same way as the JS version:
     * trim, uppercase, collapse separators/whitespace.
     */
    private function normalizeCoordinateSystemLabel(?string $coordinateSystem): ?string
    {
        if ($coordinateSystem === null) {
            return null;
        }

        $normalized = strtoupper(trim($coordinateSystem));
        $normalized = preg_replace('/[()\/_-]+/', ' ', $normalized) ?? $normalized;
        $normalized = preg_replace('/\s+/', ' ', $normalized) ?? $normalized;

        return trim($normalized);
    }

    /**
     * Resolves a free-text coordinate system label to a canonical key,
     * mirroring the JS coordinateSystemAliases map.
     */
    private function resolveCanonicalCoordinateSystem(?string $coordinateSystem): ?string
    {
        $normalized = $this->normalizeCoordinateSystemLabel($coordinateSystem);
        if ($normalized === null || $normalized === '') {
            return null;
        }

        $aliases = [
            'WGS84' => 'WGS84 GREENWICH',
            'WGS 84' => 'WGS84 GREENWICH',
            'WGS 1984' => 'WGS84 GREENWICH',
            'WGS84 GREENWICH' => 'WGS84 GREENWICH',
            'EPSG:4326' => 'WGS84 GREENWICH',
            'WGS84 UTM 32' => 'WGS84 UTM 32',
            'WGS84 UTM32' => 'WGS84 UTM 32',
            'ED50 GREENWICH' => 'ED50 GREENWICH',
            'ED50 UTM 32' => 'ED50 UTM 32',
            'ED50 UTM32' => 'ED50 UTM 32',
            'NTF MERIDIAN OF PARIS' => 'NTF MERIDIAN OF PARIS',
            'NTF LAMBERT 1' => 'NTF LAMBERT 1',
            'NTF LAMBERT I' => 'NTF LAMBERT 1',
            'NTF LAMBERT 2 EXTEND' => 'NTF LAMBERT 2 EXTEND',
            'NTF LAMBERT II EXTEND' => 'NTF LAMBERT 2 EXTEND',
            'NTF LAMBERT 2 ETENDU' => 'NTF LAMBERT 2 EXTEND',
            'RGF93 PROJECTION LAMBERT93' => 'RGF93 PROJECTION LAMBERT93',
            'RGF93 PROJECTION LAMBERT 93' => 'RGF93 PROJECTION LAMBERT93',
            'RGF93 LAMBERT 93' => 'RGF93 PROJECTION LAMBERT93',
        ];

        return $aliases[$normalized] ?? null;
    }

    /**
     * Ellipsoid parameters (a = semi-major axis, rf = inverse flattening).
     */
    private function getEllipsoidParams(string $name): array
    {
        $ellipsoids = [
            'clrk80ign' => ['a' => 6378249.2, 'rf' => 293.4660212936269],
            'intl'      => ['a' => 6378388.0,  'rf' => 297.0],
            'GRS80'     => ['a' => 6378137.0,  'rf' => 298.257222101],
            'WGS84'     => ['a' => 6378137.0,  'rf' => 298.257223563],
        ];

        $e = $ellipsoids[$name];
        $f = 1 / $e['rf'];
        $e2 = 2 * $f - $f * $f;

        return ['a' => $e['a'], 'e2' => $e2, 'e' => sqrt($e2)];
    }

    /**
     * Projection/datum definitions per canonical coordinate system.
     * Mirrors the proj4 defs from the JS getWGS84Proj4Def().
     *
     * type: 'longlat' | 'lcc' | 'utm'
     * pm:   prime meridian offset in decimal degrees East of Greenwich (0 = Greenwich)
     * towgs84: [dx, dy, dz] translation-only Helmert shift toward WGS84
     */
    private function getCoordinateSystemDefinition(string $canonical): ?array
    {
        $defs = [
            'NTF MERIDIAN OF PARIS' => [
                'type' => 'longlat',
                'ellipsoid' => 'clrk80ign',
                'pm' => 2.33722917,
                'towgs84' => [-168, -60, 320],
            ],
            'ED50 GREENWICH' => [
                'type' => 'longlat',
                'ellipsoid' => 'intl',
                'pm' => 0.0,
                'towgs84' => [-87, -98, -121],
            ],
            'NTF LAMBERT 1' => [
                'type' => 'lcc',
                'ellipsoid' => 'clrk80ign',
                'pm' => 2.33722917,
                'towgs84' => [-168, -60, 320],
                'lat1' => 49.5, 'lat2' => null, 'lat0' => 49.5, 'lon0' => 0.0,
                'k0' => 0.99987742, 'x0' => 600000.0, 'y0' => 200000.0,
            ],
            'NTF LAMBERT 2 EXTEND' => [
                'type' => 'lcc',
                'ellipsoid' => 'clrk80ign',
                'pm' => 2.33722917,
                'towgs84' => [-168, -60, 320],
                'lat1' => 45.8989188892, 'lat2' => 47.6960144189, 'lat0' => 46.8, 'lon0' => 0.0,
                'k0' => 1.0, 'x0' => 600000.0, 'y0' => 2200000.0,
            ],
            'ED50 UTM 32' => [
                'type' => 'utm',
                'ellipsoid' => 'intl',
                'pm' => 0.0,
                'towgs84' => [-87, -98, -121],
                'zone' => 32,
            ],
            'WGS84 UTM 32' => [
                'type' => 'utm',
                'ellipsoid' => 'WGS84',
                'pm' => 0.0,
                'towgs84' => [0, 0, 0],
                'zone' => 32,
            ],
            'RGF93 PROJECTION LAMBERT93' => [
                'type' => 'lcc',
                'ellipsoid' => 'GRS80',
                'pm' => 0.0,
                'towgs84' => [0, 0, 0],
                'lat1' => 44.0, 'lat2' => 49.0, 'lat0' => 46.5, 'lon0' => 3.0,
                'k0' => 1.0, 'x0' => 700000.0, 'y0' => 6600000.0,
            ],
        ];

        return $defs[$canonical] ?? null;
    }

    /**
     * Lambert Conformal Conic inverse projection (Snyder). Supports the 2SP
     * variant (lat1 != lat2) and the 1SP-with-scale-factor variant (lat2 = null,
     * k0 applied) used by e.g. NTF Lambert 1.
     *
     * @param float $x Projected easting
     * @param float $y Projected northing
     * @return array{lat: float, lon: float} Geodetic coords (degrees), relative to lon0/source ellipsoid.
     */
    private function lccInverse(float $x, float $y, array $ellipsoid, float $lat1Deg, ?float $lat2Deg, float $lat0Deg, float $lon0Deg, float $x0, float $y0, float $k0 = 1.0): array
    {
        $e = $ellipsoid['e'];
        $lat1 = deg2rad($lat1Deg);
        $lat2 = deg2rad($lat2Deg ?? $lat1Deg);
        $lat0 = deg2rad($lat0Deg);
        $lon0 = deg2rad($lon0Deg);

        $m = fn($lat) => cos($lat) / sqrt(1 - $e * $e * sin($lat) * sin($lat));
        $t = fn($lat) => tan(M_PI / 4 - $lat / 2) / pow((1 - $e * sin($lat)) / (1 + $e * sin($lat)), $e / 2);

        $m1 = $m($lat1);
        $t1 = $t($lat1);
        $t0 = $t($lat0);

        if (abs($lat1 - $lat2) < 1e-12) {
            $n = sin($lat1);
        } else {
            $m2 = $m($lat2);
            $t2 = $t($lat2);
            $n = (log($m1) - log($m2)) / (log($t1) - log($t2));
        }

        $a = $ellipsoid['a'];
        $F = $k0 * $m1 / ($n * pow($t1, $n));
        $rho0 = $a * $F * pow($t0, $n);

        $xp = $x - $x0;
        $yp = $rho0 - ($y - $y0);
        $rho = sqrt($xp * $xp + $yp * $yp);
        if ($n < 0) {
            $rho = -$rho;
            $xp = -$xp;
            $yp = -$yp;
        }
        $theta = atan2($xp, $yp);

        $tRho = pow($rho / ($a * $F), 1 / $n);

        $lat = M_PI / 2 - 2 * atan($tRho);
        for ($i = 0; $i < 15; $i++) {
            $lat = M_PI / 2 - 2 * atan($tRho * pow((1 - $e * sin($lat)) / (1 + $e * sin($lat)), $e / 2));
        }
        $lon = $theta / $n + $lon0;

        return ['lat' => rad2deg($lat), 'lon' => rad2deg($lon)];
    }

    /**
     * Transverse Mercator (UTM) inverse projection (Snyder footpoint-latitude series).
     *
     * @param float $x Projected easting
     * @param float $y Projected northing
     * @return array{lat: float, lon: float} Geodetic coords (degrees), on the source ellipsoid/meridian.
     */
    private function utmInverse(float $x, float $y, array $ellipsoid, int $zone): array
    {
        $a = $ellipsoid['a'];
        $e2 = $ellipsoid['e2'];
        $k0 = 0.9996;
        $x0 = 500000.0;
        $y0 = 0.0; // northern hemisphere assumed
        $lon0 = deg2rad(($zone * 6) - 183);

        $ePrime2 = $e2 / (1 - $e2);

        $M = ($y - $y0) / $k0;
        $mu = $M / ($a * (1 - $e2 / 4 - 3 * $e2 * $e2 / 64 - 5 * $e2 ** 3 / 256));

        $e1 = (1 - sqrt(1 - $e2)) / (1 + sqrt(1 - $e2));

        $phi1 = $mu
            + (3 * $e1 / 2 - 27 * $e1 ** 3 / 32) * sin(2 * $mu)
            + (21 * $e1 ** 2 / 16 - 55 * $e1 ** 4 / 32) * sin(4 * $mu)
            + (151 * $e1 ** 3 / 96) * sin(6 * $mu)
            + (1097 * $e1 ** 4 / 512) * sin(8 * $mu);

        $N1 = $a / sqrt(1 - $e2 * sin($phi1) * sin($phi1));
        $T1 = tan($phi1) * tan($phi1);
        $C1 = $ePrime2 * cos($phi1) * cos($phi1);
        $R1 = $a * (1 - $e2) / pow(1 - $e2 * sin($phi1) * sin($phi1), 1.5);
        $D = ($x - $x0) / ($N1 * $k0);

        $lat = $phi1 - ($N1 * tan($phi1) / $R1) * (
            $D * $D / 2
            - (5 + 3 * $T1 + 10 * $C1 - 4 * $C1 * $C1 - 9 * $ePrime2) * $D ** 4 / 24
            + (61 + 90 * $T1 + 298 * $C1 + 45 * $T1 * $T1 - 252 * $ePrime2 - 3 * $C1 * $C1) * $D ** 6 / 720
        );

        $lon = $lon0 + (
            $D
            - (1 + 2 * $T1 + $C1) * $D ** 3 / 6
            + (5 - 2 * $C1 + 28 * $T1 - 3 * $C1 * $C1 + 8 * $ePrime2 + 24 * $T1 * $T1) * $D ** 5 / 120
        ) / cos($phi1);

        return ['lat' => rad2deg($lat), 'lon' => rad2deg($lon)];
    }

    /** Geodetic (lat/lon on given ellipsoid) -> geocentric X/Y/Z. */
    private function geodeticToGeocentric(float $latDeg, float $lonDeg, array $ellipsoid): array
    {
        $lat = deg2rad($latDeg);
        $lon = deg2rad($lonDeg);
        $a = $ellipsoid['a'];
        $e2 = $ellipsoid['e2'];
        $N = $a / sqrt(1 - $e2 * sin($lat) * sin($lat));

        return [
            $N * cos($lat) * cos($lon),
            $N * cos($lat) * sin($lon),
            $N * (1 - $e2) * sin($lat),
        ];
    }

    /** Geocentric X/Y/Z -> geodetic lat/lon on WGS84 (iterative Bowring-style). */
    private function geocentricToGeodetic(float $X, float $Y, float $Z, array $ellipsoid): array
    {
        $a = $ellipsoid['a'];
        $e2 = $ellipsoid['e2'];
        $lon = atan2($Y, $X);
        $p = sqrt($X * $X + $Y * $Y);
        $lat = atan2($Z, $p * (1 - $e2));

        for ($i = 0; $i < 10; $i++) {
            $N = $a / sqrt(1 - $e2 * sin($lat) * sin($lat));
            $h = $p / cos($lat) - $N;
            $lat = atan2($Z, $p * (1 - $e2 * $N / ($N + $h)));
        }

        return ['lat' => rad2deg($lat), 'lon' => rad2deg($lon)];
    }

    /**
     * Converts a single point to WGS84 (Greenwich) if it carries a known
     * non-WGS84 coordinateSystem label. Falls back to the original point
     * on unknown/empty coordinate systems, exactly like the JS version.
     * 
     * @param mixed $latitude Latitude value (float or numeric string) correspond to Northing for lambert
     * @param mixed $longitude Longitude value (float or numeric string) correspond to Easting for lambert
     * @param string|null $coordinateSystem Optional coordinate system label
     *
     * @return array{latitude: float, longitude: float}
     */
    public function convertPointToWGS84(mixed $latitude, mixed $longitude, ?string $coordinateSystem): array
    {
        $lat = is_numeric($latitude) ? (float) $latitude : null;
        $lon = is_numeric($longitude) ? (float) $longitude : null;

        if ($lat === null || $lon === null) {
            return ['latitude' => $lat, 'longitude' => $lon];
        }

        $canonical = $this->resolveCanonicalCoordinateSystem($coordinateSystem);
        if ($canonical === null || $canonical === 'WGS84 GREENWICH') {
            return ['latitude' => $lat, 'longitude' => $lon];
        }

        $def = $this->getCoordinateSystemDefinition($canonical);
        if ($def === null) {
            return ['latitude' => $lat, 'longitude' => $lon];
        }

        try {
            $ellipsoid = $this->getEllipsoidParams($def['ellipsoid']);

            // Step 1: get geodetic lat/lon on the source ellipsoid/meridian.
            // lccInverse/utmInverse expect (x=easting, y=northing); the stored point's
            // 'longitude' field holds the projected easting and 'latitude' holds the
            // projected northing, so pass them in that order (previously swapped).
            if ($def['type'] === 'lcc') {
                $geo = $this->lccInverse(
                    $lon, $lat, $ellipsoid,
                    $def['lat1'], $def['lat2'], $def['lat0'], $def['lon0'],
                    $def['x0'], $def['y0'], $def['k0']
                );
            } elseif ($def['type'] === 'utm') {
                $geo = $this->utmInverse($lon, $lat, $ellipsoid, $def['zone']);
            } else { // longlat
                $geo = ['lat' => $lat, 'lon' => $lon];
            }

            // Step 2: apply prime meridian offset to get Greenwich-relative longitude.
            $geo['lon'] += $def['pm'];

            // Step 3: datum shift (source ellipsoid -> WGS84) via geocentric translation.
            [$X, $Y, $Z] = $this->geodeticToGeocentric($geo['lat'], $geo['lon'], $ellipsoid);
            [$dx, $dy, $dz] = $def['towgs84'];
            $wgs84Ellipsoid = $this->getEllipsoidParams('WGS84');
            $result = $this->geocentricToGeodetic($X + $dx, $Y + $dy, $Z + $dz, $wgs84Ellipsoid);
            
            return ['latitude' => $result['lat'], 'longitude' => $result['lon']];
        } catch (\Throwable $e) {
            $this->logger->warning(sprintf(
                'Coordinate conversion failed for coordinateSystem "%s": %s',
                (string) $coordinateSystem,
                $e->getMessage()
            ));
            return ['latitude' => $lat, 'longitude' => $lon];
        }
    }

    /**
     * Calculates the mean latitude and longitude from an array of sampling points,
     * converting each point to WGS84 (Greenwich) first when it declares a
     * different coordinateSystem.
     *
     * @param array $samplingPoints Array of sampling points, each with 'latitude'/'longitude'
     *                               and optionally 'coordinateSystem'
     * @return array Associative array with 'latitude' and 'longitude' keys
     */
    private function findPointsMean(array $samplingPoints): array
    {
        if (!is_array($samplingPoints) || count($samplingPoints) === 0 || !isset($samplingPoints[0]['latitude'], $samplingPoints[0]['longitude'])) {
            return ['latitude' => null, 'longitude' => null];
        }

        $latitudes = [];
        $longitudes = [];

        foreach ($samplingPoints as $point) {
            $converted = $this->convertPointToWGS84(
                $point['latitude'] ?? null,
                $point['longitude'] ?? null,
                $point['coordinateSystem'] ?? null
            );

            if ($converted['latitude'] !== null && $converted['longitude'] !== null) {
                $latitudes[] = $converted['latitude'];
                $longitudes[] = $converted['longitude'];
            }
        }

        if (empty($latitudes)) {
            return ['latitude' => null, 'longitude' => null];
        }

        return [
            'latitude' => array_sum($latitudes) / count($latitudes),
            'longitude' => array_sum($longitudes) / count($longitudes),
        ];
    }

    /**
     * Finds keywords similar to a given keyword using Elasticsearch fuzzy search.
     *
     * Fuzzy-matches datasets whose keywords_text is close to $keyword, excludes
     * drafts, then keeps only the individual keywords that are themselves close
     * to the input (substring or small edit distance) rather than returning
     * every keyword belonging to a fuzzily-matched dataset.
     *
     * @param string $keyword The keyword to find similar keywords for
     * @param int $limit The maximum number of similar keywords to return
     * @param string $datasetID The dataset ID to exclude from the search
     * @return array An array of similar keywords found in the Elasticsearch index
     */
    public function getSimilarKeywords(string $keyword, int $limit, string $datasetID): array
    {
        $suggestions = [];
        $keyword = trim($keyword);
        if ($keyword === '') {
            return [];
        }

        $index = $this->client->getIndex('data');

        $boolQuery = new \Elastica\Query\BoolQuery();
        $fuzzy = new \Elastica\Query\Fuzzy();
        $fuzzy->setField('keywords_text', $keyword);
        $boolQuery->addMust($fuzzy);
        $boolQuery->addMustNot(new \Elastica\Query\Term(['version' => 'v0']));

        $searchQuery = new \Elastica\Query($boolQuery);
        $searchQuery->setSize(max($limit, 25));
        $searchQuery->setSource(['includes' => ['id', 'metadata.keywords']]);

        try {
            $response = $index->search($searchQuery->toArray());
            $keywordLower = mb_strtolower($keyword);

            foreach ($response->getResults() as $result) {
                $source = $result->getSource();
                // skip the dataset itself
                if (isset($source['id']) && (string) $source['id'] === (string) $datasetID) {
                    continue;
                }
                foreach ($source['metadata']['keywords'] ?? [] as $kw) {
                    if (!is_string($kw) || $kw === '' || in_array($kw, $suggestions, true)) {
                        continue;
                    }
                    $kwLower = mb_strtolower($kw);
                    // Keep only keywords actually close to the search term, not every
                    // keyword belonging to a dataset that merely fuzzy-matched elsewhere.
                    if (str_contains($kwLower, $keywordLower) || levenshtein($keywordLower, $kwLower) <= 2) {
                        $suggestions[] = $kw;
                    }
                }
            }
        } catch (\Throwable $e) {
            $this->logger->error('Failed to get similar keywords: ' . $e->getMessage(), ['exception' => $e]);
        }
        return array_slice($suggestions, 0, $limit);
    }

    /**
     * Runs a size=0 Elasticsearch query with native aggregations for the fields we're
     * confident are safe to aggregate given the current mapping:
     *   - 'category' : keyword, top-level, unambiguous.
     *   - date range : 'updatedAt' is a real date field, always present.
     *
     * Only call this when the candidate set matches EXACTLY what the caller will use for
     * facets/date range — i.e. when no PHP-only post-filter (auteurs/file_type/
     * sampleDateRange) is going to further narrow the set afterward. Otherwise the native
     * aggregation would be computed over a superset and return incorrect counts.
     *
     * @param array $filterConditions Same DSL shape as used elsewhere in this class
     *                                  (term/terms/range/bool/...). For an ID-bounded set
     *                                  (semanticSearch), pass [['terms' => ['id' => $ids]]].
     * @return array{category: array, dateRange: array{firstDate: ?string, lastDate: ?string}}
     */
    private function runNativeAggregations(array $filterConditions): array
    {
        $boolQuery = new \Elastica\Query\BoolQuery();
        foreach ($filterConditions as $condition) {
            $this->addFilterConditionToBoolQuery($boolQuery, $condition);
        }
        $boolQuery->addMustNot(new \Elastica\Query\Term(['version' => 'v0']));
    
        $query = new \Elastica\Query($boolQuery);
        $query->setSize(0);
        $query->setSource(false);
    
        $queryArray = $query->toArray();
        $queryArray['aggs'] = [
            'category' => ['terms' => ['field' => 'category', 'size' => 200]],
            'date_min' => ['min' => ['field' => 'updatedAt']],
            'date_max' => ['max' => ['field' => 'updatedAt']],
        ];
    
        $index = $this->client->getIndex('data');
        $response = $index->search($queryArray);
        $aggs = $response->getAggregations();
    
        $categoryCounts = [];
        foreach (($aggs['category']['buckets'] ?? []) as $bucket) {
            $categoryCounts[(string) $bucket['key']] = (int) $bucket['doc_count'];
        }
        ksort($categoryCounts);
        $categoryFacet = array_map(
            static fn($value, $count) => ['value' => $value, 'count' => $count],
            array_keys($categoryCounts),
            $categoryCounts
        );
    
        $toIso = static function ($millis) {
            return $millis !== null ? (new \DateTime('@' . (int) round($millis / 1000)))->format('c') : null;
        };
    
        return [
            'category' => $categoryFacet,
            'dateRange' => [
                'firstDate' => $toIso($aggs['date_min']['value'] ?? null),
                'lastDate' => $toIso($aggs['date_max']['value'] ?? null),
            ],
        ];
    }

    /**
     * Fetches facet data for a list of IDs.
     *
     * Used to compute facets, date ranges, post-filters and sort order over the *whole*
     * candidate ID set cheaply. Full entity hydration (fetchEntitiesByIds) is then only
     * needed for the page actually returned to the client.
     *
     * @param array $ids
     * @return array Rows ordered like $ids; each row also carries an internal '_title'
     *               key used only for the 'title' sort (not part of the public facet shape).
     */
    private function fetchFacetDataByIds(array $ids): array
    {
        if (empty($ids)) {
            return [];
        }
    
        $idBool = new \Elastica\Query\BoolQuery();
        $idBool->addFilter(new \Elastica\Query\Terms('id', $ids));
    
        $query = new \Elastica\Query($idBool);
        $query->setSize(count($ids));
        $query->setSource([
            'includes' => [
                'id', 'category', 'updatedAt', 'doc',
                'metadata.title', 'metadata.auteur',
                'metadata.accessType', 'metadata.access_type',
                'metadata.sampleType', 'metadata.sampleDate', 'metadata.samplePeriods',
            ],
        ]);
    
        $index = $this->client->getIndex('data');
        $response = $index->search($query->toArray());
    
        $rowsById = [];
        foreach ($response->getResults() as $hit) {
            $source = $hit->getSource();
            $metadata = $source['metadata'] ?? [];
            $id = (string) ($source['id'] ?? $hit->getId());
            $rowsById[$id] = [
                'id' => $source['id'] ?? $hit->getId(),
                'category' => $source['category'] ?? [],
                'auteurs' => $metadata['auteur'] ?? [],
                'institution' => array_column($metadata['auteur'] ?? [], 'institution'),
                'access_type' => $metadata['accessType'] ?? $metadata['access_type'] ?? null,
                'sample_type' => $metadata['sampleType'] ?? null,
                'doc' => $source['doc'] ?? [],
                'date' => $source['updatedAt'] ?? null,
                'sampleDate' => $metadata['sampleDate'] ?? null,
                'samplePeriods' => $metadata['samplePeriods'] ?? null,
                '_title' => $metadata['title'] ?? null,
            ];
        }
    
        $ordered = [];
        foreach ($ids as $id) {
            if (isset($rowsById[(string) $id])) {
                $ordered[] = $rowsById[(string) $id];
            }
        }
    
        return $ordered;
    }
    
    /**
     * Sorts facet rows by a given field and order. This is a PHP-side sort that mimics the behavior of
     * sorted full Doctrine entities, but operating on cheap arrays instead.
     * 
     * @param array $rows The facet rows to sort
     * @param string $sortField The field to sort by ('relevance', 'title', 'date', 'sampleDate')
     * @param bool $sortAsc Whether to sort in ascending order (true) or descending order (false)
     * @return array The sorted facet rows
     */
    private function sortFacetRows(array $rows, string $sortField, bool $sortAsc): array
    {
        if ($sortField === 'relevance') {
            // Rows already arrive in relevance order from fetchFacetDataByIds()
            // (which preserves the order of the $ids it was given). Only reverse
            // for descending "relevance" — do not re-sort by id, which would
            // discard the hybrid term/KNN ranking established upstream.
            return $sortAsc ? $rows : array_reverse($rows);
        }

        $extractKey = function (array $row) use ($sortField) {
            switch ($sortField) {
                case 'title':
                    return mb_strtolower((string) ($row['_title'] ?? ''));
                case 'date':
                    $date = $row['date'] ?? null;
                    if ($date instanceof \DateTimeInterface) {
                        return $date->getTimestamp();
                    }
                    if ($date) {
                        try {
                            return (new \DateTime((string) $date))->getTimestamp();
                        } catch (\Exception $e) {
                            return 0;
                        }
                    }
                    return 0;
                case 'sampleDate':
                    return $this->extractEarliestSampleTimestamp($row);
                default:
                    return 0;
            }
        };

        $keyed = array_map(fn($row) => ['key' => $extractKey($row), 'id' => $row['id'] ?? null, 'row' => $row], $rows);
        usort($keyed, function ($a, $b) use ($sortAsc) {
            $cmp = $a['key'] <=> $b['key'];
            if ($cmp === 0) {
                // deterministic tie-breaker so equal-key rows don't shuffle between requests
                $cmp = $a['id'] <=> $b['id'];
            }
            return $sortAsc ? $cmp : -$cmp;
        });

        return array_map(fn($k) => $k['row'], $keyed);
    }

    /**
     * Shared ID-based pagination pipeline used by categorySearch() and semanticSearch().
     *
     * Facets/dates/post-filters/sort run on fetchFacetDataByIds() rows (cheap ES _source
     * reads); fetchEntitiesByIds() — the expensive Doctrine hydration — is called only for
     * the current page instead of the whole candidate set.
     *
     * @param array $ids Candidate document IDs (already ES-filtered)
     * @param array $postFilters
     * @param int $page
     * @param int $pageSize
     * @param callable $formatter (array $pageEntities): array
     * @param string $sortField
     * @param bool $sortAsc
     * @param array|null $nativeAggregations Result of runNativeAggregations(), when available
     *                                        (see categorySearch()/semanticSearch()). When
     *                                        provided, the 'category' facet and 'dateRange'
     *                                        are taken from it instead of being recomputed
     *                                        in PHP over $ids.
     * @return array
     */
    private function paginateFromIds(array $ids, array $postFilters, int $page, int $pageSize, callable $formatter, string $sortField, bool $sortAsc, ?array $nativeAggregations = null, bool $mapPointsOnly = false): array
    {
        if ($mapPointsOnly) {
            if (!empty($postFilters)) {
                $ids = array_column($this->applyPostFilters($this->fetchFacetDataByIds($ids), $postFilters), 'id');
            }
            return $this->buildMapPointsResponse($ids, $page, $pageSize);
        }

        $facetRows = $this->fetchFacetDataByIds($ids);
        $facetRows = $this->applyPostFilters($facetRows, $postFilters);
    
        if ($nativeAggregations !== null) {
            $facetOptions = $this->buildFacetCounts($facetRows, ['category']);
            $facetOptions['category'] = $nativeAggregations['category'];
            $dateRangeResult = $nativeAggregations['dateRange'];
        } else {
            $facetOptions = $this->buildFacetCounts($facetRows);
            $dateRangeResult = $this->extractDateRange($facetRows);
        }
    
        // sampleDateRange stays PHP-side for now (see patch header — not verified natively).
        $sampleDateRangeResult = $this->extractSampleDateRange($facetRows);
    
        $sortedRows = $this->sortFacetRows($facetRows, $sortField, $sortAsc);
    
        $total = count($sortedRows);
        $offset = ($page - 1) * $pageSize;
        $pageIds = array_column(array_slice($sortedRows, $offset, $pageSize), 'id');
    
        $pageEntities = $this->fetchEntitiesByIds($pageIds);
        $data = $this->stripInternalFields($formatter($pageEntities));
    
        return [
            'results' => $data,
            'facetOptions' => $facetOptions,
            'dateRange' => $dateRangeResult,
            'sampleDateRange' => $sampleDateRangeResult,
            'total' => $total,
            'page' => $page,
            'pageSize' => $pageSize,
        ];
    }

    /**
     * Lightweight map payload: one entry per matching dataset that has usable coordinates,
     * carrying only what the marker popup displays (title, description, DOI, position).
     * Reads ES _source only, no Doctrine hydration, and ignores pagination.
     */
    private function buildMapPointsResponse(array $ids, int $page, int $pageSize): array
    {
        $points = [];
        $index = $this->client->getIndex('data');

        foreach (array_chunk($ids, 1000) as $chunk) {
            $query = new \Elastica\Query(new \Elastica\Query\Terms('id', $chunk));
            $query->setSize(count($chunk));
            $query->setSource(['includes' => ['id', 'doi', 'metadata.title', 'metadata.description', 'metadata.samplingPoints']]);

            foreach ($index->search($query->toArray())->getResults() as $hit) {
                $source = $hit->getSource();
                $metadata = $source['metadata'] ?? [];
                $mean = $this->findPointsMean($metadata['samplingPoints'] ?? []);
                if ($mean['latitude'] === null || $mean['longitude'] === null || empty($source['doi'])) {
                    continue;
                }
                $points[] = [
                    'id' => $source['id'] ?? $hit->getId(),
                    'doi' => $source['doi'],
                    'title' => $metadata['title'] ?? null,
                    'description' => isset($metadata['description']) ? mb_substr((string) $metadata['description'], 0, 300) : null,
                    'latitude' => $mean['latitude'],
                    'longitude' => $mean['longitude'],
                ];
            }
        }

        return [
            'points' => $points,
            'results' => [],
            'facetOptions' => [],
            'dateRange' => ['firstDate' => null, 'lastDate' => null],
            'sampleDateRange' => ['firstDate' => null, 'lastDate' => null],
            'total' => count($ids),
            'page' => $page,
            'pageSize' => $pageSize,
        ];
    }

    /**
     * Gets all IDs matching a BoolQuery, using ES scroll/search_after to page through
     * the results.
     *
     * @param \Elastica\Query\BoolQuery $boolQuery
     * @param array $sort Sort order for the search_after query (default: [['id' => ['order' => 'asc']]])
     * @param int $batchSize Page size for each scroll/search_after request (default: 1000)
     * @return array An array of matching document IDs
     */
    private function executeScrollingIdSearch(\Elastica\Query\BoolQuery $boolQuery, array $sort = [['id' => ['order' => 'asc']]], int $batchSize = 1000): array
    {
        $index = $this->client->getIndex('data');

        $ids = [];
        $searchAfter = null;
        $previousSearchAfter = null;

        do {
            $query = new \Elastica\Query($boolQuery);
            $query->setSize($batchSize);
            $query->setSource(false);
            $query->setSort($sort);

            if ($searchAfter !== null) {
                $query->setParam('search_after', $searchAfter);
            }

            $response = $index->search($query);
            $hits = $response->getResults();
            $hitCount = count($hits);

            if ($hitCount === 0) {
                break;
            }

            foreach ($hits as $hit) {
                $ids[] = $hit->getId();
            }

            $lastRawHit = end($hits)->getHit();
            $newSearchAfter = $lastRawHit['sort'] ?? null;

            if ($newSearchAfter === $previousSearchAfter) {
                $this->logger->error('executeScrollingIdSearch: search_after did not advance, aborting to avoid infinite loop.');
                break;
            }
            $previousSearchAfter = $newSearchAfter;
            $searchAfter = $newSearchAfter;
        } while ($hitCount === $batchSize && $searchAfter !== null);

        return $ids;
    }

    /**
     * Formats a list of entities into an array suitable for the "related pages" response.
     *
     * @param array $entities An array of entities to format
     * @return array An array of formatted entity data
     */
    private function formatRelatedPage(array $entities): array
    {
        $data = [];
        foreach ($entities as $item) {
            $metadata = $item->getMetadata();
            $data[] = [
                'id'          => $item->getId(),
                'title'       => $metadata['title'] ?? null,
                'description' => $metadata['description'] ?? null,
                'authors'     => array_map(
                    static fn($a) => trim(($a['firstname'] ?? '') . ' ' . ($a['lastname'] ?? '')),
                    $metadata['auteur'] ?? []
                ),
                'categories'  => array_map(fn($c) => $c->getName(), $item->getCategories()->toArray()),
                'doi'         => $item->getDOI(),
                'createdAt'   => $item->getCreatedAt(),
            ];
        }

        return $data;
    }
}