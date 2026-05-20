<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\CountryRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: CountryRepository::class)]
#[ORM\Table(name: 'country')]
class Country
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    private string $countryName;

    #[ORM\Column(name: 'country_iso_1', length: 2, nullable: true)]
    private ?string $countryIso1 = null;

    #[ORM\Column(name: 'country_iso_2', length: 3, nullable: true)]
    private ?string $countryIso2 = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCountryName(): string
    {
        return $this->countryName;
    }

    public function setCountryName(string $countryName): self
    {
        $this->countryName = $countryName;

        return $this;
    }

    public function getCountryIso1(): ?string
    {
        return $this->countryIso1;
    }

    public function setCountryIso1(?string $countryIso1): self
    {
        $this->countryIso1 = $countryIso1;

        return $this;
    }

    public function getCountryIso2(): ?string
    {
        return $this->countryIso2;
    }

    public function setCountryIso2(?string $countryIso2): self
    {
        $this->countryIso2 = $countryIso2;

        return $this;
    }
}
