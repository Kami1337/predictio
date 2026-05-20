<?php

declare(strict_types=1);

namespace App\Service;

use Psr\Log\LoggerInterface;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

class VisitEuropeClient
{
    public const BASE_URL = 'https://visiteurope.com';

    private const HEADERS = [
        'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/134.0.0.0 Safari/537.36',
        'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
        'Accept-Language' => 'en-US,en;q=0.9',
    ];

    private HttpClientInterface $http;

    public function __construct(private readonly LoggerInterface $logger)
    {
        $this->http = HttpClient::create([
            'headers' => self::HEADERS,
            'timeout' => 20,
        ]);
    }

    /**
     * Fetch one page of the /events listing. Returns HTML string or null on non-200.
     */
    public function getEventsPage(int $page): ?string
    {
        $url = self::BASE_URL . '/events' . ($page > 0 ? '?page=' . $page : '');
        $resp = $this->http->request('GET', $url);
        if ($resp->getStatusCode() !== 200) {
            $this->logger->warning('VisitEurope listing non-200', ['page' => $page, 'status' => $resp->getStatusCode()]);
            $resp->getContent(false);
            return null;
        }
        return $resp->getContent(false);
    }

    /**
     * Start an async request for an event detail page.
     */
    public function eventDetailRequest(string $path): ResponseInterface
    {
        return $this->http->request('GET', self::BASE_URL . $path);
    }
}
