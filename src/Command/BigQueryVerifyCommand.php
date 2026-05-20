<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\BigQueryService;
use DateTimeInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:bigquery:verify', description: 'Verify BigQuery credentials, dataset access, and query execution')]
final class BigQueryVerifyCommand extends Command
{
    public function __construct(private readonly BigQueryService $bigQuery)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('dataset', null, InputOption::VALUE_REQUIRED, 'Dataset to verify. Defaults to BIGQUERY_DATASET when omitted.')
            ->addOption('sql', null, InputOption::VALUE_REQUIRED, 'Read-only SQL to execute for verification.', 'SELECT 1 AS ok, CURRENT_TIMESTAMP() AS checked_at')
            ->addOption('max-bytes-billed', null, InputOption::VALUE_REQUIRED, 'Optional BigQuery safety cap for the verification query in bytes.', '1048576')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $datasetId = $this->normalizeOptionalString($input->getOption('dataset'));
        $sql = (string) $input->getOption('sql');
        $maxBytesBilled = $this->normalizeOptionalInt($input->getOption('max-bytes-billed'));

        try {
            $result = $this->bigQuery->verify($datasetId, $sql, $maxBytesBilled);
        } catch (\Throwable $e) {
            $io->error('BigQuery verification failed: ' . $e->getMessage());

            return Command::FAILURE;
        }

        $datasetStatus = 'not checked';
        if ($result['datasetExists'] === true) {
            $datasetStatus = 'yes';
        } elseif ($result['datasetExists'] === false) {
            $datasetStatus = 'no';
        }

        $io->title('BigQuery verification');
        $io->definitionList(
            ['Project ID' => $result['projectId']],
            ['Credentials path' => $result['credentialsPath']],
            ['Dataset' => $result['datasetId'] ?? '(not configured)'],
            ['Dataset exists' => $datasetStatus],
        );

        $rows = $this->normalizeRows($result['rows']);
        if ($rows !== []) {
            $io->section('Query result');
            $io->writeln(json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '[]');
        }

        if ($result['datasetExists'] === false) {
            $io->error('The configured dataset was not found or is not accessible to this service account.');

            return Command::FAILURE;
        }

        $io->success('BigQuery credentials and query flow are working.');

        return Command::SUCCESS;
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array<string, mixed>>
     */
    private function normalizeRows(array $rows): array
    {
        $normalized = [];
        foreach ($rows as $row) {
            $normalizedRow = [];
            foreach ($row as $key => $value) {
                $normalizedRow[(string) $key] = $this->normalizeValue($value);
            }
            $normalized[] = $normalizedRow;
        }

        return $normalized;
    }

    private function normalizeValue(mixed $value): mixed
    {
        if (is_array($value)) {
            $normalized = [];
            foreach ($value as $key => $item) {
                $normalized[(string) $key] = $this->normalizeValue($item);
            }

            return $normalized;
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format(DateTimeInterface::ATOM);
        }

        if ($value instanceof \Stringable) {
            return (string) $value;
        }

        return $value;
    }

    private function normalizeOptionalInt(mixed $value): ?int
    {
        $normalized = $this->normalizeOptionalString($value);
        if ($normalized === null) {
            return null;
        }

        return max(0, (int) $normalized);
    }

    private function normalizeOptionalString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}


