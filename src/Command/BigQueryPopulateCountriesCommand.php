<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Country;
use App\Repository\CountryRepository;
use App\Service\BigQueryService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:bigquery:populate-countries',
    description: 'Populate the country table from bookawaygroup.dwh.dim_countries in BigQuery',
)]
final class BigQueryPopulateCountriesCommand extends Command
{
    private const DEFAULT_TABLE = 'bookawaygroup.dwh.dim_countries';

    public function __construct(
        private readonly BigQueryService $bigQuery,
        private readonly EntityManagerInterface $em,
        private readonly CountryRepository $countries,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('table', null, InputOption::VALUE_REQUIRED, 'Fully-qualified BigQuery table to read.', self::DEFAULT_TABLE)
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Read from BigQuery without writing to the database.')
            ->addOption('batch-size', null, InputOption::VALUE_REQUIRED, 'How many entities to flush at a time.', '100')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $table = trim((string) $input->getOption('table')) ?: self::DEFAULT_TABLE;
        $dryRun = (bool) $input->getOption('dry-run');
        $batchSize = max(1, (int) $input->getOption('batch-size'));

        $sql = sprintf('SELECT code, name, iso2 FROM `%s`', $table);

        try {
            $rows = $this->bigQuery->runQuery($sql);
        } catch (\Throwable $e) {
            $io->error('BigQuery query failed: ' . $e->getMessage());

            return Command::FAILURE;
        }

        $io->title(sprintf('Populating country from %s', $table));
        $io->writeln(sprintf('Fetched %d rows from BigQuery.', count($rows)));

        $created = 0;
        $updated = 0;
        $skipped = 0;
        $processed = 0;

        foreach ($rows as $row) {
            $name = $this->stringOrNull($row['name'] ?? null);
            $iso1 = $this->normalizeIso($row['iso2'] ?? $row['code'] ?? null, 2);

            if ($name === null) {
                $skipped++;
                continue;
            }

            if ($dryRun) {
                $created++;
                continue;
            }

            $country = $iso1 !== null
                ? $this->countries->findOneBy(['countryIso1' => $iso1])
                : $this->countries->findOneBy(['countryName' => $name]);

            if ($country === null) {
                $country = new Country();
                $country->setCountryName($name);
                $country->setCountryIso1($iso1);
                $this->em->persist($country);
                $created++;
            } else {
                $country->setCountryName($name);
                if ($iso1 !== null) {
                    $country->setCountryIso1($iso1);
                }
                $updated++;
            }

            $processed++;
            if ($processed % $batchSize === 0) {
                $this->em->flush();
                $this->em->clear();
            }
        }

        if (!$dryRun) {
            $this->em->flush();
            $this->em->clear();
        }

        $io->definitionList(
            ['Created' => (string) $created],
            ['Updated' => (string) $updated],
            ['Skipped (no name)' => (string) $skipped],
            ['Dry run' => $dryRun ? 'yes' : 'no'],
        );

        $io->success('Country table populated.');

        return Command::SUCCESS;
    }

    private function stringOrNull(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function normalizeIso(mixed $value, int $length): ?string
    {
        $string = $this->stringOrNull($value);
        if ($string === null) {
            return null;
        }
        $string = strtoupper($string);

        return strlen($string) === $length ? $string : null;
    }
}
