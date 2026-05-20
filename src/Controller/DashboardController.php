<?php

declare(strict_types=1);

namespace App\Controller;

use App\Repository\EventAggregationRepository;
use App\Repository\EventRepository;
use Throwable;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\UX\Map\InfoWindow;
use Symfony\UX\Map\Map;
use Symfony\UX\Map\Marker;
use Symfony\UX\Map\Point;

final class DashboardController extends AbstractController
{
    #[Route('/', name: 'dashboard_home', methods: ['GET'])]
    public function home(
        EventRepository $eventRepository,
        EventAggregationRepository $eventAggregationRepository,
    ): Response {
        $topCountries = [];
        $topCountriesBySpend = [];
        $topPois = [];
        $topPoisBySpend = [];
        $topEvents = [];
        $stats = ['eventCount' => 0, 'knownAttendanceCount' => 0, 'attendanceAverage' => null];
        $loadError = null;

        try {
            $topCountries = $eventRepository->findTopCountriesByLocalEventCount(10);
            $topCountriesBySpend = $eventAggregationRepository->findTopCountriesByTransportationSpend(10);
            $topPois = $eventRepository->findTopPoisByLocalEventCount(10);
            $topPoisBySpend = $eventAggregationRepository->findTopPoisByTransportationSpend(10);
            $topEvents = $eventRepository->findTopEventsByAttendance(10);
            $stats = $eventRepository->findGlobalStats();
        } catch (Throwable $exception) {
            $loadError = $exception->getMessage();
        }

        return $this->render('dashboard/home.html.twig', [
            'topCountries' => $topCountries,
            'topCountriesBySpend' => $topCountriesBySpend,
            'topPois' => $topPois,
            'topPoisBySpend' => $topPoisBySpend,
            'topEvents' => $topEvents,
            'stats' => $stats,
            'loadError' => $loadError,
        ]);
    }

    #[Route('/events', name: 'dashboard_events', methods: ['GET'])]
    public function events(
        Request $request,
        EventRepository $eventRepository,
    ): Response {
        $countryId = $this->parseNullableInt($request->query->get('country'));
        $poiId = $this->parseNullableInt($request->query->get('poi'));
        $providerId = $this->parseNullableInt($request->query->get('provider'));
        $minAttendance = $this->parseNullableInt($request->query->get('minAttendance'));
        $maxAttendance = $this->parseNullableInt($request->query->get('maxAttendance'));

        if ($minAttendance !== null && $maxAttendance !== null && $minAttendance > $maxAttendance) {
            [$minAttendance, $maxAttendance] = [$maxAttendance, $minAttendance];
        }

        $events = [];
        $countries = [];
        $pois = [];
        $providers = [];
        $heatmapData = [];
        $loadError = null;

        try {
            $events      = $eventRepository->findForDashboard($minAttendance, $maxAttendance, $countryId, $poiId, $providerId);
            $countries   = $eventRepository->findCountryOptions();
            $pois        = $eventRepository->findPoiOptions($countryId);
            $providers   = $eventRepository->findProviderOptions();
            $heatmapData = $eventRepository->findEventHeatmapData();
        } catch (Throwable $exception) {
            $loadError = $exception->getMessage();
        }

        $heatmapMap = $this->buildHeatmapMap($heatmapData);

        return $this->render('dashboard/events.html.twig', [
            'events'     => $events,
            'countries'  => $countries,
            'pois'       => $pois,
            'providers'  => $providers,
            'heatmapMap' => $heatmapMap,
            'filters'    => [
                'country'       => $countryId,
                'poi'           => $poiId,
                'provider'      => $providerId,
                'minAttendance' => $minAttendance,
                'maxAttendance' => $maxAttendance,
            ],
            'loadError' => $loadError,
        ]);
    }

    /**
     * @param list<array{poiName:string, countryName:string, lat:float, lon:float, eventCount:int, totalAttendance:int}> $data
     */
    private function buildHeatmapMap(array $data): ?Map
    {
        if ($data === []) {
            return null;
        }

        $maxCount = max(array_column($data, 'eventCount'));

        $map = (new Map())->fitBoundsToMarkers();

        foreach ($data as $row) {
            $count    = (int) $row['eventCount'];
            $infoHtml = \sprintf(
                '<strong>%s</strong><br>%s<br>%d event%s',
                \htmlspecialchars($row['poiName']),
                \htmlspecialchars($row['countryName']),
                $count,
                $count === 1 ? '' : 's',
            );

            if ((int) $row['totalAttendance'] > 0) {
                $infoHtml .= \sprintf('<br>~%s attendees', number_format((int) $row['totalAttendance']));
            }

            $map->addMarker(new Marker(
                position: new Point((float) $row['lat'], (float) $row['lon']),
                title: $row['poiName'],
                infoWindow: new InfoWindow(headerContent: $row['poiName'], content: $infoHtml),
            ));
        }

        return $map;
    }

    private function parseNullableInt(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }

        $normalized = trim((string) $value);
        if ($normalized === '') {
            return null;
        }

        return (int) $normalized;
    }
}


