<?php

namespace App\Repository;

use App\Entity\DatasetTokenAccess;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<DatasetTokenAccess>
 */
class DatasetTokenAccessRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, DatasetTokenAccess::class);
    }

    /**
     * Fetches all DatasetTokenAccess entities for the given dataset IDs and returns them in a map where the keys are the dataset IDs and the values are arrays of DatasetTokenAccess entities.
     *
     * @param int[] $datasetIds
     * @return array<int, DatasetTokenAccess[]> Map datasetId => tokens[]
     */
    public function findByDatasetIds(array $datasetIds): array
    {
        if (empty($datasetIds)) {
            return [];
        }

        $rows = $this->createQueryBuilder('t')
            ->where('t.datasetId IN (:datasetIds)')
            ->setParameter('datasetIds', $datasetIds)
            ->getQuery()
            ->getResult();

        $map = [];
        foreach ($rows as $token) {
            $map[$token->getDatasetId()][] = $token;
        }

        return $map;
    }
}
