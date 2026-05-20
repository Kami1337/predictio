<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\RouteRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: RouteRepository::class)]
#[ORM\Table(name: 'route')]
class Route
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    private ?int $id = null;

    #[ORM\Column(name: 'from_station_name', length: 255)]
    private string $fromStationName;

    #[ORM\Column(name: 'to_station_name', length: 255)]
    private string $toStationName;

    #[ORM\ManyToOne(targetEntity: Poi::class)]
    #[ORM\JoinColumn(name: 'from_station_id', referencedColumnName: 'id', nullable: false)]
    private Poi $fromStation;

    #[ORM\ManyToOne(targetEntity: Poi::class)]
    #[ORM\JoinColumn(name: 'to_station_id', referencedColumnName: 'id', nullable: false)]
    private Poi $toStation;

    #[ORM\Column(name: 'booking_count', type: Types::INTEGER)]
    private int $bookingCount = 0;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getFromStationName(): string
    {
        return $this->fromStationName;
    }

    public function setFromStationName(string $fromStationName): self
    {
        $this->fromStationName = $fromStationName;

        return $this;
    }

    public function getToStationName(): string
    {
        return $this->toStationName;
    }

    public function setToStationName(string $toStationName): self
    {
        $this->toStationName = $toStationName;

        return $this;
    }

    public function getFromStation(): Poi
    {
        return $this->fromStation;
    }

    public function setFromStation(Poi $fromStation): self
    {
        $this->fromStation = $fromStation;

        return $this;
    }

    public function getToStation(): Poi
    {
        return $this->toStation;
    }

    public function setToStation(Poi $toStation): self
    {
        $this->toStation = $toStation;

        return $this;
    }

    public function getBookingCount(): int
    {
        return $this->bookingCount;
    }

    public function setBookingCount(int $bookingCount): self
    {
        $this->bookingCount = $bookingCount;

        return $this;
    }
}
