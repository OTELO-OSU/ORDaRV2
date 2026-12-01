<?php

namespace App\Tests\Controller;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use App\Entity\Category;

/**
 * @group integration
 */
class DataSetControllerTest extends WebTestCase
{
    public function testShowReturns404WhenDraftParamMissing(): void
    {
        $client = static::createClient();
        $client->request('GET', '/api/data/show/10.1234,abcd');

        $this->assertResponseStatusCodeSame(404);
    }

    public function testDbModifyRequiresAuth(): void
    {
        $client = static::createClient();
        $client->request('POST', '/api/data/db-modify', [], [], [
            'CONTENT_TYPE' => 'application/json',
        ], json_encode(['id' => 1, 'key' => 'license', 'value' => 'CC-BY']));

        $this->assertResponseStatusCodeSame(401); // or 403 depending on your entry point
    }

    public function testDbModifyUpdatesLicenseAsOwner(): void
    {
        $client = static::createClient();
        $container = static::getContainer();

        $datasetServiceMock = $this->createMock(\App\Service\DataSetService::class);
        $datasetServiceMock->method('updateDataciteVersion');
        $datasetServiceMock->method('notifySubscribers');
        $container->set(\App\Service\DataSetService::class, $datasetServiceMock);

        $userRepository = $container->get(\App\Repository\UserRepository::class);
        $user = $userRepository->findOneBy(['email' => 'test@test12.fr']);
        $client->loginUser($user);

        // create a dataset owned by this user instead of assuming id 4430 exists
        $em = static::getContainer()->get('doctrine')->getManager();
        $dataset = new \App\Entity\Dataset();
        $dataset->setDoi('10.9999/test-doi');
        $dataset->setVersion('v1');
        $dataset->setCreatedAt(new \DateTimeImmutable('2024-03-15'));
        $dataset->setUpdatedAt(new \DateTimeImmutable('2024-04-01'));

        $categoryRepository = $container->get(\App\Repository\CategoryRepository::class);
        $category = $categoryRepository->findOneBy(['name' => 'Geology']);
        if (!$category) {
            $category = new Category();
            $category->setName('Geology');
            $em->persist($category);
        }
        $dataset->addCategory($category);
        $dataset->addUser($user);

        $dataset->setDoc([
            ['original' => 'samples.csv', 'saved' => 'samples_x1.csv'],
            ['original' => 'readme.pdf', 'saved' => 'readme_x2.pdf'],
        ]);

        $dataset->setReviewed(false);

        $dataset->setMetadata([
            'title' => 'Soil erosion measurements 2023',
            'subtitle' => 'A regional survey',
            'description' => 'Detailed measurements of soil erosion across sample sites.',
            'language' => 'English',
            'license' => 'Attribution',
            'publisher' => '3',
            'auteur' => [
                [
                    'firstname' => 'Marie',
                    'lastname' => 'Curie',
                    'orcid' => '0000-0001-2345-6789',
                    'institution' => '3',
                ],
            ],
            'keywords' => ['erosion', 'soil'],
            'sampleType' => ['soil'],
            "citationDoi" => [["doi" => "10.5555/other-dataset","author" => "Curie, Marie", "title" => "Related dataset"]],
            'igsn' => 'IGSN12345',
            'fundings' => ['7'],
        ]);
        $em->persist($dataset);
        $em->flush();

        $client->request('POST', '/api/data/db-modify', [], [], [
            'CONTENT_TYPE' => 'application/json',
        ], json_encode(['id' => $dataset->getId(), 'key' => 'license', 'value' => 'CC-BY']));

        $this->assertResponseIsSuccessful();
        $response = json_decode($client->getResponse()->getContent(), true);
        $this->assertSame('Dataset updated successfully', $response['message']);
        $this->assertSame('10.9999/test-doi', $response['doi']);
    }
}