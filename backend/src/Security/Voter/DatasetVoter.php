<?php

namespace App\Security\Voter;

use App\Entity\User;
use Doctrine\Common\Collections\Collection;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

final class DatasetVoter extends Voter
{
    public const VIEW = 'DATASET_VIEW'; // Allows viewing of a dataset, including its metadata and files.
    public const EDIT = 'DATASET_EDIT'; // Allows editing of a dataset, including its metadata and files.
    public const DELETE = 'DATASET_DELETE'; // Allows deletion of a dataset, including its metadata and files.
    public const REVIEW = 'DATASET_REVIEW'; // Allows reviewing of a dataset, including its metadata and files.
    public const REVIEW_ANY = 'DATASET_REVIEW_ANY'; // Allows reviewing of any dataset, including its metadata and files.
    public const ACCESS_MANAGE = 'DATASET_ACCESS_MANAGE'; // Allows managing access to a dataset, including its metadata and files.
    public const DELETE_DRAFT = 'DATASET_DELETE_DRAFT'; // Allows deletion of a draft dataset, including its metadata and files.

    /**
     * Determines if the voter supports the given attribute and subject.
     * 
     * @param string $attribute The attribute to check.
     * @param mixed $subject The subject to check.
     * @return bool True if the voter supports the attribute and subject, false otherwise.
     */
    protected function supports(string $attribute, mixed $subject): bool
    {
        if (!in_array($attribute, [self::VIEW, self::EDIT, self::DELETE, self::REVIEW, self::REVIEW_ANY, self::ACCESS_MANAGE, self::DELETE_DRAFT], true)) {
            return false;
        }

        if ($attribute === self::REVIEW_ANY) {
            return true;
        }


        if (!is_object($subject)) {
            return false;
        }

        return method_exists($subject, 'getUsers') && method_exists($subject, 'getCategories');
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
        $user = $token->getUser();

        if (!$user instanceof User) {
            return false;
        }

        $roles = $user->getRoles();
        if (in_array('ROLE_ADMIN', $roles, true)) {
            return true;
        }

        if ($attribute === self::REVIEW_ANY) {
            return in_array('ROLE_RESTRICTED_ADMIN', $roles, true) || in_array('ROLE_REVIEWER', $roles, true);
        }

        $isAuthor = $this->isAuthor($subject, $user);
        $sharesDomain = $this->sharesScientificDomain($subject, $user);
        $asAccess = $this->userInAccessList($subject, $user);

        if ($isAuthor) {
            return $attribute === self::VIEW || $attribute === self::EDIT || $attribute === self::ACCESS_MANAGE || $attribute === self::DELETE_DRAFT;
        }

        if ($asAccess){
            return $attribute === self::VIEW;
        }
        if (in_array('ROLE_RESTRICTED_ADMIN', $roles, true)) {
            if ($attribute === self::VIEW || $attribute === self::EDIT || $attribute === self::ACCESS_MANAGE || $attribute === self::DELETE || $attribute === self::REVIEW || $attribute === self::REVIEW_ANY) {
                return $sharesDomain || $isAuthor;
            }

            return $sharesDomain;
        }

        if (in_array('ROLE_REVIEWER', $roles, true)) {
            return ($attribute === self::VIEW || $attribute === self::REVIEW || $attribute === self::REVIEW_ANY) && $sharesDomain;
        }

        return false;
    }

    /**
     * Checks if user is in access list of the dataset
     * 
     * @param object $dataset   the dataset that is accessed
     * @param User $user the user asking for access
     * @return bool True if user is in the accesslist and thus can access dataset
     */
    private function userInAccessList(object $dataset, User $user): bool
    {
        $accessList = $dataset->getAccessList();
        if(!$accessList) return false;
        return in_array($user->getId(), $accessList);
    }

    /**
     * Checks if the given user is the author of the dataset-like object.
     * 
     * @param object $datasetLike The dataset-like object to check.
     * @param User $user The user to check.
     * @return bool True if the user is the author, false otherwise.
     */
    private function isAuthor(object $datasetLike, User $user): bool
    {
        $userId = $user->getId();
        if ($userId === null) {
            return false;
        }

        $datasetUsers = $datasetLike->getUsers();
        if (!$datasetUsers instanceof Collection) {
            return false;
        }

        foreach ($datasetUsers as $datasetUser) {
            if ($datasetUser instanceof User && $datasetUser->getId() === $userId) {
                return true;
            }
        }

        return false;
    }

    /**
     * Checks if the given user shares a scientific domain with the dataset-like object.
     *
     * @param object $datasetLike The dataset-like object to check.
     * @param User $user The user to check.
     * @return bool True if the user shares a scientific domain, false otherwise.
     */
    private function sharesScientificDomain(object $datasetLike, User $user): bool
    {
        $researchFields = $user->getResearchField() ?? [];
        $userFieldIds = [];
        foreach ($researchFields as $fieldId) {
            if (is_scalar($fieldId)) {
                $userFieldIds[] = (string) $fieldId;
            }
        }

        if ($userFieldIds === []) {
            return false;
        }

        $datasetCategories = $datasetLike->getCategories();
        if (!$datasetCategories instanceof Collection) {
            return false;
        }

        $datasetFieldIds = [];
        foreach ($datasetCategories as $category) {
            if (!method_exists($category, 'getId')) {
                continue;
            }

            $categoryId = $category->getId();
            if ($categoryId !== null) {
                $datasetFieldIds[] = (string) $categoryId;
            }
        }

        if ($datasetFieldIds === []) {
            return false;
        }

        return array_intersect($userFieldIds, $datasetFieldIds) !== [];
    }
}