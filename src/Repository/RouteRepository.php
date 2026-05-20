<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Route;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Route>
 */
class RouteRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Route::class);
    }

    /**
     * Returns the top inbound routes for a single POI.
     *
     * @return Route[]
     */
    public function findTopRoutesToPoi(\App\Entity\Poi $poi, int $limit = 5): array
    {
        return $this->findTopRoutesToPois([$poi], $limit);
    }

    /**
     * Returns the top inbound routes across a list of POIs, ordered by booking count.
     * Matches on toStationName using a case-insensitive LIKE for each POI name.
     *
     * @param  \App\Entity\Poi[] $pois
     * @return Route[]
     */
    public function findTopRoutesToPois(array $pois, int $limit = 10): array
    {
        if ($pois === []) {
            return [];
        }

        $qb = $this->createQueryBuilder('r');
        $or = $qb->expr()->orX();

        foreach ($pois as $i => $poi) {
            $param = 'name' . $i;
            $or->add($qb->expr()->like('LOWER(r.toStationName)', ':' . $param));
            $qb->setParameter($param, '%' . \mb_strtolower($poi->getPoiName()) . '%');
        }

        return $qb
            ->where($or)
            ->orderBy('r.bookingCount', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }
}
