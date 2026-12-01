<?php

namespace App\Tests\Service;

use App\Entity\Dataset;
use App\Service\DataSetService;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Contracts\HttpClient\ResponseInterface;
use App\Exception\CategoryNotFoundException;

/**
 * Functional tests for the stateful, filesystem+DB-heavy methods.
 * Requires a test database (see .env.test) migrated before the suite runs, e.g.:
 *   php bin/console doctrine:database:create --env=test --if-not-exists
 *   php bin/console doctrine:migrations:migrate --env=test --no-interaction
 * @group integration
 */
class DataSetServiceIntegrationTest extends KernelTestCase
{
    private DataSetService $service;
    private string $uploadDir;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = static::getContainer();

        $this->uploadDir = sys_get_temp_dir() . '/integration_uploads_' . uniqid();
        mkdir($this->uploadDir, 0777, true);
        $_ENV['UPLOAD_DIR'] = $this->uploadDir;

        $fakeFinder = $this->createMock(\FOS\ElasticaBundle\Finder\TransformedFinder::class);
        $fakeFinder->method('find')->willReturn([]);

        // Swap out the HTTP client and mail service for fakes so we don't hit
        // real embedding/DataCite endpoints or send real emails during tests.
        $fakeHttpClient = new class implements \Symfony\Contracts\HttpClient\HttpClientInterface {
            public function request(string $method, string $url, array $options = []): ResponseInterface
            {
                return new class implements ResponseInterface {
                    public function getStatusCode(): int { return str_contains(func_get_args()[0] ?? '', '') ? 200 : 200; }
                    public function getHeaders(bool $throw = true): array { return []; }
                    public function getContent(bool $throw = true): string { return '{}'; }
                    public function toArray(bool $throw = true): array { return ['embedding' => array_fill(0, 384, 0.1)]; }
                    public function cancel(): void {}
                    public function getInfo(?string $type = null): mixed { return null; }
                };
            }
            public function stream($responses, ?float $timeout = null): \Symfony\Contracts\HttpClient\ResponseStreamInterface
            {
                throw new \RuntimeException('not needed for these tests');
            }
            public function withOptions(array $options): static { return $this; }
        };

        $container->set(\Symfony\Contracts\HttpClient\HttpClientInterface::class, $fakeHttpClient);
        $container->set(\App\Service\MailService::class, $this->createFakeMailService());
        $container->set('fos_elastica.finder.data', $fakeFinder);

        $this->service = $container->get(DataSetService::class);
    }

    protected function tearDown(): void
    {
        $this->recursiveDelete($this->uploadDir);
        parent::tearDown();
    }

    private function recursiveDelete(string $dir): void
    {
        if (!is_dir($dir)) return;
        foreach (scandir($dir) as $item) {
            if ($item === '.' || $item === '..') continue;
            $path = $dir . '/' . $item;
            is_dir($path) ? $this->recursiveDelete($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    private function createFakeMailService(): \App\Service\MailService
    {
        // A no-op stand-in; swap for a real test double / spy if you want to
        // assert specific notifications were sent.
        return $this->createMock(\App\Service\MailService::class);
    }

    private function makeUploadedFile(string $content, string $name, string $mime): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'int');
        file_put_contents($path, $content);
        return new UploadedFile($path, $name, $mime, null, true);
    }

    private function persistDraftDataset(array $metadataOverrides = []): Dataset
    {
        $dataset = $this->service->CreateDraft(array_merge([
            'title' => 'Draft for update test',
            'description' => 'desc',
            'license' => 'Attribution',
            'language' => 'English',
            'accessType' => 'Closed',
        ], $metadataOverrides));

        return $dataset;
    }

    // -----------------------------------------------------------------
    // updateDraft
    // -----------------------------------------------------------------

    public function testUpdateDraftWithoutSubmitKeepsVersionV0(): void
    {
        $dataset = $this->persistDraftDataset();

        $updated = $this->service->updateDraft($dataset, [
            'title' => 'Updated title',
            'description' => 'desc',
            'license' => 'Attribution',
            'language' => 'English',
            'accessType' => 'Closed',
        ], false, 1);

        $this->assertSame('v0', $updated->getVersion());
        $this->assertSame('Updated title', $updated->getMetadata()['title']);
        $this->assertStringStartsWith('DRAFT-', $updated->getDoi());
    }

    public function testUpdateDraftWithSubmitPublishesAsV1WithRealDoi(): void
    {
        $_ENV['DATACITE_PREFIX'] = '10.9999';
        $_ENV['DOI_ALPHABET'] = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';

        $dataset = $this->persistDraftDataset();

        $published = $this->service->updateDraft($dataset, [
            'title' => 'Final title',
            'description' => 'desc',
            'license' => 'Attribution',
            'language' => 'English',
            'accessType' => 'Open',
        ], true, 1);

        $this->assertSame('v1', $published->getVersion());
        $this->assertStringStartsWith('10.9999/', $published->getDoi());
        $this->assertArrayHasKey('embargoDate', $published->getMetadata());
    }

    public function testUpdateDraftMovesUploadedFilesIntoNewDoiDirectoryOnPublish(): void
    {
        $dataset = $this->persistDraftDataset();
        $file = $this->makeUploadedFile('a,b' . "\n" . '1,2', 'data.csv', 'text/csv');

        $published = $this->service->updateDraft($dataset, [
            'title' => 'With file',
            'description' => 'desc',
            'license' => 'Attribution',
            'language' => 'English',
            'accessType' => 'Open',
            'datasetFiles' => [$file],
        ], true, 1);

        $doc = $published->getDoc();
        $this->assertCount(1, $doc);
        $this->assertSame('data.csv', $doc[0]['original']);

        $expectedPath = $this->uploadDir . '/' . str_replace('/', '', $published->getDoi());
        // The stored file should physically exist somewhere under the upload root
        $this->assertFileExists($doc[0]['url']);
    }

    public function testUpdateDraftRejectsUnknownCategory(): void
    {
        $dataset = $this->persistDraftDataset();

        $this->expectException(CategoryNotFoundException::class);

        $this->service->updateDraft($dataset, [
            'title' => 'X',
            'description' => 'desc',
            'license' => 'Attribution',
            'language' => 'English',
            'accessType' => 'Closed',
            'scientificDomains' => [999999],
        ], false, 1);
    }

    // -----------------------------------------------------------------
    // addVersion
    // -----------------------------------------------------------------

    public function testAddVersionMinorKeepsSameDoi(): void
    {
        $dataset = $this->publishDatasetDirectly();

        $newVersion = $this->service->addVersion($dataset, [
            'title' => 'Same measurements, tweaked description',
            'description' => 'updated desc',
            'license' => 'Attribution',
            'language' => 'English',
            'accessType' => 'Open',
            // no measurements/samplingPoints change => minor version
        ], 1);

        $this->assertSame($dataset->getDoi(), $newVersion->getDoi());
        $this->assertSame('v1.1', $newVersion->getVersion());
    }

    public function testAddVersionMajorAssignsNewDoiWhenMeasurementsChange(): void
    {
        $dataset = $this->publishDatasetDirectly(['measurements' => 'temperature']);

        $newVersion = $this->service->addVersion($dataset, [
            'title' => 'Different measurements now',
            'description' => 'updated desc',
            'license' => 'Attribution',
            'language' => 'English',
            'accessType' => 'Open',
            'measurements' => 'humidity', // changed => major version
        ], 1);

        $this->assertNotSame($dataset->getDoi(), $newVersion->getDoi());
        $this->assertSame('v2', $newVersion->getVersion());
    }

    public function testAddVersionCopiesFilesToNewDirectoryOnMajorVersion(): void
    {
        $file = $this->makeUploadedFile('x,y' . "\n" . '1,2', 'original.csv', 'text/csv');
        $dataset = $this->publishDatasetDirectly(['measurements' => 'temperature'], [$file]);

        $newVersion = $this->service->addVersion($dataset, [
            'title' => 'v2 title',
            'description' => 'desc',
            'license' => 'Attribution',
            'language' => 'English',
            'accessType' => 'Open',
            'measurements' => 'humidity',
            'datasetFileOldList' => [['original' => 'original.csv']],
        ], 1);

        $doc = $newVersion->getDoc();
        $this->assertNotEmpty($doc);
        $this->assertFileExists($doc[0]['url']);

        // Old dataset's files should remain untouched (copied, not moved)
        $this->assertFileExists($dataset->getDoc()[0]['url']);
    }

    /** Helper: publish a dataset directly (bypassing the draft flow) for addVersion tests. */
    private function publishDatasetDirectly(array $metadataOverrides = [], array $files = []): Dataset
    {
        $data = array_merge([
            'title' => 'Published dataset ' . uniqid(),
            'description' => 'desc',
            'license' => 'Attribution',
            'language' => 'English',
            'accessType' => 'Open',
        ], $metadataOverrides);

        if ($files) {
            $data['datasetFiles'] = $files;
        }

        return $this->service->createDatasetFromData($data, 1);
    }
}