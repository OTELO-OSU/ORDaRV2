<?php

namespace App\Repository;

use App\Entity\MailToken;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<MailToken>
 *
 * @method MailToken|null find($id, $lockMode = null, $lockVersion = null)
 * @method MailToken|null findOneBy(array $criteria, array $orderBy = null)
 * @method MailToken[]    findAll()
 * @method MailToken[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class MailTokenRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MailToken::class);
    }
}
