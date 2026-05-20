<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\EventAggregation;
use App\Entity\Location;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<EventAggregation>
 */
class EventAggregationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, EventAggregation::class);
    }

    /**
     * @return list<array{countryId:int, countryName:string, transportationSpendUsd:string}>
     */
    public function findTopCountriesByTransportationSpend(int $limit = 10): array
    {
        $rows = $this->createQueryBuilder('a')
            ->select('c.id AS countryId, c.countryName AS countryName, SUM(a.transportationSpendUsd) AS transportationSpendUsd')
            ->innerJoin('a.poi', 'p')
            ->innerJoin('p.country', 'c')
            ->where('a.transportationSpendUsd IS NOT NULL')
            ->groupBy('c.id')
            ->orderBy('transportationSpendUsd', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getArrayResult();

        $result = [];
        foreach ($rows as $row) {
            $result[] = [
                'countryId' => (int) $row['countryId'],
                'countryName' => (string) $row['countryName'],
                'transportationSpendUsd' => (string) $row['transportationSpendUsd'],
            ];
        }

        /** @var list<array{countryId:int, countryName:string, transportationSpendUsd:string}> $result */
        return $result;
    }

    /**
     * @return list<array{poiId:int, poiName:string, countryName:string, transportationSpendUsd:string}>
     */
    public function findTopPoisByTransportationSpend(int $limit = 10): array
    {
        $rows = $this->createQueryBuilder('a')
            ->select('p.id AS poiId, p.poiName AS poiName, c.countryName AS countryName, SUM(a.transportationSpendUsd) AS transportationSpendUsd')
            ->innerJoin('a.poi', 'p')
            ->innerJoin('p.country', 'c')
            ->innerJoin(Location::class, 'l', 'WITH', 'l.poi = p')
            ->where('a.transportationSpendUsd IS NOT NULL')
            ->groupBy('p.id')
            ->orderBy('transportationSpendUsd', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getArrayResult();

        $result = [];
        foreach ($rows as $row) {
            $result[] = [
                'poiId' => (int) $row['poiId'],
                'poiName' => (string) $row['poiName'],
                'countryName' => (string) $row['countryName'],
                'transportationSpendUsd' => (string) $row['transportationSpendUsd'],
            ];
        }

        /** @var list<array{poiId:int, poiName:string, countryName:string, transportationSpendUsd:string}> $result */
        return $result;
    }
}
