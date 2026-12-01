<?php

namespace App\Service;

use Elastica\Index;
use Elastica\Query;
use Elastica\Query\BoolQuery;
use Elastica\Query\Terms;

/**
 * Finds users sharing scientific domains (research fields) with a given set of fields,
 * using the Elasticsearch "users" index.
 */
class UserDomainFinder
{
    private const MAX_RESULTS = 10000;

    public function __construct(private Index $usersIndex)
    {
    }

    /**
     * IDs of regular users (neither admin nor restricted admin) sharing at least one field.
     *
     * @param array<int|string> $fields
     * @return int[]
     */
    public function findUserIds(array $fields): array
    {
        $bool = $this->scopedQuery($fields);
        if ($bool === null) return [];

        $query = new Query($bool);
        $query->setSize(self::MAX_RESULTS);
        $query->setSource(false);

        $ids = [];
        foreach ($this->usersIndex->search($query)->getResults() as $result) {
            $ids[] = (int) $result->getId();
        }

        return $ids;
    }

    /**
     * Number of users in the domain scope still waiting on an admin action
     * (not verified, or without a researcher/reviewer role).
     *
     * @param array<int|string> $fields
     */
    public function countPending(array $fields): int
    {
        $bool = $this->scopedQuery($fields);
        if ($bool === null) return 0;

        $pending = new BoolQuery();
        $pending->setMinimumShouldMatch(1);
        $pending->addShould((new BoolQuery())->addMustNot(new Terms('roles', ['ROLE_VERIFIED'])));
        $pending->addShould((new BoolQuery())->addMustNot(new Terms('roles', ['ROLE_RESEARCHER', 'ROLE_REVIEWER'])));
        $bool->addFilter($pending);

        return $this->usersIndex->count(new Query($bool));
    }

    /**
     * Emails of the restricted admins sharing at least one field.
     *
     * @param array<int|string> $fields
     * @return string[]
     */
    public function findRestrictedAdminEmails(array $fields): array
    {
        $fields = $this->normalize($fields);
        if ($fields === []) return [];

        $bool = new BoolQuery();
        $bool->addFilter(new Terms('roles', ['ROLE_RESTRICTED_ADMIN']));
        $bool->addFilter(new Terms('research_field', $fields));

        $query = new Query($bool);
        $query->setSize(self::MAX_RESULTS);
        $query->setSource(['email']);

        $emails = [];
        foreach ($this->usersIndex->search($query)->getResults() as $result) {
            $email = $result->getSource()['email'] ?? null;
            if ($email) $emails[] = $email;
        }

        return array_values(array_unique($emails));
    }

    private function scopedQuery(array $fields): ?BoolQuery
    {
        $fields = $this->normalize($fields);
        if ($fields === []) return null;

        $bool = new BoolQuery();
        $bool->addFilter(new Terms('research_field', $fields));
        $bool->addMustNot(new Terms('roles', ['ROLE_ADMIN', 'ROLE_RESTRICTED_ADMIN']));

        return $bool;
    }

    /** @return string[] */
    private function normalize(array $fields): array
    {
        return array_values(array_unique(array_map('strval', array_filter($fields, 'is_scalar'))));
    }
}
