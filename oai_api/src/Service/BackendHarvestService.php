<?php

namespace App\Service;

use DateTimeImmutable;
use DateTimeInterface;
use DOMDocument;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * BackendHarvestService - Fetches and normalizes records from Elasticsearch for OAI-PMH use.
 *
 * Public Methods:
 * - fetchPublicRecords()         : Retrieve public records from Elasticsearch and enrich with Dublin Core
 * - fetchAvailableSets()         : Build available OAI sets from category and keyword metadata
 * - fetchDublinCore()            : Generate Dublin Core XML for one Elasticsearch source document
 * - fetchDatacite()              : Generate DataCite OAI XML for one Elasticsearch source document
 * - filterRecordsByDate()        : Filter normalized records by from/until date range
 * - findRecord()                 : Resolve one record by identifier, dataset id, or oai:<repo>:<id>
 *
 * Private Helpers:
 * - normalizeDatestamp()         : Convert backend date input to OAI UTC timestamp format
 * - parseDate()                  : Parse flexible input into DateTimeImmutable
 * - parseDateStatic()            : Static variant used inside static filter callback
 *
 * Features:
 * - Delegates data source to Elasticsearch API endpoints
 * - Normalizes output shape for OAI controller consumption
 * - Builds fallback OAI identifiers when DOI is absent
 * - Guards date parsing errors and null/empty inputs safely
 */
final class BackendHarvestService
{
    private const DEFAULT_PAGE_SIZE = 100;
    private const MAX_PAGE_SIZE = 10000; // limite max_result_window d'Elasticsearch
    private array $affiliationNameCache = [];
    private array $affiliationRorCache = [];

    /**
     * Construct service with HTTP client and backend repository configuration.
     */
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly string $elasticsearchUrl,
        private readonly string $elasticsearchUser,
        private readonly string $elasticsearchPassword,
        private readonly string $indexName,
        private readonly string $repositoryId,
        private EntityManagerInterface $entityManager
    ) {
    }

    /**
     * Fetch public datasets from Elasticsearch and attach Dublin Core metadata.
     *
     * @param string $metadataPrefix The metadata format requested (e.g., 'oai_dc', 'datacite')
     * @param string|null $from Optional start date for filtering records
     * @param string|null $until Optional end date for filtering records
     * @param string|null $requestId Optional specific identifier to fetch a single record
     * @return array<int, array{identifier:string,datasetId:string,datestamp:string,dublinCore:string,datacite:string,setSpecs:array<int,string>}>
     */
    public function fetchPublicRecords(string $metadataPrefix, ?string $from, ?string $until, ?string $requestId, int $offset = 0, ?int $limit = null): array 
    {
        $records = [];

        $identifierFilter = $requestId;

        // Requête d'un seul enregistrement : pas de pagination, on prend toute la fenêtre.
        $pageSize   = $requestId !== null ? 1 : ($limit ?? self::DEFAULT_PAGE_SIZE);
        $pageOffset = $requestId !== null ? 0 : $offset;

        $documents = $this->fetchSourceDocuments($from, $until, $identifierFilter, $pageOffset, $pageSize);
        if ($requestId !== null && $documents === []) {
            return [];   // controler returns error 404 if no record found for a specific identifier
        }
        if (empty($documents)) {
            throw new \RuntimeException('No documents found in Elasticsearch for the given parameters: '. json_encode($documents));
        }

        $this->preloadAffiliations($documents); // voir fix #2

        foreach ($documents as $source) {
            $datasetId = (string) ($source['id'] ?? '');
            if ($datasetId === '') {
                continue;
            }
            $format = match ($metadataPrefix) {
                'oai_dc' => ['key'=>'dublinCore', 'func'=>$this->fetchDublinCore($source)],
                'oai_datacite' => ['key'=>'datacite', 'func'=>$this->fetchDatacite($source)],
                'oai_json' => ['key'=>'json', 'func'=>$this->fetchJson($source)],
                // 'iso19139' => ['key'=>'iso19139', 'func'=>$this->fetchIso19139($source)],
                default => ['key'=>'openaire', 'func'=>$this->fetchOpenaire($source)],
            };
            $doi = isset($source['doi']) && is_string($source['doi']) ? trim($source['doi']) : '';
            $identifier = $doi !== ''
                ? $doi
                : 'oai:' . $this->repositoryId . ':' . $datasetId;
            $records[] = [
                'identifier' => $identifier,
                'uuid'       => $this->generateUuid5($identifier),
                'datasetId' => $datasetId,
                'datestamp' => $this->normalizeDatestamp($source['updatedAt'] ?? $source['createdAt'] ?? null),
                $format['key'] => $format['func'],
                'setSpecs' => $this->extractSetSpecs($source),
            ];
        }

        if ($requestId !== null) {
            $record = $this->findRecord($records, $requestId);
            return $record !== null ? [$record] : [];
        }

        return $records;
    }

    private function fetchSourceDocuments(?string $from = null, ?string $until = null, ?string $identifier = null, int $offset = 0, int $limit = self::MAX_PAGE_SIZE): array
    {
        [$documents, , ] = $this->querySourceDocuments($from, $until, $identifier, $offset, $limit);
        return $documents;
    }

    /** 
     * Total count of public records in Elasticsearch, optionally filtered by date range. 
     */
    public function countPublicRecords(?string $from, ?string $until): int
    {
        [, $total, ] = $this->querySourceDocuments($from, $until, null, 0, 0);
        return $total;
    }

    /**
     * Récupère une page d'enregistrements publics via search_after.
     *
     * @return array{records: array<int, array<string, mixed>>, nextSearchAfter: ?array}
     */
    public function fetchPublicRecordsPage(string $metadataPrefix,?string $from,?string $until,int $limit,?array $searchAfter = null): array 
    {
        [$documents, , $lastSort] = $this->querySourceDocuments($from, $until, null, 0, $limit, $searchAfter);

        if ($documents === []) {
            return ['records' => [], 'nextSearchAfter' => null];
        }

        $this->preloadAffiliations($documents);
        $records = $this->buildRecordsFromDocuments($documents, $metadataPrefix);

        // Une page incomplète (< $limit) signifie qu'Elasticsearch a atteint la fin
        // des résultats ; on ne renvoie donc pas de curseur de continuation.
        $nextSearchAfter = (count($documents) === $limit) ? $lastSort : null;

        return ['records' => $records, 'nextSearchAfter' => $nextSearchAfter];
    }

    /**
     * Normalise un lot de documents Elasticsearch en enregistrements OAI (identifiant,
     * datestamp, setSpecs, payload de métadonnées selon $metadataPrefix).
     *
     * @return array<int, array<string, mixed>>
     */
    private function buildRecordsFromDocuments(array $documents, string $metadataPrefix): array
    {
        $records = [];

        foreach ($documents as $source) {
            $datasetId = (string) ($source['id'] ?? '');
            if ($datasetId === '') {
                continue;
            }

            $format = match ($metadataPrefix) {
                'oai_dc' => ['key' => 'dublinCore', 'func' => $this->fetchDublinCore($source)],
                'oai_datacite' => ['key' => 'datacite', 'func' => $this->fetchDatacite($source)],
                'oai_json' => ['key' => 'json', 'func' => $this->fetchJson($source)],
                default => ['key' => 'openaire', 'func' => $this->fetchOpenaire($source)],
            };

            $doi = isset($source['doi']) && is_string($source['doi']) ? trim($source['doi']) : '';
            $identifier = $doi !== ''
                ? $doi
                : 'oai:' . $this->repositoryId . ':' . $datasetId;

            $records[] = [
                'identifier'    => $identifier,
                'uuid'          => $this->generateUuid5($identifier),
                'datasetId'     => $datasetId,
                'datestamp'     => $this->normalizeDatestamp($source['updatedAt'] ?? $source['createdAt'] ?? null),
                $format['key']  => $format['func'],
                'setSpecs'      => $this->extractSetSpecs($source),
            ];
        }

        return $records;
    }

    /** 
     * Query Elasticsearch for source documents with optional date range and identifier filters.
     * 
     * @param string|null $from Optional start date for filtering records
     * @param string|null $until Optional end date for filtering records
     * @param string|null $identifier Optional specific identifier to filter records
     * @param int $offset Pagination offset for results
     * @param int $limit Pagination limit for results
     * @return array{0: array<int,array<string,mixed>>, 1: int} [$documents, $total] 
     */
    private function querySourceDocuments(?string $from,?string $until,?string $identifier,int $offset,int $limit,?array $searchAfter = null): array
    {
        $query = [
            'size'    => $limit,
            '_source' => true,
            'sort' => [
                ['updatedAt' => ['order' => 'desc', 'missing' => '_last']],
                ['id' => ['order' => 'asc']], // sort needed to stabilize search_after pagination
            ],
            'query' => [
                'bool' => [
                    'must_not' => [
                        ['term' => ['version' => 'v0']],
                    ],
                ],
            ],
        ];

        // search_after and from/size are mutually exclusive for Elasticsearch.
        if ($searchAfter !== null) {
            $query['search_after'] = $searchAfter;
        } else {
            $query['from'] = $offset;
        }

        if ($from !== null || $until !== null) {
            $range = [];
            if ($from !== null)  { $range['gte'] = $from; }
            if ($until !== null) { $range['lte'] = $until; }
            $query['query']['bool']['filter'][] = ['range' => ['updatedAt' => $range]];
        }

        if ($identifier !== null) {
            $identifierTerms = [
                ['term' => ['doi' => $identifier]],
                ['term' => ['id' => $identifier]],
            ];
            if (str_starts_with($identifier, 'oai:')) {
                $parts = explode(':', $identifier);
                $datasetId = trim((string) end($parts));
                if ($datasetId !== '') {
                    $identifierTerms[] = ['term' => ['id' => $datasetId]];
                }
            }
            $query['query']['bool']['filter'][] = [
                'bool' => ['should' => $identifierTerms, 'minimum_should_match' => 1],
            ];
        }

        $response = $this->httpClient->request('GET', rtrim($this->elasticsearchUrl, '/') . '/' . $this->indexName . '/_search', [
            'json' => $query,
            'headers' => ['Accept' => 'application/json'],
            'auth_basic' => [$this->elasticsearchUser, $this->elasticsearchPassword],
        ]);
        $payload = $response->toArray(false);
        $documents = [];
        $lastSort = null;

        foreach (($payload['hits']['hits'] ?? []) as $hit) {
            if (!is_array($hit)) { continue; }
            $source = is_array($hit['_source'] ?? null) ? $hit['_source'] : [];
            if (!isset($source['id']) && isset($hit['_id'])) {
                $source['id'] = (string) $hit['_id'];
            }
            $documents[] = $source;

            if (isset($hit['sort']) && is_array($hit['sort'])) {
                $lastSort = $hit['sort']; // last sort value for search_after pagination
            }
        }

        $total = (int) ($payload['hits']['total']['value'] ?? count($documents));

        return [$documents, $total, $lastSort];
    }

    /**
     * Preload affiliation names and ROR identifiers for a batch of documents to optimize repeated lookups.
     */
    private function preloadAffiliations(array $documents): void
    {
        $ids = [];

        foreach ($documents as $source) {
            $metadata = is_array($source['metadata'] ?? null) ? $source['metadata'] : [];

            $publisherId = $this->stringOrNull($metadata['publisher'] ?? null);
            if ($publisherId !== null && is_numeric($publisherId)) {
                $ids[] = (int) $publisherId;
            }

            $authors = is_array($metadata['auteur'] ?? null) ? $metadata['auteur'] : [];
            foreach ($authors as $author) {
                if (!empty($author['institution']) && is_numeric($author['institution'])) {
                    $ids[] = (int) $author['institution'];
                }
            }

            $fundings = is_array($metadata['fundings'] ?? null) ? $metadata['fundings'] : [];
            foreach ($fundings as $fund) {
                $fundId = is_array($fund) ? ($fund['id'] ?? null) : $fund;
                if ($fundId !== null && is_numeric($fundId)) {
                    $ids[] = (int) $fundId;
                }
            }
        }

        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return;
        }

        $entities = $this->entityManager->getRepository('App\\Entity\\Entity')->findBy(['id' => $ids]);
        foreach ($entities as $entity) {
            $id = $entity->getId();
            $this->affiliationNameCache[$id] = $entity->getName();
            $this->affiliationRorCache[$id]  = $entity->getRORId();
        }
    }

    /**
     * Find the display name of an institution/affiliation entity by its ID.
     *
     * @param int                    $id            The entity database ID
     * @param EntityManagerInterface $entityManager Doctrine entity manager
     * @return string The entity name
     * @throws \RuntimeException If the entity is not found
     */
    private function findAffiliationName(int $id, EntityManagerInterface $entityManager)
    {
        if (array_key_exists($id, $this->affiliationNameCache)) {
            return $this->affiliationNameCache[$id];
        }

        $entity = $entityManager->getRepository('App\\Entity\\Entity')->find($id);
        if (!$entity) {
            throw new \RuntimeException('Entity not found: ' . $id);
        }

        $name = $entity->getName();
        $this->affiliationNameCache[$id] = $name;
        $this->affiliationRorCache[$id]  = $entity->getRORId();

        return $name;
    }

    /**
     * Find the ROR (Research Organization Registry) identifier for an entity.
     *
     * @param int                    $id            The entity database ID
     * @param EntityManagerInterface $entityManager Doctrine entity manager
     * @return string|null The ROR identifier or null if not found
     * @throws \RuntimeException If the entity is not found
     */
    private function findRor(int $id, EntityManagerInterface $entityManager)
    {
        if (array_key_exists($id, $this->affiliationRorCache)) {
            return $this->affiliationRorCache[$id];
        }

        $entity = $entityManager->getRepository('App\\Entity\\Entity')->find($id);
        if (!$entity) {
            throw new \RuntimeException('Entity not found: ' . $id);
        }

        $ror = $entity->getRORId();
        $this->affiliationRorCache[$id] = $ror;
        $this->affiliationNameCache[$id] = $entity->getName();

        return $ror;
    }

    /**
     * Build available OAI sets from category and keyword metadata.
     *
     * @return array<int, array{spec:string,name:string}>
     */
    public function fetchAvailableSets(): array
    {
        $sets = ['openaire_data' => 'OpenAIRE data'];

        foreach ($this->fetchSourceDocuments(null, null, null) as $source) {
            foreach ($this->extractCategories($source) as $category) {
                $sets['category:' . $this->normalizeSetValue($category)] = 'Category: ' . $category;
            }

            $keywords = $this->extractKeywords($source);
            if ($keywords === []) {
                $sets['keyword:none'] = 'Keyword: none';
            } else {
                foreach ($keywords as $keyword) {
                    $sets['keyword:' . $this->normalizeSetValue($keyword)] = 'Keyword: ' . $keyword;
                }
            }

            $projects = $this->extractProjects($source);
            if ($projects === []) {
                $sets['project:none'] = 'Project: none';
            } else {
                foreach ($projects as $project) {
                    $sets['project:' . $this->normalizeSetValue($project)] = 'Project: ' . $project;
                }
            }
        }

        ksort($sets);

        $output = [];
        foreach ($sets as $spec => $name) {
            $output[] = ['spec' => $spec, 'name' => $name];
        }
        return $output;
    }

    /**
     * Map the internal contributor role to a DataCite contributorType (same mapping as generateXML).
     */
    private function mapContributorType(string $role): string
    {
        return match ($role) {
            'Operator' => 'DataCollector',
            'Analyst'  => 'DataCurator',
            'Referent' => 'ContactPerson',
            default    => 'Other',
        };
    }

    /**
     * Contributors that have a name and at least one role.
     */
    private function namedContributors(array $metadata): array
    {
        return array_values(array_filter(
            is_array($metadata['contributors'] ?? null) ? $metadata['contributors'] : [],
            static fn ($p) => is_array($p)
                && trim(($p['firstname'] ?? '') . ' ' . ($p['lastname'] ?? '')) !== ''
                && !empty($p['type'])
        ));
    }

    /**
     * All related identifiers, same content as generateXML:
     * citation DOIs + linked publications (deduplicated), igsn, swhid, RAiD, pidinst, version relations.
     *
     * @return array<int, array{value:string,type:string,relation:string,rtg:?string,author:?string,title:?string}>
     */
    private function collectRelatedIdentifiers(array $metadata): array
    {
        $out = [];

        $citationDois = $metadata['citationDoi'] ?? [];
        if (!is_array($citationDois)) {
            $citationDois = [$citationDois];
        }
        $dois = [];
        foreach ($citationDois as $item) {
            if (is_string($item) && $item !== '') {
                $dois[$item] ??= ['author' => null, 'title' => null];
            } elseif (is_array($item) && !empty($item['doi']) && is_string($item['doi'])) {
                $dois[$item['doi']] ??= ['author' => $item['author'] ?? null, 'title' => $item['title'] ?? null];
            }
        }
        foreach (($metadata['linkedPublications'] ?? []) as $publication) {
            if (is_array($publication) && !empty($publication['doi']) && is_string($publication['doi'])) {
                $dois[$publication['doi']] ??= ['author' => null, 'title' => null];
            }
        }
        foreach ($dois as $doi => $info) {
            $out[] = ['value' => (string) $doi, 'type' => 'DOI', 'relation' => 'IsCitedBy', 'rtg' => null, 'author' => $info['author'], 'title' => $info['title']];
        }

        if (!empty($metadata['igsn'])) {
            $out[] = ['value' => (string) $metadata['igsn'], 'type' => 'IGSN', 'relation' => 'IsIdenticalTo', 'rtg' => null, 'author' => null, 'title' => null];
        }
        if (!empty($metadata['swhid'])) {
            $out[] = ['value' => (string) $metadata['swhid'], 'type' => 'SWHID', 'relation' => 'IsSupplementedBy', 'rtg' => null, 'author' => null, 'title' => null];
        }
        if (!empty($metadata['RAiD'])) {
            $out[] = ['value' => (string) $metadata['RAiD'], 'type' => 'RAiD', 'relation' => 'IsPartOf', 'rtg' => null, 'author' => null, 'title' => null];
        }
        if (!empty($metadata['pidinst'])) {
            $pid = trim((string) $metadata['pidinst']);
            $pidType = str_starts_with($pid, 'http') ? 'URL'
                : (preg_match('#^10\.\d{4,9}/#', $pid) ? 'DOI' : 'Handle');
            $out[] = ['value' => $pid, 'type' => $pidType, 'relation' => 'Other', 'rtg' => 'Instrument', 'author' => null, 'title' => null];
        }
        foreach (($metadata['versionRelatedIdentifiers'] ?? []) as $rel) {
            if (!is_array($rel) || empty($rel['relatedIdentifier']) || empty($rel['relationType'])) continue;
            $out[] = [
                'value'    => (string) $rel['relatedIdentifier'],
                'type'     => !empty($rel['relatedIdentifierType']) ? (string) $rel['relatedIdentifierType'] : 'DOI',
                'relation' => (string) $rel['relationType'],
                'rtg'      => !empty($rel['resourceTypeGeneral']) ? (string) $rel['resourceTypeGeneral'] : null,
                'author'   => null,
                'title'    => null,
            ];
        }

        return $out;
    }

    /**
     * Human readable file sizes ("1.5 MB") from local files, or from a 'size' field when present.
     *
     * @return string[]
     */
    private function collectFileSizes(array $docs): array
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $sizes = [];
        foreach ($docs as $file) {
            $bytes = null;
            $path = $file['url'] ?? null;
            if (is_string($path) && $path !== '' && is_file($path)) {
                $fs = filesize($path);
                $bytes = $fs !== false ? $fs : null;
            } elseif (isset($file['size']) && is_numeric($file['size'])) {
                $bytes = (int) $file['size'];
            }
            if ($bytes === null) continue;
            $size = (float) $bytes;
            $i = 0;
            while ($size >= 1024 && $i < count($units) - 1) {
                $size /= 1024;
                $i++;
            }
            $sizes[] = round($size, 2) . ' ' . $units[$i];
        }
        return $sizes;
    }

    /**
     * Sampling points converted to WGS84 (same behaviour as generateXML).
     *
     * @return array<int, array{name:string,lon:string,lat:string}>
     */
    private function resolveGeoPoints(array $metadata): array
    {
        $points = [];
        foreach ((is_array($metadata['samplingPoints'] ?? null) ? $metadata['samplingPoints'] : []) as $point) {
            $system    = $point['coordinateSystem'] ?? null;
            $longitude = $point['longitude'] ?? '';
            $latitude  = $point['latitude'] ?? '';
            if ($longitude === '' || $latitude === '') continue;

            if ($system === 'WGS84 Greenwich') {
                $lon = $longitude;
                $lat = $latitude;
            } else {
                $converted = $this->convertPointToWGS84((float) $latitude, (float) $longitude, $system);
                if (!$converted) continue;
                $lon = $converted['longitude'];
                $lat = $converted['latitude'];
            }
            $points[] = ['name' => (string) ($point['name'] ?? ''), 'lon' => (string) $lon, 'lat' => (string) $lat];
        }
        return $points;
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
     * @return array{latitude: float, longitude: float}|null
     */
    public function convertPointToWGS84(mixed $latitude, mixed $longitude, ?string $coordinateSystem): ?array
    {
        $lat = is_numeric($latitude) ? (float) $latitude : null;
        $lon = is_numeric($longitude) ? (float) $longitude : null;

        if ($lat === null || $lon === null) {
            return null;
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
            return null;
        }
    }

    /**
     * Resolve a funder reference to [name, ror|null].
     */
    private function resolveFunder(mixed $fund): array
    {
        $key = is_array($fund) ? ($fund['name'] ?? (string) ($fund['id'] ?? '')) : (string) $fund;
        try {
            $name = $this->findAffiliationName($key, $this->entityManager);
        } catch (\RuntimeException) {
            $name = (string) $key;
        }
        $ror = null;
        try {
            $ror = $this->findRor($key, $this->entityManager);
        } catch (\Throwable) {
            // no ROR
        }
        return [$name, $ror ?: null];
    }

    private function fetchDublinCore(array $source): string
    {
        $metadata = is_array($source['metadata'] ?? null) ? $source['metadata'] : [];
        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = false;

        $root = $doc->createElementNS('http://www.openarchives.org/OAI/2.0/oai_dc/', 'oai_dc:dc');
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:dc', 'http://purl.org/dc/elements/1.1/');
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:xsi', 'http://www.w3.org/2001/XMLSchema-instance');
        $root->setAttribute('xsi:schemaLocation', 'http://www.openarchives.org/OAI/2.0/oai_dc/ http://www.openarchives.org/OAI/2.0/oai_dc.xsd');
        $doc->appendChild($root);

        // ── IDENTIFIER ────────────────────────────────────────────────────────────
        $doi = isset($source['doi']) && is_string($source['doi']) ? trim($source['doi']) : '';
        if ($doi !== '') {
            $this->appendDc($doc, $root, 'identifier', 'doi:' . $doi);
            $this->appendDc($doc, $root, 'identifier', 'https://doi.org/' . $doi);
        } else {
            $this->appendDc($doc, $root, 'identifier', 'oai:' . $this->repositoryId . ':' . (string) ($source['id'] ?? 'unknown'));
        }

        // ── TITLE + SUBTITLE ──────────────────────────────────────────────────────
        $title = $this->stringOrNull($metadata['title'] ?? null) ?? $this->stringOrNull($source['title_text'] ?? null);
        if ($title !== null) {
            $this->appendDc($doc, $root, 'title', $title);
        }
        $subtitle = $this->stringOrNull($metadata['subtitle'] ?? null) ?? $this->stringOrNull($source['subtitle_text'] ?? null);
        if ($subtitle !== null) {
            $this->appendDc($doc, $root, 'title', $subtitle);
        }

        // ── CREATORS ──────────────────────────────────────────────────────────────
        foreach ($this->extractCreators($metadata) as $creator) {
            $this->appendDc($doc, $root, 'creator', $creator);
        }

        // ── CONTRIBUTORS ──────────────────────────────────────────────────────────
        foreach ($this->namedContributors($metadata) as $person) {
            $name = trim(($person['lastname'] ?? '') . ', ' . ($person['firstname'] ?? ''), ', ');
            $roles = array_map(fn ($r) => $this->mapContributorType((string) $r), (array) $person['type']);
            $line = $name . ' (' . implode(', ', array_unique($roles)) . ')';
            if (!empty($person['orcid'])) {
                $line .= ' https://orcid.org/' . $person['orcid'];
            }
            if (!empty($person['institution'])) {
                try {
                    $line .= ' [' . $this->findAffiliationName((int) $person['institution'], $this->entityManager) . ']';
                } catch (\RuntimeException) {
                    // institution not found
                }
            }
            $this->appendDc($doc, $root, 'contributor', $line);
        }

        // ── SUBJECTS (categories + keywords + sample types) ───────────────────────
        $categories = is_array($source['category'] ?? null) ? $source['category'] : [];
        $keywords   = is_array($metadata['keywords'] ?? null) ? $metadata['keywords'] : [];
        foreach (array_filter(array_merge($categories, $keywords)) as $subject) {
            $this->appendDc($doc, $root, 'subject', (string) $subject);
        }

        // ── DESCRIPTIONS ──────────────────────────────────────────────────────────
        $description = $this->stringOrNull($metadata['description'] ?? null);
        if ($description !== null) {
            $this->appendDc($doc, $root, 'description', 'description: ' . $description);
        }

        $sampleTypes = is_array($metadata['sampleType'] ?? null) ? $metadata['sampleType'] : [];
        foreach ($sampleTypes as $sampleType) {
            if (empty($sampleType)) continue;
            $this->appendDc($doc, $root, 'description', 'sampleType: ' . $sampleType);
        }

        $methodologyKeywords = isset($metadata['methodologyKeywords']) && is_array($metadata['methodologyKeywords']) ? $metadata['methodologyKeywords'] : [];
        foreach ($methodologyKeywords as $keyword) {
            if (empty($keyword) || !is_array($keyword)) continue;
            $this->appendDc($doc, $root, 'description', 'methodology: ' . ($keyword['keyword'] ?? '') . ' — ' . ($keyword['description'] ?? ''));
        }

        $methodologyAcronyms = isset($metadata['methodologyAcronyms']) && is_array($metadata['methodologyAcronyms']) ? $metadata['methodologyAcronyms'] : [];
        foreach ($methodologyAcronyms as $acronym) {
            if (empty($acronym['acronym']) || empty($acronym['description'])) continue;
            $this->appendDc($doc, $root, 'description', 'acronym: ' . $acronym['acronym'] . ' — ' . $acronym['description']);
        }

        if (!empty($metadata['project']) && is_string($metadata['project'])) {
            $this->appendDc($doc, $root, 'description', 'project: ' . $metadata['project']);
        }

        $additionalFields = isset($metadata['additionalFields']) && is_array($metadata['additionalFields']) ? $metadata['additionalFields'] : [];
        foreach ($additionalFields as $field) {
            if (empty($field['name']) || empty($field['value'])) continue;
            $this->appendDc($doc, $root, 'description', $field['name'] . ': ' . $field['value']);
        }

        // Geo locations (WGS84; DC has no native element)
        foreach ($this->resolveGeoPoints($metadata) as $p) {
            $geo = 'geoLocation: lat=' . $p['lat'] . ' lon=' . $p['lon'];
            if ($p['name'] !== '') {
                $geo .= ' place=' . $p['name'];
            }
            $this->appendDc($doc, $root, 'description', $geo);
        }

        // Version
        $version = $this->stringOrNull($source['version'] ?? null);
        if ($version !== null) {
            $this->appendDc($doc, $root, 'description', 'version: ' . ltrim($version, 'vV'));
        }

        // ── PUBLISHER ─────────────────────────────────────────────────────────────
        $publisherId = $this->stringOrNull($metadata['publisher'] ?? null);
        $publisherName = $this->repositoryId;
        if ($publisherId !== null && is_numeric($publisherId)) {
            try {
                $publisherName = $this->findAffiliationName((int) $publisherId, $this->entityManager);
            } catch (\RuntimeException) {
                // keep repositoryId
            }
        }
        $this->appendDc($doc, $root, 'publisher', $publisherName);

        // ── DATES ─────────────────────────────────────────────────────────────────
        $date = $this->normalizeDatestamp($source['updatedAt'] ?? null);
        if ($date !== '') {
            $this->appendDc($doc, $root, 'date', 'updatedAt: ' . substr($date, 0, 10));
        }

        $date = $this->normalizeDatestamp($source['createdAt'] ?? null);
        if ($date !== '') {
            $this->appendDc($doc, $root, 'date', 'createdAt: ' . substr($date, 0, 10));
            $this->appendDc($doc, $root, 'date', 'issued: ' . substr($date, 0, 10));
        }

        if (!empty($metadata['embargoDate'])) {
            $this->appendDc($doc, $root, 'date', 'available: ' . date('Y-m-d', strtotime($metadata['embargoDate'])));
        }

        $sampleDateType = $this->stringOrNull($metadata['sampleDateType'] ?? null);
        if ($sampleDateType === 'date' && !empty($metadata['sampleDate'])) {
            $sampleDates = is_array($metadata['sampleDate']) ? $metadata['sampleDate'] : [$metadata['sampleDate']];
            foreach ($sampleDates as $sampleDate) {
                if (empty($sampleDate)) continue;
                $this->appendDc($doc, $root, 'date', 'sampleDate: ' . date('Y-m-d', strtotime($sampleDate)));
            }
        }
        if ($sampleDateType === 'period' && !empty($metadata['samplePeriods'])) {
            $periods = is_array($metadata['samplePeriods']) ? $metadata['samplePeriods'] : [];
            foreach ($periods as $period) {
                if (!empty($period['start'])) {
                    $this->appendDc($doc, $root, 'date', 'samplePeriod start: ' . date('Y-m-d', strtotime($period['start'])));
                }
                if (!empty($period['end'])) {
                    $this->appendDc($doc, $root, 'date', 'samplePeriod end: ' . date('Y-m-d', strtotime($period['end'])));
                }
            }
        }

        // ── TYPE ──────────────────────────────────────────────────────────────────
        $this->appendDc($doc, $root, 'type', 'Dataset');

        // ── FORMAT (file extensions + sizes) ──────────────────────────────────────
        $docs = is_array($source['doc'] ?? null) ? $source['doc'] : [];
        $seenFormats = [];
        foreach ($docs as $file) {
            $ext = pathinfo($file['original'] ?? '', PATHINFO_EXTENSION);
            if ($ext !== '' && !in_array($ext, $seenFormats, true)) {
                $seenFormats[] = $ext;
                $this->appendDc($doc, $root, 'format', $ext);
            }
        }
        foreach ($this->collectFileSizes($docs) as $size) {
            $this->appendDc($doc, $root, 'format', 'size: ' . $size);
        }

        // ── LANGUAGE ──────────────────────────────────────────────────────────────
        $language = $this->stringOrNull($this->toISO639($metadata['language'] ?? null));
        if ($language !== null) {
            $this->appendDc($doc, $root, 'language', $language);
        }

        // ── RIGHTS (access rights + license) ──────────────────────────────────────
        $accessRights = $this->mapAccessRights($source['accessType'] ?? 'open');
        $this->appendDc($doc, $root, 'rights', $accessRights['label'] . ' ' . $accessRights['uri']);
        if (!empty($metadata['license'])) {
            foreach ($this->getLicenseInfo($metadata['license']) as $licence) {
                $this->appendDc($doc, $root, 'rights', $licence['name'] . ' ' . $licence['uri']);
            }
        }

        // ── RELATION (citations, linked publications, igsn, swhid, RAiD, pidinst, versions) ──
        foreach ($this->collectRelatedIdentifiers($metadata) as $rel) {
            $relationStr = strtolower($rel['type']) . ':' . $rel['value'];
            if ($rel['type'] === 'DOI' && $rel['relation'] === 'IsCitedBy') {
                // keep the legacy rendering (doi:xxx (by: author) [title])
                if (!empty($rel['author'])) {
                    $relationStr .= ' (by: ' . $rel['author'] . ')';
                }
                if (!empty($rel['title'])) {
                    $relationStr .= ' [' . $rel['title'] . ']';
                }
            } elseif (!in_array($rel['type'], ['IGSN'], true)) {
                $relationStr .= ' (' . $rel['relation'] . ')';
            }
            $this->appendDc($doc, $root, 'relation', $relationStr);
        }

        // ── SOURCE (grantid + fundings) ───────────────────────────────────────────
        if (!empty($metadata['grantid'])) {
            $this->appendDc($doc, $root, 'source', 'grantid: ' . (string) $metadata['grantid']);
        }
        $fundings = is_array($metadata['fundings'] ?? null) ? $metadata['fundings'] : [];
        foreach ($fundings as $fund) {
            [$funderName, $funderRor] = $this->resolveFunder($fund);
            $this->appendDc($doc, $root, 'source', 'funder: ' . $funderName . ($funderRor !== null ? ' (' . $funderRor . ')' : ''));
        }

        $dublinCore = $doc->saveXML();
        if (!is_string($dublinCore) || $dublinCore === '') {
            throw new \RuntimeException('Failed to generate Dublin Core XML from Elasticsearch source');
        }

        return $dublinCore;
    }

    /**
     * Generate OAI DataCite XML payload from one Elasticsearch source document.
     */
    private function fetchDatacite(array $source): string
    {
        $metadata = is_array($source['metadata'] ?? null) ? $source['metadata'] : [];

        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = false;

        $dc      = 'http://datacite.org/schema/kernel-4';
        $oai     = 'http://schema.datacite.org/oai/oai-1.0/';
        $xsi     = 'http://www.w3.org/2001/XMLSchema-instance';
        $xmlNs   = 'http://www.w3.org/XML/1998/namespace';
        $xmlnsNs = 'http://www.w3.org/2000/xmlns/';

        // ── HELPERS ────────────────────────────────────────────────────────────
        // Strip characters that are illegal in XML 1.0
        $clean = static fn (string $v): string => preg_replace(
            '/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u',
            '',
            $v
        ) ?? '';

        // Create a DataCite element with a real text node (no entity/escaping pitfalls),
        // optional attributes, optional xml:lang, optionally appended to a parent.
        $el = function (
            string $name,
            ?string $value = null,
            array $attrs = [],
            ?string $lang = null,
            ?\DOMElement $parent = null
        ) use ($doc, $dc, $xmlNs, $clean): \DOMElement {
            $node = $doc->createElementNS($dc, $name);
            if ($value !== null) {
                $node->appendChild($doc->createTextNode($clean($value)));
            }
            foreach ($attrs as $k => $v) {
                if ($v !== null && $v !== '') {
                    $node->setAttribute($k, $clean((string) $v));
                }
            }
            if ($lang !== null && $lang !== '') {
                $node->setAttributeNS($xmlNs, 'xml:lang', $lang);
            }
            $parent?->appendChild($node);

            return $node;
        };

        // Scalar or array -> list of non-empty trimmed strings
        $strings = static fn (mixed $v): array => array_values(array_filter(
            array_map(
                static fn ($x) => is_scalar($x) ? trim((string) $x) : '',
                is_array($v) ? $v : [$v]
            ),
            static fn (string $x): bool => $x !== ''
        ));

        // Any date-like value -> 'Y-m-d' or null (never 1970-01-01, never "now")
        $ymd = static function (mixed $v): ?string {
            if ($v instanceof \DateTimeInterface) {
                return $v->format('Y-m-d');
            }
            if (!is_string($v) || trim($v) === '') {
                return null;
            }
            $ts = strtotime($v);

            return $ts === false ? null : gmdate('Y-m-d', $ts);
        };

        // Bare DOI: strips https://doi.org/, http://dx.doi.org/, doi:
        $normDoi = static function (mixed $v): ?string {
            if (!is_string($v)) {
                return null;
            }
            $v = trim(preg_replace('~^(?:https?://(?:dx\.)?doi\.org/|doi:\s*)~i', '', trim($v)) ?? '');

            return $v !== '' ? $v : null;
        };

        // ROR must be the full URL
        $normRor = static function (mixed $v): ?string {
            if (!is_string($v) || trim($v) === '') {
                return null;
            }
            $v = trim($v);

            return str_starts_with($v, 'http') ? $v : 'https://ror.org/' . ltrim($v, '/');
        };

        // Resolve an organisation key (DB id or plain name) -> name + ROR, never throws
        $resolveOrg = function (mixed $key) use ($normRor): array {
            $name = null;
            $ror = null;
            if (is_numeric($key)) {
                $id = (int) $key;
                try {
                    $name = $this->findAffiliationName($id, $this->entityManager);
                } catch (\RuntimeException) {
                    // unknown entity
                }
                if ($name !== null && $name !== '') {
                    try {
                        $ror = $normRor($this->findRor($id, $this->entityManager));
                    } catch (\RuntimeException) {
                        // no ROR
                    }
                }
            } elseif (is_string($key) && trim($key) !== '') {
                $name = trim($key);
            }

            return ['name' => ($name !== null && $name !== '') ? $name : null, 'ror' => $ror];
        };

        // Fill a creator/contributor node (name, given/family, ORCID, affiliation)
        $fillPerson = function (\DOMElement $node, string $nameTag, array $p) use ($el, $resolveOrg): void {
            $given  = trim((string) ($p['firstname'] ?? ''));
            $family = trim((string) ($p['lastname'] ?? ''));

            $el($nameTag, trim($family . ', ' . $given, ', '), ['nameType' => 'Personal'], null, $node);
            if ($given !== '') {
                $el('givenName', $given, [], null, $node);
            }
            if ($family !== '') {
                $el('familyName', $family, [], null, $node);
            }

            $orcid = trim((string) ($p['orcid'] ?? ''));
            if ($orcid !== '') {
                $orcid = preg_replace('~^https?://orcid\.org/~i', '', $orcid) ?? $orcid;
                $el('nameIdentifier', 'https://orcid.org/' . $orcid, [
                    'nameIdentifierScheme' => 'ORCID',
                    'schemeURI'            => 'https://orcid.org/',
                ], null, $node);
            }

            if (!empty($p['institution'])) {
                $org = $resolveOrg($p['institution']);
                if ($org['name'] !== null) {
                    $el('affiliation', $org['name'], $org['ror'] !== null ? [
                        'affiliationIdentifier'       => $org['ror'],
                        'affiliationIdentifierScheme' => 'ROR',
                        'schemeURI'                   => 'https://ror.org/',
                    ] : [], null, $node);
                }
            }
        };

        // ── OAI-DATACITE ENVELOPE ──────────────────────────────────────────────
        // Same shape as DataCite/Zenodo: schemaVersion, datacentreSymbol, payload.
        $root = $doc->createElementNS($oai, 'oai_datacite');
        $root->setAttributeNS($xmlnsNs, 'xmlns:xsi', $xsi);
        $root->setAttributeNS($xsi, 'xsi:schemaLocation', $oai . ' http://schema.datacite.org/oai/oai-1.0/oai.xsd');
        $doc->appendChild($root);

        $root->appendChild($doc->createElementNS($oai, 'schemaVersion', $dc));
        $root->appendChild($doc->createElementNS($oai, 'datacentreSymbol', (string) $this->repositoryId));

        $payload = $doc->createElementNS($oai, 'payload');
        $root->appendChild($payload);

        // ── DATACITE RESOURCE ──────────────────────────────────────────────────
        $resource = $doc->createElementNS($dc, 'resource');
        $resource->setAttributeNS($xsi, 'xsi:schemaLocation', $dc . ' http://schema.datacite.org/meta/kernel-4.7/metadata.xsd');
        $payload->appendChild($resource);

        // ── PRE-COMPUTED VALUES ────────────────────────────────────────────────
        $lang = $this->stringOrNull($this->toISO639($metadata['language'] ?? null));

        $createdDt = $this->parseDate($source['createdAt'] ?? null);
        $updatedDt = $this->parseDate($source['updatedAt'] ?? null);
        $utc = new \DateTimeZone('UTC');
        $created = $createdDt instanceof \DateTimeImmutable ? $createdDt->setTimezone($utc)->format('Y-m-d') : null;
        $updated = $updatedDt instanceof \DateTimeImmutable ? $updatedDt->setTimezone($utc)->format('Y-m-d') : null;

        $embargo = $ymd($metadata['embargoDate'] ?? null);
        $isEmbargoed = $embargo !== null && $embargo > gmdate('Y-m-d');

        $doi = $normDoi($source['doi'] ?? null);
        $landing = $this->stringOrNull($source['url'] ?? $source['landingPage'] ?? null);

        // ── IDENTIFIER ─────────────────────────────────────────────────────────
        if ($doi !== null) {
            $el('identifier', $doi, ['identifierType' => 'DOI'], null, $resource);
        } elseif ($landing !== null) {
            $el('identifier', $landing, ['identifierType' => 'URL'], null, $resource);
        } else {
            // Last resort: provide a landing page URL in the index to avoid this branch
            $el('identifier', 'oai:' . $this->repositoryId . ':' . (string) ($source['id'] ?? 'unknown'), ['identifierType' => 'OAI'], null, $resource);
        }

        // ── CREATORS ───────────────────────────────────────────────────────────
        $creatorsNode = $el('creators', null, [], null, $resource);
        $authors = is_array($metadata['auteur'] ?? null) ? $metadata['auteur'] : [];
        $creatorCount = 0;
        foreach ($authors as $author) {
            if (!is_array($author)) {
                continue;
            }
            if (trim((string) ($author['firstname'] ?? '') . (string) ($author['lastname'] ?? '')) === '') {
                continue;
            }
            $creatorNode = $el('creator', null, [], null, $creatorsNode);
            $fillPerson($creatorNode, 'creatorName', $author);
            $creatorCount++;
        }
        if ($creatorCount === 0) {
            $creatorNode = $el('creator', null, [], null, $creatorsNode);
            $el('creatorName', '(:unav)', [], null, $creatorNode); // DataCite convention for "unknown"
        }

        // ── TITLES ─────────────────────────────────────────────────────────────
        $titlesNode = $el('titles', null, [], null, $resource);
        $el('title', $this->stringOrNull($metadata['title'] ?? null) ?? 'Untitled dataset', [], $lang, $titlesNode);
        $subtitle = $this->stringOrNull($metadata['subtitle'] ?? null);
        if ($subtitle !== null) {
            $el('title', $subtitle, ['titleType' => 'Subtitle'], $lang, $titlesNode);
        }

        // ── PUBLISHER ──────────────────────────────────────────────────────────
        $pub = $resolveOrg($metadata['publisher'] ?? null);
        $el('publisher', $pub['name'] ?? (string) $this->repositoryId, $pub['ror'] !== null ? [
            'publisherIdentifier'       => $pub['ror'],
            'publisherIdentifierScheme' => 'ROR',
            'schemeURI'                 => 'https://ror.org/',
        ] : [], $lang, $resource);

        // ── PUBLICATION YEAR ───────────────────────────────────────────────────
        $year = $created !== null ? substr($created, 0, 4) : '';
        if ($year === '' || !ctype_digit($year)) {
            $year = gmdate('Y'); // DataCite requires a value
        }
        $el('publicationYear', $year, [], null, $resource);

        // ── RESOURCE TYPE ──────────────────────────────────────────────────────
        $el('resourceType', 'Dataset', ['resourceTypeGeneral' => 'Dataset'], null, $resource);

        // ── SUBJECTS ───────────────────────────────────────────────────────────
        $categories  = $strings($source['category'] ?? []);
        $keywords    = $strings($metadata['keywords'] ?? []);
        $sampleTypes = $strings($metadata['sampleType'] ?? []);
        $earthPortalKeywords = $strings($metadata['earthPortalKeywords'] ?? []);

        if ($categories !== [] || $keywords !== [] || $sampleTypes !== []) {
            $subjectsNode = $el('subjects', null, [], null, $resource);
            foreach ($categories as $category) {
                $el('subject', $category, [], 'en', $subjectsNode);
            }
            foreach ($keywords as $keyword) {
                $attrs = in_array($keyword, $earthPortalKeywords, true)
                    ? ['subjectScheme' => 'EarthPortal', 'schemeURI' => 'https://earthportal.eu/']
                    : [];
                $el('subject', $keyword, $attrs, $lang, $subjectsNode);
            }
            foreach ($sampleTypes as $sampleType) {
                $el('subject', $sampleType, ['subjectScheme' => 'sampleType'], $lang, $subjectsNode);
            }
        }

        // ── CONTRIBUTORS ───────────────────────────────────────────────────────
        $namedContributors = array_filter(
            is_array($metadata['contributors'] ?? null) ? $metadata['contributors'] : [],
            static fn ($person) => is_array($person)
                && trim(($person['firstname'] ?? '') . ' ' . ($person['lastname'] ?? '')) !== ''
                && !empty($person['type'])
        );
        if ($namedContributors !== []) {
            $contributorsNode = $el('contributors', null, [], null, $resource);
            foreach ($namedContributors as $person) {
                foreach ((array) $person['type'] as $t) {
                    $contributorNode = $el('contributor', null, [
                        'contributorType' => match ($t) {
                            'Operator' => 'DataCollector',
                            'Analyst'  => 'DataCurator',
                            'Referent' => 'ContactPerson',
                            default    => 'Other',
                        },
                    ], null, $contributorsNode);
                    $fillPerson($contributorNode, 'contributorName', $person);
                }
            }
        }

        // ── DATES ──────────────────────────────────────────────────────────────
        $datesNode = $doc->createElementNS($dc, 'dates');

        $sampleDateType = $this->stringOrNull($metadata['sampleDateType'] ?? null);
        if ($sampleDateType === 'date' && !empty($metadata['sampleDate'])) {
            $sampleDates = is_array($metadata['sampleDate']) ? $metadata['sampleDate'] : [$metadata['sampleDate']];
            foreach ($sampleDates as $sampleDate) {
                $d = $ymd($sampleDate);
                if ($d !== null) {
                    $el('date', $d, ['dateType' => 'Collected'], null, $datesNode);
                }
            }
        }
        if ($sampleDateType === 'period' && !empty($metadata['samplePeriods']) && is_array($metadata['samplePeriods'])) {
            foreach ($metadata['samplePeriods'] as $period) {
                if (!is_array($period)) {
                    continue;
                }
                $start = $ymd($period['start'] ?? null);
                $end   = $ymd($period['end'] ?? null);
                if ($start !== null && $end !== null) {
                    $el('date', $start . '/' . $end, ['dateType' => 'Collected'], null, $datesNode);
                } elseif ($start !== null) {
                    $el('date', $start, ['dateType' => 'Collected', 'dateInformation' => 'sampling start'], null, $datesNode);
                } elseif ($end !== null) {
                    $el('date', $end, ['dateType' => 'Collected', 'dateInformation' => 'sampling end'], null, $datesNode);
                }
            }
        }

        if ($created !== null) {
            $el('date', $created, ['dateType' => 'Created'], null, $datesNode);
            $el('date', $created, ['dateType' => 'Issued'], null, $datesNode);
        }
        if ($updated !== null) {
            $el('date', $updated, ['dateType' => 'Updated'], null, $datesNode);
        }
        if ($embargo !== null) {
            $el('date', $embargo, ['dateType' => 'Available'], null, $datesNode);
        }
        if ($datesNode->childNodes->length > 0) {
            $resource->appendChild($datesNode);
        }

        // ── LANGUAGE ───────────────────────────────────────────────────────────
        $isoLang = $this->stringOrNull($this->toISO639($metadata['language'] ?? null));
        if ($isoLang !== null) {
            $el('language', $isoLang, [], null, $resource);
        }

        // ── RELATED IDENTIFIERS ────────────────────────────────────────────────
        $relatedIdsNode = $doc->createElementNS($dc, 'relatedIdentifiers');
        $addRelated = function (string $value, string $idType, string $relationType, ?string $general = null) use ($el, $relatedIdsNode): void {
            $el('relatedIdentifier', $value, [
                'relatedIdentifierType' => $idType,
                'relationType'          => $relationType,
                'resourceTypeGeneral'   => $general,
            ], null, $relatedIdsNode);
        };

        // Papers linked to this dataset (citationDoi may be string or {doi: ...}; plus linkedPublications)
        $citationDois = $metadata['citationDoi'] ?? [];
        if (!is_array($citationDois) || isset($citationDois['doi'])) {
            $citationDois = [$citationDois];
        }
        $paperDois = [];
        foreach ($citationDois as $item) {
            $paperDois[] = is_array($item) ? ($item['doi'] ?? null) : $item;
        }
        foreach ((array) ($metadata['linkedPublications'] ?? []) as $publication) {
            if (is_array($publication)) {
                $paperDois[] = $publication['doi'] ?? null;
            }
        }
        $paperDois = array_values(array_unique(array_filter(array_map($normDoi, $paperDois))));
        foreach ($paperDois as $paperDoi) {
            // "this dataset supplements that publication" is what OpenAIRE uses to link data <-> papers
            $addRelated($paperDoi, 'DOI', 'IsSupplementTo', 'Text');
        }

        if (!empty($metadata['igsn'])) {
            $addRelated((string) $metadata['igsn'], 'IGSN', 'IsIdenticalTo');
        }
        if (!empty($metadata['swhid'])) {          // DataCite 4.6+
            $addRelated((string) $metadata['swhid'], 'SWHID', 'IsSupplementedBy');
        }
        if (!empty($metadata['RAiD'])) {           // DataCite 4.6+
            $addRelated((string) $metadata['RAiD'], 'RAiD', 'IsPartOf');
        }
        if (!empty($metadata['pidinst'])) {
            $pid = trim((string) $metadata['pidinst']);
            $pidType = str_starts_with($pid, 'http') ? 'URL'
                : (preg_match('#^10\.\d{4,9}/#', $pid) ? 'DOI' : 'Handle');
            $addRelated($pid, $pidType, 'Other', 'Instrument');
        }
        if ($relatedIdsNode->childNodes->length > 0) {
            $resource->appendChild($relatedIdsNode);
        }

        // ── FORMATS & SIZES ────────────────────────────────────────────────────
        $docs = is_array($source['doc'] ?? null) ? $source['doc'] : [];
        if ($docs !== []) {
            $mime = static function (string $ext): string {
                $ext = strtolower($ext);
                if (class_exists(\Symfony\Component\Mime\MimeTypes::class)) {
                    $types = \Symfony\Component\Mime\MimeTypes::getDefault()->getMimeTypes($ext);
                    if ($types !== []) {
                        return $types[0];
                    }
                }

                return $ext;
            };
            $units = ['B', 'KB', 'MB', 'GB', 'TB'];
            $formatsNode = $doc->createElementNS($dc, 'formats');
            $sizesNode   = $doc->createElementNS($dc, 'sizes');
            $seen = [];

            foreach ($docs as $file) {
                if (!is_array($file)) {
                    continue;
                }
                $ext = pathinfo((string) ($file['original'] ?? ''), PATHINFO_EXTENSION);
                if ($ext !== '') {
                    $format = $mime($ext);
                    if (!isset($seen[$format])) {
                        $seen[$format] = true;
                        $el('format', $format, [], null, $formatsNode);
                    }
                }
                if (isset($file['size']) && is_numeric($file['size']) && (float) $file['size'] > 0) {
                    $size = (float) $file['size'];
                    $i = 0;
                    while ($size >= 1024 && $i < count($units) - 1) {
                        $size /= 1024;
                        $i++;
                    }
                    $el('size', round($size, 2) . ' ' . $units[$i], [], null, $sizesNode);
                }
            }
            if ($formatsNode->childNodes->length > 0) {
                $resource->appendChild($formatsNode);
            }
            if ($sizesNode->childNodes->length > 0) {
                $resource->appendChild($sizesNode);
            }
        }

        // ── VERSION ────────────────────────────────────────────────────────────
        $version = $this->stringOrNull($source['version'] ?? null);
        if ($version !== null) {
            $el('version', ltrim($version, 'vV'), [], null, $resource);
        }

        // ── RIGHTS (COAR access right first: required by OpenAIRE) ─────────────
        $rightsListNode = $el('rightsList', null, [], null, $resource);
        // TODO: if you have restricted/closed datasets, map them to
        // info:eu-repo/semantics/restrictedAccess | closedAccess here.
        $el(
            'rights',
            $isEmbargoed ? 'Embargoed Access' : 'Open Access',
            ['rightsURI' => $isEmbargoed ? 'info:eu-repo/semantics/embargoedAccess' : 'info:eu-repo/semantics/openAccess'],
            null,
            $rightsListNode
        );
        foreach ($strings($metadata['license'] ?? []) as $licenseName) {
            $info = $this->getLicenseInfo($licenseName); // returns ONE license array, or [] if unknown
            if ($info !== []) {
                $el('rights', $info['name'], [
                    'rightsURI'              => $info['uri'],
                    'rightsIdentifier'       => $info['identifier'],
                    'rightsIdentifierScheme' => $info['rightsIdentifierScheme'],
                    'schemeURI'              => $info['schemeURI'],
                ], null, $rightsListNode);
            } else {
                $el('rights', $licenseName, [], null, $rightsListNode); // unknown license: keep the raw label
            }
        }

        // ── DESCRIPTIONS ───────────────────────────────────────────────────────
        $descriptionsNode = $doc->createElementNS($dc, 'descriptions');
        $addDescription = function (string $text, string $type) use ($el, $lang, $descriptionsNode): void {
            $el('description', $text, ['descriptionType' => $type], $lang, $descriptionsNode);
        };

        $description = $this->stringOrNull($metadata['description'] ?? null);
        if ($description !== null) {
            $addDescription($description, 'Abstract');
        }
        foreach ((array) ($metadata['methodologyKeywords'] ?? []) as $keyword) {
            if (!is_array($keyword) || empty($keyword)) {
                continue;
            }
            $addDescription('name: ' . ($keyword['keyword'] ?? '') . ' — description: ' . ($keyword['description'] ?? ''), 'Methods');
        }
        foreach ((array) ($metadata['methodologyAcronyms'] ?? []) as $acronym) {
            if (!is_array($acronym) || empty($acronym)) {
                continue;
            }
            $addDescription('acronym: ' . ($acronym['acronym'] ?? '') . ' — ' . ($acronym['description'] ?? ''), 'Other');
        }
        if (!empty($metadata['project']) && is_string($metadata['project'])) {
            $addDescription('project: ' . $metadata['project'], 'Other');
        }
        foreach (is_array($metadata['additionalFields'] ?? null) ? $metadata['additionalFields'] : [] as $field) {
            if (!is_array($field) || empty($field['name']) || empty($field['value'])) {
                continue;
            }
            $addDescription($field['name'] . ': ' . (is_scalar($field['value']) ? $field['value'] : json_encode($field['value'])), 'Other');
        }
        if ($descriptionsNode->childNodes->length > 0) {
            $resource->appendChild($descriptionsNode);
        }

        // ── GEO LOCATIONS ──────────────────────────────────────────────────────
        $geoLocationsNode = null;
        foreach (isset($metadata['samplingPoints']) ? (array) $metadata['samplingPoints'] : [] as $point) {
            if (!is_array($point)) {
                continue;
            }
            $system    = $point['coordinateSystem'] ?? null;
            $longitude = $point['longitude'] ?? '';
            $latitude  = $point['latitude'] ?? '';
            if (!is_numeric($longitude) || !is_numeric($latitude)) {
                continue;
            }

            if ($system === 'WGS84 Greenwich') {
                $lon = $longitude;
                $lat = $latitude;
            } else {
                $converted = $this->convertPointToWGS84((float) $latitude, (float) $longitude, $system);
                if (!$converted) {
                    continue;
                }
                $lon = $converted['longitude'];
                $lat = $converted['latitude'];
            }

            $geoLocationsNode ??= $el('geoLocations', null, [], null, $resource);
            $geoLocationNode = $el('geoLocation', null, [], null, $geoLocationsNode);
            if (!empty($point['name']) && is_string($point['name'])) {
                $el('geoLocationPlace', $point['name'], [], null, $geoLocationNode);
            }
            $geoPointNode = $el('geoLocationPoint', null, [], null, $geoLocationNode);
            $el('pointLongitude', (string) $lon, [], null, $geoPointNode);
            $el('pointLatitude', (string) $lat, [], null, $geoPointNode);
        }

        // ── FUNDING REFERENCES (+ award numbers) ───────────────────────────────
        $fundings = isset($metadata['fundings']) ? array_values((array) $metadata['fundings']) : [];
        $grantId  = $this->stringOrNull($metadata['grantid'] ?? null);
        $grantUsed = false;

        $fundingRefsNode = null;
        foreach ($fundings as $fund) {
            $key = is_array($fund) ? ($fund['id'] ?? $fund['name'] ?? null) : $fund;
            $funder = $resolveOrg($key);
            if ($funder['name'] === null) {
                continue;
            }

            $fundingRefsNode ??= $el('fundingReferences', null, [], null, $resource);
            $fundingRefNode = $el('fundingReference', null, [], null, $fundingRefsNode);
            $el('funderName', $funder['name'], [], null, $fundingRefNode);
            if ($funder['ror'] !== null) {
                $el('funderIdentifier', $funder['ror'], ['funderIdentifierType' => 'ROR'], null, $fundingRefNode);
            }

            // Award number: per-funder value if present, else the global grantid when there is a single funder
            $award = is_array($fund) ? $this->stringOrNull($fund['awardNumber'] ?? $fund['grantid'] ?? null) : null;
            if ($award === null && count($fundings) === 1) {
                $award = $grantId;
            }
            if ($award !== null) {
                // For EU grants OpenAIRE expects awardURI="info:eu-repo/grantAgreement/EC/H2020/<n>/..." — add via $fund['awardUri'] if you store it
                $awardUri = is_array($fund) ? $this->stringOrNull($fund['awardUri'] ?? null) : null;
                $el('awardNumber', $award, ['awardURI' => $awardUri], null, $fundingRefNode);
                $grantUsed = true;
            }
        }

        // ── ALTERNATE IDENTIFIERS ──────────────────────────────────────────────
        $altIds = [];
        if ($doi !== null && $landing !== null) {
            $altIds[] = [$landing, 'URL'];        // landing page next to the DOI
        }
        if ($grantId !== null && !$grantUsed) {
            $altIds[] = [$grantId, 'GRANTID'];    // no funding reference could carry it
        }
        if ($altIds !== []) {
            $altIdsNode = $el('alternateIdentifiers', null, [], null, $resource);
            foreach ($altIds as [$value, $type]) {
                $el('alternateIdentifier', $value, ['alternateIdentifierType' => $type], null, $altIdsNode);
            }
        }

        $result = $doc->saveXML();
        if (!is_string($result) || $result === '') {
            throw new \RuntimeException('Failed to generate OAI DataCite XML from Elasticsearch source');
        }

        return $result;
    }

    /**
     * Generate OpenAIRE XML payload from one Elasticsearch source document.
     */
    private function fetchOpenAire(array $source): string
    {
        $metadata = is_array($source['metadata'] ?? null) ? $source['metadata'] : [];
        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = false;

        $dc    = 'http://datacite.org/schema/kernel-4';
        $oa    = 'http://namespace.openaire.eu/schema/oaire/';
        $dcEl  = 'http://purl.org/dc/elements/1.1/';
        $xmlNs = 'http://www.w3.org/XML/1998/namespace';

        $root = $doc->createElementNS($oa, 'oaire:resource');
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:rdf', 'http://www.w3.org/1999/02/22-rdf-syntax-ns#');
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:xsi', 'http://www.w3.org/2001/XMLSchema-instance');
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:dc', $dcEl);
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:dcterms', 'http://purl.org/dc/terms/');
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:datacite', $dc);
        $root->setAttribute('xsi:schemaLocation', $oa . ' https://www.openaire.eu/schema/repo-lit/4.0/openaire.xsd');
        $doc->appendChild($root);

        // ── MANDATORY ──────────────────────────────────────────────────────────

        // Resource Identifier (M)
        $doi = isset($source['doi']) && is_string($source['doi']) ? trim($source['doi']) : '';
        $identifier = $doc->createElementNS(
            $dc,
            'datacite:identifier',
            htmlspecialchars($doi !== '' ? $doi : ('oai:' . $this->repositoryId . ':' . (string) ($source['id'] ?? 'unknown')))
        );
        $identifier->setAttribute('identifierType', $doi !== '' ? 'DOI' : 'URL');
        $root->appendChild($identifier);

        // Titles (M)
        $title = $this->stringOrNull($metadata['title'] ?? null) ?? $this->stringOrNull($source['title_text'] ?? null) ?? 'Untitled dataset';
        $lang = $this->stringOrNull($this->toISO639($metadata['language'] ?? null)) ?? 'en';
        $titlesNode = $doc->createElementNS($dc, 'datacite:titles');
        $titleNode = $doc->createElementNS($dc, 'datacite:title', htmlspecialchars($title));
        $titleNode->setAttributeNS($xmlNs, 'xml:lang', $lang);
        $titlesNode->appendChild($titleNode);
        $subtitle = $this->stringOrNull($metadata['subtitle'] ?? null) ?? $this->stringOrNull($source['subtitle_text'] ?? null);
        if ($subtitle !== null) {
            $subtitleNode = $doc->createElementNS($dc, 'datacite:title', htmlspecialchars($subtitle));
            $subtitleNode->setAttribute('titleType', 'Subtitle');
            $subtitleNode->setAttributeNS($xmlNs, 'xml:lang', $lang);
            $titlesNode->appendChild($subtitleNode);
        }
        $root->appendChild($titlesNode);

        // Creators (M)
        $creatorsNode = $doc->createElementNS($dc, 'datacite:creators');
        $authors = is_array($metadata['auteur'] ?? null) ? $metadata['auteur'] : [];
        if (!empty($authors)) {
            foreach ($authors as $author) {
                $creatorNode = $doc->createElementNS($dc, 'datacite:creator');
                $fullName = trim(($author['lastname'] ?? '') . ', ' . ($author['firstname'] ?? ''), ', ');
                $creatorNameNode = $doc->createElementNS($dc, 'datacite:creatorName', htmlspecialchars($fullName));
                $creatorNameNode->setAttribute('nameType', 'Personal');
                $creatorNode->appendChild($creatorNameNode);
                if (!empty($author['firstname'])) {
                    $creatorNode->appendChild($doc->createElementNS($dc, 'datacite:givenName', htmlspecialchars($author['firstname'])));
                }
                if (!empty($author['lastname'])) {
                    $creatorNode->appendChild($doc->createElementNS($dc, 'datacite:familyName', htmlspecialchars($author['lastname'])));
                }
                if (!empty($author['orcid'])) {
                    $nameIdentifier = $doc->createElementNS($dc, 'datacite:nameIdentifier', 'https://orcid.org/' . $author['orcid']);
                    $nameIdentifier->setAttribute('schemeURI', 'https://orcid.org/');
                    $nameIdentifier->setAttribute('nameIdentifierScheme', 'ORCID');
                    $creatorNode->appendChild($nameIdentifier);
                }
                if (!empty($author['institution'])) {
                    try {
                        $affiliationName = $this->findAffiliationName((int) $author['institution'], $this->entityManager);
                        $affiliationNode = $doc->createElementNS($dc, 'datacite:affiliation', htmlspecialchars($affiliationName));
                        try {
                            $ror = $this->findRor((int) $author['institution'], $this->entityManager);
                            if ($ror !== null) {
                                $affiliationNode->setAttribute('affiliationIdentifier', htmlspecialchars($ror));
                                $affiliationNode->setAttribute('schemeURI', 'https://ror.org/');
                                $affiliationNode->setAttribute('affiliationIdentifierScheme', 'ROR');
                            }
                        } catch (\RuntimeException) {
                            // ROR not found, affiliation name still added
                        }
                        $creatorNode->appendChild($affiliationNode);
                    } catch (\RuntimeException) {
                        // institution not found, skip affiliation
                    }
                }
                $creatorsNode->appendChild($creatorNode);
            }
        } else {
            $creatorNode = $doc->createElementNS($dc, 'datacite:creator');
            $creatorNode->appendChild($doc->createElementNS($dc, 'datacite:creatorName', 'Unknown creator'));
            $creatorsNode->appendChild($creatorNode);
        }
        $root->appendChild($creatorsNode);

        // Contributors (MA)
        $contributors = $this->namedContributors($metadata);
        if ($contributors !== []) {
            $contributorsNode = $doc->createElementNS($dc, 'datacite:contributors');
            foreach ($contributors as $person) {
                foreach ((array) $person['type'] as $role) {
                    $contributorNode = $doc->createElementNS($dc, 'datacite:contributor');
                    $contributorNode->setAttribute('contributorType', $this->mapContributorType((string) $role));
                    $name = trim(($person['lastname'] ?? '') . ', ' . ($person['firstname'] ?? ''), ', ');
                    $nameNode = $doc->createElementNS($dc, 'datacite:contributorName', htmlspecialchars($name));
                    $nameNode->setAttribute('nameType', 'Personal');
                    $contributorNode->appendChild($nameNode);
                    if (!empty($person['firstname'])) {
                        $contributorNode->appendChild($doc->createElementNS($dc, 'datacite:givenName', htmlspecialchars($person['firstname'])));
                    }
                    if (!empty($person['lastname'])) {
                        $contributorNode->appendChild($doc->createElementNS($dc, 'datacite:familyName', htmlspecialchars($person['lastname'])));
                    }
                    if (!empty($person['orcid'])) {
                        $nid = $doc->createElementNS($dc, 'datacite:nameIdentifier', 'https://orcid.org/' . $person['orcid']);
                        $nid->setAttribute('nameIdentifierScheme', 'ORCID');
                        $nid->setAttribute('schemeURI', 'https://orcid.org/');
                        $contributorNode->appendChild($nid);
                    }
                    if (!empty($person['institution'])) {
                        try {
                            $affName = $this->findAffiliationName((int) $person['institution'], $this->entityManager);
                            $affNode = $doc->createElementNS($dc, 'datacite:affiliation', htmlspecialchars($affName));
                            try {
                                $ror = $this->findRor((int) $person['institution'], $this->entityManager);
                                if ($ror !== null) {
                                    $affNode->setAttribute('affiliationIdentifier', htmlspecialchars($ror));
                                    $affNode->setAttribute('affiliationIdentifierScheme', 'ROR');
                                    $affNode->setAttribute('schemeURI', 'https://ror.org/');
                                }
                            } catch (\RuntimeException) {
                                // ROR not found
                            }
                            $contributorNode->appendChild($affNode);
                        } catch (\RuntimeException) {
                            // institution not found
                        }
                    }
                    $contributorsNode->appendChild($contributorNode);
                }
            }
            $root->appendChild($contributorsNode);
        }

        // Dates: Publication date (M) + embargo (MA) + all other DataCite dates
        $normalizedDate = $this->normalizeDatestamp($source['createdAt'] ?? null);
        if ($normalizedDate === '') {
            $normalizedDate = gmdate('Y-m-d');
        }
        $createdDay = substr($normalizedDate, 0, 10);
        $datesNode = $doc->createElementNS($dc, 'datacite:dates');
        $addDate = function (string $value, string $type, ?string $info = null) use ($doc, $dc, $datesNode): void {
            $n = $doc->createElementNS($dc, 'datacite:date', $value);
            $n->setAttribute('dateType', $type);
            if ($info !== null) {
                $n->setAttribute('dateInformation', $info);
            }
            $datesNode->appendChild($n);
        };

        $addDate($createdDay, 'Issued');
        $addDate($createdDay, 'Accepted');
        $addDate($createdDay, 'Created');

        $updatedAt = $this->normalizeDatestamp($source['updatedAt'] ?? null);
        if ($updatedAt !== '') {
            $addDate(substr($updatedAt, 0, 10), 'Updated');
        }
        // Embargo end date: only meaningful for embargoed resources in the OpenAIRE profile
        if (!empty($metadata['embargoDate'])) {
            $addDate(date('Y-m-d', strtotime($metadata['embargoDate'])), 'Available');
        }

        $sampleDateType = $this->stringOrNull($metadata['sampleDateType'] ?? null);
        if ($sampleDateType === 'date' && !empty($metadata['sampleDate'])) {
            $sampleDates = is_array($metadata['sampleDate']) ? $metadata['sampleDate'] : [$metadata['sampleDate']];
            foreach ($sampleDates as $sampleDate) {
                if (empty($sampleDate)) continue;
                $addDate(date('Y-m-d', strtotime($sampleDate)), 'Collected');
            }
        }
        if ($sampleDateType === 'period' && !empty($metadata['samplePeriods']) && is_array($metadata['samplePeriods'])) {
            foreach ($metadata['samplePeriods'] as $period) {
                if (!empty($period['start'])) {
                    $addDate(date('Y-m-d', strtotime($period['start'])), 'Collected', 'sampledate start');
                }
                if (!empty($period['end'])) {
                    $addDate(date('Y-m-d', strtotime($period['end'])), 'Collected', 'sampledate end');
                }
            }
        }
        $root->appendChild($datesNode);

        // Resource Type (M)
        $resourceTypeNode = $doc->createElementNS($oa, 'oaire:resourceType', 'dataset');
        $resourceTypeNode->setAttribute('resourceTypeGeneral', 'dataset');
        $resourceTypeNode->setAttribute('uri', 'http://purl.org/coar/resource_type/c_ddb1');
        $root->appendChild($resourceTypeNode);

        // Access Rights (M) — COAR access right vocabulary only; licences go in oaire:licenseCondition
        $accessRights = $this->mapAccessRights($source['accessType'] ?? 'open');
        $rightsListNode = $doc->createElementNS($dc, 'datacite:rightsList');
        $rights = $doc->createElementNS($dc, 'datacite:rights', htmlspecialchars($accessRights['label']));
        $rights->setAttribute('rightsURI', $accessRights['uri']);
        $rightsListNode->appendChild($rights);
        $root->appendChild($rightsListNode);

        // ── MANDATORY IF APPLICABLE ────────────────────────────────────────────

        // Publisher (MA)
        $publisherId = $this->stringOrNull($metadata['publisher'] ?? null);
        $publisherName = $this->repositoryId;
        if ($publisherId !== null && is_numeric($publisherId)) {
            try {
                $publisherName = $this->findAffiliationName((int) $publisherId, $this->entityManager);
            } catch (\RuntimeException) {
                // keep repositoryId
            }
        }
        $root->appendChild($doc->createElementNS($dcEl, 'dc:publisher', htmlspecialchars($publisherName)));

        // Language (MA)
        $language = $this->stringOrNull($this->toISO639($metadata['language'] ?? null));
        if ($language !== null) {
            $root->appendChild($doc->createElementNS($dcEl, 'dc:language', $language));
        }

        // Descriptions (MA)
        $description = $this->stringOrNull($metadata['description'] ?? null) ?? $this->stringOrNull($source['description_text'] ?? null);
        if ($description !== null) {
            $this->appendDc($doc, $root, 'description', 'description: ' . $description);
        }
        $sampleTypes = array_values(array_filter(array_map('strval', (array) ($metadata['sampleType'] ?? []))));
        foreach ((is_array($metadata['methodologyKeywords'] ?? null) ? $metadata['methodologyKeywords'] : []) as $keyword) {
            if (empty($keyword) || !is_array($keyword)) continue;
            $this->appendDc($doc, $root, 'description', 'methodology: ' . ($keyword['keyword'] ?? '') . ' — ' . ($keyword['description'] ?? ''));
        }
        foreach ((is_array($metadata['methodologyAcronyms'] ?? null) ? $metadata['methodologyAcronyms'] : []) as $acronym) {
            if (empty($acronym['acronym']) || empty($acronym['description'])) continue;
            $this->appendDc($doc, $root, 'description', 'acronym: ' . $acronym['acronym'] . ' — ' . $acronym['description']);
        }
        if (!empty($metadata['project']) && is_string($metadata['project'])) {
            $this->appendDc($doc, $root, 'description', 'project: ' . $metadata['project']);
        }
        foreach ((is_array($metadata['additionalFields'] ?? null) ? $metadata['additionalFields'] : []) as $field) {
            if (empty($field['name']) || empty($field['value'])) continue;
            $this->appendDc($doc, $root, 'description', $field['name'] . ': ' . $field['value']);
        }
        $versionRaw = $this->stringOrNull($source['version'] ?? null);
        if ($versionRaw !== null) {
            $this->appendDc($doc, $root, 'description', 'version: ' . ltrim($versionRaw, 'vV'));
        }

        // Subjects (MA): categories, keywords (EarthPortal scheme when verified), sample types
        $categories = array_filter(is_array($source['category'] ?? null) ? $source['category'] : []);
        $keywords = array_values(array_filter(array_map('strval', (array) ($metadata['keywords'] ?? []))));
        $earthPortalKeywords = is_array($metadata['earthPortalKeywords'] ?? null) ? $metadata['earthPortalKeywords'] : [];
        if ($categories !== [] || $keywords !== [] || $sampleTypes !== []) {
            $subjectsNode = $doc->createElementNS($dc, 'datacite:subjects');
            foreach ($categories as $category) {
                $n = $doc->createElementNS($dc, 'datacite:subject', htmlspecialchars((string) $category));
                $n->setAttributeNS($xmlNs, 'xml:lang', 'en');
                $subjectsNode->appendChild($n);
            }
            foreach ($keywords as $keyword) {
                $n = $doc->createElementNS($dc, 'datacite:subject', htmlspecialchars($keyword));
                $n->setAttributeNS($xmlNs, 'xml:lang', $lang);
                if (in_array($keyword, $earthPortalKeywords, true)) {
                    $n->setAttribute('subjectScheme', 'EarthPortal');
                    $n->setAttribute('schemeURI', 'https://earthportal.eu/');
                }
                $subjectsNode->appendChild($n);
            }
            foreach ($sampleTypes as $sampleType) {
                $n = $doc->createElementNS($dc, 'datacite:subject', htmlspecialchars($sampleType));
                $n->setAttributeNS($xmlNs, 'xml:lang', $lang);
                $n->setAttribute('subjectScheme', 'sampleType');
                $subjectsNode->appendChild($n);
            }
            $root->appendChild($subjectsNode);
        }

        // Funding References (MA) — oaire:fundingReference per the OpenAIRE v4 profile
        $fundings = is_array($metadata['fundings'] ?? null) ? $metadata['fundings'] : [];
        if (!empty($fundings)) {
            $fundingRefsNode = $doc->createElementNS($oa, 'oaire:fundingReferences');
            foreach ($fundings as $fund) {
                [$funderName, $funderRor] = $this->resolveFunder($fund);
                $fundingRefNode = $doc->createElementNS($oa, 'oaire:fundingReference');
                $fundingRefNode->appendChild($doc->createElementNS($oa, 'oaire:funderName', htmlspecialchars($funderName)));
                if ($funderRor !== null) {
                    $fid = $doc->createElementNS($oa, 'oaire:funderIdentifier', htmlspecialchars($funderRor));
                    $fid->setAttribute('funderIdentifierType', 'ROR');
                    $fundingRefNode->appendChild($fid);
                }
                $fundingRefsNode->appendChild($fundingRefNode);
            }
            $root->appendChild($fundingRefsNode);
        }

        // ── RECOMMENDED ────────────────────────────────────────────────────────

        // License Condition (R)
        if (!empty($metadata['license'])) {
            foreach ($this->getLicenseInfo($metadata['license']) as $licence) {
                $licenseNode = $doc->createElementNS($oa, 'oaire:licenseCondition', htmlspecialchars($licence['name']));
                $licenseNode->setAttribute('uri', $licence['uri']);
                $root->appendChild($licenseNode);
            }
        }

        // Version (R)
        $versionNode = $doc->createElementNS($oa, 'oaire:version', 'Version of Record');
        $versionNode->setAttribute('uri', 'http://purl.org/coar/version/c_970fb48d4fbd8a85');
        $root->appendChild($versionNode);

        // Alternate Identifier (R)
        if (!empty($metadata['grantid'])) {
            $altIdsNode = $doc->createElementNS($dc, 'datacite:alternateIdentifiers');
            $altIdNode = $doc->createElementNS($dc, 'datacite:alternateIdentifier', htmlspecialchars((string) $metadata['grantid']));
            $altIdNode->setAttribute('alternateIdentifierType', 'GRANTID');
            $altIdsNode->appendChild($altIdNode);
            $root->appendChild($altIdsNode);
        }

        // Related Identifiers (R)
        $related = $this->collectRelatedIdentifiers($metadata);
        if ($related !== []) {
            $relatedIdsNode = $doc->createElementNS($dc, 'datacite:relatedIdentifiers');
            foreach ($related as $rel) {
                $n = $doc->createElementNS($dc, 'datacite:relatedIdentifier', htmlspecialchars($rel['value']));
                $n->setAttribute('relatedIdentifierType', $rel['type']);
                $n->setAttribute('relationType', $rel['relation']);
                if ($rel['rtg'] !== null) {
                    $n->setAttribute('resourceTypeGeneral', $rel['rtg']);
                }
                $relatedIdsNode->appendChild($n);
            }
            $root->appendChild($relatedIdsNode);
        }

        // ── OPTIONAL ───────────────────────────────────────────────────────────

        // Geo Locations (O) — converted to WGS84
        $geoPoints = $this->resolveGeoPoints($metadata);
        if ($geoPoints !== []) {
            $geoLocationsNode = $doc->createElementNS($dc, 'datacite:geoLocations');
            foreach ($geoPoints as $p) {
                $geoLocationNode = $doc->createElementNS($dc, 'datacite:geoLocation');
                if ($p['name'] !== '') {
                    $geoLocationNode->appendChild($doc->createElementNS($dc, 'datacite:geoLocationPlace', htmlspecialchars($p['name'])));
                }
                $geoPointNode = $doc->createElementNS($dc, 'datacite:geoLocationPoint');
                $geoPointNode->appendChild($doc->createElementNS($dc, 'datacite:pointLongitude', $p['lon']));
                $geoPointNode->appendChild($doc->createElementNS($dc, 'datacite:pointLatitude', $p['lat']));
                $geoLocationNode->appendChild($geoPointNode);
                $geoLocationsNode->appendChild($geoLocationNode);
            }
            $root->appendChild($geoLocationsNode);
        }

        // Formats (R) and Sizes (O)
        $docs = is_array($source['doc'] ?? null) ? $source['doc'] : [];
        $seenFormats = [];
        foreach ($docs as $file) {
            $ext = pathinfo($file['original'] ?? '', PATHINFO_EXTENSION);
            if ($ext !== '' && !in_array($ext, $seenFormats, true)) {
                $seenFormats[] = $ext;
                $this->appendDc($doc, $root, 'format', $ext);
            }
        }
        // $sizes = $this->collectFileSizes($docs);
        // if ($sizes !== []) {
        //     $sizesNode = $doc->createElementNS($dc, 'datacite:sizes');
        //     foreach ($sizes as $size) {
        //         $sizesNode->appendChild($doc->createElementNS($dc, 'datacite:size', $size));
        //     }
        //     $root->appendChild($sizesNode);
        // }

        $openaire = $doc->saveXML();
        if (!is_string($openaire) || $openaire === '') {
            throw new \RuntimeException('Failed to generate OpenAIRE XML from Elasticsearch source');
        }

        return $openaire;
    }

    /**
     * Resolve an institution/affiliation id to a name; null when empty or not found.
     */
    private function resolveAffiliation(mixed $id): ?string
    {
        if ($id === null || $id === '' || $id === false) {
            return null;
        }
        if (!is_numeric($id)) {
            return (string) $id; // already a name
        }
        try {
            return $this->findAffiliationName((int) $id, $this->entityManager);
        } catch (\RuntimeException) {
            return null;
        }
    }

    /**
     * Generate a sanitized JSON array from one Elasticsearch source document, suitable for OAI-PMH output.
     */
    private function fetchJson(array $source): array
    {
        $copy = json_decode(json_encode($source), true) ?? [];

        // remove keys ending with "_text" and top-level null values
        $copy = array_filter(
            $copy,
            static fn ($value, $key) => !str_ends_with((string) $key, '_text') && $value !== null,
            ARRAY_FILTER_USE_BOTH
        );

        // remove elasticsearch fields
        unset(
            $copy['metadata_vector'],
            $copy['sampling_points_geo'],
            $copy['id'],
            $copy['sample_type'],
            $copy['sampleDate'],
            $copy['samplePeriods']
        );
        $copy['files'] = array_column(is_array($copy['doc'] ?? null) ? $copy['doc'] : [], 'original');
        unset($copy['doc']);

        // authors / contributors: drop private data, resolve institution id to a name
        $mapPerson = function (mixed $person) {
            if (!is_array($person)) {
                return $person;
            }
            unset($person['email']);
            if (array_key_exists('institution', $person)) {
                $person['institution'] = $this->resolveAffiliation($person['institution']);
            }
            return $person;
        };

        $final = [];

        foreach ($copy as $key => $value) {
            if ($key === 'createdAt' || $key === 'updatedAt') {
                $final[$key] = $this->normalizeDatestamp($value);
                continue;
            }
            if ($key === 'category') {
                $final['scientific domain'] = $value;
                continue;
            }
            if ($key === 'metadata' && is_array($value)) {
                $final['metadata'] = [];
                foreach ($value as $metaKey => $metaValue) {
                    switch ($metaKey) {
                        case 'metadata_vector':
                        case 'noMeasurement':
                        case 'category':
                            break; // dropped
                        case 'auteur':
                            $final['metadata']['author'] = is_array($metaValue) ? array_map($mapPerson, $metaValue) : $metaValue;
                            break;
                        case 'contributors':
                            $final['metadata']['contributors'] = is_array($metaValue) ? array_map($mapPerson, $metaValue) : $metaValue;
                            break;
                        case 'publisher':
                            $final['metadata']['publisher'] = $this->resolveAffiliation($metaValue) ?? $metaValue;
                            break;
                        case 'fundings':
                            $final['metadata']['fundings'] = array_map(
                                fn ($fund) => $this->resolveFunder($fund)[0],
                                is_array($metaValue) ? $metaValue : []
                            );
                            break;
                        default:
                            $final['metadata'][$metaKey] = $metaValue;
                    }
                }
                continue;
            }
            $final[$key] = $value;
        }

        return $final;
    }

    /**
     * Generate ISO 19139 XML payload from one Elasticsearch source document.
     */
    private function fetchIso19139(array $source): string
    {
        $metadata = is_array($source['metadata'] ?? null) ? $source['metadata'] : [];
        $doi  = isset($source['doi']) && is_string($source['doi']) ? trim($source['doi']) : '';
        $uuid = $this->generateUuid5($doi !== '' ? $doi : 'oai:' . $this->repositoryId . ':' . ($source['id'] ?? 'unknown'));
        $lang = $this->stringOrNull($this->toISO639($metadata['language'] ?? null)) ?? 'eng'; // ISO 19139 uses 3-letter codes
        $lang3 = $this->toISO639_2B($lang);

        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = false;

        $GMD = 'http://www.isotc211.org/2005/gmd';
        $GCO = 'http://www.isotc211.org/2005/gco';
        $XSI = 'http://www.w3.org/2001/XMLSchema-instance';

        $root = $doc->createElementNS($GMD, 'gmd:MD_Metadata');
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:gmd', $GMD);
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:gco', $GCO);
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:xsi', $XSI);
        $root->setAttribute('xsi:schemaLocation', 'http://www.isotc211.org/2005/gmd http://www.isotc211.org/2005/gmd/gmd.xsd');
        $doc->appendChild($root);

        // ── FILE IDENTIFIER (UUID) ─────────────────────────────────────────────
        $this->gmdCharString($doc, $root, $GMD, $GCO, 'gmd:fileIdentifier', $uuid);

        // ── LANGUAGE ──────────────────────────────────────────────────────────
        $langEl = $doc->createElementNS($GMD, 'gmd:language');
        $langCode = $doc->createElementNS($GMD, 'gmd:LanguageCode', $lang3);
        $langCode->setAttribute('codeList', 'http://www.loc.gov/standards/iso639-2/');
        $langCode->setAttribute('codeListValue', $lang3);
        $langEl->appendChild($langCode);
        $root->appendChild($langEl);

        // ── HIERARCHY LEVEL ───────────────────────────────────────────────────
        $hierarchyEl = $doc->createElementNS($GMD, 'gmd:hierarchyLevel');
        $scopeCode = $doc->createElementNS($GMD, 'gmd:MD_ScopeCode', 'dataset');
        $scopeCode->setAttribute('codeList', 'http://standards.iso.org/iso/19139/resources/gmxCodelists.xml#MD_ScopeCode');
        $scopeCode->setAttribute('codeListValue', 'dataset');
        $hierarchyEl->appendChild($scopeCode);
        $root->appendChild($hierarchyEl);

        // ── CONTACT (metadata contact) ────────────────────────────────────────
        // Publisher resolved here (mirrors DataCite <publisher>), used both as the
        // metadata contact organisation and re-used below in the citation as well.
        $publisherId = $this->stringOrNull($metadata['publisher'] ?? null);
        $publisherName = $this->repositoryId;
        $publisherRor = null;

        if ($publisherId !== null && is_numeric($publisherId)) {
            try {
                $publisherName = $this->findAffiliationName((int) $publisherId, $this->entityManager);
                try {
                    $publisherRor = $this->findRor((int) $publisherId, $this->entityManager);
                } catch (\RuntimeException) {
                    // ROR not found, publisher name still used
                }
            } catch (\RuntimeException) {
                $publisherName = $this->repositoryId;
            }
        }

        $contact = $doc->createElementNS($GMD, 'gmd:contact');
        $ciResp = $doc->createElementNS($GMD, 'gmd:CI_ResponsibleParty');
        $this->gmdCharString($doc, $ciResp, $GMD, $GCO, 'gmd:organisationName', $publisherName);
        if ($publisherRor !== null) {
            $contactIdEl = $doc->createElementNS($GMD, 'gmd:individualName');
            // ROR carried as an online resource identifier on the contact, since
            // CI_ResponsibleParty has no native identifier field in ISO 19139.
            $contactOnline = $doc->createElementNS($GMD, 'gmd:contactInfo');
            $ciContact = $doc->createElementNS($GMD, 'gmd:CI_Contact');
            $olEl = $doc->createElementNS($GMD, 'gmd:onlineResource');
            $ciOl = $doc->createElementNS($GMD, 'gmd:CI_OnlineResource');
            $linkEl = $doc->createElementNS($GMD, 'gmd:linkage');
            $linkEl->appendChild($doc->createElementNS($GMD, 'gmd:URL', htmlspecialchars($publisherRor)));
            $ciOl->appendChild($linkEl);
            $this->gmdCharString($doc, $ciOl, $GMD, $GCO, 'gmd:name', 'ROR');
            $olEl->appendChild($ciOl);
            $ciContact->appendChild($olEl);
            $contactOnline->appendChild($ciContact);
            $ciResp->appendChild($contactOnline);
        }
        $roleEl = $doc->createElementNS($GMD, 'gmd:role');
        $roleCode = $doc->createElementNS($GMD, 'gmd:CI_RoleCode', 'pointOfContact');
        $roleCode->setAttribute('codeList', 'http://standards.iso.org/iso/19139/resources/gmxCodelists.xml#CI_RoleCode');
        $roleCode->setAttribute('codeListValue', 'pointOfContact');
        $roleEl->appendChild($roleCode);
        $ciResp->appendChild($roleEl);
        $contact->appendChild($ciResp);
        $root->appendChild($contact);

        // ── DATE STAMP ────────────────────────────────────────────────────────
        $dateStamp = $doc->createElementNS($GMD, 'gmd:dateStamp');
        $dateStamp->appendChild($doc->createElementNS($GCO, 'gco:DateTime',
            $this->normalizeDatestamp($source['updatedAt'] ?? $source['createdAt'] ?? null)
        ));
        $root->appendChild($dateStamp);

        // ── IDENTIFICATION INFO ───────────────────────────────────────────────
        $idInfo = $doc->createElementNS($GMD, 'gmd:identificationInfo');
        $dataId = $doc->createElementNS($GMD, 'gmd:MD_DataIdentification');

        // Citation
        $citation = $doc->createElementNS($GMD, 'gmd:citation');
        $ciCitation = $doc->createElementNS($GMD, 'gmd:CI_Citation');

        $title = $this->stringOrNull($metadata['title'] ?? null) ?? 'Untitled dataset';
        $this->gmdCharString($doc, $ciCitation, $GMD, $GCO, 'gmd:title', $title);

        // Subtitle (DataCite: <title titleType="Subtitle">) — ISO 19139 has no
        // native subtitle field, so it's appended as an alternate title.
        $subtitle = $this->stringOrNull($metadata['subtitle'] ?? null);
        if ($subtitle !== null) {
            $this->gmdCharString($doc, $ciCitation, $GMD, $GCO, 'gmd:alternateTitle', $subtitle);
        }

        // Citation date(s) — Created / Updated / Available (embargo), mirroring
        // the <dates> block in DataCite (Accepted/Created/Updated/Available).
        $createdAt = $this->normalizeDatestamp($source['createdAt'] ?? null);
        if ($createdAt !== '') {
            $citDate = $doc->createElementNS($GMD, 'gmd:date');
            $ciDate = $doc->createElementNS($GMD, 'gmd:CI_Date');
            $ciDate->appendChild($this->gmdDateNode($doc, $GMD, $GCO, substr($createdAt, 0, 10)));
            $dateTypeEl = $doc->createElementNS($GMD, 'gmd:dateType');
            $dateTypeCode = $doc->createElementNS($GMD, 'gmd:CI_DateTypeCode', 'publication');
            $dateTypeCode->setAttribute('codeList', 'http://standards.iso.org/iso/19139/resources/gmxCodelists.xml#CI_DateTypeCode');
            $dateTypeCode->setAttribute('codeListValue', 'publication');
            $dateTypeEl->appendChild($dateTypeCode);
            $ciDate->appendChild($dateTypeEl);
            $citDate->appendChild($ciDate);
            $ciCitation->appendChild($citDate);

            $citDateCreated = $doc->createElementNS($GMD, 'gmd:date');
            $ciDateCreated = $doc->createElementNS($GMD, 'gmd:CI_Date');
            $ciDateCreated->appendChild($this->gmdDateNode($doc, $GMD, $GCO, substr($createdAt, 0, 10)));
            $dateTypeElC = $doc->createElementNS($GMD, 'gmd:dateType');
            $dateTypeCodeC = $doc->createElementNS($GMD, 'gmd:CI_DateTypeCode', 'creation');
            $dateTypeCodeC->setAttribute('codeList', 'http://standards.iso.org/iso/19139/resources/gmxCodelists.xml#CI_DateTypeCode');
            $dateTypeCodeC->setAttribute('codeListValue', 'creation');
            $dateTypeElC->appendChild($dateTypeCodeC);
            $ciDateCreated->appendChild($dateTypeElC);
            $citDateCreated->appendChild($ciDateCreated);
            $ciCitation->appendChild($citDateCreated);
        }

        $updatedAt = $this->normalizeDatestamp($source['updatedAt'] ?? null);
        if ($updatedAt !== '') {
            $citDateUpd = $doc->createElementNS($GMD, 'gmd:date');
            $ciDateUpd = $doc->createElementNS($GMD, 'gmd:CI_Date');
            $ciDateUpd->appendChild($this->gmdDateNode($doc, $GMD, $GCO, substr($updatedAt, 0, 10)));
            $dateTypeElU = $doc->createElementNS($GMD, 'gmd:dateType');
            $dateTypeCodeU = $doc->createElementNS($GMD, 'gmd:CI_DateTypeCode', 'revision');
            $dateTypeCodeU->setAttribute('codeList', 'http://standards.iso.org/iso/19139/resources/gmxCodelists.xml#CI_DateTypeCode');
            $dateTypeCodeU->setAttribute('codeListValue', 'revision');
            $dateTypeElU->appendChild($dateTypeCodeU);
            $ciDateUpd->appendChild($dateTypeElU);
            $citDateUpd->appendChild($ciDateUpd);
            $ciCitation->appendChild($citDateUpd);
        }

        // DOI as identifier in citation
        if ($doi !== '') {
            $citIdEl = $doc->createElementNS($GMD, 'gmd:identifier');
            $mdId = $doc->createElementNS($GMD, 'gmd:MD_Identifier');
            $this->gmdCharString($doc, $mdId, $GMD, $GCO, 'gmd:code', 'https://doi.org/' . $doi);
            $citIdEl->appendChild($mdId);
            $ciCitation->appendChild($citIdEl);
        }

        // Alternate identifiers — GRANTID (DataCite <alternateIdentifiers>)
        if (!empty($metadata['grantid'])) {
            $grantIdEl = $doc->createElementNS($GMD, 'gmd:identifier');
            $mdGrantId = $doc->createElementNS($GMD, 'gmd:MD_Identifier');
            $this->gmdCharString($doc, $mdGrantId, $GMD, $GCO, 'gmd:code', (string) $metadata['grantid']);
            $this->gmdCharString($doc, $mdGrantId, $GMD, $GCO, 'gmd:codeSpace', 'GRANTID');
            $grantIdEl->appendChild($mdGrantId);
            $ciCitation->appendChild($grantIdEl);
        }

        // Related identifiers — citationDoi / igsn (DataCite <relatedIdentifiers>)
        if (!empty($metadata['citationDoi'])) {
            $citationDois = is_array($metadata['citationDoi']) ? $metadata['citationDoi'] : [$metadata['citationDoi']];
            foreach ($citationDois as $citationDoi) {
                if (empty($citationDoi)) continue;
                $relIdEl = $doc->createElementNS($GMD, 'gmd:identifier');
                $mdRelId = $doc->createElementNS($GMD, 'gmd:MD_Identifier');
                $this->gmdCharString($doc, $mdRelId, $GMD, $GCO, 'gmd:code', (string) $citationDoi);
                $this->gmdCharString($doc, $mdRelId, $GMD, $GCO, 'gmd:codeSpace', 'IsCitedBy:DOI');
                $relIdEl->appendChild($mdRelId);
                $ciCitation->appendChild($relIdEl);
            }
        }
        if (!empty($metadata['igsn'])) {
            $igsnEl = $doc->createElementNS($GMD, 'gmd:identifier');
            $mdIgsn = $doc->createElementNS($GMD, 'gmd:MD_Identifier');
            $this->gmdCharString($doc, $mdIgsn, $GMD, $GCO, 'gmd:code', (string) $metadata['igsn']);
            $this->gmdCharString($doc, $mdIgsn, $GMD, $GCO, 'gmd:codeSpace', 'IsIdenticalTo:IGSN');
            $igsnEl->appendChild($mdIgsn);
            $ciCitation->appendChild($igsnEl);
        }

        // Creators / authors as citedResponsibleParty (DataCite <creators>),
        // including ORCID and institution affiliation with ROR where available.
        $authors = is_array($metadata['auteur'] ?? null) ? $metadata['auteur'] : [];
        if (!empty($authors)) {
            foreach ($authors as $author) {
                $citedRespEl = $doc->createElementNS($GMD, 'gmd:citedResponsibleParty');
                $ciRespCited = $doc->createElementNS($GMD, 'gmd:CI_ResponsibleParty');

                $fullName = trim(($author['firstname'] ?? '') . ' ' . ($author['lastname'] ?? ''));
                $this->gmdCharString($doc, $ciRespCited, $GMD, $GCO, 'gmd:individualName', $fullName);

                if (!empty($author['institution'])) {
                    try {
                        $affName = $this->findAffiliationName((int) $author['institution'], $this->entityManager);
                        $this->gmdCharString($doc, $ciRespCited, $GMD, $GCO, 'gmd:organisationName', $affName);
                    } catch (\RuntimeException) {
                        // institution not found, skip affiliation
                    }
                }

                if (!empty($author['orcid']) || !empty($author['institution'])) {
                    $contactInfoEl = $doc->createElementNS($GMD, 'gmd:contactInfo');
                    $ciContactAuth = $doc->createElementNS($GMD, 'gmd:CI_Contact');
                    $hasContactInfo = false;

                    if (!empty($author['orcid'])) {
                        $olEl = $doc->createElementNS($GMD, 'gmd:onlineResource');
                        $ciOl = $doc->createElementNS($GMD, 'gmd:CI_OnlineResource');
                        $linkEl = $doc->createElementNS($GMD, 'gmd:linkage');
                        $linkEl->appendChild($doc->createElementNS($GMD, 'gmd:URL', 'https://orcid.org/' . htmlspecialchars($author['orcid'])));
                        $ciOl->appendChild($linkEl);
                        $this->gmdCharString($doc, $ciOl, $GMD, $GCO, 'gmd:name', 'ORCID');
                        $olEl->appendChild($ciOl);
                        $ciContactAuth->appendChild($olEl);
                        $hasContactInfo = true;
                    }

                    if (!empty($author['institution'])) {
                        try {
                            $authRor = $this->findRor((int) $author['institution'], $this->entityManager);
                            if ($authRor !== null) {
                                $olRorEl = $doc->createElementNS($GMD, 'gmd:onlineResource');
                                $ciOlRor = $doc->createElementNS($GMD, 'gmd:CI_OnlineResource');
                                $linkRorEl = $doc->createElementNS($GMD, 'gmd:linkage');
                                $linkRorEl->appendChild($doc->createElementNS($GMD, 'gmd:URL', htmlspecialchars($authRor)));
                                $ciOlRor->appendChild($linkRorEl);
                                $this->gmdCharString($doc, $ciOlRor, $GMD, $GCO, 'gmd:name', 'ROR');
                                $olRorEl->appendChild($ciOlRor);
                                $ciContactAuth->appendChild($olRorEl);
                                $hasContactInfo = true;
                            }
                        } catch (\RuntimeException) {
                            // ROR not found, affiliation name already added above
                        }
                    }

                    if ($hasContactInfo) {
                        $contactInfoEl->appendChild($ciContactAuth);
                        $ciRespCited->appendChild($contactInfoEl);
                    }
                }

                $authRoleEl = $doc->createElementNS($GMD, 'gmd:role');
                $authRoleCode = $doc->createElementNS($GMD, 'gmd:CI_RoleCode', 'author');
                $authRoleCode->setAttribute('codeList', 'http://standards.iso.org/iso/19139/resources/gmxCodelists.xml#CI_RoleCode');
                $authRoleCode->setAttribute('codeListValue', 'author');
                $authRoleEl->appendChild($authRoleCode);
                $ciRespCited->appendChild($authRoleEl);

                $citedRespEl->appendChild($ciRespCited);
                $ciCitation->appendChild($citedRespEl);
            }
        }

        // Publisher as citedResponsibleParty (role: publisher)
        $pubRespEl = $doc->createElementNS($GMD, 'gmd:citedResponsibleParty');
        $ciRespPub = $doc->createElementNS($GMD, 'gmd:CI_ResponsibleParty');
        $this->gmdCharString($doc, $ciRespPub, $GMD, $GCO, 'gmd:organisationName', $publisherName);
        $pubRoleEl = $doc->createElementNS($GMD, 'gmd:role');
        $pubRoleCode = $doc->createElementNS($GMD, 'gmd:CI_RoleCode', 'publisher');
        $pubRoleCode->setAttribute('codeList', 'http://standards.iso.org/iso/19139/resources/gmxCodelists.xml#CI_RoleCode');
        $pubRoleCode->setAttribute('codeListValue', 'publisher');
        $pubRoleEl->appendChild($pubRoleCode);
        $ciRespPub->appendChild($pubRoleEl);
        $pubRespEl->appendChild($ciRespPub);
        $ciCitation->appendChild($pubRespEl);

        // Funding references (DataCite <fundingReferences>) carried as citation
        // responsible parties with role "funder".
        $fundings = isset($metadata['fundings']) ? (array) $metadata['fundings'] : [];
        foreach ($fundings as $fund) {
            $funderRespEl = $doc->createElementNS($GMD, 'gmd:citedResponsibleParty');
            $ciRespFunder = $doc->createElementNS($GMD, 'gmd:CI_ResponsibleParty');
            $funderName = is_array($fund) ? ($fund['name'] ?? (string) ($fund['id'] ?? $fund)) : (string) $fund;
            $this->gmdCharString($doc, $ciRespFunder, $GMD, $GCO, 'gmd:organisationName', htmlspecialchars($this->findAffiliationName($funderName, $this->entityManager)));
            $funderRoleEl = $doc->createElementNS($GMD, 'gmd:role');
            $funderRoleCode = $doc->createElementNS($GMD, 'gmd:CI_RoleCode', 'funder');
            $funderRoleCode->setAttribute('codeList', 'http://standards.iso.org/iso/19139/resources/gmxCodelists.xml#CI_RoleCode');
            $funderRoleCode->setAttribute('codeListValue', 'funder');
            $funderRoleEl->appendChild($funderRoleCode);
            $ciRespFunder->appendChild($funderRoleEl);
            $funderRespEl->appendChild($ciRespFunder);
            $ciCitation->appendChild($funderRespEl);
        }

        $citation->appendChild($ciCitation);
        $dataId->appendChild($citation);

        // Abstract
        $abstract = $this->stringOrNull($metadata['description'] ?? null) ?? 'No description available';
        $this->gmdCharString($doc, $dataId, $GMD, $GCO, 'gmd:abstract', $abstract);

        // Supplemental information — everything DataCite puts in <descriptions>
        // beyond the main Abstract: methodology keywords, sample types,
        // methodology acronyms, swhid/pidinst, additional fields.
        $supplementalParts = [];

        $methodologyKeywords = isset($metadata['methodologyKeywords']) ? (array) $metadata['methodologyKeywords'] : [];
        foreach ($methodologyKeywords as $keyword) {
            if (empty($keyword)) continue;
            $supplementalParts[] = 'name: ' . $keyword['keyword'] . ' — description: ' . $keyword['description'];
        }

        $sampleTypes = isset($metadata['sampleType']) ? (array) $metadata['sampleType'] : [];
        foreach ($sampleTypes as $sampleType) {
            if (empty($sampleType)) continue;
            $supplementalParts[] = 'sampleType: ' . $sampleType;
        }

        $methodologyAcronyms = isset($metadata['methodologyAcronyms']) ? (array) $metadata['methodologyAcronyms'] : [];
        foreach ($methodologyAcronyms as $acronym) {
            if (empty($acronym)) continue;
            $supplementalParts[] = 'acronym: ' . $acronym['acronym'] . ' — ' . $acronym['description'];
        }

        foreach (['swhid', 'pidinst'] as $field) {
            if (!empty($metadata[$field])) {
                $supplementalParts[] = $field . ': ' . $metadata[$field];
            }
        }

        $additionalFields = is_array($metadata['additionalFields'] ?? null) ? $metadata['additionalFields'] : [];
        foreach ($additionalFields as $field) {
            if (empty($field['name']) || empty($field['value'])) continue;
            $supplementalParts[] = $field['name'] . ': ' . $field['value'];
        }

        if (!empty($supplementalParts)) {
            $this->gmdCharString($doc, $dataId, $GMD, $GCO, 'gmd:supplementalInformation', htmlspecialchars(implode(' | ', $supplementalParts)));
        }

        // Authors as pointOfContact
        foreach ($authors as $author) {
            $pocEl = $doc->createElementNS($GMD, 'gmd:pointOfContact');
            $ciRespPoc = $doc->createElementNS($GMD, 'gmd:CI_ResponsibleParty');
            $fullName = trim(($author['firstname'] ?? '') . ' ' . ($author['lastname'] ?? ''));
            $this->gmdCharString($doc, $ciRespPoc, $GMD, $GCO, 'gmd:individualName', $fullName);
            if (!empty($author['institution'])) {
                try {
                    $affName = $this->findAffiliationName((int) $author['institution'], $this->entityManager);
                    $this->gmdCharString($doc, $ciRespPoc, $GMD, $GCO, 'gmd:organisationName', $affName);
                } catch (\RuntimeException) {}
            }
            $pocRoleEl = $doc->createElementNS($GMD, 'gmd:role');
            $pocRoleCode = $doc->createElementNS($GMD, 'gmd:CI_RoleCode', 'author');
            $pocRoleCode->setAttribute('codeList', 'http://standards.iso.org/iso/19139/resources/gmxCodelists.xml#CI_RoleCode');
            $pocRoleCode->setAttribute('codeListValue', 'author');
            $pocRoleEl->appendChild($pocRoleCode);
            $ciRespPoc->appendChild($pocRoleEl);
            $pocEl->appendChild($ciRespPoc);
            $dataId->appendChild($pocEl);
        }

        // Keywords (categories + metadata keywords — mirrors DataCite <subjects>)
        $allKeywords = array_filter(array_merge(
            is_array($source['category'] ?? null) ? $source['category'] : [],
            is_array($metadata['keywords'] ?? null) ? $metadata['keywords'] : []
        ));
        if (!empty($allKeywords)) {
            $kwEl = $doc->createElementNS($GMD, 'gmd:descriptiveKeywords');
            $mdKw = $doc->createElementNS($GMD, 'gmd:MD_Keywords');
            foreach ($allKeywords as $kw) {
                $this->gmdCharString($doc, $mdKw, $GMD, $GCO, 'gmd:keyword', (string) $kw);
            }
            $kwTypeEl = $doc->createElementNS($GMD, 'gmd:type');
            $kwTypeCode = $doc->createElementNS($GMD, 'gmd:MD_KeywordTypeCode', 'theme');
            $kwTypeCode->setAttribute('codeList', 'http://standards.iso.org/iso/19139/resources/gmxCodelists.xml#MD_KeywordTypeCode');
            $kwTypeCode->setAttribute('codeListValue', 'theme');
            $kwTypeEl->appendChild($kwTypeCode);
            $mdKw->appendChild($kwTypeEl);
            $kwEl->appendChild($mdKw);
            $dataId->appendChild($kwEl);
        }

        // Resource constraints — license / rights (DataCite <rightsList>)
        if (!empty($metadata['license'])) {
            $licences = $this->getLicenseInfo($metadata['license']);
            foreach ($licences as $licence) {
                $constraintsEl = $doc->createElementNS($GMD, 'gmd:resourceConstraints');
                $legalConstraints = $doc->createElementNS($GMD, 'gmd:MD_LegalConstraints');
                $this->gmdCharString($doc, $legalConstraints, $GMD, $GCO, 'gmd:otherConstraints', htmlspecialchars($licence['name'] . ' (' . $licence['uri'] . ')'));
                $constraintsEl->appendChild($legalConstraints);
                $dataId->appendChild($constraintsEl);
            }
        }

        // Language of dataset
        $dataLangEl = $doc->createElementNS($GMD, 'gmd:language');
        $dataLangCode = $doc->createElementNS($GMD, 'gmd:LanguageCode', $lang3);
        $dataLangCode->setAttribute('codeList', 'http://www.loc.gov/standards/iso639-2/');
        $dataLangCode->setAttribute('codeListValue', $lang3);
        $dataLangEl->appendChild($dataLangCode);
        $dataId->appendChild($dataLangEl);

        // ── EXTENT (geographic bounding box + temporal coverage) ───────────────
        $samplingPoints = is_array($metadata['samplingPoints'] ?? null) ? $metadata['samplingPoints'] : [];
        $hasBbox = false;
        if (!empty($samplingPoints)) {
            $lats = array_filter(array_column($samplingPoints, 'latitude'));
            $lons = array_filter(array_column($samplingPoints, 'longitude'));
            $hasBbox = !empty($lats) && !empty($lons);
        }
        else{
            $lats = [];
            $lons = [];
        }

        // Temporal extent from sampleDate / samplePeriods (DataCite Collected/Coverage dates)
        $sampleDateType = $this->stringOrNull($metadata['sampleDateType'] ?? null);
        $temporalDates = [];
        if ($sampleDateType === 'date' && !empty($metadata['sampleDate'])) {
            $sampleDates = is_array($metadata['sampleDate']) ? $metadata['sampleDate'] : [$metadata['sampleDate']];
            foreach ($sampleDates as $sampleDate) {
                if (empty($sampleDate)) continue;
                $temporalDates[] = date('Y-m-d', strtotime($sampleDate));
            }
        }
        $temporalPeriods = [];
        if ($sampleDateType === 'period' && !empty($metadata['samplePeriods'])) {
            $periods = is_array($metadata['samplePeriods']) ? $metadata['samplePeriods'] : [];
            foreach ($periods as $period) {
                $start = !empty($period['start']) ? date('Y-m-d', strtotime($period['start'])) : null;
                $end = !empty($period['end']) ? date('Y-m-d', strtotime($period['end'])) : null;
                if ($start !== null || $end !== null) {
                    $temporalPeriods[] = ['start' => $start, 'end' => $end];
                }
            }
        }

        if ($hasBbox || !empty($temporalDates) || !empty($temporalPeriods)) {
            $extentEl = $doc->createElementNS($GMD, 'gmd:extent');
            $exExtent = $doc->createElementNS($GMD, 'gmd:EX_Extent');

            if ($hasBbox) {
                $geoEl = $doc->createElementNS($GMD, 'gmd:geographicElement');
                $bbox = $doc->createElementNS($GMD, 'gmd:EX_GeographicBoundingBox');
                $this->gmdDecimal($doc, $bbox, $GMD, $GCO, 'gmd:westBoundLongitude', (string) min($lons));
                $this->gmdDecimal($doc, $bbox, $GMD, $GCO, 'gmd:eastBoundLongitude', (string) max($lons));
                $this->gmdDecimal($doc, $bbox, $GMD, $GCO, 'gmd:southBoundLatitude', (string) min($lats));
                $this->gmdDecimal($doc, $bbox, $GMD, $GCO, 'gmd:northBoundLatitude', (string) max($lats));
                $geoEl->appendChild($bbox);
                $exExtent->appendChild($geoEl);

                // Geographic place names (DataCite <geoLocationPlace>)
                foreach ($samplingPoints as $point) {
                    if (empty($point['name'])) continue;
                    $geoDescEl = $doc->createElementNS($GMD, 'gmd:geographicElement');
                    $geoDesc = $doc->createElementNS($GMD, 'gmd:EX_GeographicDescription');
                    $geoIdCode = $doc->createElementNS($GMD, 'gmd:geographicIdentifier');
                    $mdGeoId = $doc->createElementNS($GMD, 'gmd:MD_Identifier');
                    $this->gmdCharString($doc, $mdGeoId, $GMD, $GCO, 'gmd:code', htmlspecialchars($point['name']));
                    $geoIdCode->appendChild($mdGeoId);
                    $geoDesc->appendChild($geoIdCode);
                    $geoDescEl->appendChild($geoDesc);
                    $exExtent->appendChild($geoDescEl);
                }
            }

            foreach ($temporalDates as $tDate) {
                $tempEl = $doc->createElementNS($GMD, 'gmd:temporalElement');
                $exTemp = $doc->createElementNS($GMD, 'gmd:EX_TemporalExtent');
                $extentTimeEl = $doc->createElementNS($GMD, 'gmd:extent');
                $extentTimeEl->appendChild($doc->createElementNS($GCO, 'gco:Date', $tDate));
                $exTemp->appendChild($extentTimeEl);
                $tempEl->appendChild($exTemp);
                $exExtent->appendChild($tempEl);
            }

            foreach ($temporalPeriods as $period) {
                $tempEl = $doc->createElementNS($GMD, 'gmd:temporalElement');
                $exTemp = $doc->createElementNS($GMD, 'gmd:EX_TemporalExtent');
                $extentTimeEl = $doc->createElementNS($GMD, 'gmd:extent');
                $timePeriod = $doc->createElementNS('http://www.opengis.net/gml', 'gml:TimePeriod');
                if ($period['start'] !== null) {
                    $timePeriod->appendChild($doc->createElementNS('http://www.opengis.net/gml', 'gml:beginPosition', $period['start']));
                }
                if ($period['end'] !== null) {
                    $timePeriod->appendChild($doc->createElementNS('http://www.opengis.net/gml', 'gml:endPosition', $period['end']));
                }
                $extentTimeEl->appendChild($timePeriod);
                $exTemp->appendChild($extentTimeEl);
                $tempEl->appendChild($exTemp);
                $exExtent->appendChild($tempEl);
            }

            $extentEl->appendChild($exExtent);
            $dataId->appendChild($extentEl);
        }

        $idInfo->appendChild($dataId);
        $root->appendChild($idInfo);

        // ── DISTRIBUTION INFO (DOI link + formats + version) ──────────────────
        $docs = is_array($source['doc'] ?? null) ? $source['doc'] : [];
        $formats = [];
        foreach ($docs as $file) {
            $ext = pathinfo($file['original'] ?? '', PATHINFO_EXTENSION);
            if ($ext !== '' && !in_array($ext, $formats, true)) {
                $formats[] = $ext;
            }
        }

        $version = $this->stringOrNull($source['version'] ?? null);

        if ($doi !== '' || !empty($formats) || $version !== null) {
            $distInfo = $doc->createElementNS($GMD, 'gmd:distributionInfo');
            $mdDist = $doc->createElementNS($GMD, 'gmd:MD_Distribution');

            // Formats (DataCite <formats>)
            foreach ($formats as $ext) {
                $distFormatEl = $doc->createElementNS($GMD, 'gmd:distributionFormat');
                $mdFormat = $doc->createElementNS($GMD, 'gmd:MD_Format');
                $this->gmdCharString($doc, $mdFormat, $GMD, $GCO, 'gmd:name', $ext);
                // Version (DataCite <version>), attached to the format block since
                // MD_Format carries its own "version" element in ISO 19139.
                if ($version !== null) {
                    $versionClean = ltrim($version, 'vV');
                    $this->gmdCharString($doc, $mdFormat, $GMD, $GCO, 'gmd:version', $versionClean);
                }
                $distFormatEl->appendChild($mdFormat);
                $mdDist->appendChild($distFormatEl);
            }

            if ($doi !== '') {
                $transferOpt = $doc->createElementNS($GMD, 'gmd:transferOptions');
                $mdTransfer = $doc->createElementNS($GMD, 'gmd:MD_DigitalTransferOptions');
                $onlineEl = $doc->createElementNS($GMD, 'gmd:onLine');
                $ciOnline = $doc->createElementNS($GMD, 'gmd:CI_OnlineResource');
                $linkageEl = $doc->createElementNS($GMD, 'gmd:linkage');
                $urlEl = $doc->createElementNS($GMD, 'gmd:URL', 'https://doi.org/' . $doi);
                $linkageEl->appendChild($urlEl);
                $ciOnline->appendChild($linkageEl);
                $this->gmdCharString($doc, $ciOnline, $GMD, $GCO, 'gmd:protocol', 'WWW:LINK-1.0-http--link');
                $this->gmdCharString($doc, $ciOnline, $GMD, $GCO, 'gmd:name', $doi);
                $onlineEl->appendChild($ciOnline);
                $mdTransfer->appendChild($onlineEl);
                $transferOpt->appendChild($mdTransfer);
                $mdDist->appendChild($transferOpt);
            }

            $distInfo->appendChild($mdDist);
            $root->appendChild($distInfo);
        }

        $result = $doc->saveXML();
        if (!is_string($result) || $result === '') {
            throw new \RuntimeException('Failed to generate ISO 19139 XML');
        }

        return $result;
    }

    /**
     * Generate a UUID v5 string based on a DOI or other unique identifier.
     */
    private function generateUuid5(string $doi): string
    {
        // UUID v5 using DNS namespace + DOI
        $namespace = hex2bin('6ba7b8109dad11d180b400c04fd430c8'); // UUID v5 DNS namespace
        $hash = sha1($namespace . $doi);
        return sprintf(
            '%08s-%04s-5%03s-%04x-%12s',
            substr($hash, 0, 8),
            substr($hash, 8, 4),
            substr($hash, 13, 3),
            hexdec(substr($hash, 16, 4)) & 0x3fff | 0x8000,
            substr($hash, 20, 12)
        );
    }

    /**
     * Helper to create a gmd:CharacterString element with a given value and append it to a parent node.
     */
    private function gmdCharString(DOMDocument $doc, \DOMElement $parent, string $gmd, string $gco, string $tag, string $value): void
    {
        $el = $doc->createElementNS($gmd, $tag);
        $el->appendChild($doc->createElementNS($gco, 'gco:CharacterString', htmlspecialchars($value)));
        $parent->appendChild($el);
    }

    /**
     * Helper to create a gmd:Decimal element with a given value and append it to a parent node.
     */
    private function gmdDecimal(DOMDocument $doc, \DOMElement $parent, string $gmd, string $gco, string $tag, string $value): void
    {
        $el = $doc->createElementNS($gmd, $tag);
        $el->appendChild($doc->createElementNS($gco, 'gco:Decimal', $value));
        $parent->appendChild($el);
    }

    /**
     * Helper to create a gmd:Date element with a given value and append it to a parent node.
     */
    private function gmdDateNode(DOMDocument $doc, string $gmd, string $gco, string $value): \DOMElement
    {
        $el = $doc->createElementNS($gmd, 'gmd:date');
        $el->appendChild($doc->createElementNS($gco, 'gco:Date', $value));
        return $el;
    }

    /**
     * Convert ISO 639-1 language code to ISO 639-2/B code.
     */
    private function toISO639_2B(string $iso639_1): string
    {
        return match($iso639_1) {
            'fr' => 'fre',
            'de' => 'ger',
            'es' => 'spa',
            'zh' => 'chi',
            'ja' => 'jpn',
            'ru' => 'rus',
            'it' => 'ita',
            'pt' => 'por',
            'nl' => 'dut',
            default => 'eng',
        };
    }

    /**
     * Filter records using optional from/until boundaries.
     *
     * @param array<int, array{identifier:string,datasetId:string,datestamp:string,dublinCore:string,datacite:string,setSpecs:array<int,string>}> $records
     * @return array<int, array{identifier:string,datasetId:string,datestamp:string,dublinCore:string,datacite:string,setSpecs:array<int,string>}>
     */
    public function filterRecordsByDate(array $records, ?string $from, ?string $until): array
    {
        $fromDate = $this->parseDate($from);
        $untilDate = $this->parseDate($until);

        return array_values(array_filter($records, static function (array $record) use ($fromDate, $untilDate): bool {
            $recordDate = self::parseDateStatic($record['datestamp'] ?? null);

            if ($fromDate instanceof DateTimeImmutable && $recordDate instanceof DateTimeImmutable && $recordDate < $fromDate) {
                return false;
            }

            if ($untilDate instanceof DateTimeImmutable && $recordDate instanceof DateTimeImmutable && $recordDate > $untilDate) {
                return false;
            }

            return true;
        }));
    }

    /**
     * Find one record by DOI/OAI identifier or by numeric dataset id.
     *
     * @param array<int, array{identifier:string,datasetId:string,datestamp:string,dublinCore:string,datacite:string,setSpecs:array<int,string>}> $records
     */
    public function findRecord(array $records, string $identifier): ?array
    {
        $needle = trim($identifier);
        if ($needle === '') {
            return null;
        }

        foreach ($records as $record) {
             if (
                $record['identifier'] === $needle
                || $record['datasetId'] === $needle
                || ($record['uuid'] ?? '') === $needle
            ) {
                return $record;
            }
        }

        if (str_starts_with($needle, 'oai:')) {
            $parts = explode(':', $needle);
            $datasetId = (string) end($parts);
            foreach ($records as $record) {
                if ($record['datasetId'] === $datasetId) {
                    return $record;
                }
            }
        }

        return null;
    }

    /**
     * Normalize input date value to OAI UTC timestamp format.
     */
    private function normalizeDatestamp(mixed $value): ?string
    {
        $date = $this->parseDate($value);

        if (!$date instanceof DateTimeImmutable) {
            return null;
        }

        return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * Parse a date-like value into DateTimeImmutable in UTC.
     */
    private function parseDate(mixed $value): ?DateTimeImmutable
    {
        $utc = new \DateTimeZone('UTC');

        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value)->setTimezone($utc);
        }

        // Elasticsearch epoch_millis or epoch seconds
        if (is_int($value) || (is_string($value) && ctype_digit($value) && strlen($value) >= 9)) {
            $n = (int) $value;
            if ($n > 99999999999) { // milliseconds
                $n = intdiv($n, 1000);
            }
            return (new DateTimeImmutable('@' . $n))->setTimezone($utc);
        }

        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        $normalized = str_replace(' ', 'T', trim($value));
        $normalized = preg_replace('/Z$/i', '+00:00', $normalized);

        try {
            // 2nd argument only applies when the string has no timezone of its own
            return (new DateTimeImmutable($normalized, $utc))->setTimezone($utc);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Extract set specs attached to a source document.
     *
     * @return array<int, string>
     */
    private function extractSetSpecs(array $source): array
    {
        $setSpecs = ['openaire_data'];

        foreach ($this->extractCategories($source) as $category) {
            $setSpecs[] = 'category:' . $this->normalizeSetValue($category);
        }

        $keywords = $this->extractKeywords($source);
        if ($keywords === []) {
            $setSpecs[] = 'keyword:none';
        } else {
            foreach ($keywords as $keyword) {
                $setSpecs[] = 'keyword:' . $this->normalizeSetValue($keyword);
            }
        }

        $projects = $this->extractProjects($source);
        if ($projects === []) {
            $setSpecs[] = 'project:none';
        } else {
            foreach ($projects as $project) {
                $setSpecs[] = 'project:' . $this->normalizeSetValue($project);
            }
        }

        return array_values(array_unique($setSpecs));
    }

    /**
     * Extract category labels from source.
     *
     * @return array<int, string>
     */
    private function extractCategories(array $source): array
    {
        $categories = [];
        $raw = $source['category'] ?? ($source['metadata']['category'] ?? null);

        if (is_string($raw)) {
            $value = $this->stringOrNull($raw);
            if ($value !== null) {
                $categories[] = $value;
            }
        } elseif (is_array($raw)) {
            foreach ($raw as $entry) {
                $value = $this->stringOrNull($entry);
                if ($value !== null) {
                    $categories[] = $value;
                }
            }
        }

        return array_values(array_unique($categories));
    }

    /**
     * Extract keyword labels from source metadata.
     *
     * @return array<int, string>
     */
    private function extractKeywords(array $source): array
    {
        $keywords = [];
        $raw = $source['metadata']['keywords'] ?? null;

        if (is_string($raw)) {
            $value = $this->stringOrNull($raw);
            if ($value !== null) {
                $keywords[] = $value;
            }
        } elseif (is_array($raw)) {
            foreach ($raw as $entry) {
                $value = $this->stringOrNull($entry);
                if ($value !== null) {
                    $keywords[] = $value;
                }
            }
        }

        return array_values(array_unique($keywords));
    }

    /**
     * Extract project labels from source metadata.
     *
     * @param array<string, mixed> $source
     * @return array<int, string>
     */
    private function extractProjects(array $source): array
    {
        $projects = [];
        $raw = $source['metadata']['project'] ?? null;

        $value = $this->stringOrNull($raw);
        if ($value !== null) {
            $projects[] = $value;
        }

        return array_values(array_unique($projects));
    }

    /**
     * Normalize category/keyword value into OAI set-safe value.
     */
    private function normalizeSetValue(string $value): string
    {
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
        if (!is_string($ascii) || $ascii === '') {
            $ascii = $value;
        }

        $normalized = strtolower($ascii);
        $normalized = preg_replace('/[^a-z0-9]+/', '-', $normalized) ?? '';
        $normalized = trim($normalized, '-');

        return $normalized !== '' ? $normalized : 'unknown';
    }

    /**
     * Parse date-like value in static context for array_filter callback usage.
     */
    private static function parseDateStatic(mixed $value): ?DateTimeImmutable
    {
        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value)->setTimezone(new \DateTimeZone('UTC'));
        }

        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        $normalized = str_replace(' ', 'T', trim($value));
        $normalized = str_replace('Z', '+00:00', $normalized);

        try {
            return new DateTimeImmutable($normalized);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Append a dc:* node to the Dublin Core document.
     */
    private function appendDc(DOMDocument $doc, \DOMElement $root, string $name, string $value): void
    {
        $node = $doc->createElementNS('http://purl.org/dc/elements/1.1/', 'dc:' . $name, $value);
        $root->appendChild($node);
    }

    /**
     * Normalize any scalar to a non-empty string or null.
     */
    private function stringOrNull(mixed $value): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }

        $string = trim((string) $value);
        return $string !== '' ? $string : null;
    }

    /**
     * Extract creator display names from metadata auteur array.
     *
     * @return array<int, string>
     */
    private function extractCreators(array $metadata): array
    {
        $creators = [];
        $authors = $metadata['auteur'] ?? null;
        if (!is_array($authors)) {
            return $creators;
        }

        foreach ($authors as $author) {
            if (!is_array($author)) {
                continue;
            }

            $first = $this->stringOrNull($author['firstname'] ?? null);
            $last = $this->stringOrNull($author['lastname'] ?? null);
            $full = trim(($first ?? '') . ' ' . ($last ?? '') . (isset($author['orcid']) ? ' (orcid: ' . $author['orcid'] . ')' : ''));
            if ($full !== '') {
                $creators[] = $full;
            }
        }

        return array_values(array_unique($creators));
    }

    /**
     * Map access type string to COAR access rights label and URI.
     * 
     * @param string $accessType
     * @return array{label:string,uri:string}
     */
    private function mapAccessRights(string $accessType): array
    {
        return match(strtolower($accessType)) {
            'open'     => [
                'label' => 'open access',
                'uri'   => 'http://purl.org/coar/access_right/c_abf2'
            ],
            'embargo'  => [
                'label' => 'embargoed access',
                'uri'   => 'http://purl.org/coar/access_right/c_f1cf'
            ],
            'closed' => [
                'label' => 'metadata only access',
                'uri'   => 'http://purl.org/coar/access_right/c_16ec'
            ],
            default    => [
                'label' => 'restricted access',
                'uri'   => 'http://purl.org/coar/access_right/c_14cb'
            ],
        };
    }

    /**
     * Look up license metadata (name, identifier, URI, scheme) by license name.
     * Supports Creative Commons variants: Attribution, Commons, ShareAlike, Noncommercial, NoDerivatives.
     *
     * @param string $licenceName The license name possibly containing multiple keywords
     * @return array Array of matching license info arrays
     */
    private function getLicenseInfo(string $licenceName): array
    {
        // Simple mapping of common licenses to their identifiers and URIs
        $mapping = [
            'Creative Commons zero Universal' => [
                'name' => 'Creative Commons Zero v1.0 Universal',
                'identifier' => 'CC0-1.0',
                'uri' => 'https://creativecommons.org/publicdomain/zero/1.0/',
                'schemeURI' => 'https://spdx.org/licenses/',
                'rightsIdentifierScheme' => 'SPDX',
            ],
            'Creative Commons Attribution Alone' => [
                'name' => 'Creative Commons Attribution 4.0 International',
                'identifier' => 'CC-BY-4.0',
                'uri' => 'https://creativecommons.org/licenses/by/4.0/',
                'schemeURI' => 'https://spdx.org/licenses/',
                'rightsIdentifierScheme' => 'SPDX',
            ],
            'Creative Commons Attribution + ShareAlike' => [
                'name' => 'Creative Commons Attribution ShareAlike 4.0 International',
                'identifier' => 'CC-BY-SA-4.0',
                'uri' => 'https://creativecommons.org/licenses/by-sa/4.0/',
                'schemeURI' => 'https://spdx.org/licenses/',
                'rightsIdentifierScheme' => 'SPDX',
            ],
            'Creative Commons Attribution + NonCommercial' => [
                'name' => 'Creative Commons Attribution NonCommercial 4.0 International',
                'identifier' => 'CC-BY-NC-4.0',
                'uri' => 'https://creativecommons.org/licenses/by-nc/4.0/',
                'schemeURI' => 'https://spdx.org/licenses/',
                'rightsIdentifierScheme' => 'SPDX',
            ],
            'Creative Commons Attribution + NoDerivatives' => [
                'name' => 'Creative Commons Attribution NoDerivatives 4.0 International',
                'identifier' => 'CC-BY-ND-4.0',
                'uri' => 'https://creativecommons.org/licenses/by-nd/4.0/',
                'schemeURI' => 'https://spdx.org/licenses/',
                'rightsIdentifierScheme' => 'SPDX',
            ],
            'Creative Commons Attribution + NonCommercial + ShareAlike' => [
                'name' => 'Creative Commons Attribution NonCommercial ShareAlike 4.0 International',
                'identifier' => 'CC-BY-NC-SA-4.0',
                'uri' => 'https://creativecommons.org/licenses/by-nc-sa/4.0/',
                'schemeURI' => 'https://spdx.org/licenses/',
                'rightsIdentifierScheme' => 'SPDX',
            ],
            'Creative Commons Attribution + NonCommercial + NoDerivatives' => [
                'name' => 'Creative Commons Attribution NonCommercial NoDerivatives 4.0 International',
                'identifier' => 'CC-BY-NC-ND-4.0',
                'uri' => 'https://creativecommons.org/licenses/by-nc-nd/4.0/',
                'schemeURI' => 'https://spdx.org/licenses/',
                'rightsIdentifierScheme' => 'SPDX',
            ],

        ];
    

        $licences = $mapping[$licenceName] ?? [];


        return $licences;
    }

    /**
     * Convert a language name to its ISO 639-1 code.
     *
     * @param string $language Full language name (case-insensitive)
     * @return string|false The two-letter ISO 639-1 code, or false if not found
     */
    private function toISO639(string $language)
    {
        if (!is_string($language) || trim($language) === '') {
            return false;
        }

        // Simple mapping of common languages to ISO 639-1 codes
        $mapping = [
            'english' => 'en',
            'french' => 'fr',
            'spanish' => 'es',
            'german' => 'de',
            'chinese' => 'zh',
            'japanese' => 'ja',
            'russian' => 'ru',
            'italian' => 'it',
            'portuguese' => 'pt',
            'dutch' => 'nl',
        ];

        $lowerLang = strtolower($language);
        return $mapping[$lowerLang] ?? false;
    }
}