<?php

declare(strict_types=1);

namespace App\Service;

use Psr\Log\LoggerInterface;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

class SofascoreClient
{
    private const BASE_URL = 'https://api.sofascore.com/api/v1';

    private const USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/134.0.0.0 Safari/537.36';

    private const HEADERS = [
        'User-Agent' => self::USER_AGENT,
        'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/apng,*/*;q=0.8,application/signed-exchange;v=b3;q=0.7',
        'Accept-Language' => 'en-US,en;q=0.9',
        'Cache-Control' => 'max-age=0',
        'Priority' => 'u=0, i',
        'Sec-Ch-Ua' => '"Chromium";v="134", "Not:A-Brand";v="24", "Google Chrome";v="134"',
        'Sec-Ch-Ua-Mobile' => '?0',
        'Sec-Ch-Ua-Platform' => '"Windows"',
        'Sec-Fetch-Dest' => 'document',
        'Sec-Fetch-Mode' => 'navigate',
        'Sec-Fetch-Site' => 'none',
        'Sec-Fetch-User' => '?1',
        'Upgrade-Insecure-Requests' => '1',
    ];

    private HttpClientInterface $http;

    public function __construct(private readonly LoggerInterface $logger)
    {
        $this->http = HttpClient::create([
            'headers' => self::HEADERS,
            'timeout' => 20,
            'max_redirects' => 3,
        ]);
    }

    /**
     * Fetch scheduled events for a sport on a date.
     * Returns decoded array, or [] on 404 (sport has no events that day).
     */
    public function getScheduledEvents(string $sportSlug, \DateTimeImmutable $date): array
    {
        $url = sprintf('%s/sport/%s/scheduled-events/%s', self::BASE_URL, $sportSlug, $date->format('Y-m-d'));
        $resp = $this->http->request('GET', $url);
        $code = $resp->getStatusCode();
        if ($code === 404) {
            return [];
        }
        if ($code !== 200) {
            $this->logger->warning('Sofascore scheduled-events non-200', ['sport' => $sportSlug, 'date' => $date->format('Y-m-d'), 'status' => $code]);
            return [];
        }
        $data = $resp->toArray(false);
        return $data['events'] ?? [];
    }

    /**
     * Start an async request for event detail. Caller streams responses.
     */
    public function eventDetailRequest(int $eventId): ResponseInterface
    {
        return $this->http->request('GET', sprintf('%s/event/%d', self::BASE_URL, $eventId));
    }

    /**
     * Start an async request for event votes. Caller streams responses.
     */
    public function eventVotesRequest(int $eventId): ResponseInterface
    {
        return $this->http->request('GET', sprintf('%s/event/%d/votes', self::BASE_URL, $eventId));
    }

    public function getHttpClient(): HttpClientInterface
    {
        return $this->http;
    }
}
