<?php
namespace App\Service;

use Elastica\Query;
use Elastica\Query\BoolQuery;
use Elastica\Query\Prefix;
use FOS\ElasticaBundle\Finder\PaginatedFinderInterface;

/**
 * AutocompletionService - Provides real-time search suggestions for autocomplete UI
 *
 * Public Methods:
 * - getSuggestions()          : Get autocomplete suggestions based on query text prefix
 * - getUsersSuggestions()     : Get user autocomplete suggestions (name, firstname, email, ORCID)
 *
 * Private Methods:
 * - maskedEmail()             : Utility to mask email addresses for privacy
 *
 * Features:
 * - Prefix matching on document titles and descriptions
 * - Case-sensitive matching on flattened keyword fields
 * - Relevance ranking with title boost
 * - Applies a configurable result limit capped at 20 for responsive UI rendering
 * - Suggestion format includes title, description, category, and ID
 *
 * Implementation:
 * - Uses Elasticsearch prefix queries on flattened metadata fields
 * - Combines suggestions using bool should-clauses
 * - Boosts title matches for better ranking than description matches
 * - Limits to 10 results for performance and UI responsiveness
 *
 * Elasticsearch Strategy:
 * - No wildcard support on flattened fields (too expensive)
 * - Uses Prefix query with case-sensitive keyword matching
 * - Applies to metadata.title and metadata.description fields for dataset suggestions
 * - Applies to name, firstname, email, orcid_sub fields for user suggestions
 * - Returns structured suggestion objects with full metadata
 */
class AutocompletionService
{
    private PaginatedFinderInterface $finder;
    private PaginatedFinderInterface $userFinder;

    /**
     * Constructor.
     *
     * @param PaginatedFinderInterface $finder The Elasticsearch paginated finder
     */
    public function __construct(PaginatedFinderInterface $finder, PaginatedFinderInterface $userFinder)
    {
        $this->finder = $finder;
        $this->userFinder = $userFinder;
    }

    /**
     * Returns autocomplete suggestions based on partial query text.
     *
     * Searches across document titles and descriptions using prefix matching on
     * flattened fields. Note: prefix matching on flattened/keyword data is case-sensitive.
     * Returns top matches ordered by simple boosts (title > description).
     *
     * @param string $queryText The partial search query text
     * @param int    $limit     Maximum number of suggestions to return (default: 10)
     *
     * @return array An array of unique suggestion strings (titles and categories only)
     */
    public function getSuggestions(string $queryText, int $limit = 10): array
    {
        // Return empty if query is too short
        if (mb_strlen(trim($queryText)) < 3) {
            return [];
        }

        $limit = max(1, min($limit, 20));

        // Build prefix queries for title and description on flattened fields
        // Use multiple case variants and token-based prefixes to improve recall
        $boolQuery = new BoolQuery();

        $q = trim($queryText);
        $variants = array_values(array_unique([
            $q,
            mb_strtolower($q),
            mb_strtoupper($q),
            mb_convert_case($q, MB_CASE_TITLE, 'UTF-8'),
        ]));

        // Add prefixes for full query variants
        foreach ($variants as $v) {
            if ($v === '') { continue; }
            $boolQuery->addShould(new Prefix(['metadata.title' => ['value' => $v, 'boost' => 2.0]]));
            $boolQuery->addShould(new Prefix(['metadata.description' => ['value' => $v]]));
        }

        // Add prefixes for each token variant (e.g., multi-word inputs)
        $tokens = preg_split('/\s+/', $q) ?: [];
        foreach ($tokens as $t) {
            $t = trim($t);
            if ($t === '' || mb_strlen($t) < 2) { continue; }
            $tVars = array_values(array_unique([
                $t,
                mb_strtolower($t),
                mb_strtoupper($t),
                mb_convert_case($t, MB_CASE_TITLE, 'UTF-8'),
            ]));
            foreach ($tVars as $tv) {
                $boolQuery->addShould(new Prefix(['metadata.title' => ['value' => $tv, 'boost' => 2.0]]));
                $boolQuery->addShould(new Prefix(['metadata.description' => ['value' => $tv]]));
            }
        }

        // At least one of the should clauses must match
        $boolQuery->setMinimumShouldMatch(1);

        // Exclude draft documents (version = v0)
        $boolQuery->addMustNot(new Query\Term(['version' => 'v0']));
        $query = new Query($boolQuery);
        $query->setSize($limit);

        // Execute prefix search (single-shot)
        $results = $this->finder->find($query);

        // Collect unique suggestion values from titles and categories
        $seen = [];
        foreach ($results as $item) {
            $metadata = $item->getMetadata();
            $title = isset($metadata['title']) ? trim((string)$metadata['title']) : '';
            $categoryNames = array_map(fn($cat) => $cat->getName(), $item->getCategories()->toArray());
            $category = trim((string) implode(', ', $categoryNames));

            if ($title !== '') {
                $seen[$title] = true;
            }
            if ($category !== '') {
                $seen[$category] = true;
            }
        }

        // Convert to list and apply limit
        $uniqueValues = array_keys($seen);
        return array_slice($uniqueValues, 0, $limit);

        // // Format results for autocomplete UI
        // $suggestions = [];
        // foreach ($results as $item) {
        //     $metadata = $item->getMetadata();
        //     $suggestions[] = [
        //         'id' => $item->getId(),
        //         'title' => $metadata['title'] ?? 'Sans titre',
        //         'description' => $this->truncateDescription($metadata['description'] ?? ''),
        //         'auteurs' => $metadata['auteur'] ?? null,
        //         'category' => $categoryNames,
        //     ];
        // }

        // return $suggestions;
    }

    /**
     * Returns autocomplete suggestions of users based on partial query text.
     * 
     * @param string $queryText The partial search query text for author names
     * @param int    $limit     Maximum number of suggestions to return (default: 10)
     * @return array An array of unique author name suggestions matching the query prefix
     */
    public function getUsersSuggestions(string $queryText, int $limit = 10): array
    {
        // Return empty if query is too short
        if (strlen(trim($queryText)) < 2) {
            return [];
        }

        // Build prefix query for author names
        $boolQuery = new BoolQuery();
        $q = trim($queryText);
        $variants = array_values(array_unique([
            $q,
            mb_strtolower($q),
            mb_strtoupper($q),
            mb_convert_case($q, MB_CASE_TITLE, 'UTF-8'),
        ]));

        foreach ($variants as $v) {
            if ($v === '') { continue; }
            $boolQuery->addShould(new Prefix(['name' => $v]));
            $boolQuery->addShould(new Prefix(['firstname' => $v]));
            $boolQuery->addShould(new Prefix(['email' => $v]));
            $boolQuery->addShould(new Prefix(['orcid_sub' => $v]));
        }

        // At least one of the should clauses must match
        $boolQuery->setMinimumShouldMatch(1);

        // Execute prefix search (single-shot)
        $query = new Query($boolQuery);
        $query->setSize($limit);
        $results = $this->userFinder->find($query);

        // Format results for autocomplete UI
        $suggestions = [];
        foreach (array_values($results) as $item) {
            $suggestions[] = [
                'id' => $item->getId(),
                'name' => $item->getName(),
                'firstname' => $item->getFirstname(),
                'orcid_sub' => $item->getOrcidSub(),
                'institution' => $item->getInstitution(),
                'email' => $this->maskedEmail($item->getEmail()),
            ];
        }

        return $suggestions;
    }

    private function maskedEmail(string $email): string
    {
        // Simple email masking: replace middle characters with asterisks
        $parts = explode('@', $email);
        if (count($parts) !== 2) {
            throw new \InvalidArgumentException("Invalid email format: $email");
        }

        $domain = $parts[1];

        return "***@" . $domain;
    }
}
