<?php

namespace App\Tests\Service;

use App\Entity\Dataset;
use App\Entity\OutboxMessage;
use App\Entity\User;
use App\Repository\CategoryRepository;
use App\Repository\DatasetRepository;
use App\Repository\UserRepository;
use App\Service\DataSetService;
use App\Service\EmbeddingTokenService;
use App\Service\MailService;
use App\Service\OutBoxStatusUpdater;
use App\Service\SearchService;
use Doctrine\ORM\EntityManagerInterface;
use FOS\ElasticaBundle\Finder\PaginatedFinderInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

class DatasetContributorsTest extends TestCase
{
    private DataSetService $service;
    private User $matched;
    private User $other;
    private string $uploadDir;
    private mixed $oldUploadDir;
    private mixed $oldEmbeddingUrl;

    protected function setUp(): void
    {
        $this->matched = (new User())->setEmail('matched@example.test');
        $this->other = (new User())->setEmail('other@example.test');
        $users = $this->createStub(UserRepository::class);
        $users->method('findOneBy')->willReturnCallback(fn (array $criteria) => match ($criteria['email']) {
            'matched@example.test' => $this->matched,
            'other@example.test' => $this->other,
            default => null,
        });
        $datasets = $this->createStub(DatasetRepository::class);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturnCallback(
            static fn (string $class) => $class === User::class ? $users : $datasets
        );
        $em->method('persist')->willReturnCallback(static function (object $entity): void {
            if ($entity instanceof Dataset || $entity instanceof OutboxMessage) {
                (new \ReflectionProperty($entity, 'id'))->setValue($entity, 1);
            }
        });
        $response = $this->createStub(ResponseInterface::class);
        $response->method('toArray')->willReturn(['embedding' => array_fill(0, 384, 0.1)]);
        $http = $this->createStub(HttpClientInterface::class);
        $http->method('request')->willReturn($response);
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static fn (object $message) => new Envelope($message));
        $finder = $this->createStub(PaginatedFinderInterface::class);
        $finder->method('find')->willReturn([]);
        $this->service = new DataSetService(
            $em, $http, $this->createStub(LoggerInterface::class),
            $this->createStub(CategoryRepository::class), $finder,
            $this->createStub(MailService::class), $this->createStub(SearchService::class),
            $this->createStub(EmbeddingTokenService::class), $bus,
            $this->createStub(OutBoxStatusUpdater::class), $this->createStub(\Elastica\Client::class),
            $this->createStub(\App\Service\DataciteRegistrar::class)
        );
        $this->oldUploadDir = $_ENV['UPLOAD_DIR'] ?? null;
        $this->oldEmbeddingUrl = $_ENV['EMBEDDING_URL'] ?? null;
        $this->uploadDir = sys_get_temp_dir() . '/ordar-contributors-' . bin2hex(random_bytes(8));
        $_ENV['UPLOAD_DIR'] = $this->uploadDir;
        $_ENV['EMBEDDING_URL'] = 'http://embedding.test';
    }

    protected function tearDown(): void
    {
        foreach (['/DRAFT/1', '/DRAFT', '/10.1234/example', '/10.1234'] as $directory) {
            if (is_dir($this->uploadDir . $directory)) {
                rmdir($this->uploadDir . $directory);
            }
        }
        if (is_dir($this->uploadDir)) {
            rmdir($this->uploadDir);
        }
        if ($this->oldUploadDir === null) unset($_ENV['UPLOAD_DIR']);
        else $_ENV['UPLOAD_DIR'] = $this->oldUploadDir;
        if ($this->oldEmbeddingUrl === null) unset($_ENV['EMBEDDING_URL']);
        else $_ENV['EMBEDDING_URL'] = $this->oldEmbeddingUrl;
    }

    public function testDraftAndPublicationLinkOnlyMatchedContributors(): void
    {
        $data = [
            'doi' => '10.1234/example',
            'contributors' => [
                ['firstname' => 'matched', 'email' => ' matched@example.test '],
                ['email' => 'matched@example.test'],
                ['email' => 'missing@example.test'],
                ['email' => ''],
                ['firstname' => 'No email'],
            ],
        ];
        foreach ([$this->service->CreateDraft($data), $this->service->createDatasetFromData($data, 1)] as $dataset) {
            self::assertSame([$this->matched], $dataset->getContributors()->toArray());
            self::assertCount(0, $dataset->getUsers());
            self::assertCount(5, $dataset->getMetadata()['contributors']);
        }
    }

    public function testDraftUpdateReplacesContributorAssociations(): void
    {
        $dataset = (new Dataset())->setDoi('DRAFT-1')->setVersion('v0');
        $dataset->addContributor($this->matched);
        $this->service->updateDraft($dataset, ['contributors' => [['email' => 'other@example.test']]], false, 1);
        self::assertSame([$this->other], array_values($dataset->getContributors()->toArray()));
        $this->service->updateDraft($dataset, ['contributors' => []], false, 1);
        self::assertCount(0, $dataset->getContributors());
    }

    public function testNewVersionReplacesContributorsWithoutMutatingOriginal(): void
    {
        $dataset = (new Dataset())->setDoi('10.1234/example')->setVersion('v1')
            ->setMetadata(['accessType' => 'Closed']);
        $dataset->addContributor($this->matched);
        $new = $this->service->addVersion($dataset, [
            'accessType' => 'Closed',
            'contributors' => [['email' => 'other@example.test']],
        ], 1);
        self::assertSame([$this->matched], $dataset->getContributors()->toArray());
        self::assertSame([$this->other], array_values($new->getContributors()->toArray()));
    }

    public function testClonePreservesContributorsWithoutSharingCollection(): void
    {
        $dataset = new Dataset();
        $dataset->addContributor($this->matched);
        $clone = clone $dataset;
        self::assertSame([$this->matched], $clone->getContributors()->toArray());
        $clone->removeContributor($this->matched);
        self::assertSame([$this->matched], $dataset->getContributors()->toArray());
    }
}
