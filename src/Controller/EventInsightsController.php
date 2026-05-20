<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Event;
use App\Service\EventMarketingService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\Routing\Attribute\Route;

final class EventInsightsController extends AbstractController
{
    public function __construct(
        private readonly EventMarketingService $marketing,
    ) {}

    #[Route('/api/events/{id}/marketing-insights', name: 'api_event_marketing_insights', methods: ['GET'])]
    public function insights(
        #[MapEntity(id: 'id')] Event $event,
        Request $request,
    ): JsonResponse {
        $limit = max(1, min(10, (int) $request->query->get('limit', (string) EventMarketingService::DEFAULT_TOP_N)));
        $radiusKm = max(1.0, (float) $request->query->get('radius_km', (string) EventMarketingService::DEFAULT_RADIUS_KM));

        $results = $this->marketing->getInsightsForEvent($event, $limit, $radiusKm);

        $location = $event->getLocation();
        $eventPoi = $location->getPoi();

        $totalRevenue = 0.0;
        $routes = [];
        foreach ($results as $row) {
            $route = $row['route'];
            $insight = $row['insight'];
            $payload = $insight->getPayload();
            $totalRevenue += $insight->getPredictedRevenue();

            $routes[] = [
                'route_id' => $route->getId(),
                'from_station' => $route->getFromStationName(),
                'to_station' => $route->getToStationName(),
                'booking_count_30d' => $route->getBookingCount(),
                'distance_km' => $row['distance_km'] !== null ? round($row['distance_km'], 2) : null,
                'predicted_revenue' => $insight->getPredictedRevenue(),
                'marketing' => [
                    'intensity' => $payload['intensity'] ?? 'unknown',
                    'rationale' => $payload['rationale'] ?? null,
                    'landing_page_url' => $payload['landing_page_url'] ?? null,
                    'paid_ads_found' => $payload['paid_ads_found'] ?? false,
                    'external_mentions' => $payload['external_mentions'] ?? [],
                ],
                'computed_at' => $insight->getComputedAt()->format(\DateTimeInterface::ATOM),
            ];
        }

        return new JsonResponse([
            'event' => [
                'id' => $event->getId(),
                'name' => $event->getEventName(),
                'starts_at' => $event->getStartDatetime()->format(\DateTimeInterface::ATOM),
                'projected_attendance' => $event->getProjectedAttendance(),
                'venue' => [
                    'name' => $location->getLocationName(),
                    'latitude' => $location->getLatitude(),
                    'longitude' => $location->getLongitude(),
                    'country' => $eventPoi->getCountry()->getCountryName(),
                ],
            ],
            'routes' => $routes,
            'total_predicted_revenue' => round($totalRevenue, 2),
            'parameters' => [
                'limit' => $limit,
                'radius_km' => $radiusKm,
                'ttl_hours' => EventMarketingService::DEFAULT_TTL_HOURS,
            ],
        ]);
    }
}
