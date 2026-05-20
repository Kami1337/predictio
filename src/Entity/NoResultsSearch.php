<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\NoResultsSearchRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: NoResultsSearchRepository::class)]
#[ORM\Table(name: 'no_results_search')]
class NoResultsSearch
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    private ?int $id = null;

    #[ORM\Column(name: 'route_slug', length: 255, unique: true)]
    private string $routeSlug;

    #[ORM\Column(name: 'from_city', length: 255, nullable: true)]
    private ?string $fromCity = null;

    #[ORM\Column(name: 'to_city', length: 255, nullable: true)]
    private ?string $toCity = null;

    #[ORM\Column(name: 'from_country', length: 255, nullable: true)]
    private ?string $fromCountry = null;

    #[ORM\Column(name: 'to_country', length: 255, nullable: true)]
    private ?string $toCountry = null;

    #[ORM\Column(name: 'search_count', type: Types::INTEGER)]
    private int $searchCount = 0;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getRouteSlug(): string
    {
        return $this->routeSlug;
    }

    public function setRouteSlug(string $routeSlug): self
    {
        $this->routeSlug = $routeSlug;

        return $this;
    }

    public function getFromCity(): ?string
    {
        return $this->fromCity;
    }

    public function setFromCity(?string $fromCity): self
    {
        $this->fromCity = $fromCity;

        return $this;
    }

    public function getToCity(): ?string
    {
        return $this->toCity;
    }

    public function setToCity(?string $toCity): self
    {
        $this->toCity = $toCity;

        return $this;
    }

    public function getFromCountry(): ?string
    {
        return $this->fromCountry;
    }

    public function setFromCountry(?string $fromCountry): self
    {
        $this->fromCountry = $fromCountry;

        return $this;
    }

    public function getToCountry(): ?string
    {
        return $this->toCountry;
    }

    public function setToCountry(?string $toCountry): self
    {
        $this->toCountry = $toCountry;

        return $this;
    }

    public function getSearchCount(): int
    {
        return $this->searchCount;
    }

    public function setSearchCount(int $searchCount): self
    {
        $this->searchCount = $searchCount;

        return $this;
    }
}
