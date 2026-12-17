<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
// repositoryClass removed — DatasetVersioning should not reuse Dataset repository
use Doctrine\Common\Collections\Collection;
use Doctrine\Common\Collections\ArrayCollection;



#[ORM\Entity]
class DatasetVersioning
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToMany(targetEntity: User::class)]
    #[ORM\JoinTable(name: 'datasetversioning_user')]
    private Collection $users;

    #[ORM\ManyToMany(targetEntity: User::class)]
    #[ORM\JoinTable(name: 'datasetversioning_contributor')]
    private Collection $contributors;

    #[ORM\ManyToMany(targetEntity: Category::class, inversedBy: 'datasets')]
    #[ORM\JoinTable(name: 'datasetversioning_category')]
    private Collection $categories;

    #[ORM\OneToOne(targetEntity: DatasetViewStat::class, cascade: ['persist'])]
    #[ORM\JoinColumn(name: 'view_stat_id')]
    private ?DatasetViewStat $viewStat = null;

    #[ORM\Column]
    private int $originalId;

    #[ORM\Column]
    private int $newerVersionId;

    #[ORM\Column]
    private \DateTimeImmutable $versionedAt;

    #[ORM\Column(type: 'json')]
    private ?array $metadata = [];

    #[ORM\Column(type: 'json')]
    private ?array $doc = [];

    #[ORM\Column(type: 'json')]
    private ?array $metadata_vector = [];

    #[ORM\Column(length: 255)]
    private ?string $DOI = null;

    #[ORM\Column(length: 50)]
    private string $version;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    #[ORM\Column]
    private ?bool $reviewed = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $reviewedBy = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $ReviewedAt = null;

    #[ORM\Column(nullable: true)]
    private ?array $accessList = null;

    public function __construct()
    {
        $this->categories = new ArrayCollection();
        $this->users = new ArrayCollection();
        $this->contributors = new ArrayCollection();
    }

    public function getId(): ?int 
    { 
        return $this->id; 
    }

    public function getOriginalId(): ?int 
    {
        return $this->originalId; 
    }

    public function setOriginalId(int $originalId): static 
    {
        $this->originalId = $originalId; 
        return $this; 
    }

    public function getNewerVersionId(): int 
    {
        return $this->newerVersionId; 
    }

    public function setNewerVersionId(int $newerVersionId): static 
    {
        $this->newerVersionId = $newerVersionId; 
        return $this; 
    }

    /**
     * @return Collection<int, Category>
     */
    public function getCategories(): Collection
    {
        return $this->categories;
    }

    /**
     * Convenience getter for Elasticsearch indexing.
     * Returns category names as an array for the "category" field.
     */
    public function getCategory(): array
    {
        return array_map(static fn(Category $category) => $category->getName(), $this->categories->toArray());
    }

    public function addCategory(Category $category): static
    {
        if (!$this->categories->contains($category)) {
            $this->categories->add($category);
        }

        return $this;
    }

    /**
     * @return Collection<int, User>
     */
    public function getUsers(): Collection
    {
        return $this->users;
    }

    public function addUser(User $user): static
    {
        if (!$this->users->contains($user)) {
            $this->users->add($user);
        }

        return $this;
    }

    public function getVersionedAt(): ?\DateTimeImmutable 
    { 
        return $this->versionedAt; 
    }

    public function setVersionedAt(\DateTimeImmutable $versionedAt): static 
    { 
        $this->versionedAt = $versionedAt; 
        return $this; 
    }

    public function getMetadata(): array 
    { 
        return $this->metadata; 
    }

    public function setMetadata(array $metadata): static 
    { 
        $this->metadata = $metadata; 
        return $this; 
    }

    public function getDoc(): ?array 
    { 
        return $this->doc; 
    }

    public function setDoc(?array $doc): static 
    { 
        $this->doc = $doc; 
        return $this; 
    }

    public function getMetadataVector(): array 
    { 
        return $this->metadata_vector; 
    }

    public function setMetadataVector(array $metadata_vector): static 
    { 
        $this->metadata_vector = $metadata_vector; 
        return $this; 
    }

    public function getDOI(): ?string 
    { 
        return $this->DOI; 
    }

    public function setDOI(?string $DOI): static 
    { 
        $this->DOI = $DOI; 
        return $this; 
    }

    public function getVersion(): ?string 
    { 
        return $this->version; 
    }

    public function setVersion(?string $version): static 
    { 
        $this->version = $version; 
        return $this; 
    }

    public function getCreatedAt(): ?\DateTimeImmutable 
    { 
        return $this->createdAt; 
    }

    public function setCreatedAt(?\DateTimeImmutable $createdAt): static 
    { 
        $this->createdAt = $createdAt; 
        return $this; 
    }

    public function getUpdatedAt(): ?\DateTimeImmutable 
    { 
        return $this->updatedAt; 
    }

    public function setUpdatedAt(?\DateTimeImmutable $updatedAt): static 
    { 
        $this->updatedAt = $updatedAt; 
        return $this; 
    }

    public function removeUser(User $user): static
    {
        $this->users->removeElement($user);

        return $this;
    }

    /** @return Collection<int, User> */
    public function getContributors(): Collection
    {
        return $this->contributors;
    }

    public function addContributor(User $user): static
    {
        if (!$this->contributors->contains($user)) {
            $this->contributors->add($user);
        }

        return $this;
    }

    public function removeContributor(User $user): static
    {
        $this->contributors->removeElement($user);

        return $this;
    }

    public function removeCategory(Category $category): static
    {
        $this->categories->removeElement($category);

        return $this;
    }

    public function isReviewed(): ?bool
    {
        return $this->reviewed;
    }

    public function setReviewed(bool $reviewed): static
    {
        $this->reviewed = $reviewed;

        return $this;
    }

    public function getReviewedBy(): ?string
    {
        return $this->reviewedBy;
    }

    public function setReviewedBy(?string $reviewedBy): static
    {
        $this->reviewedBy = $reviewedBy;

        return $this;
    }

    public function getReviewedAt(): ?\DateTimeImmutable
    {
        return $this->ReviewedAt;
    }

    public function setReviewedAt(\DateTimeImmutable $ReviewedAt): static
    {
        $this->ReviewedAt = $ReviewedAt;

        return $this;
    }

   public function getViewStat(): ?DatasetViewStat
    {
        return $this->viewStat;
    }

    public function setViewStat(?DatasetViewStat $viewStat): static
    {
        $this->viewStat = $viewStat;

        return $this;
    }

    public function getAccessList(): ?array
    {
        return $this->accessList;
    }

    public function setAccessList(?array $accessList): static
    {
        $this->accessList = $accessList;

        return $this;
    }
}