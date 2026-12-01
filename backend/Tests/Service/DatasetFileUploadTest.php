<?php

namespace App\Tests\Service;

use App\Exception\InternalErrorException;
use App\Service\DataSetService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\File\UploadedFile;

class DatasetFileUploadTest extends TestCase
{
    private string $uploadDir;
    private DataSetService $service;
    private mixed $previousUploadDir;

    protected function setUp(): void
    {
        $this->uploadDir = sys_get_temp_dir() . '/dataset_upload_' . bin2hex(random_bytes(8));
        mkdir($this->uploadDir);
        $this->previousUploadDir = $_ENV['UPLOAD_DIR'] ?? null;
        $_ENV['UPLOAD_DIR'] = $this->uploadDir;

        $reflection = new \ReflectionClass(DataSetService::class);
        $this->service = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('logger')->setValue($this->service, new NullLogger());
    }

    protected function tearDown(): void
    {
        foreach (glob($this->uploadDir . '/*') as $path) {
            unlink($path);
        }
        rmdir($this->uploadDir);
        if ($this->previousUploadDir === null) {
            unset($_ENV['UPLOAD_DIR']);
        } else {
            $_ENV['UPLOAD_DIR'] = $this->previousUploadDir;
        }
    }

    public function testZipWithTextSignatureIsPersistedByBuildDocList(): void
    {
        $zip = base64_decode('UEsDBBQAAAAAAARQbF0qpv9dKAAAACgAAAAIAAAAZGF0YS50eHRiaW5hcnkgZGF0YSBjb250YWluaW5nIDw/PSBpbiBhbiBhcmNoaXZlUEsBAhQDFAAAAAAABFBsXSqm/10oAAAAKAAAAAgAAAAAAAAAAAAAAIABAAAAAGRhdGEudHh0UEsFBgAAAAABAAEANgAAAE4AAAAAAA==', true);
        $file = $this->upload('archive.ZIP', $zip);

        $method = new \ReflectionMethod(DataSetService::class, 'buildDocList');
        $docs = $method->invoke($this->service, ['datasetFiles' => [$file]], [], '10.1234/test', '10.1234/test', $this->uploadDir);

        self::assertCount(1, $docs);
        self::assertSame('archive.ZIP', $docs[0]['original']);
        self::assertSame($zip, file_get_contents($this->uploadDir . '/' . $docs[0]['saved']));
    }

    public function testTextUploadStillRejectsEmbeddedCode(): void
    {
        $file = $this->upload('data.txt', 'Text containing <?= a signature');

        try {
            $this->persist($file);
            self::fail('Text containing an embedded-code signature must be rejected.');
        } catch (InternalErrorException) {
            self::assertSame([], glob($this->uploadDir . '/*'));
        }
    }

    public function testZipExtensionStillRequiresZipMimeType(): void
    {
        $file = $this->upload('fake.zip', 'This is plain text, not a ZIP archive.');

        $this->expectException(InternalErrorException::class);
        $this->persist($file);
    }

    private function upload(string $name, string $contents): UploadedFile
    {
        $path = tempnam($this->uploadDir, 'incoming_');
        file_put_contents($path, $contents);

        return new UploadedFile($path, $name, null, null, true);
    }

    private function persist(UploadedFile $file): string
    {
        $method = new \ReflectionMethod(DataSetService::class, 'securePersistUploadedFile');
        return $method->invoke($this->service, $file, $this->uploadDir);
    }
}
