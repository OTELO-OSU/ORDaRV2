<?php

namespace App\Security\Voter;

use App\Entity\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

final class UserManagementVoter extends Voter
{
    public const LIST = 'USER_MANAGEMENT_LIST';
    public const MANAGE = 'USER_MANAGEMENT_MANAGE';
    public const ASSIGN_ADMIN_ROLE = 'USER_MANAGEMENT_ASSIGN_ADMIN_ROLE';

    /**
     * Determines if the voter supports the given attribute and subject.
     *
     * @param string $attribute The attribute to check.
     * @param mixed $subject The subject to check.
     * @return bool True if the voter supports the attribute and subject, false otherwise.
     */
    protected function supports(string $attribute, mixed $subject): bool
    {
        if ($attribute === self::LIST) {
            return true;
        }

        if (!in_array($attribute, [self::MANAGE, self::ASSIGN_ADMIN_ROLE], true)) {
            return false;
        }

        return $subject instanceof User;
    }

    /**
     * Votes on the attribute for the given subject.
     *
     * @param string $attribute The attribute to check.
     * @param mixed $subject The subject to check.
     * @param TokenInterface $token The security token.
     * @return bool True if the vote is positive, false otherwise.
     */
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token): bool
    {
        $actor = $token->getUser();
        if (!$actor instanceof User) {
            return false;
        }

        if (in_array('ROLE_ADMIN', $actor->getRoles(), true)) {
            return true;
        }

        if ($attribute === self::ASSIGN_ADMIN_ROLE) {
            return false;
        }

        if (!in_array('ROLE_RESTRICTED_ADMIN', $actor->getRoles(), true)) {
            return false;
        }

        if ($attribute === self::LIST) {
            return true;
        }

        if (!$subject instanceof User) {
            return false;
        }

        $targetRoles = $subject->getRoles();
        if (in_array('ROLE_ADMIN', $targetRoles, true)
            || in_array('ROLE_RESTRICTED_ADMIN', $targetRoles, true)) {
            return false;
        }

        return $this->sharesScientificDomain($actor, $subject);
    }

    /**
     * Checks if the given actor shares a scientific domain with the target user.
     *
     * @param User $actor The actor user.
     * @param User $target The target user.
     * @return bool True if they share a scientific domain, false otherwise.
     */
    private function sharesScientificDomain(User $actor, User $target): bool
    {
        $actorFields = $this->normalizeFields($actor->getResearchField());
        $targetFields = $this->normalizeFields($target->getResearchField());

        if ($actorFields === [] || $targetFields === []) {
            return false;
        }

        return array_intersect($actorFields, $targetFields) !== [];
    }

    /**
     * Normalizes the research fields array by filtering out non-scalar values and ensuring uniqueness.
     * 
     * @param array<int|string>|null $fields
     * @return array<string>
     */
    private function normalizeFields(?array $fields): array
    {
        if ($fields === null) {
            return [];
        }

        $normalized = [];
        foreach ($fields as $field) {
            if (is_scalar($field)) {
                $normalized[] = (string) $field;
            }
        }

        return array_values(array_unique($normalized));
    }
}