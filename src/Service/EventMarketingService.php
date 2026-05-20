<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Event;
use App\Entity\EventMarketingInsight;
use App\Entity\Route;
use App\Repository\EventMarketingInsightRepository;
use App\Repository\RouteRepository;
use Doctrine\ORM\EntityManagerInterface;

final class EventMarketingService
{
    public const DEFAULT_RADIUS_KM = 100.0;
    public const DEFAULT_TOP_N = 3;
    public const DEFAULT_TTL_HOURS = 24;
    private const DEFAULT_AVG_TICKET_PRICE = 20.0;
    private const ROUTE_CANDIDATE_POOL = 200;

    public function __construct(
        private readonly RouteRepository $routes,
        private readonly EventMarketingInsightRepository $cache,
        private readonly ClaudeCurlService $claude,
        private readonly EntityManagerInterface $em,
    ) {}

    /**
     * @return list<array{route: Route, distance_km: ?float, insight: EventMarketingInsight}>
     */
    public function getInsightsForEvent(Event $event, int $limit = self::DEFAULT_TOP_N, float $radiusKm = self::DEFAULT_RADIUS_KM): array
    {
        $candidates = $this->findCandidateRoutes($event, $radiusKm, $limit);

        $results = [];
        foreach ($candidates as $candidate) {
            $insight = $this->getOrCreateInsight($event, $candidate['route'], $candidate['distance_km']);
            $results[] = [
                'route' => $candidate['route'],
                'distance_km' => $candidate['distance_km'],
                'insight' => $insight,
            ];
        }

        return $results;
    }

    /**
     * @return list<array{route: Route, distance_km: ?float}>
     */
    public function findCandidateRoutes(Event $event, float $radiusKm, int $limit): array
    {
        $location = $event->getLocation();
        $eventLat = $location->getLatitude();
        $eventLng = $location->getLongitude();
        $eventCountry = $location->getPoi()->getCountry();

        $rows = $this->routes->createQueryBuilder('r')
            ->select('r', 'toStation')
            ->innerJoin('r.toStation', 'toStation')
            ->where('toStation.country = :country')
            ->setParameter('country', $eventCountry)
            ->orderBy('r.bookingCount', 'DESC')
            ->setMaxResults(self::ROUTE_CANDIDATE_POOL)
            ->getQuery()
            ->getResult();

        $candidates = [];
        foreach ($rows as $route) {
            /** @var Route $route */
            $toLat = $route->getToStation()->getLatitude();
            $toLng = $route->getToStation()->getLongitude();

            $distance = null;
            if ($eventLat !== null && $eventLng !== null && $toLat !== null && $toLng !== null) {
                $distance = $this->haversineKm($eventLat, $eventLng, $toLat, $toLng);
                if ($distance > $radiusKm) {
                    continue;
                }
            }

            $candidates[] = ['route' => $route, 'distance_km' => $distance];
        }

        usort($candidates, function (array $a, array $b): int {
            $aDist = $a['distance_km'] ?? PHP_FLOAT_MAX;
            $bDist = $b['distance_km'] ?? PHP_FLOAT_MAX;
            $cmp = $aDist <=> $bDist;
            if ($cmp !== 0) {
                return $cmp;
            }
            return $b['route']->getBookingCount() <=> $a['route']->getBookingCount();
        });

        return array_slice($candidates, 0, $limit);
    }

    public function getOrCreateInsight(Event $event, Route $route, ?float $distanceKm): EventMarketingInsight
    {
        $since = (new \DateTimeImmutable())->modify(sprintf('-%d hours', self::DEFAULT_TTL_HOURS));
        $cached = $this->cache->findFreshFor($event, $route, $since);
        if ($cached !== null) {
            return $cached;
        }

        $payload = $this->fetchMarketingPayload($event, $route);
        $intensity = (string) ($payload['intensity'] ?? 'unknown');
        $revenue = $this->computeRevenue($event, $route, $intensity, $distanceKm);

        $insight = new EventMarketingInsight();
        $insight->setEvent($event);
        $insight->setRoute($route);
        $insight->setPayload($payload);
        $insight->setPredictedRevenue($revenue);
        $insight->setComputedAt(new \DateTimeImmutable());
        $this->em->persist($insight);
        $this->em->flush();

        return $insight;
    }

    public function computeRevenue(Event $event, Route $route, string $intensity, ?float $distanceKm): float
    {
        $attendance = $event->getProjectedAttendance() ?? 1000;
        $captureRate = $this->captureRateForDistance($distanceKm);
        $marketShare = $this->marketShareForRoute($route);
        $price = self::DEFAULT_AVG_TICKET_PRICE;
        $uplift = match (strtolower($intensity)) {
            'high' => 1.2,
            'medium' => 1.1,
            'low' => 0.9,
            'none' => 0.8,
            default => 1.0,
        };

        return round($attendance * $captureRate * $marketShare * $price * $uplift, 2);
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchMarketingPayload(Event $event, Route $route): array
    {
        $eventName = $event->getEventName() ?? 'Unnamed event';
        $eventDate = $event->getStartDatetime()->format('Y-m-d');
        $venue = $event->getLocation()->getLocationName();
        $from = $route->getFromStationName();
        $to = $route->getToStationName();

        $prompt = <<<PROMPT
Investigate online marketing activity for the bus/transfer route from "{$from}" to "{$to}" in the context of an event named "{$eventName}" happening at "{$venue}" on {$eventDate}.

Search the web to find:
1. Any landing page or promotional page on bookaway.com or travelier.com specifically targeting this route, or this route + event combination.
2. Paid Google/Facebook ads or any commercial promotion for this route (regardless of who runs them).
3. Travel blogs, affiliate posts, or social media campaigns mentioning this route + the event.

Return ONLY a single JSON object on the LAST line of your response. Use this exact schema:
{"intensity":"none|low|medium|high","rationale":"one short sentence","landing_page_url":"URL or null","paid_ads_found":true|false,"external_mentions":["short snippet 1","short snippet 2"]}
PROMPT;

        try {
            $text = $this->claude->searchWeb($prompt, 5, 2000, 120);
        } catch (\Throwable $e) {
            return [
                'intensity' => 'unknown',
                'rationale' => 'Claude call failed: ' . $e->getMessage(),
                'landing_page_url' => null,
                'paid_ads_found' => false,
                'external_mentions' => [],
                'error' => true,
            ];
        }

        $payload = $this->extractJsonPayload($text);
        $payload['raw_text'] = $text;

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    private function extractJsonPayload(string $text): array
    {
        if (preg_match_all('/\{(?:[^{}]|(?R))*\}/s', $text, $matches)) {
            for ($i = count($matches[0]) - 1; $i >= 0; $i--) {
                $decoded = json_decode($matches[0][$i], true);
                if (is_array($decoded) && isset($decoded['intensity'])) {
                    return $decoded;
                }
            }
        }

        return [
            'intensity' => 'unknown',
            'rationale' => 'Could not parse JSON from Claude response',
            'landing_page_url' => null,
            'paid_ads_found' => false,
            'external_mentions' => [],
            'parse_error' => true,
        ];
    }

    private function marketShareForRoute(Route $route): float
    {
        $bookings = max(0, $route->getBookingCount());
        if ($bookings >= 1000) {
            return 0.30;
        }
        if ($bookings >= 200) {
            return 0.20;
        }
        if ($bookings >= 50) {
            return 0.10;
        }
        if ($bookings >= 10) {
            return 0.05;
        }
        return 0.02;
    }

    private function captureRateForDistance(?float $km): float
    {
        if ($km === null) {
            return 0.10;
        }
        if ($km < 30) {
            return 1.0;
        }
        if ($km < 100) {
            return 0.50;
        }
        if ($km < 300) {
            return 0.20;
        }
        return 0.05;
    }

    private function haversineKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $earthKm = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));

        return $earthKm * $c;
    }
}
