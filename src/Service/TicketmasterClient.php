<?php

declare(strict_types=1);

namespace App\Service;

use Psr\Log\LoggerInterface;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class TicketmasterClient
{
    private const BASE_URL = 'https://app.ticketmaster.com/discovery/v2/events.json';

    private const PAGE_SIZE = 100;
    private const CLASSIFICATION_NAME = 'Concert,Festival,Music,Award Show';

    public const MAX_PAGE_COUNT = 5;

    public const COUNTRIES = [
        'US', 'AD', 'AI', 'AR', 'AU', 'AT', 'AZ', 'BS', 'BH', 'BB',
        'BE', 'BM', 'BR', 'BG', 'CA', 'CL', 'CN', 'CO', 'CR', 'HR',
        'CY', 'CZ', 'DK', 'DO', 'EC', 'EE', 'FO', 'FI', 'FR', 'GE',
        'DE', 'GH', 'GI', 'GB', 'GR', 'HK', 'HU', 'IS', 'IN', 'IE',
        'IL', 'IT', 'JM', 'JP', 'KR', 'LV', 'LB', 'LT', 'LU', 'MY',
        'MT', 'MX', 'MC', 'ME', 'MA', 'NL', 'AN', 'NZ', 'ND', 'NO',
        'PE', 'PL', 'PT', 'RO', 'RU', 'LC', 'SA', 'RS', 'SG', 'SK',
        'SI', 'ZA', 'ES', 'SE', 'CH', 'TW', 'TH', 'TT', 'TR', 'UA',
        'AE', 'UY', 'VE',
    ];

    private HttpClientInterface $http;

    public function __construct(
        private readonly string $apiKey,
        private readonly LoggerInterface $logger,
    ) {
        $this->http = HttpClient::create([
            'timeout' => 20,
            'max_redirects' => 3,
        ]);
    }

    /**
     * Fetch events for a country between $startDateTime and $endDateTime.
     * Always fetches page 0; if totalPages > 1, fetches additional pages up to MAX_PAGE_COUNT and merges.
     */
    public function getEventsForCountry(
        string $countryCode,
        \DateTimeImmutable $startDateTime,
        \DateTimeImmutable $endDateTime,
        int $maxPages = self::MAX_PAGE_COUNT,
    ): array {
        $data = $this->fetchPage($countryCode, 0, $startDateTime, $endDateTime);
        if ($data === null) {
            return [];
        }

        $events = [];
        foreach ($data['_embedded']['events'] ?? [] as $event) {
            unset($event['images']);
            $events[] = $event;
        }

        $totalPages = (int) ($data['page']['totalPages'] ?? 0);

        if ($totalPages > 1) {
            $lastPage = min($totalPages, $maxPages);
            for ($page = 1; $page < $lastPage; $page++) {
                $next = $this->fetchPage($countryCode, $page, $startDateTime, $endDateTime);
                if ($next === null) {
                    break;
                }
                foreach ($next['_embedded']['events'] ?? [] as $event) {
                    unset($event['images']);
                    $events[] = $event;
                }
            }
        }

        return $events;
    }


    private function fetchPage(
        string $countryCode,
        int $page,
        \DateTimeImmutable $startDateTime,
        \DateTimeImmutable $endDateTime,
    ): ?array {
        $resp = $this->http->request('GET', self::BASE_URL, [
            'query' => [
                'apikey' => $this->apiKey,
                'countryCode' => $countryCode,
                'size' => self::PAGE_SIZE,
                'page' => $page,
                'startDateTime' => self::formatDateTime($startDateTime),
                'endDateTime' => self::formatDateTime($endDateTime),
                'sort' => 'relevance,desc',
                'includeTBA' => 'no',
                'includeTBD' => 'no',
                'includeTest' => 'no',
                'classificationName' => self::CLASSIFICATION_NAME,
            ],
        ]);

        $code = $resp->getStatusCode();

        if ($code === 404) {
            return null;
        }
        if ($code !== 200) {
            $this->logger->warning('Ticketmaster events non-200', [
                'countryCode' => $countryCode,
                'page' => $page,
                'status' => $code,
            ]);
            return null;
        }

        return $resp->toArray(false);
    }

    private static function formatDateTime(\DateTimeImmutable $dt): string
    {
        return $dt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}
