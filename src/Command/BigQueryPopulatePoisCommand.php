<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Country;
use App\Entity\Poi;
use App\Repository\CountryRepository;
use App\Repository\PoiRepository;
use App\Service\BigQueryService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:bigquery:populate-pois',
    description: 'Populate the poi table from dwh.dim_transfers (DWH station IDs) with accurate lat/lng pulled from raw_data.stations',
)]
final class BigQueryPopulatePoisCommand extends Command
{
    private const DEFAULT_TABLE = 'bookawaygroup.dwh.dim_transfers';
    private const RAW_STATIONS_TABLE = 'bookawaygroup.raw_data.stations';
    private const DEFAULT_RADIUS_KM = 30;

    public function __construct(
        private readonly BigQueryService $bigQuery,
        private readonly EntityManagerInterface $em,
        private readonly PoiRepository $pois,
        private readonly CountryRepository $countries,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('table', null, InputOption::VALUE_REQUIRED, 'Fully-qualified BigQuery table to read stations from.', self::DEFAULT_TABLE)
            ->addOption('radius-km', null, InputOption::VALUE_REQUIRED, 'Default radius applied to every POI.', (string) self::DEFAULT_RADIUS_KM)
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Optional LIMIT applied to the BigQuery read.')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Read from BigQuery without writing to the database.')
            ->addOption('batch-size', null, InputOption::VALUE_REQUIRED, 'How many entities to flush at a time.', '500')
            ->addOption('skip-coordinates', null, InputOption::VALUE_NONE, 'Skip the raw_data.stations lat/lng enrichment step.')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $table = trim((string) $input->getOption('table')) ?: self::DEFAULT_TABLE;
        $radiusKm = max(1, (int) $input->getOption('radius-km'));
        $dryRun = (bool) $input->getOption('dry-run');
        $batchSize = max(1, (int) $input->getOption('batch-size'));
        $limit = $this->normalizeOptionalInt($input->getOption('limit'));
        $skipCoords = (bool) $input->getOption('skip-coordinates');

        $io->title(sprintf('Populating poi from %s', $table));

        $coordIndex = [];
        if (!$skipCoords) {
            try {
                $coordIndex = $this->loadCoordinatesIndex();
            } catch (\Throwable $e) {
                $io->error('Failed to load raw_data.stations coordinates: ' . $e->getMessage());

                return Command::FAILURE;
            }
            $io->writeln(sprintf('Coordinates index built for %d countries.', count($coordIndex)));
        }

        $sql = $this->buildStationsQuery($table, $limit);
        try {
            $rows = $this->bigQuery->runQuery($sql);
        } catch (\Throwable $e) {
            $io->error('BigQuery query failed: ' . $e->getMessage());

            return Command::FAILURE;
        }
        $io->writeln(sprintf('Fetched %d distinct stations from BigQuery.', count($rows)));

        /** @var array<string, Country|false> $countryByIso */
        $countryByIso = [];
        /** @var array<string, Country|false> $countryByName */
        $countryByName = [];

        $created = 0;
        $updated = 0;
        $skippedNoData = 0;
        $skippedNoCountry = 0;
        $coordExactHits = 0;
        $coordPrefixHits = 0;
        $coordMisses = 0;
        $processed = 0;

        foreach ($rows as $row) {
            $externalId = $this->stringOrNull($row['station_id'] ?? null);
            $name = $this->stringOrNull($row['name'] ?? null);
            $iso = $this->normalizeIso($row['country_code'] ?? null);
            $countryName = $this->stringOrNull($row['country_name'] ?? null);

            if ($externalId === null || $name === null) {
                $skippedNoData++;
                continue;
            }

            if ($dryRun) {
                $created++;
                continue;
            }

            $country = $this->resolveCountry($iso, $countryName, $countryByIso, $countryByName);
            if ($country === null) {
                $skippedNoCountry++;
                continue;
            }

            [$lat, $lng, $hitType] = $skipCoords
                ? [null, null, 'skipped']
                : $this->resolveCoordinates($coordIndex, $country->getCountryIso1(), $name);

            if ($hitType === 'exact') {
                $coordExactHits++;
            } elseif ($hitType === 'prefix') {
                $coordPrefixHits++;
            } elseif ($hitType === 'none') {
                $coordMisses++;
                continue;
            }

            $poi = $this->pois->findOneBy(['externalId' => $externalId]);
            if ($poi === null) {
                $poi = new Poi();
                $poi->setExternalId($externalId);
                $poi->setRadiusKm($radiusKm);
                $this->em->persist($poi);
                $created++;
            } else {
                $updated++;
            }

            $poi->setPoiName($name);
            $poi->setCountry($country);
            $poi->setLatitude($lat);
            $poi->setLongitude($lng);

            $processed++;
            if ($processed % $batchSize === 0) {
                $this->em->flush();
                $this->em->clear();
                $countryByIso = [];
                $countryByName = [];
            }
        }

        if (!$dryRun) {
            $this->em->flush();
            $this->em->clear();
        }

        $summary = [
            ['Created' => (string) $created],
            ['Updated' => (string) $updated],
            ['Skipped (missing id/name)' => (string) $skippedNoData],
            ['Skipped (unknown country)' => (string) $skippedNoCountry],
            ['Radius km' => (string) $radiusKm],
            ['Dry run' => $dryRun ? 'yes' : 'no'],
        ];
        if (!$skipCoords) {
            $summary[] = ['Coord matches (exact)' => (string) $coordExactHits];
            $summary[] = ['Coord matches (prefix avg)' => (string) $coordPrefixHits];
            $summary[] = ['Coord misses (lat/lng NULL)' => (string) $coordMisses];
        }
        $io->definitionList(...$summary);

        $io->success('POI table populated.');

        return Command::SUCCESS;
    }

    private function buildStationsQuery(string $table, ?int $limit): string
    {
        $limitClause = $limit !== null ? sprintf(' LIMIT %d', $limit) : '';

        return sprintf(
            <<<'SQL'
                WITH from_side AS (
                    SELECT
                        from_station_id AS station_id,
                        from_station_name AS name,
                        from_country_code AS country_code,
                        from_country_name AS country_name
                    FROM `%s`
                    WHERE from_station_id IS NOT NULL AND from_station_name IS NOT NULL
                ),
                to_side AS (
                    SELECT
                        to_station_id AS station_id,
                        to_station_name AS name,
                        CAST(NULL AS STRING) AS country_code,
                        to_country_name AS country_name
                    FROM `%s`
                    WHERE to_station_id IS NOT NULL AND to_station_name IS NOT NULL
                )
                SELECT
                    station_id,
                    MAX(name) AS name,
                    MAX(country_code) AS country_code,
                    MAX(country_name) AS country_name
                FROM (SELECT * FROM from_side UNION ALL SELECT * FROM to_side)
                GROUP BY station_id%s
                SQL,
            $table,
            $table,
            $limitClause,
        );
    }

    /**
     * @return array<string, list<array{name_lower:string, lat:float, lng:float}>>
     */
    private function loadCoordinatesIndex(): array
    {
        $sql = sprintf(
            <<<'SQL'
                SELECT
                    UPPER(country_code) AS country_code,
                    name,
                    AVG(SAFE_CAST(latitude AS FLOAT64)) AS lat,
                    AVG(SAFE_CAST(longitude AS FLOAT64)) AS lng
                FROM `%s`
                WHERE country_code IS NOT NULL
                  AND name IS NOT NULL
                  AND latitude IS NOT NULL
                  AND longitude IS NOT NULL
                GROUP BY country_code, name
                SQL,
            self::RAW_STATIONS_TABLE,
        );

        $rows = $this->bigQuery->runQuery($sql);

        $index = [];
        foreach ($rows as $row) {
            $cc = (string) ($row['country_code'] ?? '');
            $name = trim((string) ($row['name'] ?? ''));
            $lat = $this->floatOrNull($row['lat'] ?? null);
            $lng = $this->floatOrNull($row['lng'] ?? null);
            if ($cc === '' || $name === '' || $lat === null || $lng === null) {
                continue;
            }
            $index[$cc][] = [
                'name_lower' => strtolower($name),
                'lat' => $lat,
                'lng' => $lng,
            ];
        }

        return $index;
    }

    /**
     * @param array<string, list<array{name_lower:string, lat:float, lng:float}>> $index
     * @return array{0:?float, 1:?float, 2:'exact'|'prefix'|'none'}
     */
    private function resolveCoordinates(array $index, ?string $iso, string $name): array
    {
        if ($iso === null || !isset($index[$iso])) {
            return [null, null, 'none'];
        }

        $needle = strtolower(trim($name));
        if ($needle === '') {
            return [null, null, 'none'];
        }

        $exact = [];
        $prefix = [];
        $needlePrefix = $needle . ' ';
        foreach ($index[$iso] as $candidate) {
            if ($candidate['name_lower'] === $needle) {
                $exact[] = $candidate;
            } elseif (str_starts_with($candidate['name_lower'], $needlePrefix)) {
                $prefix[] = $candidate;
            }
        }

        $picked = $exact !== [] ? $exact : $prefix;
        if ($picked === []) {
            return [null, null, 'none'];
        }

        $count = count($picked);
        $lat = array_sum(array_column($picked, 'lat')) / $count;
        $lng = array_sum(array_column($picked, 'lng')) / $count;

        return [$lat, $lng, $exact !== [] ? 'exact' : 'prefix'];
    }

    /**
     * @param array<string, Country|false> $countryByIso
     * @param array<string, Country|false> $countryByName
     */
    private function resolveCountry(
        ?string $iso,
        ?string $countryName,
        array &$countryByIso,
        array &$countryByName,
    ): ?Country {
        if ($iso !== null) {
            if (!array_key_exists($iso, $countryByIso)) {
                $countryByIso[$iso] = $this->countries->findOneBy(['countryIso1' => $iso]) ?? false;
            }
            if ($countryByIso[$iso] instanceof Country) {
                return $countryByIso[$iso];
            }
        }

        if ($countryName !== null) {
            if (!array_key_exists($countryName, $countryByName)) {
                $countryByName[$countryName] = $this->countries->findOneBy(['countryName' => $countryName]) ?? false;
            }
            if ($countryByName[$countryName] instanceof Country) {
                return $countryByName[$countryName];
            }
        }

        return null;
    }

    private function stringOrNull(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function floatOrNull(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        if (is_string($value) && is_numeric($value)) {
            return (float) $value;
        }

        return null;
    }

    private function normalizeIso(mixed $value): ?string
    {
        $string = $this->stringOrNull($value);
        if ($string === null) {
            return null;
        }
        $string = strtoupper($string);

        return strlen($string) === 2 ? $string : null;
    }

    private function normalizeOptionalInt(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim((string) $value);
        if ($trimmed === '') {
            return null;
        }

        return max(1, (int) $trimmed);
    }
}
