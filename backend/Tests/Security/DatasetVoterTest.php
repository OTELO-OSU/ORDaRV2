<?php

namespace App\Tests\Security;

use App\Entity\User;
use App\Security\Voter\DatasetVoter;
use Doctrine\Common\Collections\ArrayCollection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

class DatasetVoterTest extends TestCase
{
    private DatasetVoter $voter;

    protected function setUp(): void
    {
        $this->voter = new DatasetVoter();
    }

    private function user(int $id, array $roles = [], array $fields = []): User
    {
        $user = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, $id);
        $user->setRoles($roles);
        $user->setResearchField($fields);
        return $user;
    }

    private function dataset(array $authors = [], array $categoryIds = [], ?array $accessList = null): object
    {
        $categories = array_map(fn (int $id) => new class($id) {
            public function __construct(private int $id) {}
            public function getId(): int { return $this->id; }
        }, $categoryIds);

        return new class(new ArrayCollection($authors), new ArrayCollection($categories), $accessList) {
            public function __construct(private ArrayCollection $users, private ArrayCollection $categories, private ?array $accessList) {}
            public function getUsers(): ArrayCollection { return $this->users; }
            public function getCategories(): ArrayCollection { return $this->categories; }
            public function getAccessList(): ?array { return $this->accessList; }
        };
    }

    private function granted(User $user, string $attribute, mixed $subject = null): bool
    {
        $token = new UsernamePasswordToken($user, 'main', $user->getRoles());
        return $this->voter->vote($token, $subject, [$attribute]) === VoterInterface::ACCESS_GRANTED;
    }

    private const ALL = [
        DatasetVoter::VIEW, DatasetVoter::EDIT, DatasetVoter::DELETE, DatasetVoter::REVIEW,
        DatasetVoter::ACCESS_MANAGE, DatasetVoter::DELETE_DRAFT,
    ];

    public function testAnonymousIsDenied(): void
    {
        $result = $this->voter->vote(new NullToken(), $this->dataset(), [DatasetVoter::VIEW]);
        $this->assertSame(VoterInterface::ACCESS_DENIED, $result);
    }

    public function testAbstainsOnUnsupportedAttributeOrSubject(): void
    {
        $user = $this->user(1, ['ROLE_ADMIN']);
        $token = new UsernamePasswordToken($user, 'main', $user->getRoles());
        $this->assertSame(VoterInterface::ACCESS_ABSTAIN, $this->voter->vote($token, $this->dataset(), ['OTHER']));
        $this->assertSame(VoterInterface::ACCESS_ABSTAIN, $this->voter->vote($token, 'not-an-object', [DatasetVoter::VIEW]));
    }

    #[DataProvider('allAttributes')]
    public function testAdminCanDoEverything(string $attribute): void
    {
        $this->assertTrue($this->granted($this->user(1, ['ROLE_ADMIN']), $attribute, $this->dataset()));
    }

    public static function allAttributes(): iterable
    {
        foreach (self::ALL as $a) {
            yield $a => [$a];
        }
    }

    public function testAuthorPermissions(): void
    {
        $author = $this->user(5, ['ROLE_USER']);
        $dataset = $this->dataset([$author]);

        foreach ([DatasetVoter::VIEW, DatasetVoter::EDIT, DatasetVoter::ACCESS_MANAGE, DatasetVoter::DELETE_DRAFT] as $a) {
            $this->assertTrue($this->granted($author, $a, $dataset), $a);
        }
        foreach ([DatasetVoter::DELETE, DatasetVoter::REVIEW] as $a) {
            $this->assertFalse($this->granted($author, $a, $dataset), $a);
        }
    }

    public function testNonAuthorWithoutRoleIsDeniedEvenWithSharedDomain(): void
    {
        $user = $this->user(6, ['ROLE_USER'], [10]);
        $dataset = $this->dataset([$this->user(5)], [10]);

        foreach (self::ALL as $a) {
            $this->assertFalse($this->granted($user, $a, $dataset), $a);
        }
    }

    public function testAccessListGrantsViewOnly(): void
    {
        $user = $this->user(7, ['ROLE_USER']);
        $dataset = $this->dataset([$this->user(5)], [], [7, 8]);

        $this->assertTrue($this->granted($user, DatasetVoter::VIEW, $dataset));
        foreach ([DatasetVoter::EDIT, DatasetVoter::DELETE, DatasetVoter::REVIEW, DatasetVoter::ACCESS_MANAGE, DatasetVoter::DELETE_DRAFT] as $a) {
            $this->assertFalse($this->granted($user, $a, $dataset), $a);
        }
    }

    public function testUserNotInAccessListIsDenied(): void
    {
        $this->assertFalse($this->granted($this->user(9, ['ROLE_USER']), DatasetVoter::VIEW, $this->dataset([], [], [7, 8])));
    }

    public function testRestrictedAdminWithSharedDomain(): void
    {
        $admin = $this->user(20, ['ROLE_RESTRICTED_ADMIN'], [10, 11]);
        $dataset = $this->dataset([$this->user(5)], [11]);

        foreach ([DatasetVoter::VIEW, DatasetVoter::EDIT, DatasetVoter::DELETE, DatasetVoter::REVIEW, DatasetVoter::ACCESS_MANAGE] as $a) {
            $this->assertTrue($this->granted($admin, $a, $dataset), $a);
        }
    }

    public function testRestrictedAdminWithoutSharedDomainIsDenied(): void
    {
        $admin = $this->user(20, ['ROLE_RESTRICTED_ADMIN'], [10]);
        $dataset = $this->dataset([$this->user(5)], [99]);

        foreach (self::ALL as $a) {
            $this->assertFalse($this->granted($admin, $a, $dataset), $a);
        }
    }

    public function testRestrictedAdminWithNoFieldsIsDenied(): void
    {
        $admin = $this->user(20, ['ROLE_RESTRICTED_ADMIN'], []);
        $this->assertFalse($this->granted($admin, DatasetVoter::VIEW, $this->dataset([], [10])));
    }

    public function testReviewerWithSharedDomain(): void
    {
        $reviewer = $this->user(30, ['ROLE_REVIEWER'], [10]);
        $dataset = $this->dataset([$this->user(5)], [10]);

        $this->assertTrue($this->granted($reviewer, DatasetVoter::VIEW, $dataset));
        $this->assertTrue($this->granted($reviewer, DatasetVoter::REVIEW, $dataset));
        foreach ([DatasetVoter::EDIT, DatasetVoter::DELETE, DatasetVoter::ACCESS_MANAGE, DatasetVoter::DELETE_DRAFT] as $a) {
            $this->assertFalse($this->granted($reviewer, $a, $dataset), $a);
        }
    }

    public function testReviewerWithoutSharedDomainIsDenied(): void
    {
        $reviewer = $this->user(30, ['ROLE_REVIEWER'], [10]);
        $dataset = $this->dataset([$this->user(5)], [99]);

        $this->assertFalse($this->granted($reviewer, DatasetVoter::VIEW, $dataset));
        $this->assertFalse($this->granted($reviewer, DatasetVoter::REVIEW, $dataset));
    }

    public function testReviewAnyRoles(): void
    {
        $this->assertTrue($this->granted($this->user(1, ['ROLE_RESTRICTED_ADMIN']), DatasetVoter::REVIEW_ANY));
        $this->assertTrue($this->granted($this->user(2, ['ROLE_REVIEWER']), DatasetVoter::REVIEW_ANY));
        $this->assertTrue($this->granted($this->user(3, ['ROLE_ADMIN']), DatasetVoter::REVIEW_ANY));
        $this->assertFalse($this->granted($this->user(4, ['ROLE_USER']), DatasetVoter::REVIEW_ANY));
    }
}
