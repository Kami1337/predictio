<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\EventRouteCache;
use App\Repository\EventRouteCacheRepository;
use App\Repository\EventRepository;
use App\Repository\PoiRepository;
use App\Repository\RouteRepository;
use Doctrine\ORM\EntityManagerInterface;
use App\Service\ClaudeCurlService;
use App\Service\McpClient;
use Symfony\UX\Chartjs\Builder\ChartBuilderInterface;
use Symfony\UX\Chartjs\Model\Chart;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\UX\Map\InfoWindow;
use Symfony\UX\Map\Map;
use Symfony\UX\Map\Marker;
use Symfony\UX\Map\Point;

final class EventController extends AbstractController
{
    #[Route('/events/{id}', name: 'event_show', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function show(int $id, EventRepository $eventRepository): Response
    {
        $event = $eventRepository->find($id);
        if ($event === null) {
            throw new NotFoundHttpException(sprintf('Event %d not found', $id));
        }

        $location = $event->getLocation();
        $poi = $location->getPoi();

        $map = (new Map())
            ->center(new Point($location->getLatitude(), $location->getLongitude()))
            ->zoom(13)
            ->addMarker(new Marker(
                position: new Point($location->getLatitude(), $location->getLongitude()),
                title: $location->getLocationName(),
                infoWindow: new InfoWindow(
                    headerContent: $location->getLocationName(),
                    content: sprintf(
                        '<strong>%s</strong><br>%s<br><small>%.4f, %.4f</small>',
                        $event->getEventName() ?? 'Event #' . $event->getId(),
                        $event->getStartDatetime()->format('M j, Y H:i'),
                        $location->getLatitude(),
                        $location->getLongitude(),
                    ),
                ),
            ));

        if ($poi->getLatitude() !== null && $poi->getLongitude() !== null
            && ($poi->getLatitude() !== $location->getLatitude() || $poi->getLongitude() !== $location->getLongitude())
        ) {
            $map->addMarker(new Marker(
                position: new Point($poi->getLatitude(), $poi->getLongitude()),
                title: $poi->getPoiName() . ' (POI center)',
                infoWindow: new InfoWindow(
                    headerContent: $poi->getPoiName(),
                    content: sprintf(
                        'POI centre &middot; radius %d km<br><small>%.4f, %.4f</small>',
                        $poi->getRadiusKm(),
                        $poi->getLatitude(),
                        $poi->getLongitude(),
                    ),
                ),
            ));
        }

        return $this->render('event/show.html.twig', [
            'event' => $event,
            'map' => $map,
        ]);
    }

    #[Route('/events/{id}/poi-routes', name: 'event_poi_routes', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function poiRoutes(
        int $id,
        EventRepository $eventRepository,
        PoiRepository $poiRepository,
        RouteRepository $routeRepository,
        EventRouteCacheRepository $cacheRepository,
        McpClient $mcp,
        EntityManagerInterface $em,
    ): Response {
        $event = $eventRepository->find($id);
        if ($event === null) {
            throw new NotFoundHttpException(sprintf('Event %d not found', $id));
        }

        $data = $this->collectRouteTrips($event, $poiRepository, $routeRepository, $cacheRepository, $mcp, $em);

        return $this->render('event/_poi_routes.html.twig', [
            'poi'         => $event->getLocation()->getPoi(),
            'similarPois' => $data['similarPois'],
            'results'     => $data['results'],
        ]);
    }

    /**
     * Fetches trips across all POIs similar to the event's POI.
     * Reads from the event_route_cache table if available; writes to it on a live fetch.
     *
     * @return array{
     *     similarPois: \App\Entity\Poi[],
     *     results: list<array{route: \App\Entity\Route, trips: array<string,mixed>|null, error: string|null}>,
     *     allTrips: list<array<string,mixed>>
     * }
     */
    private function collectRouteTrips(
        \App\Entity\Event $event,
        PoiRepository $poiRepository,
        RouteRepository $routeRepository,
        EventRouteCacheRepository $cacheRepository,
        McpClient $mcp,
        EntityManagerInterface $em,
        int $routeLimit = 10,
    ): array {
        $cached = $cacheRepository->findByEvent($event);
        if ($cached !== null) {
            return $this->hydrateFromCache($cached->getData(), $poiRepository, $routeRepository);
        }

        $poi         = $event->getLocation()->getPoi();
        $similarPois = $poiRepository->findSimilarByName($poi);
        $dbRoutes    = $routeRepository->findTopRoutesToPois($similarPois, $routeLimit);

        $eventDate = $event->getStartDatetime()->format('Y-m-d');
        $dayBefore = $event->getStartDatetime()->modify('-1 day')->format('Y-m-d');

        $results  = [];
        $allTrips = [];

        foreach ($dbRoutes as $route) {
            $rawTrips = [];
            $error    = null;
            try {
                foreach ([$dayBefore, $eventDate] as $date) {
                    $raw = $mcp->searchRoutes($route->getFromStationName(), $route->getToStationName(), $date);
                    if ($raw !== null) {
                        $decoded = \json_decode($raw, true);
                        if (\is_array($decoded)) {
                            $rawTrips = \array_merge($rawTrips, $decoded);
                        }
                    }
                }
            } catch (\Throwable $e) {
                $error = $e->getMessage();
            }

            $allTrips  = \array_merge($allTrips, $rawTrips);
            $results[] = [
                'route'  => $route,
                'trips'  => $rawTrips !== [] ? $this->processTrips($rawTrips) : null,
                'error'  => $error,
            ];
        }

        $cacheData = [
            'similarPoiIds' => \array_map(static fn (\App\Entity\Poi $p) => $p->getId(), $similarPois),
            'results'       => \array_map(static fn (array $r) => [
                'routeId' => $r['route']->getId(),
                'trips'   => $r['trips'],
                'error'   => $r['error'],
            ], $results),
            'allTrips'      => $allTrips,
        ];

        try {
            $em->persist(new EventRouteCache($event, $cacheData));
            $em->flush();
        } catch (\Doctrine\DBAL\Exception\UniqueConstraintViolationException) {
            // Another concurrent request already wrote the cache — safe to ignore.
        }

        return ['similarPois' => $similarPois, 'results' => $results, 'allTrips' => $allTrips];
    }

    /**
     * @return array{
     *     similarPois: \App\Entity\Poi[],
     *     results: list<array{route: \App\Entity\Route, trips: array<string,mixed>|null, error: string|null}>,
     *     allTrips: list<array<string,mixed>>
     * }
     */
    private function hydrateFromCache(
        array $data,
        PoiRepository $poiRepository,
        RouteRepository $routeRepository,
    ): array {
        $similarPois = $poiRepository->findBy(['id' => $data['similarPoiIds']]);

        $results = [];
        foreach ($data['results'] as $r) {
            $route = $routeRepository->find($r['routeId']);
            if ($route === null) {
                continue;
            }
            $results[] = ['route' => $route, 'trips' => $r['trips'], 'error' => $r['error']];
        }

        return ['similarPois' => $similarPois, 'results' => $results, 'allTrips' => $data['allTrips']];
    }

    /**
     * Aggregates a flat list of trip objects from the MCP search response.
     *
     * @param  array<int, array<string, mixed>> $trips
     * @return array<string, mixed>
     */
    private function processTrips(array $trips): array
    {
        if ($trips === []) {
            return ['total' => 0, 'byVehicle' => [], 'minPrice' => null, 'maxPrice' => null, 'cheapestUrl' => null, 'dateRange' => null];
        }

        $prices = \array_column($trips, 'price');
        $departures = \array_filter(\array_column($trips, 'departure'));
        \sort($departures);

        $minPrice = \min($prices);
        $cheapestTrip = $trips[\array_search($minPrice, $prices, true)];

        $byVehicle = [];
        foreach ($trips as $trip) {
            $classes = (array) ($trip['vehclasses'] ?? ['unknown']);
            $key = $classes[0] ?? 'unknown';
            if (!isset($byVehicle[$key])) {
                $byVehicle[$key] = ['count' => 0, 'minPrice' => PHP_INT_MAX, 'maxPrice' => 0, 'cheapestUrl' => null];
            }
            $byVehicle[$key]['count']++;
            if ($trip['price'] < $byVehicle[$key]['minPrice']) {
                $byVehicle[$key]['minPrice'] = $trip['price'];
                $byVehicle[$key]['cheapestUrl'] = $trip['booking_url'] ?? null;
            }
            $byVehicle[$key]['maxPrice'] = \max($byVehicle[$key]['maxPrice'], $trip['price']);
        }

        \uasort($byVehicle, static fn ($a, $b) => $a['minPrice'] <=> $b['minPrice']);

        $firstDate = $departures !== [] ? \substr(\reset($departures), 0, 10) : null;
        $lastDate  = $departures !== [] ? \substr(\end($departures), 0, 10) : null;
        $dateRange = ($firstDate === $lastDate || $lastDate === null) ? $firstDate : "$firstDate – $lastDate";

        return [
            'total'       => \count($trips),
            'minPrice'    => $minPrice,
            'maxPrice'    => \max($prices),
            'cheapestUrl' => $cheapestTrip['booking_url'] ?? null,
            'dateRange'   => $dateRange,
            'byVehicle'   => $byVehicle,
        ];
    }

    #[Route('/events/{id}/google-ads', name: 'event_google_ads', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function googleAds(int $id, EventRepository $eventRepository, ClaudeCurlService $claude): Response
    {
        $event = $eventRepository->find($id);
        if ($event === null) {
            throw new NotFoundHttpException(sprintf('Event %d not found', $id));
        }

        $poi      = $event->getLocation()->getPoi();
        $name     = $event->getEventName() ?? '';
        $poiName  = $poi->getPoiName();
        $dateFrom = $event->getStartDatetime()->modify('-1 day')->format('Y-m-d');
        $dateTo   = $event->getStartDatetime()->format('Y-m-d');

        $result = null;
        $error  = null;

        try {
            $response = $claude->messagesWithWebSearch([
                [
                    'role'    => 'user',
                    'content' => sprintf(
                        'Search Google for these two queries: 1) "%s %s" and 2) "%s travel %s". '
                        . 'Report ONLY paid/sponsored ads whose advertiser name or URL contains '
                        . 'one of: 12go, bookaway, traveling.com, plataforma10. '
                        . 'For each matching ad output exactly: advertiser | headline | URL. '
                        . 'If none found from those platforms output only: "No ads found." '
                        . 'No preamble, no commentary, results only.',
                        $name,
                        $dateFrom,
                        $poiName,
                        $dateFrom,
                    ),
                ],
            ]);

            // The first text block is often Claude's preamble; take the last one.
            $content = $response['content'] ?? [];
            foreach (\array_reverse($content) as $block) {
                if (\is_array($block) && ($block['type'] ?? null) === 'text' && isset($block['text'])) {
                    $result = \trim((string) $block['text']);
                    break;
                }
            }
        } catch (\Throwable $e) {
            $error = $e->getMessage();
        }

        return $this->render('event/_google_ads.html.twig', [
            'event'  => $event,
            'result' => $result,
            'error'  => $error,
        ]);
    }

    #[Route('/events/{id}/ticket-estimation', name: 'event_ticket_estimation', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function ticketEstimation(
        int $id,
        EventRepository $eventRepository,
        PoiRepository $poiRepository,
        RouteRepository $routeRepository,
        EventRouteCacheRepository $cacheRepository,
        McpClient $mcp,
        EntityManagerInterface $em,
        ChartBuilderInterface $chartBuilder,
    ): Response {
        $event = $eventRepository->find($id);
        if ($event === null) {
            throw new NotFoundHttpException(sprintf('Event %d not found', $id));
        }

        $attendance = $event->getProjectedAttendance();
        if ($attendance === null || $attendance < 1) {
            return $this->render('event/_ticket_estimation.html.twig', ['data' => null, 'error' => 'No projected attendance on this event.']);
        }

        $routeData = $this->collectRouteTrips($event, $poiRepository, $routeRepository, $cacheRepository, $mcp, $em);

        // Aggregate trip counts + prices by vehicle mode from the shared route data
        $modeCounts = [];
        $modePrices = [];
        $totalTrips = 0;
        foreach ($routeData['allTrips'] as $trip) {
            $key = (array) ($trip['vehclasses'] ?? ['other']);
            $key = $key[0] ?? 'other';
            $modeCounts[$key] = ($modeCounts[$key] ?? 0) + 1;
            if (isset($trip['price']) && \is_numeric($trip['price'])) {
                $modePrices[$key][] = (float) $trip['price'];
            }
            $totalTrips++;
        }

        // Prices from MCP are in THB. 1 EUR = 38 THB.
        $thbToEur       = 1 / 38;
        $avgPriceByMode = [];
        foreach ($modePrices as $key => $prices) {
            $avgPriceByMode[$key] = \array_sum($prices) / \count($prices); // raw THB
        }

        // Transport demand rate by event category (fraction of attendees who travel)
        $categoryRates = [
            'sports'           => 0.65,
            'concert'          => 0.58,
            'music'            => 0.58,
            'festival'         => 0.62,
            'performing-arts'  => 0.55,
            'conference'       => 0.78,
            'exhibition'       => 0.72,
            'community'        => 0.45,
        ];
        $categoryKey  = \strtolower(\str_replace([' ', '_'], '-', $event->getEventCategory()->getName()));
        $transportRate = $categoryRates[$categoryKey] ?? 0.60;

        // Conservative 12go market share estimate
        $twelveGoShare = 0.15;

        $travelersCount    = (int) \round($attendance * $transportRate);
        $estimatedTickets  = (int) \round($travelersCount * $twelveGoShare);

        // Build per-mode breakdown
        $modeConfig = [
            'bus'     => ['label' => 'Bus',               'icon' => '🚌', 'color' => 'blue'],
            'avia'    => ['label' => 'Flights',            'icon' => '✈️', 'color' => 'indigo'],
            'charter' => ['label' => 'Private transfers',  'icon' => '🚕', 'color' => 'orange'],
            'ferry'   => ['label' => 'Ferries',            'icon' => '⛴️', 'color' => 'teal'],
            'train'   => ['label' => 'Trains',             'icon' => '🚂', 'color' => 'green'],
            'van'     => ['label' => 'Vans',               'icon' => '🚐', 'color' => 'yellow'],
        ];

        $hexMap = ['bus' => '#3b82f6', 'avia' => '#6366f1', 'charter' => '#f97316', 'ferry' => '#14b8a6', 'train' => '#22c55e', 'van' => '#eab308'];

        $byMode = [];
        arsort($modeCounts);
        foreach ($modeCounts as $key => $count) {
            $pct      = $totalTrips > 0 ? $count / $totalTrips : 0;
            $cfg      = $modeConfig[$key] ?? ['label' => \ucfirst($key), 'icon' => '🚗'];
            $tickets      = (int) \round($estimatedTickets * $pct);
            $avgThb       = $avgPriceByMode[$key] ?? null;
            $avgPriceEur  = $avgThb !== null ? \round($avgThb * $thbToEur, 2) : null;
            $revenueEur   = $avgPriceEur !== null ? (int) \round($tickets * $avgPriceEur) : null;
            $byMode[$key] = [
                'label'      => $cfg['label'],
                'icon'       => $cfg['icon'],
                'color'      => $hexMap[$key] ?? '#9ca3af',
                'pct'        => $pct,
                'tickets'    => $tickets,
                'avgPriceEur' => $avgPriceEur,
                'revenueEur'  => $revenueEur,
            ];
        }

        // Fall back to generic split (no price data available)
        if ($byMode === []) {
            $byMode = [
                'bus'     => ['label' => 'Bus',              'icon' => '🚌', 'color' => '#3b82f6', 'pct' => 0.50, 'tickets' => (int) \round($estimatedTickets * 0.50), 'avgPriceEur' => null, 'revenueEur' => null],
                'avia'    => ['label' => 'Flights',           'icon' => '✈️', 'color' => '#6366f1', 'pct' => 0.35, 'tickets' => (int) \round($estimatedTickets * 0.35), 'avgPriceEur' => null, 'revenueEur' => null],
                'charter' => ['label' => 'Private transfers', 'icon' => '🚕', 'color' => '#f97316', 'pct' => 0.15, 'tickets' => (int) \round($estimatedTickets * 0.15), 'avgPriceEur' => null, 'revenueEur' => null],
            ];
        }

        $totalRevenueEur = \array_sum(\array_filter(\array_column($byMode, 'revenueEur'))) ?: null;

        // ── Chart 1: Funnel (horizontal bar) ──────────────────────────────
        $funnelChart = $chartBuilder->createChart(Chart::TYPE_BAR);
        $funnelChart->setData([
            'labels' => ['Projected attendees', 'Need transport', 'Estimated 12go tickets'],
            'datasets' => [[
                'label'           => 'People',
                'data'            => [$attendance, $travelersCount, $estimatedTickets],
                'backgroundColor' => ['rgba(59,130,246,0.7)', 'rgba(99,102,241,0.7)', 'rgba(34,197,94,0.7)'],
                'borderColor'     => ['#3b82f6', '#6366f1', '#22c55e'],
                'borderWidth'     => 2,
                'borderRadius'    => 8,
            ]],
        ]);
        $funnelChart->setOptions([
            'indexAxis'  => 'y',
            'responsive' => true,
            'plugins'    => ['legend' => ['display' => false], 'tooltip' => ['callbacks' => []]],
            'scales'     => [
                'x' => ['grid' => ['display' => false], 'ticks' => ['color' => '#6b7280']],
                'y' => ['grid' => ['display' => false], 'ticks' => ['color' => '#374151', 'font' => ['weight' => '600']]],
            ],
        ]);

        // ── Chart 2: Revenue by mode (vertical bar) ──────────────────────
        $revenueChart = $chartBuilder->createChart(Chart::TYPE_BAR);
        $revenueLabels   = [];
        $revenueValues   = [];
        $revenueColors   = [];
        foreach ($byMode as $mode) {
            if ($mode['revenueEur'] !== null) {
                $revenueLabels[] = $mode['label'];
                $revenueValues[] = $mode['revenueEur'];
                $revenueColors[] = $mode['color'];
            }
        }
        $revenueChart->setData([
            'labels'   => $revenueLabels,
            'datasets' => [[
                'label'           => 'Est. revenue (EUR)',
                'data'            => $revenueValues,
                'backgroundColor' => \array_map(fn ($c) => $c . 'cc', $revenueColors),
                'borderColor'     => $revenueColors,
                'borderWidth'     => 2,
                'borderRadius'    => 8,
            ]],
        ]);
        $revenueChart->setOptions([
            'responsive' => true,
            'plugins'    => [
                'legend' => ['display' => false],
                'tooltip' => ['callbacks' => []],
            ],
            'scales' => [
                'y' => ['grid' => ['color' => 'rgba(0,0,0,0.05)'], 'ticks' => ['color' => '#6b7280']],
                'x' => ['grid' => ['display' => false], 'ticks' => ['color' => '#374151', 'font' => ['weight' => '600']]],
            ],
        ]);

        // ── Chart 3: Mode split (doughnut) ────────────────────────────────
        $doughnutChart = $chartBuilder->createChart(Chart::TYPE_DOUGHNUT);
        $doughnutChart->setData([
            'labels'   => \array_column($byMode, 'label'),
            'datasets' => [[
                'data'            => \array_map(fn ($m) => (int) \round($m['pct'] * 100), $byMode),
                'backgroundColor' => \array_column($byMode, 'color'),
                'borderWidth'     => 2,
                'borderColor'     => '#ffffff',
                'hoverOffset'     => 8,
            ]],
        ]);
        $doughnutChart->setOptions([
            'responsive' => true,
            'cutout'     => '68%',
            'plugins'    => [
                'legend' => ['position' => 'bottom', 'labels' => ['padding' => 16, 'usePointStyle' => true, 'color' => '#374151']],
                'tooltip' => ['callbacks' => []],
            ],
        ]);

        return $this->render('event/_ticket_estimation.html.twig', [
            'data' => [
                'attendance'       => $attendance,
                'transportRate'    => $transportRate,
                'travelersCount'   => $travelersCount,
                'twelveGoShare'    => $twelveGoShare,
                'estimatedTickets' => $estimatedTickets,
                'totalRevenueEur'  => $totalRevenueEur,
                'byMode'           => $byMode,
                'routeCount'       => \count($routeData['results']),
                'hasMcpData'       => $totalTrips > 0,
            ],
            'funnelChart'   => $funnelChart,
            'revenueChart'  => $revenueChart,
            'doughnutChart' => $doughnutChart,
            'error'         => null,
        ]);
    }

    #[Route('/events/{id}/transport-overview', name: 'event_transport_overview', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function transportOverview(int $id, EventRepository $eventRepository, ClaudeCurlService $claude): Response
    {
        $event = $eventRepository->find($id);
        if ($event === null) {
            throw new NotFoundHttpException(sprintf('Event %d not found', $id));
        }

        $poi = $event->getLocation()->getPoi();
        $overview = null;
        $error = null;

        try {
            $response = $claude->messages([
                [
                    'role' => 'user',
                    'content' => sprintf(
                        'Give a short transportation overview (3-5 sentences) for this event from a travel demand perspective. '
                        . 'Focus on: what types of travellers attend, how they typically get there (transport modes), '
                        . 'and any notable patterns or peaks in inbound travel demand. '
                        . 'Do not mention specific ticket prices or booking links. '
                        . 'Event: "%s" | Category: %s | Date: %s | Venue: %s | City/POI: %s, %s.',
                        $event->getEventName() ?? 'Unknown event',
                        $event->getEventCategory()->getName(),
                        $event->getStartDatetime()->format('F j, Y'),
                        $event->getLocation()->getLocationName(),
                        $poi->getPoiName(),
                        $poi->getCountry()->getCountryName(),
                    ),
                ],
            ], maxTokens: 300);

            $content = $response['content'] ?? [];
            foreach ($content as $block) {
                if (\is_array($block) && ($block['type'] ?? null) === 'text' && isset($block['text'])) {
                    $overview = \trim((string) $block['text']);
                    break;
                }
            }
        } catch (\Throwable $e) {
            $error = $e->getMessage();
        }

        return $this->render('event/_transport_overview.html.twig', [
            'event' => $event,
            'overview' => $overview,
            'error' => $error,
        ]);
    }
}
