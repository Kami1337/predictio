<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\EventMarketingInsightRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: EventMarketingInsightRepository::class)]
#[ORM\Table(name: 'event_marketing_insight')]
#[ORM\UniqueConstraint(name: 'UNIQ_emi_event_route', columns: ['event_id', 'route_id'])]
class EventMarketingInsight
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Event::class)]
    #[ORM\JoinColumn(name: 'event_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private Event $event;

    #[ORM\ManyToOne(targetEntity: Route::class)]
    #[ORM\JoinColumn(name: 'route_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private Route $route;

    /** @var array<string, mixed> */
    #[ORM\Column(name: 'payload', type: Types::JSON)]
    private array $payload = [];

    #[ORM\Column(name: 'predicted_revenue', type: Types::FLOAT)]
    private float $predictedRevenue = 0.0;

    #[ORM\Column(name: 'computed_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $computedAt;

    public function __construct()
    {
        $this->computedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEvent(): Event
    {
        return $this->event;
    }

    public function setEvent(Event $event): self
    {
        $this->event = $event;

        return $this;
    }

    public function getRoute(): Route
    {
        return $this->route;
    }

    public function setRoute(Route $route): self
    {
        $this->route = $route;

        return $this;
    }

    /** @return array<string, mixed> */
    public function getPayload(): array
    {
        return $this->payload;
    }

    /** @param array<string, mixed> $payload */
    public function setPayload(array $payload): self
    {
        $this->payload = $payload;

        return $this;
    }

    public function getPredictedRevenue(): float
    {
        return $this->predictedRevenue;
    }

    public function setPredictedRevenue(float $predictedRevenue): self
    {
        $this->predictedRevenue = $predictedRevenue;

        return $this;
    }

    public function getComputedAt(): \DateTimeImmutable
    {
        return $this->computedAt;
    }

    public function setComputedAt(\DateTimeImmutable $computedAt): self
    {
        $this->computedAt = $computedAt;

        return $this;
    }
}
