<?php

namespace App\Tests\Security;

use App\Entity\User;
use App\Security\Voter\UserManagementVoter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

class UserManagementVoterTest extends TestCase
{
    private UserManagementVoter $voter;

    protected function setUp(): void
    {
        $this->voter = new UserManagementVoter();
    }

    private function user(int $id, array $roles = [], array $fields = []): User
    {
        $user = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, $id);
        $user->setRoles($roles);
        $user->setResearchField($fields);
        return $user;
    }

    private function granted(User $actor, string $attribute, mixed $subject = null): bool
    {
        $token = new UsernamePasswordToken($actor, 'main', $actor->getRoles());
        return $this->voter->vote($token, $subject, [$attribute]) === VoterInterface::ACCESS_GRANTED;
    }

    public function testAnonymousIsDenied(): void
    {
        $this->assertSame(VoterInterface::ACCESS_DENIED, $this->voter->vote(new NullToken(), null, [UserManagementVoter::LIST]));
    }

    public function testAbstainsWhenSubjectIsNotAUser(): void
    {
        $token = new UsernamePasswordToken($this->user(1, ['ROLE_ADMIN']), 'main', ['ROLE_ADMIN']);
        $this->assertSame(VoterInterface::ACCESS_ABSTAIN, $this->voter->vote($token, 'x', [UserManagementVoter::MANAGE]));
    }

    public function testFullAdminCanDoEverything(): void
    {
        $admin = $this->user(1, ['ROLE_ADMIN']);
        $target = $this->user(2, ['ROLE_ADMIN']);

        $this->assertTrue($this->granted($admin, UserManagementVoter::LIST));
        $this->assertTrue($this->granted($admin, UserManagementVoter::MANAGE, $target));
        $this->assertTrue($this->granted($admin, UserManagementVoter::ASSIGN_ADMIN_ROLE, $target));
    }

    public function testRestrictedAdminCanList(): void
    {
        $this->assertTrue($this->granted($this->user(1, ['ROLE_RESTRICTED_ADMIN']), UserManagementVoter::LIST));
    }

    public function testRestrictedAdminCannotAssignAdminRole(): void
    {
        $restricted = $this->user(1, ['ROLE_RESTRICTED_ADMIN'], [10]);
        $this->assertFalse($this->granted($restricted, UserManagementVoter::ASSIGN_ADMIN_ROLE, $this->user(2, ['ROLE_USER'], [10])));
    }

    public function testRestrictedAdminManagesUserSharingDomain(): void
    {
        $restricted = $this->user(1, ['ROLE_RESTRICTED_ADMIN'], [10, 11]);
        $this->assertTrue($this->granted($restricted, UserManagementVoter::MANAGE, $this->user(2, ['ROLE_USER'], [11])));
    }

    public function testRestrictedAdminCannotManageUserOutsideDomain(): void
    {
        $restricted = $this->user(1, ['ROLE_RESTRICTED_ADMIN'], [10]);
        $this->assertFalse($this->granted($restricted, UserManagementVoter::MANAGE, $this->user(2, ['ROLE_USER'], [99])));
        $this->assertFalse($this->granted($restricted, UserManagementVoter::MANAGE, $this->user(3, ['ROLE_USER'], [])));
    }

    public function testRestrictedAdminWithoutFieldsIsDenied(): void
    {
        $restricted = $this->user(1, ['ROLE_RESTRICTED_ADMIN'], []);
        $this->assertFalse($this->granted($restricted, UserManagementVoter::MANAGE, $this->user(2, ['ROLE_USER'], [10])));
    }

    public function testRestrictedAdminCannotManageAdmins(): void
    {
        $restricted = $this->user(1, ['ROLE_RESTRICTED_ADMIN'], [10]);
        $this->assertFalse($this->granted($restricted, UserManagementVoter::MANAGE, $this->user(2, ['ROLE_ADMIN'], [10])));
        $this->assertFalse($this->granted($restricted, UserManagementVoter::MANAGE, $this->user(3, ['ROLE_RESTRICTED_ADMIN'], [10])));
    }

    public function testRegularUserIsDenied(): void
    {
        $user = $this->user(1, ['ROLE_USER'], [10]);
        $this->assertFalse($this->granted($user, UserManagementVoter::LIST));
        $this->assertFalse($this->granted($user, UserManagementVoter::MANAGE, $this->user(2, ['ROLE_USER'], [10])));
        $this->assertFalse($this->granted($user, UserManagementVoter::ASSIGN_ADMIN_ROLE, $this->user(2)));
    }

}
