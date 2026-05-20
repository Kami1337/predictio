<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\EventRouteCacheRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: EventRouteCacheRepository::class)]
#[ORM\Table(name: 'event_route_cache')]
class EventRouteCache
{
    #[ORM\Id]
    #[ORM\OneToOne(targetEntity: Event::class)]
    #[ORM\JoinColumn(name: 'event_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private Event $event;

    #[ORM\Column(type: Types::JSON)]
    private array $data = [];

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function __construct(Event $event, array $data)
    {
        $this->event     = $event;
        $this->data      = $data;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getEvent(): Event
    {
        return $this->event;
    }

    public function getData(): array
    {
        return $this->data;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
