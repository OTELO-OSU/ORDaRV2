<?php

namespace App\DataFixtures;

use App\Entity\User;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Persistence\ObjectManager;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

class AppFixtures extends Fixture
{
    public function __construct(
        private UserPasswordHasherInterface $passwordHasher
    ) {}

    public function load(ObjectManager $manager): void
    {
        $user = new User();
        $user->setEmail('test@test12.fr');
        $user->setFirstname('Test');
        $user->setName('User');
        $user->setRoles(['ROLE_USER', 'ROLE_VERIFIED']);
        $user->setMailValidation(true);
        $user->setResearchField([]);

        $hashedPassword = $this->passwordHasher->hashPassword($user, 'testpassword123');
        $user->setPassword($hashedPassword);

        $manager->persist($user);
        $manager->flush();
    }
}