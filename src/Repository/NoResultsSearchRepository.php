<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\NoResultsSearch;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<NoResultsSearch>
 */
class NoResultsSearchRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, NoResultsSearch::class);
    }

    /**
     * @return list<array{id:int, routeSlug:string, fromCity:?string, toCity:?string, fromCountry:?string, toCountry:?string, searchCount:int}>
     */
    public function findOrderedBySearchCount(?string $fromCountry = null, ?string $toCountry = null): array
    {
        $qb = $this->createQueryBuilder('n')
            ->select(
                'n.id AS id',
                'n.routeSlug AS routeSlug',
                'n.fromCity AS fromCity',
                'n.toCity AS toCity',
                'n.fromCountry AS fromCountry',
                'n.toCountry AS toCountry',
                'n.searchCount AS searchCount',
            )
            ->orderBy('n.searchCount', 'DESC');

        if ($fromCountry !== null && $fromCountry !== '') {
            $qb
                ->andWhere('n.fromCountry = :fromCountry')
                ->setParameter('fromCountry', $fromCountry);
        }

        if ($toCountry !== null && $toCountry !== '') {
            $qb
                ->andWhere('n.toCountry = :toCountry')
                ->setParameter('toCountry', $toCountry);
        }

        $rows = $qb->getQuery()->getArrayResult();

        /** @var list<array{id:int, routeSlug:string, fromCity:?string, toCity:?string, fromCountry:?string, toCountry:?string, searchCount:int}> $rows */
        return $rows;
    }

    /**
     * @return list<string>
     */
    public function findDistinctCountries(): array
    {
        $fromRows = $this->createQueryBuilder('n')
            ->select('DISTINCT n.fromCountry AS country')
            ->where('n.fromCountry IS NOT NULL')
            ->andWhere("n.fromCountry != ''")
            ->getQuery()
            ->getArrayResult();

        $toRows = $this->createQueryBuilder('n')
            ->select('DISTINCT n.toCountry AS country')
            ->where('n.toCountry IS NOT NULL')
            ->andWhere("n.toCountry != ''")
            ->getQuery()
            ->getArrayResult();

        $countries = [];
        foreach (array_merge($fromRows, $toRows) as $row) {
            $countries[$row['country']] = true;
        }
        $list = array_keys($countries);
        sort($list);

        /** @var list<string> $list */
        return $list;
    }
}
