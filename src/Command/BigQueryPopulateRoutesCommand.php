<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Poi;
use App\Entity\Route;
use App\Repository\PoiRepository;
use App\Service\BigQueryService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:bigquery:populate-routes',
    description: 'Populate the route table with the top N routes by booking count (last 30 days)',
)]
final class BigQueryPopulateRoutesCommand extends Command
{
    private const TRANSFERS_TABLE = 'bookawaygroup.dwh.dim_transfers';
    private const BOOKINGS_TABLE = 'bookawaygroup.dwh.fact_booking';
    private const DEFAULT_LIMIT = 10000;
    private const DEFAULT_DAYS = 30;
    /** @var list<string> */
    private const DEFAULT_STATUSES = ['approved', 'booked'];

    public function __construct(
        private readonly BigQueryService $bigQuery,
        private readonly EntityManagerInterface $em,
        private readonly PoiRepository $pois,
        private readonly Connection $db,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Top N routes to import.', (string) self::DEFAULT_LIMIT)
            ->addOption('days', null, InputOption::VALUE_REQUIRED, 'How many days of bookings to count.', (string) self::DEFAULT_DAYS)
            ->addOption('statuses', null, InputOption::VALUE_REQUIRED, 'Comma-separated booking statuses to count.', implode(',', self::DEFAULT_STATUSES))
            ->addOption('no-truncate', null, InputOption::VALUE_NONE, 'Do not truncate the route table before inserting.')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Read from BigQuery without writing to the database.')
            ->addOption('batch-size', null, InputOption::VALUE_REQUIRED, 'How many entities to flush at a time.', '500')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $limit = max(1, (int) $input->getOption('limit'));
        $days = max(1, (int) $input->getOption('days'));
        $statuses = $this->parseStatuses((string) $input->getOption('statuses'));
        $truncate = !(bool) $input->getOption('no-truncate');
        $dryRun = (bool) $input->getOption('dry-run');
        $batchSize = max(1, (int) $input->getOption('batch-size'));

        if ($statuses === []) {
            $io->error('At least one status must be provided.');

            return Command::FAILURE;
        }

        $sql = $this->buildQuery($days, $statuses, $limit);

        try {
            $rows = $this->bigQuery->runQuery($sql);
        } catch (\Throwable $e) {
            $io->error('BigQuery query failed: ' . $e->getMessage());

            return Command::FAILURE;
        }

        $io->title('Populating route');
        $io->writeln(sprintf('Fetched %d candidate routes from BigQuery.', count($rows)));

        if ($dryRun) {
            $sample = array_slice($rows, 0, 5);
            $io->section('Sample (first 5)');
            foreach ($sample as $row) {
                $io->writeln(sprintf(
                    '  %s → %s   (%s → %s)   bookings=%d',
                    (string) ($row['from_station_name'] ?? ''),
                    (string) ($row['to_station_name'] ?? ''),
                    (string) ($row['from_station_id'] ?? ''),
                    (string) ($row['to_station_id'] ?? ''),
                    (int) ($row['booking_count'] ?? 0),
                ));
            }
            $io->success('Dry run complete.');

            return Command::SUCCESS;
        }

        if ($truncate) {
            $this->truncateRouteTable();
            $io->writeln('Truncated route table.');
        }

        $missingFromIds = [];
        $missingToIds = [];
        $stationIds = [];
        foreach ($rows as $row) {
            $from = $this->stringOrNull($row['from_station_id'] ?? null);
            $to = $this->stringOrNull($row['to_station_id'] ?? null);
            if ($from !== null) {
                $stationIds[$from] = true;
            }
            if ($to !== null) {
                $stationIds[$to] = true;
            }
        }
        $poiByExternalId = $this->loadPoisByExternalIds(array_keys($stationIds));

        $created = 0;
        $skipped = 0;
        $processed = 0;

        foreach ($rows as $row) {
            $fromId = $this->stringOrNull($row['from_station_id'] ?? null);
            $toId = $this->stringOrNull($row['to_station_id'] ?? null);
            $fromName = $this->stringOrNull($row['from_station_name'] ?? null);
            $toName = $this->stringOrNull($row['to_station_name'] ?? null);
            $bookingCount = (int) ($row['booking_count'] ?? 0);

            if ($fromId === null || $toId === null || $fromName === null || $toName === null) {
                $skipped++;
                continue;
            }

            $fromPoi = $poiByExternalId[$fromId] ?? null;
            $toPoi = $poiByExternalId[$toId] ?? null;
            if ($fromPoi === null) {
                $missingFromIds[$fromId] = true;
            }
            if ($toPoi === null) {
                $missingToIds[$toId] = true;
            }
            if ($fromPoi === null || $toPoi === null) {
                $skipped++;
                continue;
            }

            $route = new Route();
            $route->setFromStation($fromPoi);
            $route->setToStation($toPoi);
            $route->setFromStationName($fromName);
            $route->setToStationName($toName);
            $route->setBookingCount($bookingCount);
            $this->em->persist($route);

            $created++;
            $processed++;
            if ($processed % $batchSize === 0) {
                $this->em->flush();
                $this->em->clear();
                $poiByExternalId = $this->loadPoisByExternalIds(array_keys($stationIds));
            }
        }

        $this->em->flush();
        $this->em->clear();

        $io->definitionList(
            ['Created' => (string) $created],
            ['Skipped (missing poi or data)' => (string) $skipped],
            ['Missing from-station ids' => (string) count($missingFromIds)],
            ['Missing to-station ids' => (string) count($missingToIds)],
            ['Statuses' => implode(',', $statuses)],
            ['Days' => (string) $days],
        );

        $io->success('Route table populated.');

        return Command::SUCCESS;
    }

    /**
     * @param list<string> $statuses
     */
    private function buildQuery(int $days, array $statuses, int $limit): string
    {
        $statusList = implode(', ', array_map(static fn (string $s): string => "'" . str_replace("'", "''", $s) . "'", $statuses));

        return sprintf(
            <<<'SQL'
                WITH bookings AS (
                    SELECT from_station_id, to_station_id, COUNT(*) AS booking_count
                    FROM `%s`
                    WHERE booked_at >= DATE_SUB(CURRENT_DATE(), INTERVAL %d DAY)
                      AND from_station_id IS NOT NULL
                      AND to_station_id IS NOT NULL
                      AND status IN (%s)
                    GROUP BY from_station_id, to_station_id
                ),
                routes AS (
                    SELECT from_station_id, to_station_id,
                           ANY_VALUE(from_station_name) AS from_station_name,
                           ANY_VALUE(to_station_name)   AS to_station_name
                    FROM `%s`
                    WHERE from_station_id IS NOT NULL
                      AND to_station_id IS NOT NULL
                      AND from_station_name IS NOT NULL
                      AND to_station_name IS NOT NULL
                    GROUP BY from_station_id, to_station_id
                )
                SELECT r.from_station_id, r.to_station_id,
                       r.from_station_name, r.to_station_name,
                       b.booking_count
                FROM routes r
                JOIN bookings b USING (from_station_id, to_station_id)
                ORDER BY b.booking_count DESC
                LIMIT %d
                SQL,
            self::BOOKINGS_TABLE,
            $days,
            $statusList,
            self::TRANSFERS_TABLE,
            $limit,
        );
    }

    /**
     * @param list<string> $externalIds
     * @return array<string, Poi>
     */
    private function loadPoisByExternalIds(array $externalIds): array
    {
        if ($externalIds === []) {
            return [];
        }

        $result = [];
        foreach (array_chunk($externalIds, 500) as $chunk) {
            $rows = $this->em->createQueryBuilder()
                ->select('p')
                ->from(Poi::class, 'p')
                ->where('p.externalId IN (:ids)')
                ->setParameter('ids', $chunk)
                ->getQuery()
                ->getResult();
            /** @var list<Poi> $rows */
            foreach ($rows as $poi) {
                $externalId = $poi->getExternalId();
                if ($externalId !== null) {
                    $result[$externalId] = $poi;
                }
            }
        }

        return $result;
    }

    private function truncateRouteTable(): void
    {
        $platform = $this->db->getDatabasePlatform();
        $this->db->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        $this->db->executeStatement($platform->getTruncateTableSQL('route', true));
        $this->db->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
    }

    /**
     * @return list<string>
     */
    private function parseStatuses(string $raw): array
    {
        $values = array_map('trim', explode(',', $raw));

        return array_values(array_filter($values, static fn (string $v): bool => $v !== ''));
    }

    private function stringOrNull(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
