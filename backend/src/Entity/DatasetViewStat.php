<?php

namespace App\Entity;

use App\Repository\DatasetViewStatRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: DatasetViewStatRepository::class)]
class DatasetViewStat
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column]
    private ?int $datasetId = null;

    #[ORM\Column(nullable: true)]
    private ?int $viewCount = null;

    #[ORM\Column(nullable: true)]
    private ?array $userIdList = null;

    #[ORM\Column(nullable: true)]
    private ?array $downloadCount = null;

    #[ORM\Column(nullable: true)]
    private ?array $downloadList = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getDatasetId(): ?int
    {
        return $this->datasetId;
    }

    public function setDatasetId(int $datasetId): static
    {
        $this->datasetId = $datasetId;

        return $this;
    }

    public function getViewCount(): ?int
    {
        return $this->viewCount;
    }

    public function setViewCount(?int $viewCount): static
    {
        $this->viewCount = $viewCount;

        return $this;
    }

    public function getUserIdList(): ?array
    {
        return $this->userIdList;
    }

    public function setUserIdList(?array $userIdList): static
    {
        $this->userIdList = $userIdList;

        return $this;
    }

    public function getDownloadCount(): ?array
    {
        return $this->downloadCount;
    }

    public function setDownloadCount(?array $downloadCount): static
    {
        $this->downloadCount = $downloadCount;

        return $this;
    }

    public function getDownloadList(): ?array
    {
        return $this->downloadList;
    }

    public function setDownloadList(?array $downloadList): static
    {
        $this->downloadList = $downloadList;

        return $this;
    }
}
