<?php

namespace App\Entity;

use App\Repository\ServiceEntryRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: ServiceEntryRepository::class)]
#[ORM\Table(name: 'service_entry')]
#[ORM\UniqueConstraint(name: 'uniq_slug', columns: ['slug'])]
class ServiceEntry
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 100)]
    private string $slug;

    #[ORM\Column(length: 255)]
    private string $label;

    #[ORM\Column(length: 50)]
    private string $minRole;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $healthUrl = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $url = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getSlug(): string
    {
        return $this->slug;
    }

    public function setSlug(string $slug): self
    {
        $this->slug = $slug;
        return $this;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function setLabel(string $label): self
    {
        $this->label = $label;
        return $this;
    }

    public function getMinRole(): string
    {
        return $this->minRole;
    }

    public function setMinRole(string $minRole): self
    {
        $this->minRole = $minRole;
        return $this;
    }

    public function getHealthUrl(): ?string
    {
        return $this->healthUrl;
    }

    public function setHealthUrl(?string $healthUrl): self
    {
        $this->healthUrl = $healthUrl;
        return $this;
    }

    public function getUrl(): ?string
    {
        return $this->url;
    }

    public function setUrl(?string $url): self
    {
        $this->url = $url;
        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
