<?php

namespace App\Repository;

use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordUpgraderInterface;

/**
 * @extends ServiceEntityRepository<User>
 *
 * @implements PasswordUpgraderInterface<User>
 *
 * @method User|null find($id, $lockMode = null, $lockVersion = null)
 * @method User|null findOneBy(array $criteria, array $orderBy = null)
 * @method User[]    findAll()
 * @method User[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class UserRepository extends ServiceEntityRepository implements PasswordUpgraderInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, User::class);
    }

    /**
     * Used to upgrade (rehash) the user's password automatically over time.
     */
    public function upgradePassword(PasswordAuthenticatedUserInterface $user, string $newHashedPassword): void
    {
        if (!$user instanceof User) {
            throw new UnsupportedUserException(sprintf('Instances of "%s" are not supported.', $user::class));
        }

        $user->setPassword($newHashedPassword);
        $this->getEntityManager()->persist($user);
        $this->getEntityManager()->flush();
    }

    /**
     * Resolves a list of user IDs by their email addresses.
     *
     * @param string[] $emails
     * @return array<string, int> Map email => id
     */
    public function findIdsByEmails(array $emails): array
    {
        if (empty($emails)) {
            return [];
        }

        $rows = $this->createQueryBuilder('u')
            ->select('u.id', 'u.email')
            ->where('u.email IN (:emails)')
            ->setParameter('emails', $emails)
            ->getQuery()
            ->getResult();

        $map = [];
        foreach ($rows as $row) {
            $map[$row['email']] = $row['id'];
        }

        return $map;
    }

    /**
     * @param int[]|null $scopedUserIds Users a restricted admin may see (from the domain lookup); null means no restriction
     */
    public function findPaginatedForAdmin(?array $scopedUserIds, ?string $search, int $offset, int $limit, string $sortField, bool $sortAsc): array
    {
        $qb = $this->createQueryBuilder('u');

        if ($scopedUserIds !== null) {
            if ($scopedUserIds === []) {
                return ['items' => [], 'total' => 0];
            }
            $qb->andWhere('u.id IN (:scopedIds)')->setParameter('scopedIds', $scopedUserIds);
        }

        if ($search) {
            $qb->andWhere('(LOWER(u.name) LIKE :s OR LOWER(u.firstname) LIKE :s OR LOWER(u.email) LIKE :s)')
            ->setParameter('s', '%' . mb_strtolower($search) . '%');
        }

        // Clone AVANT d'ajouter l'orderBy/limit : le clone hérite des mêmes filtres
        // (WHERE + paramètres) mais on remplace le SELECT par un COUNT.
        $total = (int) (clone $qb)
            ->select('COUNT(u.id)')
            ->getQuery()
            ->getSingleScalarResult();

        $allowedSort = ['name', 'firstname', 'email'];
        $qb->orderBy('u.' . (in_array($sortField, $allowedSort, true) ? $sortField : 'name'), $sortAsc ? 'ASC' : 'DESC')
        ->setFirstResult($offset)
        ->setMaxResults($limit);

        return [
            'items' => $qb->getQuery()->getResult(),
            'total' => $total,
        ];
    }
}
