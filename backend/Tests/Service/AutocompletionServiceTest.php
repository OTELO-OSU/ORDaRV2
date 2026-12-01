<?php

namespace App\Tests\Service;

use App\Service\AutocompletionService;
use FOS\ElasticaBundle\Finder\PaginatedFinderInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class AutocompletionServiceTest extends TestCase
{
    private PaginatedFinderInterface&MockObject $finder;
    private PaginatedFinderInterface&MockObject $userFinder;
    private AutocompletionService $service;

    protected function setUp(): void
    {
        $this->finder = $this->createMock(PaginatedFinderInterface::class);
        $this->userFinder = $this->createMock(PaginatedFinderInterface::class);
        $this->service = new AutocompletionService($this->finder, $this->userFinder);
    }

    /**
     * Builds a lightweight fake "dataset document" exposing only the methods
     * AutocompletionService actually calls: getMetadata() and getCategories().
     */
    private function fakeDatasetItem(array $metadata, array $categoryNames = []): object
    {
        $categories = array_map(function (string $name) {
            return new class($name) {
                public function __construct(private string $name)
                {
                }

                public function getName(): string
                {
                    return $this->name;
                }
            };
        }, $categoryNames);

        return new class($metadata, $categories) {
            public function __construct(private array $metadata, private array $categories)
            {
            }

            public function getMetadata(): array
            {
                return $this->metadata;
            }

            public function getCategories(): object
            {
                return new class($this->categories) {
                    public function __construct(private array $categories)
                    {
                    }

                    public function toArray(): array
                    {
                        return $this->categories;
                    }
                };
            }
        };
    }

    /**
     * Builds a fake "user document" exposing the getters used by
     * getUsersSuggestions()/maskedEmail().
     */
    private function fakeUserItem(
        string $id,
        string $name,
        string $firstname,
        ?string $orcidSub,
        ?string $institution,
        string $email
    ): object {
        return new class($id, $name, $firstname, $orcidSub, $institution, $email) {
            public function __construct(
                private string $id,
                private string $name,
                private string $firstname,
                private ?string $orcidSub,
                private ?string $institution,
                private string $email
            ) {
            }

            public function getId(): string
            {
                return $this->id;
            }

            public function getName(): string
            {
                return $this->name;
            }

            public function getFirstname(): string
            {
                return $this->firstname;
            }

            public function getOrcidSub(): ?string
            {
                return $this->orcidSub;
            }

            public function getInstitution(): ?string
            {
                return $this->institution;
            }

            public function getEmail(): string
            {
                return $this->email;
            }
        };
    }

    // ---------------------------------------------------------------------
    // getSuggestions()
    // ---------------------------------------------------------------------

    public function testGetSuggestionsReturnsEmptyArrayWhenQueryTooShort(): void
    {
        $this->finder->expects($this->never())->method('find');

        $this->assertSame([], $this->service->getSuggestions('a'));
    }

    public function testGetSuggestionsReturnsEmptyArrayWhenQueryIsOnlyWhitespace(): void
    {
        $this->finder->expects($this->never())->method('find');

        $this->assertSame([], $this->service->getSuggestions('   '));
    }

    public function testGetSuggestionsReturnsUniqueTitlesAndCategories(): void
    {
        $items = [
            $this->fakeDatasetItem(['title' => 'Climate Data'], ['Environment']),
            $this->fakeDatasetItem(['title' => 'Climate Trends'], ['Environment']),
            $this->fakeDatasetItem(['title' => ''], ['Biology']),
        ];

        $this->finder->expects($this->once())
            ->method('find')
            ->willReturn($items);

        $result = $this->service->getSuggestions('clim');

        $this->assertContains('Climate Data', $result);
        $this->assertContains('Climate Trends', $result);
        $this->assertContains('Environment', $result);
        $this->assertContains('Biology', $result);
        // Duplicates ("Environment" appears twice) must be collapsed.
        $this->assertSame(array_unique($result), $result);
    }

    public function testGetSuggestionsRespectsLimit(): void
    {
        $items = [];
        for ($i = 0; $i < 20; $i++) {
            $items[] = $this->fakeDatasetItem(['title' => "Title $i"]);
        }

        $this->finder->method('find')->willReturn($items);

        $result = $this->service->getSuggestions('title', 5);

        $this->assertCount(5, $result);
    }

    public function testGetSuggestionsReturnsEmptyArrayWhenNoResults(): void
    {
        $this->finder->method('find')->willReturn([]);

        $this->assertSame([], $this->service->getSuggestions('nomatch'));
    }

    // ---------------------------------------------------------------------
    // getUsersSuggestions()
    // ---------------------------------------------------------------------

    public function testGetUsersSuggestionsReturnsEmptyArrayWhenQueryTooShort(): void
    {
        $this->userFinder->expects($this->never())->method('find');

        $this->assertSame([], $this->service->getUsersSuggestions('a'));
    }

    public function testGetUsersSuggestionsMasksEmailAddresses(): void
    {
        $items = [
            $this->fakeUserItem('1', 'Doe', 'John', '0000-0001', 'MIT', 'john.doe@example.com'),
        ];

        $this->userFinder->method('find')->willReturn($items);

        $result = $this->service->getUsersSuggestions('John');

        $this->assertCount(1, $result);
        $this->assertSame('1', $result[0]['id']);
        $this->assertSame('Doe', $result[0]['name']);
        $this->assertSame('John', $result[0]['firstname']);
        $this->assertSame('0000-0001', $result[0]['orcid_sub']);
        $this->assertSame('MIT', $result[0]['institution']);
        $this->assertSame('***@example.com', $result[0]['email']);
    }

    public function testGetUsersSuggestionsThrowsForMalformedEmail(): void
    {
        $items = [
            $this->fakeUserItem('1', 'Doe', 'John', null, null, 'not-an-email'),
        ];

        $this->userFinder->method('find')->willReturn($items);

        $this->expectException(\InvalidArgumentException::class);

        $this->service->getUsersSuggestions('John');
    }

    public function testGetUsersSuggestionsReturnsEmptyArrayWhenNoResults(): void
    {
        $this->userFinder->method('find')->willReturn([]);

        $this->assertSame([], $this->service->getUsersSuggestions('nomatch'));
    }
}