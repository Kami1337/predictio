<?php

declare(strict_types=1);

namespace App\Service;

use Google\Auth\Credentials\ServiceAccountCredentials;
use Google\Cloud\BigQuery\BigQueryClient;
use Google\Cloud\BigQuery\Dataset;

final class BigQueryService
{
    private const DEFAULT_VERIFY_QUERY = 'SELECT 1 AS ok, CURRENT_TIMESTAMP() AS checked_at';

    private ?BigQueryClient $client = null;

    public function __construct(
        private readonly string $projectId,
        private readonly string $credentialsPath,
        private readonly string $projectDir,
        private readonly ?string $defaultDataset = null,
        private readonly ?string $location = null,
    ) {}

    public function getProjectId(): string
    {
        return $this->projectId;
    }

    public function getDefaultDataset(): ?string
    {
        return $this->normalizeOptionalString($this->defaultDataset);
    }

    public function getResolvedCredentialsPath(): string
    {
        return $this->resolveCredentialsPath();
    }

    /**
     * @param array<string, mixed>|list<mixed> $parameters
     *
     * @return list<array<string, mixed>>
     */
    public function runQuery(
        string $sql,
        array $parameters = [],
        ?string $datasetId = null,
        bool $useQueryCache = true,
        ?int $maximumBytesBilled = null,
    ): array {
        $query = $this->client()->query($sql)
            ->useQueryCache($useQueryCache);

        if ($parameters !== []) {
            $query->parameters($parameters);
        }

        $resolvedDatasetId = $this->resolveDatasetId($datasetId, false);
        if ($resolvedDatasetId !== null) {
            $query->defaultDataset($this->dataset($resolvedDatasetId));
        }

        if ($maximumBytesBilled !== null) {
            $query->maximumBytesBilled($maximumBytesBilled);
        }

        $job = $this->client()->startQuery($query);
        $job->waitUntilComplete(['maxRetries' => 120]);

        $rows = [];
        foreach ($job->queryResults(['maxResults' => 10000]) as $row) {
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    public function insertRows(string $tableId, array $rows, ?string $datasetId = null): void
    {
        if ($rows === []) {
            throw new \InvalidArgumentException('At least one row is required for a BigQuery insert.');
        }

        $wrappedRows = [];
        foreach ($rows as $index => $row) {
            $wrappedRows[] = [
                'data' => $row,
                'insertId' => sha1($tableId . '|' . $index . '|' . json_encode($row, JSON_THROW_ON_ERROR)),
            ];
        }

        $insertResponse = $this->dataset($datasetId)
            ->table($tableId)
            ->insertRows($wrappedRows, [
                'skipInvalidRows' => false,
                'ignoreUnknownValues' => false,
            ]);

        if (!$insertResponse->isSuccessful()) {
            throw new \RuntimeException(sprintf(
                'BigQuery row insert failed: %s',
                json_encode($insertResponse->failedRows(), JSON_THROW_ON_ERROR)
            ));
        }
    }

    public function dataset(?string $datasetId = null): Dataset
    {
        return $this->client()->dataset($this->resolveDatasetId($datasetId, true));
    }

    /**
     * @return array{
     *     projectId:string,
     *     credentialsPath:string,
     *     datasetId: ?string,
     *     datasetExists: ?bool,
     *     rows:list<array<string, mixed>>
     * }
     */
    public function verify(
        ?string $datasetId = null,
        string $sql = self::DEFAULT_VERIFY_QUERY,
        ?int $maximumBytesBilled = 1048576,
    ): array {
        $resolvedDatasetId = $this->resolveDatasetId($datasetId, false);
        $datasetExists = null;

        if ($resolvedDatasetId !== null) {
            $datasetExists = $this->dataset($resolvedDatasetId)->exists();
        }

        return [
            'projectId' => $this->projectId,
            'credentialsPath' => $this->resolveCredentialsPath(),
            'datasetId' => $resolvedDatasetId,
            'datasetExists' => $datasetExists,
            'rows' => $this->runQuery($sql, [], null, false, $maximumBytesBilled),
        ];
    }

    private function client(): BigQueryClient
    {
        if ($this->client instanceof BigQueryClient) {
            return $this->client;
        }

        if ($this->normalizeOptionalString($this->projectId) === null) {
            throw new \RuntimeException('BIGQUERY_PROJECT_ID is empty. Set it in `.env.local`.');
        }

        $config = [
            'projectId' => $this->projectId,
            'credentialsFetcher' => $this->createCredentialsFetcher(),
            'requestTimeout' => 30,
            'retries' => 3,
        ];

        $location = $this->normalizeOptionalString($this->location);
        if ($location !== null) {
            $config['location'] = $location;
        }

        $this->client = new BigQueryClient($config);

        return $this->client;
    }

    private function createCredentialsFetcher(): ServiceAccountCredentials
    {
        $path = $this->resolveCredentialsPath();
        $json = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        if (!is_array($json)) {
            throw new \RuntimeException('BigQuery credentials JSON must decode to an object.');
        }

        if (($json['type'] ?? null) !== 'service_account') {
            throw new \RuntimeException('BigQuery credentials must be a service account JSON file.');
        }

        if (!isset($json['client_email'], $json['private_key']) || !is_string($json['client_email']) || !is_string($json['private_key'])) {
            throw new \RuntimeException('BigQuery service account JSON is missing client_email or private_key.');
        }

        return new ServiceAccountCredentials([BigQueryClient::SCOPE], $json);
    }

    private function resolveCredentialsPath(): string
    {
        $credentialsPath = $this->normalizeOptionalString($this->credentialsPath);
        if ($credentialsPath === null) {
            throw new \RuntimeException('BIGQUERY_CREDENTIALS_PATH is empty. Point it at your service account JSON file.');
        }

        if (!str_starts_with($credentialsPath, '/')) {
            $credentialsPath = rtrim($this->projectDir, '/') . '/' . ltrim($credentialsPath, '/');
        }

        if (!is_file($credentialsPath)) {
            throw new \RuntimeException(sprintf('BigQuery credentials file was not found at `%s`.', $credentialsPath));
        }

        if (!is_readable($credentialsPath)) {
            throw new \RuntimeException(sprintf('BigQuery credentials file is not readable at `%s`.', $credentialsPath));
        }

        return $credentialsPath;
    }

    private function resolveDatasetId(?string $datasetId, bool $required): ?string
    {
        $resolvedDatasetId = $this->normalizeOptionalString($datasetId) ?? $this->normalizeOptionalString($this->defaultDataset);

        if ($required && $resolvedDatasetId === null) {
            throw new \RuntimeException('No BigQuery dataset is configured. Set BIGQUERY_DATASET or pass a dataset explicitly.');
        }

        return $resolvedDatasetId;
    }

    private function normalizeOptionalString(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}


