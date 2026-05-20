<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Event;
use App\Entity\EventMarketingInsight;
use App\Entity\Route;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<EventMarketingInsight>
 */
class EventMarketingInsightRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, EventMarketingInsight::class);
    }

    public function findFreshFor(Event $event, Route $route, \DateTimeImmutable $notOlderThan): ?EventMarketingInsight
    {
        return $this->createQueryBuilder('i')
            ->where('i.event = :event')
            ->andWhere('i.route = :route')
            ->andWhere('i.computedAt >= :since')
            ->setParameter('event', $event)
            ->setParameter('route', $route)
            ->setParameter('since', $notOlderThan)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
