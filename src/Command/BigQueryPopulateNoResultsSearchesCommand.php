<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\NoResultsSearch;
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
    name: 'app:bigquery:populate-no-results-searches',
    description: 'Populate no_results_search with routes that users searched but for which no inventory was returned',
)]
final class BigQueryPopulateNoResultsSearchesCommand extends Command
{
    private const SEARCHES_TABLE = 'bookawaygroup.dwh.fact_searches';
    private const DEFAULT_LIMIT = 10000;
    private const DEFAULT_DAYS = 30;

    public function __construct(
        private readonly BigQueryService $bigQuery,
        private readonly EntityManagerInterface $em,
        private readonly Connection $db,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Top N routes by search volume.', (string) self::DEFAULT_LIMIT)
            ->addOption('days', null, InputOption::VALUE_REQUIRED, 'How many days of searches to include.', (string) self::DEFAULT_DAYS)
            ->addOption('no-truncate', null, InputOption::VALUE_NONE, 'Do not truncate the table before inserting.')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Read from BigQuery without writing to the database.')
            ->addOption('batch-size', null, InputOption::VALUE_REQUIRED, 'How many entities to flush at a time.', '500')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $limit = max(1, (int) $input->getOption('limit'));
        $days = max(1, (int) $input->getOption('days'));
        $truncate = !(bool) $input->getOption('no-truncate');
        $dryRun = (bool) $input->getOption('dry-run');
        $batchSize = max(1, (int) $input->getOption('batch-size'));

        $sql = $this->buildQuery($days, $limit);

        try {
            $rows = $this->bigQuery->runQuery($sql);
        } catch (\Throwable $e) {
            $io->error('BigQuery query failed: ' . $e->getMessage());

            return Command::FAILURE;
        }

        $io->title('Populating no_results_search');
        $io->writeln(sprintf('Fetched %d routes from BigQuery.', count($rows)));

        if ($dryRun) {
            foreach (array_slice($rows, 0, 5) as $row) {
                $io->writeln(sprintf(
                    '  %s   %s → %s   (%s → %s)   searches=%d',
                    (string) ($row['route_slug'] ?? ''),
                    (string) ($row['from_city'] ?? ''),
                    (string) ($row['to_city'] ?? ''),
                    (string) ($row['from_country'] ?? ''),
                    (string) ($row['to_country'] ?? ''),
                    (int) ($row['search_count'] ?? 0),
                ));
            }
            $io->success('Dry run complete.');

            return Command::SUCCESS;
        }

        if ($truncate) {
            $this->truncateTable();
            $io->writeln('Truncated no_results_search table.');
        }

        $created = 0;
        $skipped = 0;
        $processed = 0;

        foreach ($rows as $row) {
            $slug = $this->stringOrNull($row['route_slug'] ?? null);
            if ($slug === null) {
                $skipped++;
                continue;
            }

            $entity = new NoResultsSearch();
            $entity->setRouteSlug($slug);
            $entity->setFromCity($this->stringOrNull($row['from_city'] ?? null));
            $entity->setToCity($this->stringOrNull($row['to_city'] ?? null));
            $entity->setFromCountry($this->stringOrNull($row['from_country'] ?? null));
            $entity->setToCountry($this->stringOrNull($row['to_country'] ?? null));
            $entity->setSearchCount((int) ($row['search_count'] ?? 0));
            $this->em->persist($entity);

            $created++;
            $processed++;
            if ($processed % $batchSize === 0) {
                $this->em->flush();
                $this->em->clear();
            }
        }

        $this->em->flush();
        $this->em->clear();

        $io->definitionList(
            ['Created' => (string) $created],
            ['Skipped (missing slug)' => (string) $skipped],
            ['Days' => (string) $days],
            ['Limit' => (string) $limit],
        );

        $io->success('no_results_search table populated.');

        return Command::SUCCESS;
    }

    private function buildQuery(int $days, int $limit): string
    {
        return sprintf(
            <<<'SQL'
                SELECT route_slug,
                       ANY_VALUE(from_city) AS from_city,
                       ANY_VALUE(to_city) AS to_city,
                       ANY_VALUE(from_country) AS from_country,
                       ANY_VALUE(to_country) AS to_country,
                       COUNT(*) AS search_count
                FROM `%s`
                WHERE date >= DATE_SUB(CURRENT_DATE(), INTERVAL %d DAY)
                  AND route_slug IS NOT NULL
                  AND num_of_available_results = 0
                GROUP BY route_slug
                ORDER BY search_count DESC
                LIMIT %d
                SQL,
            self::SEARCHES_TABLE,
            $days,
            $limit,
        );
    }

    private function truncateTable(): void
    {
        $platform = $this->db->getDatabasePlatform();
        $this->db->executeStatement($platform->getTruncateTableSQL('no_results_search', true));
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
