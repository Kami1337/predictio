<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\EventAggregationRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: EventAggregationRepository::class)]
#[ORM\Table(name: 'event_aggregation')]
#[ORM\UniqueConstraint(name: 'uniq_event_agg', columns: ['poi_id', 'event_category_id', 'provider_id', 'aggregation_date'])]
#[ORM\Index(columns: ['aggregation_date'], name: 'idx_event_agg_date')]
class EventAggregation
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Poi::class)]
    #[ORM\JoinColumn(name: 'poi_id', referencedColumnName: 'id', nullable: false)]
    private Poi $poi;

    #[ORM\ManyToOne(targetEntity: EventCategory::class)]
    #[ORM\JoinColumn(name: 'event_category_id', referencedColumnName: 'id', nullable: false)]
    private EventCategory $eventCategory;

    #[ORM\ManyToOne(targetEntity: Provider::class)]
    #[ORM\JoinColumn(name: 'provider_id', referencedColumnName: 'id', nullable: false)]
    private Provider $provider;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $aggregationDate;

    #[ORM\Column(type: Types::INTEGER, options: ['default' => 0])]
    private int $eventCount = 0;

    #[ORM\Column(type: Types::INTEGER, options: ['default' => 0])]
    private int $attendanceSum = 0;

    #[ORM\Column(type: Types::DECIMAL, precision: 15, scale: 2, nullable: true)]
    private ?string $transportationSpendUsd = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $collectedAt;

    public function getId(): ?int { return $this->id; }

    public function getPoi(): Poi { return $this->poi; }
    public function setPoi(Poi $v): self { $this->poi = $v; return $this; }

    public function getEventCategory(): EventCategory { return $this->eventCategory; }
    public function setEventCategory(EventCategory $v): self { $this->eventCategory = $v; return $this; }

    public function getProvider(): Provider { return $this->provider; }
    public function setProvider(Provider $v): self { $this->provider = $v; return $this; }

    public function getAggregationDate(): \DateTimeImmutable { return $this->aggregationDate; }
    public function setAggregationDate(\DateTimeImmutable $v): self { $this->aggregationDate = $v; return $this; }

    public function getEventCount(): int { return $this->eventCount; }
    public function setEventCount(int $v): self { $this->eventCount = $v; return $this; }

    public function getAttendanceSum(): int { return $this->attendanceSum; }
    public function setAttendanceSum(int $v): self { $this->attendanceSum = $v; return $this; }

    public function getTransportationSpendUsd(): ?string { return $this->transportationSpendUsd; }
    public function setTransportationSpendUsd(?string $v): self { $this->transportationSpendUsd = $v; return $this; }

    public function getCollectedAt(): \DateTimeImmutable { return $this->collectedAt; }
    public function setCollectedAt(\DateTimeImmutable $v): self { $this->collectedAt = $v; return $this; }
}
