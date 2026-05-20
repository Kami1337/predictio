<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Poi;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Poi>
 */
class PoiRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Poi::class);
    }

    /**
     * Returns all POIs whose name shares the first keyword with the given POI.
     * Always includes the given POI itself.
     *
     * @return Poi[]
     */
    public function findSimilarByName(Poi $poi): array
    {
        $keyword = mb_strtolower(explode(' ', $poi->getPoiName())[0]);

        $results = $this->createQueryBuilder('p')
            ->where('LOWER(p.poiName) LIKE :keyword')
            ->setParameter('keyword', '%' . $keyword . '%')
            ->getQuery()
            ->getResult();

        $ids = array_map(static fn (Poi $p) => $p->getId(), $results);
        if (!\in_array($poi->getId(), $ids, true)) {
            $results[] = $poi;
        }

        return $results;
    }

    /**
     * Return the closest POI whose radius_km covers the given coordinates, or null if none.
     *
     * Uses ST_Distance_Sphere (great-circle distance in meters). Zero-coord POIs are excluded.
     */
    public function findClosestForCoordinates(float $latitude, float $longitude): ?Poi
    {
        if ($latitude === 0.0 && $longitude === 0.0) {
            return null;
        }
        if ($latitude < -90.0 || $latitude > 90.0 || $longitude < -180.0 || $longitude > 180.0) {
            return null;
        }
        $sql = <<<'SQL'
            SELECT id
            FROM poi p
            WHERE (p.latitude <> 0 OR p.longitude <> 0)
              AND p.latitude BETWEEN -90 AND 90
              AND p.longitude BETWEEN -180 AND 180
              AND ST_Distance_Sphere(POINT(p.longitude, p.latitude), POINT(:lon, :lat)) <= p.radius_km * 1000
            ORDER BY ST_Distance_Sphere(POINT(p.longitude, p.latitude), POINT(:lon, :lat)) ASC
            LIMIT 1
        SQL;

        $id = $this->getEntityManager()->getConnection()
            ->fetchOne($sql, ['lat' => $latitude, 'lon' => $longitude]);

        return $id ? $this->find((int) $id) : null;
    }
}
