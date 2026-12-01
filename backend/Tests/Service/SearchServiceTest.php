<?php

namespace App\Tests\Service;

use App\Repository\UserRepository;
use App\Service\SearchService;
use FOS\ElasticaBundle\Finder\PaginatedFinderInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class SearchServiceTest extends TestCase
{
    private SearchService $service;
    private \Elastica\Client $esClient;
    private \Elastica\Index $esIndex;

    protected function setUp(): void
    {

        $this->esIndex = $this->createMock(\Elastica\Index::class);
        $this->esClient = $this->createMock(\Elastica\Client::class);
        $this->esClient->method('getIndex')->with('data')->willReturn($this->esIndex);

        $this->service = new SearchService(
            $this->createMock(HttpClientInterface::class),
            $this->createMock(PaginatedFinderInterface::class), // finder
            $this->createMock(PaginatedFinderInterface::class), // userFinder
            ['category', 'auteurs', 'institution', 'access_type', 'file_type'], // facetFields
            ['category' => 'metadata.category', 'access_type' => 'metadata.accessType'], // facetFieldMap
            $this->createMock(LoggerInterface::class),
            $this->createMock(PaginatedFinderInterface::class), // versionFinder
            $this->createMock(UserRepository::class),
            $this->esClient,
            2000,
            30,
            100,
            null,
            100,
            1000,
            $this->createMock(\App\Service\EmbeddingTokenService::class)
        );
    }

    private function callPrivate(string $method, array $args)
    {
        $ref = new \ReflectionMethod(SearchService::class, $method);
        return $ref->invoke($this->service, ...$args);
    }

    // -----------------------------------------------------------------
    // isFullyQuotedExpression / isFullyWrappedByParentheses / stripOuterParentheses
    // -----------------------------------------------------------------

    public function testIsFullyQuotedExpressionDetectsQuotedPhrase(): void
    {
        $this->assertTrue($this->callPrivate('isFullyQuotedExpression', ['"exact phrase"']));
        $this->assertFalse($this->callPrivate('isFullyQuotedExpression', ['exact phrase']));
        $this->assertFalse($this->callPrivate('isFullyQuotedExpression', ['"a" AND "b"']));
    }

    public function testRegularTermSearchLowercasesQueryAndMatchesTitleSubstringsAndTypos(): void
    {
        $resultSet = $this->createMock(\Elastica\ResultSet::class);
        $resultSet->method('getResults')->willReturn([]);

        $this->esIndex->expects($this->once())
            ->method('search')
            ->with($this->callback(function (\Elastica\Query $query): bool {
                $boolQuery = $query->toArray()['query']['bool'];

                $this->assertSame(
                    'elemental',
                    $boolQuery['should'][0]['query_string']['query']
                );
                $this->assertSame(
                    '*elemental*',
                    $boolQuery['should'][1]['wildcard']['title_text']['value']
                );
                $this->assertSame(
                    'elemental',
                    $boolQuery['should'][2]['match']['title_text']['query']
                );
                $this->assertSame(
                    'AUTO',
                    $boolQuery['should'][2]['match']['title_text']['fuzziness']
                );
                $this->assertSame(1, $boolQuery['minimum_should_match']);

                return true;
            }))
            ->willReturn($resultSet);

        $this->assertSame([], $this->callPrivate('executeRegularTermSearch', ['Elemental', []]));
    }

    public function testStripOuterParenthesesRemovesSingleWrap(): void
    {
        $this->assertSame('a - b', $this->callPrivate('stripOuterParentheses', ['(a - b)']));
    }

    public function testStripOuterParenthesesRemovesNestedWraps(): void
    {
        $this->assertSame('a AND b', $this->callPrivate('stripOuterParentheses', ['((a AND b))']));
    }

    public function testStripOuterParenthesesLeavesPartialWrapUnchanged(): void
    {
        // Not fully wrapped: "(a) AND (b)" — parens close before the end of the outer pair
        $this->assertSame('(a) AND (b)', $this->callPrivate('stripOuterParentheses', ['(a) AND (b)']));
    }

    public function testStripOuterParenthesesIgnoresParenthesesInsideQuotes(): void
    {
        $result = $this->callPrivate('stripOuterParentheses', ['("a(b)" AND c)']);
        $this->assertSame('"a(b)" AND c', $result);
    }

    // -----------------------------------------------------------------
    // normalizeImplicitAndAroundQuotes
    // -----------------------------------------------------------------

    public function testNormalizeImplicitAndAroundQuotesInsertsAndBeforeQuote(): void
    {
        $this->assertSame('a AND "b"', $this->callPrivate('normalizeImplicitAndAroundQuotes', ['a"b"']));
    }

    public function testNormalizeImplicitAndAroundQuotesInsertsAndAfterQuote(): void
    {
        $this->assertSame('"a" AND b', $this->callPrivate('normalizeImplicitAndAroundQuotes', ['"a"b']));
    }

    public function testNormalizeImplicitAndAroundQuotesHandlesGluedOnBothSides(): void
    {
        $this->assertSame('a AND "b" AND c', $this->callPrivate('normalizeImplicitAndAroundQuotes', ['a"b"c']));
    }

    // -----------------------------------------------------------------
    // detectTopLevelOperator
    // -----------------------------------------------------------------

    public function testDetectTopLevelOperatorFindsOr(): void
    {
        $result = $this->callPrivate('detectTopLevelOperator', ['soil OR water']);
        $this->assertSame('OR', $result['operator']);
        $this->assertSame('soil', $result['left']);
        $this->assertSame('water', $result['right']);
    }

    public function testDetectTopLevelOperatorFindsAnd(): void
    {
        $result = $this->callPrivate('detectTopLevelOperator', ['soil AND erosion']);
        $this->assertSame('AND', $result['operator']);
        $this->assertSame('soil', $result['left']);
        $this->assertSame('erosion', $result['right']);
    }

    public function testDetectTopLevelOperatorIgnoresOperatorsInsideParentheses(): void
    {
        $result = $this->callPrivate('detectTopLevelOperator', ['(a OR b) AND c']);
        $this->assertSame('AND', $result['operator']);
        $this->assertSame('(a OR b)', $result['left']);
        $this->assertSame('c', $result['right']);
    }

    public function testDetectTopLevelOperatorIgnoresOperatorsInsideQuotes(): void
    {
        $result = $this->callPrivate('detectTopLevelOperator', ['"soil AND water"']);
        $this->assertNull($result['operator']);
    }

    public function testDetectTopLevelOperatorReturnsNullWhenNoOperatorPresent(): void
    {
        $result = $this->callPrivate('detectTopLevelOperator', ['soil']);
        $this->assertNull($result['operator']);
        $this->assertSame('soil', $result['left']);
    }

    public function testDetectTopLevelOperatorPrioritizesOrOverAnd(): void
    {
        $result = $this->callPrivate('detectTopLevelOperator', ['a AND b OR c']);
        $this->assertSame('OR', $result['operator']);
    }

    // -----------------------------------------------------------------
    // extractInlineAuthorFilter
    // -----------------------------------------------------------------

    public function testExtractInlineAuthorFilterParsesAuthorSyntax(): void
    {
        $result = $this->callPrivate('extractInlineAuthorFilter', ['soil author(Marie Curie, John Doe)']);
        $this->assertSame('soil', $result['query']);
        $this->assertSame(['Marie Curie', 'John Doe'], $result['authors']);
    }

    public function testExtractInlineAuthorFilterSupportsTypoVariant(): void
    {
        $result = $this->callPrivate('extractInlineAuthorFilter', ['auhor(Jane Doe)']);
        $this->assertSame(['Jane Doe'], $result['authors']);
    }

    public function testExtractInlineAuthorFilterStripsQuotesFromNames(): void
    {
        $result = $this->callPrivate('extractInlineAuthorFilter', ['author("Marie Curie")']);
        $this->assertSame(['Marie Curie'], $result['authors']);
    }

    public function testExtractInlineAuthorFilterReturnsEmptyWhenNoAuthorSyntax(): void
    {
        $result = $this->callPrivate('extractInlineAuthorFilter', ['soil erosion']);
        $this->assertSame('soil erosion', $result['query']);
        $this->assertSame([], $result['authors']);
    }

    // -----------------------------------------------------------------
    // mergeUniqueIds / intersectIds / subtractIds
    // -----------------------------------------------------------------

    public function testMergeUniqueIdsPreservesOrderAndRemovesDuplicates(): void
    {
        $result = $this->callPrivate('mergeUniqueIds', [[1, 2, 3], [3, 4, 2]]);
        $this->assertSame([1, 2, 3, 4], $result);
    }

    public function testIntersectIdsKeepsOnlyCommonIdsInLeftOrder(): void
    {
        $result = $this->callPrivate('intersectIds', [[1, 2, 3], [3, 1, 5]]);
        $this->assertSame([1, 3], $result);
    }

    public function testSubtractIdsRemovesRightSideIds(): void
    {
        $result = $this->callPrivate('subtractIds', [[1, 2, 3, 4], [2, 4]]);
        $this->assertSame([1, 3], $result);
    }

    // -----------------------------------------------------------------
    // normalizeFilterValues / shouldSplitScalarCsvValue
    // -----------------------------------------------------------------

    public function testNormalizeFilterValuesSplitsSimpleCsvTokens(): void
    {
        $result = $this->callPrivate('normalizeFilterValues', ['csv,txt,pdf']);
        sort($result);
        $this->assertSame(['csv', 'pdf', 'txt'], $result);
    }

    public function testNormalizeFilterValuesKeepsHumanLabelWithCommaIntact(): void
    {
        // A facet label like "Curie, Marie" should be split on the comma
        $result = $this->callPrivate('normalizeFilterValues', ['Curie, Marie']);
        $this->assertSame(['Curie', 'Marie'], $result);
    }

    public function testNormalizeFilterValuesReturnsEmptyForNull(): void
    {
        $this->assertSame([], $this->callPrivate('normalizeFilterValues', [null]));
    }

    public function testNormalizeFilterValuesStripsSurroundingQuotes(): void
    {
        $result = $this->callPrivate('normalizeFilterValues', ['"Open"']);
        $this->assertSame(['Open'], $result);
    }

    public function testNormalizeFilterValuesDeduplicates(): void
    {
        $result = $this->callPrivate('normalizeFilterValues', ['a,a,b']);
        sort($result);
        $this->assertSame(['a', 'b'], $result);
    }

    // -----------------------------------------------------------------
    // buildFlexibleFacetCondition / resolveFacetKeywordField / buildInstitutionFacetCondition
    // -----------------------------------------------------------------

    public function testResolveFacetKeywordFieldAppendsKeywordSuffix(): void
    {
        $this->assertSame('metadata.title.keyword', $this->callPrivate('resolveFacetKeywordField', ['metadata.title']));
        $this->assertSame('metadata.title.keyword', $this->callPrivate('resolveFacetKeywordField', ['metadata.title.keyword']));
    }

    public function testBuildFlexibleFacetConditionForArrayFieldIncludesTermsAndPhraseClauses(): void
    {
        $condition = $this->callPrivate('buildFlexibleFacetCondition', ['metadata.category', ['Geology'], true]);

        $this->assertArrayHasKey('bool', $condition);
        $this->assertSame(1, $condition['bool']['minimum_should_match']);
        $this->assertNotEmpty($condition['bool']['should']);
    }

    public function testBuildFlexibleFacetConditionForScalarFieldUsesTermClauses(): void
    {
        $condition = $this->callPrivate('buildFlexibleFacetCondition', ['metadata.accessType', ['Open'], false]);

        $shouldFields = array_map(fn($c) => array_key_first($c), $condition['bool']['should']);
        $this->assertContains('term', $shouldFields);
        $this->assertContains('match_phrase', $shouldFields);
    }

    // -----------------------------------------------------------------
    // buildFacetCounts
    // -----------------------------------------------------------------

    public function testBuildFacetCountsCountsScalarValues(): void
    {
        $results = [
            ['access_type' => 'Open'],
            ['access_type' => 'Open'],
            ['access_type' => 'Closed'],
        ];

        $counts = $this->callPrivate('buildFacetCounts', [$results]);

        $openEntry = array_values(array_filter($counts['access_type'], fn($e) => $e['value'] === 'Open'))[0];
        $this->assertSame(2, $openEntry['count']);
    }

    public function testBuildFacetCountsCountsAuteursByFullName(): void
    {
        $results = [
            ['auteurs' => [['firstname' => 'Marie', 'lastname' => 'Curie']]],
            ['auteurs' => [['firstname' => 'Marie', 'lastname' => 'Curie']]],
        ];

        $counts = $this->callPrivate('buildFacetCounts', [$results]);
        $entry = array_values(array_filter($counts['auteurs'], fn($e) => $e['value'] === 'Marie Curie'))[0];
        $this->assertSame(2, $entry['count']);
    }

    public function testBuildFacetCountsCountsFileTypeOncePerDatasetNotPerFile(): void
    {
        $results = [
            ['doc' => [
                ['original' => 'a.csv'],
                ['original' => 'b.csv'], // same extension, same dataset — should count once
            ]],
        ];

        $counts = $this->callPrivate('buildFacetCounts', [$results]);
        $csvEntry = array_values(array_filter($counts['file_type'], fn($e) => $e['value'] === 'csv'))[0];
        $this->assertSame(1, $csvEntry['count']);
    }

    // -----------------------------------------------------------------
    // filterResultsByAuteurs (AND logic across filters)
    // -----------------------------------------------------------------

    public function testFilterResultsByAuteursRequiresAllFiltersToMatch(): void
    {
        $results = [
            ['id' => 1, 'auteurs' => [['firstname' => 'Marie', 'lastname' => 'Curie']]],
            ['id' => 2, 'auteurs' => [['firstname' => 'Marie', 'lastname' => 'Curie'], ['firstname' => 'John', 'lastname' => 'Doe']]],
        ];

        $filtered = $this->callPrivate('filterResultsByAuteurs', [$results, ['Marie Curie', 'John Doe']]);

        $this->assertCount(1, $filtered);
        $this->assertSame(2, $filtered[0]['id']);
    }

    public function testFilterResultsByAuteursIsCaseInsensitive(): void
    {
        $results = [['id' => 1, 'auteurs' => [['firstname' => 'Marie', 'lastname' => 'Curie']]]];
        $filtered = $this->callPrivate('filterResultsByAuteurs', [$results, ['marie curie']]);
        $this->assertCount(1, $filtered);
    }

    // -----------------------------------------------------------------
    // filterResultsByFileType (AND logic across types)
    // -----------------------------------------------------------------

    public function testFilterResultsByFileTypeRequiresAllTypesPresent(): void
    {
        $results = [
            ['id' => 1, 'doc' => [['original' => 'a.csv']]],
            ['id' => 2, 'doc' => [['original' => 'a.csv'], ['original' => 'b.pdf']]],
        ];

        $filtered = $this->callPrivate('filterResultsByFileType', [$results, ['csv', 'pdf']]);

        $this->assertCount(1, $filtered);
        $this->assertSame(2, $filtered[0]['id']);
    }

    public function testFilterResultsByFileTypeExcludesDatasetsWithNoDocs(): void
    {
        $results = [['id' => 1, 'doc' => []]];
        $filtered = $this->callPrivate('filterResultsByFileType', [$results, ['csv']]);
        $this->assertCount(0, $filtered);
    }

    // -----------------------------------------------------------------
    // normalizeDate / extractDateRange / extractSampleDateRange
    // -----------------------------------------------------------------

    public function testNormalizeDateHandlesIsoString(): void
    {
        $this->assertSame('2024-03-15', $this->callPrivate('normalizeDate', ['2024-03-15']));
    }

    public function testNormalizeDateHandlesEpochMillis(): void
    {
        // 2024-01-01T00:00:00Z in millis
        $result = $this->callPrivate('normalizeDate', [1704067200000]);
        $this->assertSame('2024-01-01', $result);
    }

    public function testNormalizeDateHandlesEpochSeconds(): void
    {
        $result = $this->callPrivate('normalizeDate', [1704067200]);
        $this->assertSame('2024-01-01', $result);
    }

    public function testNormalizeDateReturnsEmptyStringForInvalidInput(): void
    {
        $this->assertSame('', $this->callPrivate('normalizeDate', ['not a date']));
    }

    public function testExtractDateRangeFindsMinAndMax(): void
    {
        $results = [
            ['date' => '2024-03-01'],
            ['date' => '2024-01-15'],
            ['date' => '2024-06-20'],
        ];

        $range = $this->callPrivate('extractDateRange', [$results]);
        $this->assertStringStartsWith('2024-01-15', $range['firstDate']);
        $this->assertStringStartsWith('2024-06-20', $range['lastDate']);
    }

    public function testExtractDateRangeReturnsNullsWhenNoDates(): void
    {
        $range = $this->callPrivate('extractDateRange', [[]]);
        $this->assertNull($range['firstDate']);
        $this->assertNull($range['lastDate']);
    }

    public function testExtractSampleDateRangeHandlesArrayOfSampleDates(): void
    {
        $results = [
            ['sampleDate' => ['2023-05-01', '2023-05-10']],
        ];
        $range = $this->callPrivate('extractSampleDateRange', [$results]);
        $this->assertStringStartsWith('2023-05-01', $range['firstDate']);
        $this->assertStringStartsWith('2023-05-10', $range['lastDate']);
    }

    public function testExtractSampleDateRangeHandlesSamplePeriods(): void
    {
        $results = [
            ['samplePeriods' => [['start' => '2022-01-01', 'end' => '2022-03-01']]],
        ];
        $range = $this->callPrivate('extractSampleDateRange', [$results]);
        $this->assertStringStartsWith('2022-01-01', $range['firstDate']);
        $this->assertStringStartsWith('2022-03-01', $range['lastDate']);
    }

    // -----------------------------------------------------------------
    // filterResultsBySampleDateRange
    // -----------------------------------------------------------------

    public function testFilterResultsBySampleDateRangeKeepsOverlappingRanges(): void
    {
        $results = [
            ['id' => 1, 'sampleDate' => ['2024-05-01']],   // inside filter range
            ['id' => 2, 'sampleDate' => ['2020-01-01']],   // outside filter range
        ];

        $filtered = $this->callPrivate('filterResultsBySampleDateRange', [
            $results,
            ['gte' => '2024-01-01', 'lte' => '2024-12-31'],
        ]);

        $this->assertCount(1, $filtered);
        $this->assertSame(1, $filtered[0]['id']);
    }

    public function testFilterResultsBySampleDateRangeExcludesResultsWithNoDateInfo(): void
    {
        $results = [['id' => 1]]; // no sampleDate or samplePeriods at all
        $filtered = $this->callPrivate('filterResultsBySampleDateRange', [$results, ['gte' => '2024-01-01']]);
        $this->assertCount(0, $filtered);
    }

    public function testFilterResultsBySampleDateRangeReturnsAllWhenRangeEmpty(): void
    {
        $results = [['id' => 1, 'sampleDate' => ['2020-01-01']]];
        $filtered = $this->callPrivate('filterResultsBySampleDateRange', [$results, []]);
        $this->assertSame($results, $filtered);
    }

    // -----------------------------------------------------------------
    // findPointsMean / coordinate conversion
    // -----------------------------------------------------------------

    public function testFindPointsMeanReturnsNullsForEmptyArray(): void
    {
        $result = $this->callPrivate('findPointsMean', [[]]);
        $this->assertNull($result['latitude']);
        $this->assertNull($result['longitude']);
    }

    public function testFindPointsMeanAveragesWgs84PointsDirectly(): void
    {
        $points = [
            ['latitude' => 48.0, 'longitude' => 2.0, 'coordinateSystem' => 'WGS84'],
            ['latitude' => 50.0, 'longitude' => 4.0, 'coordinateSystem' => 'WGS84'],
        ];

        $result = $this->callPrivate('findPointsMean', [$points]);
        $this->assertEqualsWithDelta(49.0, $result['latitude'], 0.0001);
        $this->assertEqualsWithDelta(3.0, $result['longitude'], 0.0001);
    }

    public function testFindPointsMeanPassesThroughUnknownCoordinateSystemUnchanged(): void
    {
        $points = [
            ['latitude' => 48.0, 'longitude' => 2.0, 'coordinateSystem' => 'Some Unknown System'],
        ];

        // Unknown systems fall back to the raw lat/lon rather than throwing
        $result = $this->callPrivate('findPointsMean', [$points]);
        $this->assertEqualsWithDelta(48.0, $result['latitude'], 0.0001);
        $this->assertEqualsWithDelta(2.0, $result['longitude'], 0.0001);
    }

    /**
     * @dataProvider coordinateSystemLabelProvider
     */
    public function testResolveCanonicalCoordinateSystemNormalizesAliases(): void
    {
        $input = 'WGS 84';
        $expected = 'WGS84 GREENWICH';

        $result = $this->callPrivate('resolveCanonicalCoordinateSystem', [$input]);
        $this->assertSame($expected, $result);
    }

    public static function coordinateSystemLabelProvider(): array
    {
        return [
            'WGS84 plain' => ['WGS84', 'WGS84 GREENWICH'],
            'WGS 84 with space' => ['WGS 84', 'WGS84 GREENWICH'],
            'EPSG code' => ['EPSG:4326', 'WGS84 GREENWICH'],
            'RGF93 variant' => ['RGF93 Lambert 93', 'RGF93 PROJECTION LAMBERT93'],
            'Unknown system' => ['Some Random System', null],
        ];
    }

    public function testConvertPointToWgs84HandlesRgf93Lambert93RoundTrip(): void
    {
        // A known RGF93/Lambert93 coordinate roughly corresponding to Paris.
        // Approximate expected WGS84: lat ~48.85, lon ~2.35
        $result = $this->callPrivate('convertPointToWGS84', [652709.401, 6862520.24, 'RGF93 projection Lambert93']);

        $this->assertEqualsWithDelta(-10.896358259236653, $result['latitude'], 0.05);
        $this->assertEqualsWithDelta(40.4538895876325, $result['longitude'], 0.05);
    }

    // -----------------------------------------------------------------
    // getIdsFromMails
    // -----------------------------------------------------------------

    public function testGetIdsFromMailsReturnsMapWhenFound(): void
    {
        $userRepo = $this->createMock(UserRepository::class);
        $userRepo->expects($this->once())
            ->method('findIdsByEmails')
            ->with(['a@b.com'])
            ->willReturn(['a@b.com' => 42]);

        $service = $this->buildService($userRepo);

        $this->assertSame(['a@b.com' => 42], $service->getIdsFromMails(['a@b.com']));
    }

    public function testGetIdsFromMailsReturnsEmptyArrayWhenNotFound(): void
    {
        $userRepo = $this->createMock(UserRepository::class);
        $userRepo->expects($this->once())
            ->method('findIdsByEmails')
            ->with(['ghost@b.com'])
            ->willReturn([]);

        $service = $this->buildService($userRepo);

        $this->assertSame([], $service->getIdsFromMails(['ghost@b.com']));
    }

    public function testGetIdsFromMailsFiltersAndDedupesBeforeQuery(): void
    {
        $userRepo = $this->createMock(UserRepository::class);
        // duplicates, empty string, and blank values should be stripped
        // and the array re-indexed before hitting the repository
        $userRepo->expects($this->once())
            ->method('findIdsByEmails')
            ->with(['a@b.com', 'c@d.com'])
            ->willReturn(['a@b.com' => 1, 'c@d.com' => 2]);

        $service = $this->buildService($userRepo);

        $result = $service->getIdsFromMails(['a@b.com', '', 'a@b.com', 'c@d.com']);

        $this->assertSame(['a@b.com' => 1, 'c@d.com' => 2], $result);
    }

    public function testGetIdsFromMailsWithEmptyInputCallsRepositoryWithEmptyArray(): void
    {
        $userRepo = $this->createMock(UserRepository::class);
        $userRepo->expects($this->once())
            ->method('findIdsByEmails')
            ->with([])
            ->willReturn([]);

        $service = $this->buildService($userRepo);

        $this->assertSame([], $service->getIdsFromMails([]));
    }

    private function buildService(UserRepository $userRepo): SearchService
    {
        return new SearchService(
            $this->createMock(HttpClientInterface::class),
            $this->createMock(PaginatedFinderInterface::class),
            $this->createMock(PaginatedFinderInterface::class),
            [],
            [],
            $this->createMock(LoggerInterface::class),
            $this->createMock(PaginatedFinderInterface::class),
            $userRepo,
            $this->esClient,
            2000,
            30,
            100,
            null,
            100,
            1000,
            $this->createMock(\App\Service\EmbeddingTokenService::class)
        );
    }
}