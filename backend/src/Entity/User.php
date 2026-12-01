<?php

namespace App\Entity;

use App\Repository\UserRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(name: '`user`')]
#[ORM\UniqueConstraint(name: 'UNIQ_IDENTIFIER_EMAIL', fields: ['email'])]
class User implements UserInterface, PasswordAuthenticatedUserInterface
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 180)]
    private ?string $email = null;

    #[ORM\Column(type: 'json')]
    private array $roles = [];

    #[ORM\Column]
    private ?string $password = null;

    #[ORM\Column]
    private bool $mail_validation = false;

    #[ORM\Column(length: 255)]
    private ?string $name = null;

    #[ORM\Column(length: 255)]
    private ?string $firstname = null;

    #[ORM\OneToOne(mappedBy: 'user', cascade: ['remove'])]
    private ?MailToken $mailToken = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $orcid_sub = null;

    #[ORM\OneToMany(targetEntity: RefreshToken::class, mappedBy: 'user', orphanRemoval: true)]
    private Collection $refreshTokens;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $institution = null;

    #[ORM\Column(length: 255)]
    private ?array $research_field = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $requestedRole = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: false)]
    private ?\DateTimeImmutable $createdAt = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: false)]
    private ?\DateTimeImmutable $updatedAt = null;

    #[ORM\ManyToMany(targetEntity: self::class, inversedBy: 'subscribers')]
    #[ORM\JoinTable(name: 'user_subscriptions',
        joinColumns: [new ORM\JoinColumn(name: 'subscriber_id', referencedColumnName: 'id')],
        inverseJoinColumns: [new ORM\JoinColumn(name: 'subscribed_user_id', referencedColumnName: 'id')]
    )]
    private Collection $subscribedUsers;

    #[ORM\ManyToMany(targetEntity: Category::class, inversedBy: 'subscribers')]
    #[ORM\JoinTable(name: 'user_category_subscriptions',
        joinColumns: [new ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id')],
        inverseJoinColumns: [new ORM\JoinColumn(name: 'category_id', referencedColumnName: 'id')]
    )]
    private Collection $subscribedCategories;

    public function __construct()
    {
        $this->refreshTokens = new ArrayCollection();
        $this->subscribedUsers = new ArrayCollection();
        $this->subscribedCategories = new ArrayCollection();
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): ?\DateTimeImmutable
    {
        return $this->updatedAt;
    }
    
    public function setUpdatedAt(\DateTimeImmutable $updatedAt): static
    {
        $this->updatedAt = $updatedAt;

        return $this;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function setEmail(string $email): static
    {
        $this->email = $email;
        $this->setUpdatedAt(new \DateTimeImmutable());

        return $this;
    }

    public function getUserIdentifier(): string
    {
        return (string) $this->email;
    }

    public function getRoles(): array
    {
        return $this->roles;
    }

    public function setRoles(array $roles): static
    {
        $this->roles = $roles;
        $this->setUpdatedAt(new \DateTimeImmutable());

        return $this;
    }

    public function addVerifiedRole()
    {
        if (!in_array("ROLE_VERIFIED", $this->roles)) {
            $this->roles[] = "ROLE_VERIFIED";
        }
        $this->setUpdatedAt(new \DateTimeImmutable());
    }

    public function getPassword(): ?string
    {
        return $this->password;
    }

    public function setPassword(string $password): static
    {
        $this->password = $password;
        $this->setUpdatedAt(new \DateTimeImmutable());

        return $this;
    }

    public function eraseCredentials(): void
    {
    }

    public function isMailValidation(): ?bool
    {
        return $this->mail_validation;
    }

    public function setMailValidation(bool $mail_validation): static
    {
        $this->mail_validation = $mail_validation;
        $this->setUpdatedAt(new \DateTimeImmutable());

        return $this;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = $name;
        $this->setUpdatedAt(new \DateTimeImmutable());

        return $this;
    }

    public function getFirstname(): ?string
    {
        return $this->firstname;
    }

    public function setFirstname(string $firstname): static
    {
        $this->firstname = $firstname;
        $this->setUpdatedAt(new \DateTimeImmutable());

        return $this;
    }

    public function getOrcidSub(): ?string
    {
        return $this->orcid_sub;
    }

    public function setOrcidSub(?string $orcid_sub): static
    {
        $this->orcid_sub = $orcid_sub;
        $this->setUpdatedAt(new \DateTimeImmutable());

        return $this;
    }

    public function getInstitution(): ?string
    {
        return $this->institution;
    }

    public function setInstitution(?string $institution): static
    {
        $this->institution = $institution;
        $this->setUpdatedAt(new \DateTimeImmutable());

        return $this;
    }

    public function getResearchField(): ?array
    {
        return $this->research_field;
    }

    public function setResearchField(?array $research_field): static
    {
        $this->research_field = $research_field;
        $this->setUpdatedAt(new \DateTimeImmutable());

        return $this;
    }

    public function getRequestedRole(): ?string
    {
        return $this->requestedRole;
    }

    public function setRequestedRole(?string $requestedRole): static
    {
        $this->requestedRole = $requestedRole;
        $this->setUpdatedAt(new \DateTimeImmutable());

        return $this;
    }

    /**
     * @return Collection<int, self>
     */
    public function getSubscribedUsers(): Collection
    {
        return $this->subscribedUsers;
    }

    public function addSubscribedUser(self $user): static
    {
        if (!$this->subscribedUsers->contains($user)) {
            $this->subscribedUsers->add($user);
        }
        $this->setUpdatedAt(new \DateTimeImmutable());

        return $this;
    }

    public function removeSubscribedUser(self $user): static
    {
        $this->subscribedUsers->removeElement($user);
        $this->setUpdatedAt(new \DateTimeImmutable());

        return $this;
    }

    /**
     * @return Collection<int, Category>
     */
    public function getSubscribedCategories(): Collection
    {
        return $this->subscribedCategories;
    }

    public function addSubscribedCategory(Category $category): static
    {
        if (!$this->subscribedCategories->contains($category)) {
            $this->subscribedCategories->add($category);
            $category->addSubscriber($this);
        }
        $this->setUpdatedAt(new \DateTimeImmutable());

        return $this;
    }

    public function removeSubscribedCategory(Category $category): static
    {
        if ($this->subscribedCategories->removeElement($category)) {
            $category->removeSubscriber($this);
        }
        $this->setUpdatedAt(new \DateTimeImmutable());

        return $this;
    }
}
