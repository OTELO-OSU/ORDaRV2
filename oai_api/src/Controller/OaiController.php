<?php

namespace App\Controller;

use App\Exception\OaiException;
use App\Service\BackendHarvestService;
use DOMDocument;
use DOMElement;
use DOMNode;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * OaiController - Handles OAI-PMH endpoints and XML response generation.
 *
 * Public Endpoints:
 * - health()                           : GET /health - Health check endpoint for container orchestration
 * - oai()                              : GET /oai    - OAI-PMH router (Identify, ListMetadataFormats, ListSets, ListIdentifiers, ListRecords, GetRecord)
 *
 * OAI Builders:
 * - buildIdentifyDocument()            : Build Identify response document
 * - buildListMetadataFormatsDocument() : Build ListMetadataFormats response document
 * - buildListSetsDocument()            : Build ListSets response document
 * - buildGetRecordDocument()           : Build GetRecord response document
 * - buildListIdentifiersDocument()     : Build ListIdentifiers response document with pagination
 * - buildListRecordsDocument()         : Build ListRecords response document with pagination
 *
 * Pagination & Token Helpers:
 * - appendResumptionTokenIfNeeded()    : Add resumptionToken when another page exists
 * - resolveListState()                 : Resolve effective query state from arguments or resumptionToken
 * - applySetFilter()                   : Apply set filtering to record list
 * - encodeResumptionToken()            : Create signed token payload with expiration
 * - decodeResumptionToken()            : Validate and decode signed token payload
 *
 * XML Helpers:
 * - buildRecordEnvelope()              : Build single-record envelope
 * - createRecordElement()              : Build a record node (header + metadata)
 * - createHeaderElement()              : Build record header node
 * - createDocument()                   : Build base OAI-PMH XML document
 * - createErrorDocument()              : Build OAI-PMH error XML document
 * - appendOaiText()                    : Append a text node in OAI namespace
 * - importXmlFragment()                : Import XML fragment into the response document
 * - xmlResponse()                      : Return XML HTTP response
 *
 * Features:
 * - Strict OAI-PMH verb dispatch
 * - oai_dc and oai_datacite metadata format support
 * - Signed resumptionToken with 5-minute TTL
 * - Page size fixed to 10 records
 * - Consistent XML error mapping via OaiException
 */
final class OaiController extends AbstractController
{
    private const OAI_NS = 'http://www.openarchives.org/OAI/2.0/';
    private const OAI_DC_NS = 'http://www.openarchives.org/OAI/2.0/oai_dc/';
    private const OAI_DATACITE_NS = 'http://schema.datacite.org/oai/oai-1.0/';
    private const OAI_OPENAIRE_NS = 'http://namespace.openaire.eu/schema/oaire/';
    private const OAI_JSON_NS = 'http://json-schema.org/draft-07/schema#';
    // private const OAI_ISO19139_NS = 'http://www.isotc211.org/2005/gmd';
    private const PAGE_SIZE = 10;
    private const TOKEN_TTL_SECONDS = 300;
    private const MAX_SET_FILTER_ROUNDTRIPS = 50;

    public function __construct(
        private readonly BackendHarvestService $harvestService,
        private readonly string $baseUrl,
        private readonly string $repositoryName,
        private readonly string $adminEmail,
        private readonly string $tokenSecret,
    ) {
    }

    /**
     * Return service health status.
     */
    #[Route('/health', name: 'health', methods: ['GET'])]
    public function health(): Response
    {
        return $this->json(['status' => 'ok']);
    }

    /**
     * Route OAI-PMH requests by verb and return XML responses.
     */
    #[Route('/oai', name: 'oai', methods: ['GET'])]
    public function oai(Request $request): Response
    {
        $verb = trim((string) $request->query->get('verb', ''));
        if ($verb === '') {
            return $this->xmlResponse($this->createErrorDocument('badVerb', 'Missing verb parameter'));
        }

        $verb = strtolower($verb);

        try {
            return match ($verb) {
                'identify' => $this->xmlResponse($this->buildIdentifyDocument()),
                'listmetadataformats' => $this->xmlResponse($this->buildListMetadataFormatsDocument()),
                'listsets' => $this->xmlResponse($this->buildListSetsDocument()),
                'getrecord' => $this->resolveResponseType($request,'getrecord'),
                'listidentifiers' => $this->xmlResponse($this->buildListIdentifiersDocument($request)),
                'listrecords' => $this->resolveResponseType($request,'listrecords'),
                default => $this->xmlResponse($this->createErrorDocument('badVerb', sprintf('Unsupported verb: %s', $verb))),
            };
        } catch (OaiException $exception) {
            return $this->xmlResponse($this->createErrorDocument($exception->getOaiCode(), $exception->getMessage()));
        } catch (\Throwable $exception) {
            return $this->xmlResponse($this->createErrorDocument('badArgument','Internal harvesting error'),502);
        }
    }

    private function resolveResponseType(Request $request, string $verb): Response
    {
        $metadataPrefix = $request->query->get('metadataPrefix');
        if ($metadataPrefix === 'oai_json') {
            if ($verb === 'getrecord') {
                return $this->json($this->buildGetRecordDocument($request));
            }
            else {
                return $this->json($this->buildListRecordsDocument($request));
            }
        }
        else{
            if ($verb === 'getrecord') {
                return $this->xmlResponse($this->buildGetRecordDocument($request));
            }
            else {
                return $this->xmlResponse($this->buildListRecordsDocument($request));
            }
        }
    }

    /**
     * Build Identify response XML.
     */
    private function buildIdentifyDocument(): DOMDocument
    {
        $document = $this->createDocument('Identify');
        $identify = $document->createElementNS(self::OAI_NS, 'Identify');
        $document->documentElement->appendChild($identify);

        $this->appendOaiText($document, $identify, 'repositoryName', $this->repositoryName);
        $this->appendOaiText($document, $identify, 'baseURL', $this->baseUrl);
        $this->appendOaiText($document, $identify, 'protocolVersion', '2.0');
        $this->appendOaiText($document, $identify, 'adminEmail', $this->adminEmail);
        $this->appendOaiText($document, $identify, 'earliestDatestamp', '2000-01-01T00:00:00Z');
        $this->appendOaiText($document, $identify, 'deletedRecord', 'no');
        $this->appendOaiText($document, $identify, 'granularity', 'YYYY-MM-DDThh:mm:ssZ');

        return $document;
    }

    /**
     * Build ListMetadataFormats response XML.
     */
    private function buildListMetadataFormatsDocument(): DOMDocument
    {
        $document = $this->createDocument('ListMetadataFormats');
        $list = $document->createElementNS(self::OAI_NS, 'ListMetadataFormats');
        $document->documentElement->appendChild($list);

        // oai_dc metadata format
        $metadataFormat = $document->createElementNS(self::OAI_NS, 'metadataFormat');
        $list->appendChild($metadataFormat);
        $this->appendOaiText($document, $metadataFormat, 'metadataPrefix', 'oai_dc');
        $this->appendOaiText($document, $metadataFormat, 'schema', 'http://www.openarchives.org/OAI/2.0/oai_dc.xsd');
        $this->appendOaiText($document, $metadataFormat, 'metadataNamespace', self::OAI_DC_NS);

        // oai_datacite metadata format
        $metadataFormat = $document->createElementNS(self::OAI_NS, 'metadataFormat');
        $list->appendChild($metadataFormat);
        $this->appendOaiText($document, $metadataFormat, 'metadataPrefix', 'oai_datacite');
        $this->appendOaiText($document, $metadataFormat, 'schema', 'http://schema.datacite.org/oai/oai-1.0/oai_datacite.xsd');
        $this->appendOaiText($document, $metadataFormat, 'metadataNamespace', self::OAI_DATACITE_NS);

        // oai_openaire metadata format
        $metadataFormat = $document->createElementNS(self::OAI_NS, 'metadataFormat');
        $list->appendChild($metadataFormat);
        $this->appendOaiText($document, $metadataFormat, 'metadataPrefix', 'oai_openaire');
        $this->appendOaiText($document, $metadataFormat, 'schema', 'https://www.openaire.eu/schema/repo-lit/4.0/openaire.xsd');
        $this->appendOaiText($document, $metadataFormat, 'metadataNamespace', self::OAI_OPENAIRE_NS);

        // oai_json metadata format
        $metadataFormat = $document->createElementNS(self::OAI_NS, 'metadataFormat');
        $list->appendChild($metadataFormat);
        $this->appendOaiText($document, $metadataFormat, 'metadataPrefix', 'oai_json');
        $this->appendOaiText($document, $metadataFormat, 'schema', 'http://json-schema.org/draft-07/schema#');
        $this->appendOaiText($document, $metadataFormat, 'metadataNamespace', self::OAI_JSON_NS);


        // iso19139 metadata format
        // $metadataFormat = $document->createElementNS(self::OAI_NS, 'metadataFormat');
        // $list->appendChild($metadataFormat);
        // $this->appendOaiText($document, $metadataFormat, 'metadataPrefix', 'iso19139');
        // $this->appendOaiText($document, $metadataFormat, 'schema', 'http://www.isotc211.org/2005/gmd/gmd.xsd');
        // $this->appendOaiText($document, $metadataFormat, 'metadataNamespace', self::OAI_ISO19139_NS);

        return $document;
    }

    /**
     * Build ListSets response XML.
     */
    private function buildListSetsDocument(): DOMDocument
    {
        $document = $this->createDocument('ListSets');
        $listSets = $document->createElementNS(self::OAI_NS, 'ListSets');
        $document->documentElement->appendChild($listSets);

         $sets = $this->harvestService->fetchAvailableSets();

        $specs = array_column($sets, 'spec');
        if (!in_array('openaire_data', $specs, true)) {
            $sets[] = ['spec' => 'openaire_data', 'name' => 'OpenAIRE data'];
        }

        foreach ($sets as $entry) {
            $set = $document->createElementNS(self::OAI_NS, 'set');
            $listSets->appendChild($set);
            $this->appendOaiText($document, $set, 'setSpec', $entry['spec']);
            $this->appendOaiText($document, $set, 'setName', $entry['name']);
        }

        return $document;
    }

    /**
     * Build GetRecord response XML for a single identifier.
     */
    private function buildGetRecordDocument(Request $request): DOMDocument|array
    {
        $metadataPrefix = (string) $request->query->get('metadataPrefix', '');
        if (!in_array($metadataPrefix, ['oai_dc', 'oai_datacite', 'oai_openaire', 'oai_json'], true)) {
            throw new OaiException('cannotDisseminateFormat', 'Supported metadataPrefix values are oai_dc, oai_datacite, oai_openaire and oai_json');
        }

        $identifier = (string) ($request->query->get('identifier') ?? $request->query->get('id') ?? '');
        if ($identifier === '') {
            throw new OaiException('badArgument', 'Missing identifier parameter');
        }

        $record = $this->harvestService->fetchPublicRecords($metadataPrefix, null, null, $identifier);
        $record = $record[0] ?? null;
        if ($record === null) {
            throw new OaiException('idDoesNotExist', 'Record not found', 404);
        }

        if($metadataPrefix === 'oai_json') {
            return $record['json'];
        }
        return $this->buildRecordEnvelope('GetRecord', $record, $metadataPrefix, true);
    }

    /**
     * Build ListIdentifiers response XML for the current page.
     */
    private function buildListIdentifiersDocument(Request $request): DOMDocument
    {
        $state = $this->resolveListState($request, 'ListIdentifiers');
        $page = $this->collectPage($state);

        // Absence de résultat dès la première requête (pas de resumptionToken en cours) = noRecordsMatch.
        if ($page['records'] === [] && $state['searchAfter'] === null) {
            throw new OaiException('noRecordsMatch', 'No records match the requested date range and/or set', 404);
        }

        $document = $this->createDocument('ListIdentifiers');
        $list = $document->createElementNS(self::OAI_NS, 'ListIdentifiers');
        $document->documentElement->appendChild($list);

        foreach ($page['records'] as $record) {
            $list->appendChild($this->createHeaderElement($document, $record, $state['metadataPrefix']));
        }

        $this->appendResumptionTokenIfNeeded($document, $list, $state, $page);

        return $document;
    }

    /**
     * Build ListRecords response XML for the current page.
     */
    private function buildListRecordsDocument(Request $request): DOMDocument|array
    {
        $state = $this->resolveListState($request, 'ListRecords');
        $page = $this->collectPage($state);

        if ($page['records'] === [] && $state['searchAfter'] === null) {
            throw new OaiException('noRecordsMatch', 'No records match the requested date range and/or set', 404);
        }

        if ($state['metadataPrefix'] === 'oai_json') {
            return array_column($page['records'], 'json');
        }

        $document = $this->createDocument('ListRecords');
        $container = $document->createElementNS(self::OAI_NS, 'ListRecords');
        $document->documentElement->appendChild($container);

        foreach ($page['records'] as $record) {
            $container->appendChild($this->createRecordElement($document, $record, $state['metadataPrefix']));
        }

        $this->appendResumptionTokenIfNeeded($document, $container, $state, $page);

        return $document;
    }

    /**
     * Add a resumptionToken when additional records remain.
     *
     * @param DOMDocument $document The XML document to which the token will be appended
     * @param DOMElement $container The parent element to which the token will be appended
     * @param array{verb:string,metadataPrefix:string,from:?string,until:?string,set:?string,position:int} $state
     * @param array{records:array,nextSearchAfter:?array} $page
     */
    private function appendResumptionTokenIfNeeded(DOMDocument $document, DOMElement $container, array $state, array $page): void
    {
        if ($page['nextSearchAfter'] === null) {
            return; // pagination complete, no resumptionToken needed
        }

        $newPosition = $state['position'] + count($page['records']);

        $tokenValue = $this->encodeResumptionToken([
            'verb' => $state['verb'],
            'metadataPrefix' => $state['metadataPrefix'],
            'from' => $state['from'],
            'until' => $state['until'],
            'set' => $state['set'],
            'searchAfter' => $page['nextSearchAfter'],
            'position' => $newPosition,
        ]);

        $token = $document->createElementNS(self::OAI_NS, 'resumptionToken', $tokenValue);

        // If the original request did not include a set filter, we can provide the total count of matching records.
        if ($state['set'] === null) {
            $token->setAttribute('completeListSize', (string) $this->harvestService->countPublicRecords($state['from'], $state['until']));
        }

        $token->setAttribute('cursor', (string) $state['position']);
        $token->setAttribute('expirationDate', gmdate('Y-m-d\TH:i:s\Z', time() + self::TOKEN_TTL_SECONDS));
        $container->appendChild($token);
    }

    /**
     * Resolve list request state from query args or a resumptionToken.
     *
     * @return array{verb:string,metadataPrefix:string,from:?string,until:?string,set:?string,offset:int}
     */
    private function resolveListState(Request $request, string $verb): array
    {
        $token = trim((string) $request->query->get('resumptionToken', ''));
        if ($token !== '') {
            return $this->decodeResumptionToken($token, $verb);
        }

        $metadataPrefix = trim((string) $request->query->get('metadataPrefix', ''));
        if (!in_array($metadataPrefix, ['oai_dc', 'oai_datacite', 'oai_openaire', 'oai_json'], true)) {
            throw new OaiException('cannotDisseminateFormat', 'Supported metadataPrefix values are oai_dc, oai_datacite, oai_openaire and oai_json');
        }

        $set = $request->query->get('set');

        return [
            'verb' => $verb,
            'metadataPrefix' => $metadataPrefix,
            'from' => $request->query->get('from'),
            'until' => $request->query->get('until'),
            'set' => $set !== '' ? $set : null,
            'searchAfter' => null,
            'position' => 0,
        ];
    }

    /**
     * @param array{metadataPrefix:string,from:?string,until:?string,set:?string,searchAfter:?array} $state
     * @return array{records: array<int, array<string,mixed>>, nextSearchAfter: ?array}
     */
    private function collectPage(array $state): array
    {
        $collected = [];
        $searchAfter = $state['searchAfter'];
        $exhausted = false;
        $roundTrips = 0;

        while (count($collected) < self::PAGE_SIZE && !$exhausted) {
            if (++$roundTrips > self::MAX_SET_FILTER_ROUNDTRIPS) {
                // Filtre de set trop sélectif : on rend une page partielle plutôt
                // que d'enchaîner indéfiniment les allers-retours Elasticsearch.
                break;
            }

            $remaining = self::PAGE_SIZE - count($collected);

            $page = $this->harvestService->fetchPublicRecordsPage(
                $state['metadataPrefix'],
                $state['from'],
                $state['until'],
                $remaining,
                $searchAfter
            );

            if ($page['records'] === []) {
                $exhausted = true;
                break;
            }

            foreach ($this->applySetFilter($page['records'], $state['set']) as $record) {
                $collected[] = $record;
            }

            $searchAfter = $page['nextSearchAfter'];
            if ($searchAfter === null) {
                $exhausted = true;
            }
        }

        return [
            'records' => $collected,
            'nextSearchAfter' => $exhausted ? null : $searchAfter,
        ];
    }

    /**
     * Filter records by OAI set spec.
     *
     * @param array<int, array{identifier:string,datasetId:string,datestamp:string,dublinCore:string,setSpecs:array<int,string>}> $records
     * @param string|null $set The set spec to filter by (e.g. 'public')
     * @return array<int, array{identifier:string,datasetId:string,datestamp:string,dublinCore:string,setSpecs:array<int,string>}>
     */
    private function applySetFilter(array $records, ?string $set): array
    {
        if ($set === null || $set === '') {
            return $records;
        }

        return array_values(array_filter($records, static function (array $record) use ($set): bool {
            foreach ($record['setSpecs'] ?? [] as $spec) {
                if ($spec === $set || str_starts_with($spec, $set . ':')) {
                    return true;
                }
            }
            return false;
        }));
    }

    /**
     * Encode a signed resumptionToken payload with expiration timestamp.
     *
     * @param array{verb:string,metadataPrefix:string,from:?string,until:?string,set:?string,offset:int} $payload
     * @return string The encoded token string to be included in the XML response
     */
    private function encodeResumptionToken(array $payload): string
    {
        $payload['exp'] = time() + self::TOKEN_TTL_SECONDS;
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            throw new OaiException('badResumptionToken', 'Unable to generate resumptionToken', 500);
        }

        $signature = hash_hmac('sha256', $json, $this->tokenSecret);
        return rtrim(strtr(base64_encode($json . '|' . $signature), '+/', '-_'), '=');
    }

    /**
     * Decode and validate a signed resumptionToken.
     *
     * @param string $token The resumptionToken string received from the client
     * @param string $verb The expected OAI verb associated with this token (e.g. 'ListRecords')
     * @return array{verb:string,metadataPrefix:string,from:?string,until:?string,set:?string,offset:int}
     */
    private function decodeResumptionToken(string $token, string $verb): array
    {
        $raw = strtr($token, '-_', '+/');
        $padding = strlen($raw) % 4;
        if ($padding > 0) {
            $raw .= str_repeat('=', 4 - $padding);
        }

        $decoded = base64_decode($raw, true);
        if (!is_string($decoded) || !str_contains($decoded, '|')) {
            throw new OaiException('badResumptionToken', 'Invalid resumptionToken format');
        }

        $parts = explode('|', $decoded);
        $signature = array_pop($parts);
        $json = implode('|', $parts);
        $expected = hash_hmac('sha256', $json, $this->tokenSecret);

        if (!is_string($signature) || !hash_equals($expected, $signature)) {
            throw new OaiException('badResumptionToken', 'Invalid resumptionToken signature');
        }

        $payload = json_decode($json, true);
        if (!is_array($payload)) {
            throw new OaiException('badResumptionToken', 'Invalid resumptionToken payload');
        }

        if (($payload['verb'] ?? '') !== $verb) {
            throw new OaiException('badResumptionToken', 'resumptionToken does not match requested verb');
        }

        if (!isset($payload['exp']) || (int) $payload['exp'] < time()) {
            throw new OaiException('badResumptionToken', 'resumptionToken expired');
        }

        $metadataPrefix = isset($payload['metadataPrefix']) && is_string($payload['metadataPrefix'])
            ? $payload['metadataPrefix']
            : '';

        if (!in_array($metadataPrefix, ['oai_dc', 'oai_datacite', 'oai_openaire', 'oai_json'], true)) {
            throw new OaiException('cannotDisseminateFormat', 'Supported metadataPrefix values are oai_dc, oai_datacite, oai_openaire and oai_json');
        }

        $searchAfter = null;
        if (isset($payload['searchAfter']) && is_array($payload['searchAfter'])) {
            $searchAfter = array_values($payload['searchAfter']);
        }

        return [
            'verb' => $verb,
            'metadataPrefix' => $metadataPrefix,
            'from' => isset($payload['from']) && is_string($payload['from']) ? $payload['from'] : null,
            'until' => isset($payload['until']) && is_string($payload['until']) ? $payload['until'] : null,
            'set' => isset($payload['set']) && is_string($payload['set']) ? $payload['set'] : null,
            'searchAfter' => $searchAfter,
            'position' => max(0, (int) ($payload['position'] ?? 0)),
        ];
    }

    /**
     * Build an envelope XML containing a single OAI record.
     * 
     * @param string $verb The OAI verb for which this record is being returned (e.g. 'GetRecord')
     * @param array{identifier:string,datasetId:string,datestamp:string,dublinCore:string,datacite:string,setSpecs:array<int,string>} $record The record data to include in the response
     * @param string $metadataPrefix Requested metadataPrefix (oai_dc or oai_datacite)
     * @param bool $includeMetadata Whether to include the metadata section in the response (true for GetRecord, false for ListIdentifiers)
     * @return DOMDocument The complete XML document ready to be returned as a response
     */
    private function buildRecordEnvelope(string $verb, array $record, string $metadataPrefix, bool $includeMetadata = true): DOMDocument
    {
        // $requestIdentifier = $metadataPrefix === 'iso19139'
        //     ? ($record['uuid'] ?? $record['identifier'])
        //     : $record['identifier'];
        $requestIdentifier = $record['identifier'];

        $document = $this->createDocument($verb, $requestIdentifier);
        $container = $document->createElementNS(self::OAI_NS, $verb);
        $document->documentElement->appendChild($container);
        $container->appendChild($this->createRecordElement($document, $record, $metadataPrefix, $includeMetadata));

        return $document;
    }

    /**
     * Build a record XML element with header and optional metadata.
     *
     * @param DOMDocument $document The XML document to which the record element will belong
     * @param array{identifier:string,datasetId:string,datestamp:string,dublinCore:string,datacite:string,setSpecs:array<int,string>} $record
     * @param string $metadataPrefix Requested metadataPrefix (oai_dc or oai_datacite)
     * @param bool $includeMetadata Whether to include the metadata section in the response
     * @return DOMElement The record XML element ready to be appended to the response document
     */
    private function createRecordElement(DOMDocument $document, array $record, string $metadataPrefix, bool $includeMetadata = true): DOMElement
    {
        $recordElement = $document->createElementNS(self::OAI_NS, 'record');
        $recordElement->appendChild($this->createHeaderElement($document, $record, $metadataPrefix));

        if ($includeMetadata) {
            $metadataElement = $document->createElementNS(self::OAI_NS, 'metadata');
            $recordElement->appendChild($metadataElement);
            $metadataXml = match ($metadataPrefix) {
                'oai_datacite' => $record['datacite'],
                'oai_openaire' => $record['openaire'],
                // 'iso19139'     => $record['iso19139'],
                'oai_json'     => $record['json'],
                default        => $record['dublinCore'],
            };
            $metadataElement->appendChild($this->importXmlFragment($document, $metadataXml));
        }

        return $recordElement;
    }

    /**
     * Build a record header XML element.
     *
     * @param DOMDocument $document The XML document to which the header element will belong
    * @param array{identifier:string,datasetId:string,datestamp:string,dublinCore:string,datacite:string,setSpecs:array<int,string>} $record
     * @param string $metadataPrefix The requested metadata prefix
     * @return DOMElement The header XML element ready to be appended to the record element
     */
    private function createHeaderElement(DOMDocument $document, array $record, string $metadataPrefix): DOMElement
    {
        $header = $document->createElementNS(self::OAI_NS, 'header');
        // if ($metadataPrefix === 'iso19139') {
        //     $this->appendOaiText($document, $header, 'identifier', $record['uuid']);
        // }
        // else{
            $this->appendOaiText($document, $header, 'identifier', $record['identifier']);
        // }
        $this->appendOaiText($document, $header, 'datestamp', $record['datestamp']);
        foreach ($record['setSpecs'] as $spec) {
            $this->appendOaiText($document, $header, 'setSpec', $spec);
        }

        return $header;
    }

    /**
     * Build the base OAI-PMH XML document with responseDate and request node.
     * 
     * @param string $verb The OAI verb for which this document is being built (e.g. 'Identify', 'ListRecords')
     * @param string|null $identifier Optional identifier to include in the request node (used for GetRecord responses)
     * @return DOMDocument The base XML document with common OAI-PMH structure, ready to have verb-specific content appended to it
     */
    private function createDocument(string $verb, ?string $identifier = null): DOMDocument
    {
        $document = new DOMDocument('1.0', 'UTF-8');
        $document->formatOutput = true;

        $root = $document->createElementNS(self::OAI_NS, 'OAI-PMH');
        $document->appendChild($root);

        $this->appendOaiText($document, $root, 'responseDate', gmdate('Y-m-d\TH:i:s\Z'));

        $requestElement = $document->createElementNS(self::OAI_NS, 'request', $this->baseUrl);
        $requestElement->setAttribute('verb', $verb);
        if ($identifier !== null) {
            $requestElement->setAttribute('identifier', $identifier);
        }
        $root->appendChild($requestElement);

        return $document;
    }

    /**
     * Build an OAI-PMH XML error document.
     * 
     * @param string $code The OAI error code to include in the response (e.g. 'badVerb', 'noRecordsMatch')
     * @param string $message A human-readable error message to include in the response
     * @return DOMDocument The complete XML document containing the error response, ready to be returned as a response
     */
    private function createErrorDocument(string $code, string $message): DOMDocument
    {
        $document = $this->createDocument('error');
        $error = $document->createElementNS(self::OAI_NS, 'error', $message);
        $error->setAttribute('code', $code);
        $document->documentElement->appendChild($error);

        return $document;
    }

    /**
     * Append a text element in the OAI namespace.
     * 
     * @param DOMDocument $document The XML document to which the element will belong
     * @param DOMElement $parent The parent element to which the new element will be appended
     * @param string $tagName The local name of the element to create (e.g. 'repositoryName', 'identifier')
     * @param string $value The text content to set for the new element
     * @return DOMElement The newly created element that was appended to the parent, ready for further manipulation if needed
     */
    private function appendOaiText(DOMDocument $document, DOMElement $parent, string $tagName, string $value): DOMElement
    {
        $element = $document->createElementNS(self::OAI_NS, $tagName, $value);
        $parent->appendChild($element);

        return $element;
    }

    /**
     * Import external XML fragment into current output document.
     * 
     * @param DOMDocument $document The XML document to which the fragment will be imported
     * @param string $xml The XML string containing the fragment to import
     * @return DOMNode The imported node, ready for further manipulation if needed
     */
    private function importXmlFragment(DOMDocument $document, string $xml): DOMNode
    {
        $fragment = new DOMDocument('1.0', 'UTF-8');
        $fragment->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS);

        return $document->importNode($fragment->documentElement, true);
    }

    /**
     * Return final XML response with content-type header.
     * 
     * @param DOMDocument $document The XML document to be returned as the response body
     * @param int $status The HTTP status code for the response (default: 200 OK)
     * @return Response The HTTP response object containing the XML document as the body and appropriate headers set
     */
    private function xmlResponse(DOMDocument $document, int $status = 200): Response
    {
        return new Response($document->saveXML(), $status, [
            'Content-Type' => 'text/xml; charset=utf-8',
        ]);
    }
}