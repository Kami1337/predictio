<?php

declare(strict_types=1);

namespace App\Service;

use Psr\Log\LoggerInterface;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class PredictHqClient
{
    public const BASE_URL = 'https://api.predicthq.com/v1';

    private HttpClientInterface $http;

    public function __construct(
        #[\Symfony\Component\DependencyInjection\Attribute\Autowire(env: 'PREDICTHQ_API_KEY')]
        private readonly string $apiKey,
        private readonly LoggerInterface $logger,
    ) {
        if ($this->apiKey === '') {
            $this->logger->warning('PREDICTHQ_API_KEY is empty; PredictHQ requests will 401');
        }
        $this->http = HttpClient::create([
            'headers' => [
                'Authorization' => 'Bearer ' . $this->apiKey,
                'Accept' => 'application/json',
                'User-Agent' => 'predictio/1.0 (php symfony)',
            ],
            'timeout' => 30,
        ]);
    }

    /**
     * One page of /v1/events/. Returns decoded body or null on non-200.
     *
     * @param array<string, mixed> $query
     * @return array<string, mixed>|null
     */
    public function eventsPage(array $query): ?array
    {
        $resp = $this->http->request('GET', self::BASE_URL . '/events/', ['query' => $query]);
        $code = $resp->getStatusCode();
        $body = $resp->getContent(false);
        if ($code === 429) {
            $this->logger->warning('PredictHQ 429 rate limit; sleeping 10s and retrying');
            sleep(10);
            $resp = $this->http->request('GET', self::BASE_URL . '/events/', ['query' => $query]);
            $code = $resp->getStatusCode();
            $body = $resp->getContent(false);
        }
        if ($code !== 200) {
            $this->logger->warning('PredictHQ /events/ non-200', ['status' => $code, 'body' => substr($body, 0, 400)]);
            return null;
        }
        $decoded = json_decode($body, true);
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Fetch the URL returned in a `next` pagination cursor (already includes query).
     *
     * @return array<string, mixed>|null
     */
    public function fetchNext(string $url): ?array
    {
        $resp = $this->http->request('GET', $url);
        if ($resp->getStatusCode() !== 200) {
            $resp->getContent(false);
            return null;
        }
        $decoded = json_decode($resp->getContent(false), true);
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * POST /v1/features/ with the given JSON body.
     *
     * Returns:
     *   ['status' => int, 'body' => array|null, 'error_text' => ?string]
     * Caller handles 403 (e.g. spend features unavailable) by retrying without those keys.
     *
     * @param array<string, mixed> $body
     * @return array{status:int, body:array<string,mixed>|null, error_text:?string}
     */
    public function features(array $body): array
    {
        $resp = $this->http->request('POST', self::BASE_URL . '/features/', [
            'headers' => ['Content-Type' => 'application/json'],
            'body' => json_encode($body, JSON_THROW_ON_ERROR),
        ]);
        $code = $resp->getStatusCode();
        $raw = $resp->getContent(false);
        if ($code === 429) {
            $this->logger->warning('PredictHQ /features/ 429; sleeping 10s and retrying');
            sleep(10);
            $resp = $this->http->request('POST', self::BASE_URL . '/features/', [
                'headers' => ['Content-Type' => 'application/json'],
                'body' => json_encode($body, JSON_THROW_ON_ERROR),
            ]);
            $code = $resp->getStatusCode();
            $raw = $resp->getContent(false);
        }
        if ($code !== 200) {
            return ['status' => $code, 'body' => null, 'error_text' => substr($raw, 0, 400)];
        }
        $decoded = json_decode($raw, true);
        return ['status' => 200, 'body' => is_array($decoded) ? $decoded : null, 'error_text' => null];
    }
}
