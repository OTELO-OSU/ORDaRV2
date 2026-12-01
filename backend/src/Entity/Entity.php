<?php

namespace App\Entity;

use App\Repository\EntityRepository;
use Doctrine\ORM\Mapping as ORM;
use App\Entity\UniCategory;

#[ORM\Entity(repositoryClass: EntityRepository::class)]
class Entity
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 200)]
    private ?string $name = null;

    #[ORM\Column(length: 200, nullable: true)]
    private ?string $en_name = null;

    #[ORM\Column(length: 50, nullable: true)]
    private ?string $acronym = null;

    #[ORM\Column(length: 50, nullable: true)]
    private ?string $nature = null;

    #[ORM\Column(length: 50, nullable: true)]
    private ?string $legal_status = null;

    #[ORM\Column(length: 50, nullable: true)]
    private ?string $typology = null;

    #[ORM\Column]
    private ?bool $employer = null;

    #[ORM\Column(length: 200, nullable: true)]
    private ?string $webSite = null;

    #[ORM\ManyToOne(targetEntity: UniCategory::class)]
    #[ORM\JoinColumn(name: 'category_id', referencedColumnName: 'id', nullable: true)]
    private ?UniCategory $category = null;

    #[ORM\Column(length: 50, nullable: true)]
    private ?string $ROR_id = null;

    #[ORM\Column(length: 50, nullable: true)]
    private ?string $suggestion_ROR_id = null;

    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $rejectedROR = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function getEnName(): ?string
    {
        return $this->en_name;
    }

    public function setEnName(?string $en_name): static
    {
        $this->en_name = $en_name;

        return $this;
    }

    public function getAcronym(): ?string
    {
        return $this->acronym;
    }

    public function setAcronym(?string $acronym): static
    {
        $this->acronym = $acronym;

        return $this;
    }

    public function isEmployer(): ?bool
    {
        return $this->employer;
    }

    public function setEmployer(bool $employer): static
    {
        $this->employer = $employer;

        return $this;
    }

    public function getWebSite(): ?string
    {
        return $this->webSite;
    }

    public function getCategory(): ?UniCategory
    {
        return $this->category;
    }

    public function setCategory(?UniCategory $category): static
    {
        $this->category = $category;

        return $this;
    }

    public function getRORId(): ?string
    {
        return $this->ROR_id;
    }

    public function setRORId(?string $ROR_id): static
    {
        $this->ROR_id = $ROR_id;

        return $this;
    }

    public function getSuggestionRORId(): ?string
    {
        return $this->suggestion_ROR_id;
    }

    public function setSuggestionRORId(?string $suggestion_ROR_id): static
    {
        $this->suggestion_ROR_id = $suggestion_ROR_id;

        return $this;
    }

    public function getRejectedROR(): ?array
    {
        return $this->rejectedROR;
    }

    public function setRejectedROR(?array $rejectedROR): static
    {
        $this->rejectedROR = $rejectedROR;

        return $this;
    }
}
