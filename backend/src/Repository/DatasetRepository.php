<?php

namespace App\Repository;

use App\Entity\Dataset;
use App\Entity\DatasetVersioning;
use App\Entity\DatasetDeactivated;
use app\Entity\DatasetViewStat;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Dataset>
 */
class DatasetRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Dataset::class);
    }

    /**
     * Find datasets with a failed registration, including legacy failures
     * whose DataCite sync state does not identify the operation.
     *
     * @return array<array{dataset_id: int|string}>
     */
    public function findFailedDataciteRegistrations(?string $doi = null): array
    {
        return $this->getEntityManager()->getConnection()->fetchAllAssociative(
            <<<'SQL'
                SELECT d.id AS dataset_id
                FROM dataset d
                WHERE (d.sync_state->'dataciteRegistration'->>'status' = 'failed'
                  OR (d.sync_state->'dataciteRegistration' IS NULL
                    AND d.sync_state->'datacite'->>'status' = 'failed'
                    AND COALESCE(d.sync_state->'datacite'->>'operation', 'register') = 'register'))
                  AND (CAST(:doi AS text) IS NULL OR d.doi = :doi)
                ORDER BY d.id
            SQL,
            ['doi' => $doi]
        );
    }

    /**
     * Return datasets whose embargo date is due on or before the provided day.
     *
     * The embargo date is stored in JSON metadata and may include a time portion,
     * so the comparison normalizes to the first 10 chars (YYYY-MM-DD).
     *
     * @return Dataset[]
     */
    public function findEmbargoesDueUpTo(DateTimeImmutable $day): array
    {
        $ids = $this->getEntityManager()
            ->getConnection()
            ->fetchFirstColumn(
                <<<'SQL'
                    SELECT id
                    FROM dataset
                    WHERE LOWER(COALESCE(metadata->>'accessType', '')) = :access_type
                      AND LEFT(COALESCE(metadata->>'embargoDate', ''), 10) ~ '^[0-9]{4}-[0-9]{2}-[0-9]{2}$'
                      AND LEFT(COALESCE(metadata->>'embargoDate', ''), 10) <= :embargo_date
                SQL,
                [
                    'access_type' => 'embargo',
                    'embargo_date' => $day->format('Y-m-d'),
                ]
            );

        if ($ids === []) {
            return [];
        }

        return $this->findBy(['id' => array_map('intval', $ids)]);
    }

    /**
     * Save a new version of Dataset.
     *
     * This method expects the original (old) Dataset and the newly-created Dataset
     * and will persist a DatasetVersioning entity built from the old dataset,
     * remove the old dataset row, persist the new dataset and flush.
     */
    public function saveNewVersion(Dataset $oldDataset, Dataset $newDataset): void
    {
        $em = $this->getEntityManager();
        // Persist the new dataset first so it has an ID required for versioning/DOI
        $em->persist($newDataset);
        $em->flush();

        // Create a versioning record from the old dataset
        $versioning = new DatasetVersioning();
        $versioning->setOriginalId($oldDataset->getId());
        $versioning->setNewerVersionId($newDataset->getId());
        $versioning->setVersionedAt(new \DateTimeImmutable());
        $versioning->setMetadata($oldDataset->getMetadata());
        $versioning->setDoc($oldDataset->getDoc());
        $versioning->setMetadataVector($oldDataset->getMetadataVector());
        $versioning->setDOI($oldDataset->getDOI());
        $versioning->setVersion($oldDataset->getVersion());
        $versioning->setCreatedAt($oldDataset->getCreatedAt());
        $versioning->setUpdatedAt($oldDataset->getUpdatedAt());
        $versioning->setReviewed($oldDataset->isReviewed());

        $versioning->setAccessList($oldDataset->getAccessList());
        
        foreach ($oldDataset->getUsers() as $user) {
            $versioning->addUser($user);
        }
        foreach ($oldDataset->getCategories() as $category) {
            $versioning->addCategory($category);
        }

        // Persist versioning and remove the old dataset
        $em->persist($versioning);
        $em->flush();

        $copyViewStat = $oldDataset->getViewStat();
        if ($copyViewStat !== null){
            $newVieswStat = new DatasetViewStat();
            $newVieswStat->setDatasetId($versioning->getId());
            $newVieswStat->setViewCount($copyViewStat->getViewCount());
            $newVieswStat->setUserIdList($copyViewStat->getUserIdList());
            $newVieswStat->setDownloadCount($copyViewStat->getDownloadCount());
            $newVieswStat->setDownloadList($copyViewStat->getDownloadList());
            $em->persist($newVieswStat);
            $em->flush();
            $versioning->setViewStat($newVieswStat);
        }
        
        $this->deleteDatasetUserRelations($oldDataset);
        $em->remove($oldDataset);
        $em->flush();
    }

    /**
     * Persist a deactivated dataset record and remove the original dataset.
     *
     * This ensures the deactivated row is written to the `datasetdeactivated` table
     * before the original row is removed from the `dataset` table.
     */
    public function saveDeactivated(Dataset $oldDataset): void
    {
        $em = $this->getEntityManager();

        $datasetDeactivated = new DatasetDeactivated();
        $datasetDeactivated->setOriginalId($oldDataset->getId());
        $datasetDeactivated->setCreatedAt($oldDataset->getCreatedAt());
        $datasetDeactivated->setUpdatedAt($oldDataset->getUpdatedAt());
        $datasetDeactivated->setVersion($oldDataset->getVersion());
        $datasetDeactivated->setMetadata($oldDataset->getMetadata());
        $datasetDeactivated->setDoc($oldDataset->getDoc());
        $datasetDeactivated->setMetadataVector($oldDataset->getMetadataVector());
        $datasetDeactivated->setDOI($oldDataset->getDOI());
        $datasetDeactivated->setDeactivatedAt(new \DateTimeImmutable());
        $datasetDeactivated->setReviewed($oldDataset->isReviewed());
        $datasetDeactivated->setViewStat($oldDataset->getViewStat());
        $datasetDeactivated->setAccessList($oldDataset->getAccessList());

        foreach ($oldDataset->getCategories() as $category) {
            $datasetDeactivated->addCategory($category);
        }

        foreach ($oldDataset->getUsers() as $user) {
            $datasetDeactivated->addUser($user);
        }

        // copy categories/users already set on $deactivated by caller
        $em->persist($datasetDeactivated);
        $this->deleteDatasetUserRelations($oldDataset);
        $em->remove($oldDataset);
        $em->flush();
    }

    /**
     * Delete all relations in the dataset_user join table for a given dataset.
     * 
     * @param Dataset $dataset The dataset for which to delete user relations.
     */
    private function deleteDatasetUserRelations(Dataset $dataset): void
    {
        $datasetId = $dataset->getId();
        if ($datasetId === null) {
            return;
        }

        $this->getEntityManager()
            ->getConnection()
            ->delete('dataset_user', ['dataset_id' => $datasetId]);
    }

    public function save(Dataset $entity, bool $flush = false): void
    {
        $this->getEntityManager()->persist($entity);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

}
