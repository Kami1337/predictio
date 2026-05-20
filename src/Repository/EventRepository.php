<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Event;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Event>
 */
class EventRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Event::class);
    }

    private function futureCutoff(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('+3 days midnight');
    }

    /**
     * @return list<Event>
     */
    public function findForDashboard(
        ?int $minAttendance,
        ?int $maxAttendance,
        ?int $countryId,
        ?int $poiId,
        ?int $providerId,
        int $limit = 200,
    ): array {
        $qb = $this->createQueryBuilder('e')
            ->addSelect('l', 'p', 'c', 'cat', 'pr')
            ->innerJoin('e.location', 'l')
            ->innerJoin('l.poi', 'p')
            ->innerJoin('p.country', 'c')
            ->innerJoin('e.eventCategory', 'cat')
            ->innerJoin('e.provider', 'pr')
            ->where('e.startDatetime >= :cutoff')
            ->setParameter('cutoff', $this->futureCutoff())
            ->orderBy('e.projectedAttendance', 'DESC')
            ->addOrderBy('e.startDatetime', 'ASC')
            ->setMaxResults($limit);

        if ($minAttendance !== null) {
            $qb
                ->andWhere('e.projectedAttendance IS NOT NULL')
                ->andWhere('e.projectedAttendance >= :minAttendance')
                ->setParameter('minAttendance', $minAttendance);
        }

        if ($maxAttendance !== null) {
            $qb
                ->andWhere('e.projectedAttendance IS NOT NULL')
                ->andWhere('e.projectedAttendance <= :maxAttendance')
                ->setParameter('maxAttendance', $maxAttendance);
        }

        if ($countryId !== null) {
            $qb
                ->andWhere('c.id = :countryId')
                ->setParameter('countryId', $countryId);
        }

        if ($poiId !== null) {
            $qb
                ->andWhere('p.id = :poiId')
                ->setParameter('poiId', $poiId);
        }

        if ($providerId !== null) {
            $qb
                ->andWhere('pr.id = :providerId')
                ->setParameter('providerId', $providerId);
        }

        /** @var list<Event> $events */
        $events = $qb->getQuery()->getResult();

        return $events;
    }

    /**
     * @return list<array{id:int,name:string}>
     */
    public function findProviderOptions(): array
    {
        $rows = $this->createQueryBuilder('e')
            ->select('DISTINCT pr.id AS id, pr.providerName AS name')
            ->innerJoin('e.provider', 'pr')
            ->where('e.startDatetime >= :cutoff')
            ->setParameter('cutoff', $this->futureCutoff())
            ->orderBy('pr.providerName', 'ASC')
            ->getQuery()
            ->getArrayResult();

        /** @var list<array{id:int,name:string}> $rows */
        return $rows;
    }

    /**
     * @return list<array{id:int,name:string}>
     */
    public function findCountryOptions(): array
    {
        $rows = $this->createQueryBuilder('e')
            ->select('DISTINCT c.id AS id, c.countryName AS name')
            ->innerJoin('e.location', 'l')
            ->innerJoin('l.poi', 'p')
            ->innerJoin('p.country', 'c')
            ->where('e.startDatetime >= :cutoff')
            ->setParameter('cutoff', $this->futureCutoff())
            ->orderBy('c.countryName', 'ASC')
            ->getQuery()
            ->getArrayResult();

        /** @var list<array{id:int,name:string}> $rows */
        return $rows;
    }

    /**
     * @return list<array{countryId:int, countryName:string, eventCount:int}>
     */
    public function findTopCountriesByLocalEventCount(int $limit = 10): array
    {
        $rows = $this->createQueryBuilder('e')
            ->select('c.id AS countryId, c.countryName AS countryName, COUNT(e.id) AS eventCount')
            ->innerJoin('e.location', 'l')
            ->innerJoin('l.poi', 'p')
            ->innerJoin('p.country', 'c')
            ->groupBy('c.id')
            ->orderBy('eventCount', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getArrayResult();

        $result = [];
        foreach ($rows as $row) {
            $result[] = [
                'countryId' => (int) $row['countryId'],
                'countryName' => (string) $row['countryName'],
                'eventCount' => (int) $row['eventCount'],
            ];
        }

        /** @var list<array{countryId:int, countryName:string, eventCount:int}> $result */
        return $result;
    }

    /**
     * @return list<array{poiId:int, poiName:string, countryName:string, eventCount:int}>
     */
    public function findTopPoisByLocalEventCount(int $limit = 10): array
    {
        $rows = $this->createQueryBuilder('e')
            ->select('p.id AS poiId, p.poiName AS poiName, c.countryName AS countryName, COUNT(e.id) AS eventCount')
            ->innerJoin('e.location', 'l')
            ->innerJoin('l.poi', 'p')
            ->innerJoin('p.country', 'c')
            ->groupBy('p.id')
            ->orderBy('eventCount', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getArrayResult();

        $result = [];
        foreach ($rows as $row) {
            $result[] = [
                'poiId' => (int) $row['poiId'],
                'poiName' => (string) $row['poiName'],
                'countryName' => (string) $row['countryName'],
                'eventCount' => (int) $row['eventCount'],
            ];
        }

        /** @var list<array{poiId:int, poiName:string, countryName:string, eventCount:int}> $result */
        return $result;
    }

    /**
     * @return list<array{id:int, eventName:?string, locationName:string, poiName:string, countryName:string, projectedAttendance:int}>
     */
    public function findTopEventsByAttendance(int $limit = 10): array
    {
        $rows = $this->createQueryBuilder('e')
            ->select(
                'e.id AS id',
                'e.eventName AS eventName',
                'l.locationName AS locationName',
                'p.poiName AS poiName',
                'c.countryName AS countryName',
                'e.projectedAttendance AS projectedAttendance',
            )
            ->innerJoin('e.location', 'l')
            ->innerJoin('l.poi', 'p')
            ->innerJoin('p.country', 'c')
            ->where('e.projectedAttendance IS NOT NULL')
            ->andWhere('e.startDatetime >= :cutoff')
            ->setParameter('cutoff', $this->futureCutoff())
            ->orderBy('e.projectedAttendance', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getArrayResult();

        /** @var list<array{id:int, eventName:?string, locationName:string, poiName:string, countryName:string, projectedAttendance:int}> $rows */
        return $rows;
    }

    /**
     * @return array{eventCount:int, knownAttendanceCount:int, attendanceAverage:?int}
     */
    public function findGlobalStats(): array
    {
        $row = $this->createQueryBuilder('e')
            ->select(
                'COUNT(e.id) AS eventCount',
                'COUNT(e.projectedAttendance) AS knownAttendanceCount',
                'AVG(e.projectedAttendance) AS attendanceAverage',
            )
//            ->where('e.startDatetime >= :cutoff')
//            ->setParameter('cutoff', $this->futureCutoff())
            ->getQuery()
            ->getSingleResult();

        $average = $row['attendanceAverage'];

        return [
            'eventCount' => (int) $row['eventCount'],
            'knownAttendanceCount' => (int) $row['knownAttendanceCount'],
            'attendanceAverage' => $average !== null ? (int) round((float) $average) : null,
        ];
    }

    /**
     * Returns per-POI event counts and attendance totals for the heatmap,
     * restricted to POIs that have valid (non-zero) coordinates.
     *
     * @return list<array{poiName:string, countryName:string, lat:float, lon:float, eventCount:int, totalAttendance:int}>
     */
    public function findEventHeatmapData(): array
    {
        $rows = $this->createQueryBuilder('e')
            ->select(
                'p.poiName AS poiName',
                'c.countryName AS countryName',
                'p.latitude AS lat',
                'p.longitude AS lon',
                'COUNT(e.id) AS eventCount',
                'COALESCE(SUM(e.projectedAttendance), 0) AS totalAttendance',
            )
            ->innerJoin('e.location', 'l')
            ->innerJoin('l.poi', 'p')
            ->innerJoin('p.country', 'c')
            ->where('p.latitude IS NOT NULL')
            ->andWhere('p.longitude IS NOT NULL')
            ->andWhere('p.latitude != 0')
            ->andWhere('p.longitude != 0')
            ->groupBy('p.id', 'p.poiName', 'p.latitude', 'p.longitude', 'c.countryName')
            ->orderBy('eventCount', 'DESC')
            ->getQuery()
            ->getArrayResult();

        /** @var list<array{poiName:string, countryName:string, lat:float, lon:float, eventCount:int, totalAttendance:int}> $rows */
        return $rows;
    }

    /**
     * @return list<array{id:int,name:string,countryId:int}>
     */
    public function findPoiOptions(?int $countryId): array
    {
        $qb = $this->createQueryBuilder('e')
            ->select('DISTINCT p.id AS id, p.poiName AS name, c.id AS countryId')
            ->innerJoin('e.location', 'l')
            ->innerJoin('l.poi', 'p')
            ->innerJoin('p.country', 'c')
            ->where('e.startDatetime >= :cutoff')
            ->setParameter('cutoff', $this->futureCutoff())
            ->orderBy('p.poiName', 'ASC');

        if ($countryId !== null) {
            $qb
                ->andWhere('c.id = :countryId')
                ->setParameter('countryId', $countryId);
        }

        $rows = $qb->getQuery()->getArrayResult();

        /** @var list<array{id:int,name:string,countryId:int}> $rows */
        return $rows;
    }
}
