<?php

namespace App\Tests\Command;

use App\Entity\Dataset;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Requires a PostgreSQL test database.
 * @group integration
 */
class RetryDataciteRegistrationSelectionTest extends KernelTestCase
{
    public function testSelectsDatasetSyncFailuresWithoutOutboxRecords(): void
    {
        self::bootKernel();
        $em = static::getContainer()->get('doctrine')->getManager();
        $connection = $em->getConnection();
        $connection->executeStatement('CREATE TEMPORARY TABLE dataset (id INTEGER, doi TEXT, sync_state JSON)');

        try {
            $fixtures = [
                [1, '10.test/legacy', ['datacite' => ['status' => 'failed']]],
                [2, '10.test/register', ['datacite' => ['status' => 'failed', 'operation' => 'register']]],
                [3, '10.test/update', ['datacite' => ['status' => 'failed', 'operation' => 'update']]],
                [4, '10.test/separate', ['datacite' => ['status' => 'done', 'operation' => 'update'], 'dataciteRegistration' => ['status' => 'failed']]],
                [5, '10.test/done', ['datacite' => ['status' => 'done']]],
                [6, '10.test/updated', ['datacite' => ['status' => 'failed', 'operation' => 'update'], 'dataciteRegistration' => ['status' => 'done']]],
            ];
            foreach ($fixtures as [$id, $doi, $state]) {
                $connection->insert('dataset', ['id' => $id, 'doi' => $doi, 'sync_state' => json_encode($state, JSON_THROW_ON_ERROR)]);
            }

            $repository = $em->getRepository(Dataset::class);
            self::assertSame([1, 2, 4], array_map('intval', array_column($repository->findFailedDataciteRegistrations(), 'dataset_id')));
            self::assertSame([1], array_map('intval', array_column($repository->findFailedDataciteRegistrations('10.test/legacy'), 'dataset_id')));
            self::assertSame([], $repository->findFailedDataciteRegistrations('10.test/update'));
            self::assertSame([], $repository->findFailedDataciteRegistrations('10.test/missing'));
        } finally {
            $connection->executeStatement('DROP TABLE pg_temp.dataset');
        }
    }
}
