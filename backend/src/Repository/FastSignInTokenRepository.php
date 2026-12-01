<?php

namespace App\Repository;

use App\Entity\FastSignInToken;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<FastSignInToken>
 *
 * @method FastSignInToken|null find($id, $lockMode = null, $lockVersion = null)
 * @method FastSignInToken|null findOneBy(array $criteria, array $orderBy = null)
 * @method FastSignInToken[]    findAll()
 * @method FastSignInToken[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class FastSignInTokenRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, FastSignInToken::class);
    }
}
