<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Country;
use App\Entity\Event;
use App\Entity\EventCategory;
use App\Entity\Location;
use App\Entity\Poi;
use App\Entity\Provider;
use App\Repository\CountryRepository;
use App\Repository\EventCategoryRepository;
use App\Repository\EventRepository;
use App\Repository\LocationRepository;
use App\Repository\PoiRepository;
use App\Repository\ProviderRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

class SofascoreEventCrawler implements EventCrawlerInterface
{
    public function getName(): string
    {
        return self::SOURCE;
    }

    /**
     * Sport slugs Sofascore exposes via /sport/{slug}/scheduled-events.
     * Endpoints return 404 for sports with no events on a given day — that's expected.
     */
    public const SPORT_SLUGS = [
        'football',
        'basketball',
        'tennis',
        'ice-hockey',
        'volleyball',
        'handball',
        'baseball',
        'american-football',
        'rugby',
        'cricket',
        'mma',
        'motorsport',
        'esports',
        'futsal',
        'snooker',
        'table-tennis',
        'darts',
        'water-polo',
        'badminton',
        'aussie-rules',
        'floorball',
        'bandy',
    ];

    private const CONCURRENCY = 10;

    public function __construct(
        private readonly SofascoreClient $client,
        private readonly EntityManagerInterface $em,
        private readonly CountryRepository $countryRepo,
        private readonly EventCategoryRepository $categoryRepo,
        private readonly PoiRepository $poiRepo,
        private readonly LocationRepository $locationRepo,
        private readonly EventRepository $eventRepo,
        private readonly ProviderRepository $providerRepo,
        private readonly LoggerInterface $logger,
    ) {}

    private const SOURCE = 'sofascore';

    /**
     * Options:
     *  - days (int, default 7)
     *  - sports (array<string>|null, default = all SPORT_SLUGS)
     *
     * @param array<string, mixed> $options
     * @return array{events:int,sports:int,days:int}
     */
    public function crawl(array $options, ?callable $progress = null): array
    {
        $days = max(1, (int) ($options['days'] ?? 7));
        $sports = $options['sports'] ?? self::SPORT_SLUGS;
        if (!is_array($sports) || $sports === []) {
            $sports = self::SPORT_SLUGS;
        }

        $now = new \DateTimeImmutable('today');
        $dates = [];
        for ($i = 0; $i < $days; $i++) {
            $dates[] = $now->modify('+' . $i . ' days');
        }

        $listed = [];
        foreach ($sports as $sport) {
            foreach ($dates as $date) {
                $events = $this->client->getScheduledEvents($sport, $date);
                if ($progress) {
                    $progress(sprintf('scheduled-events %s %s: %d', $sport, $date->format('Y-m-d'), count($events)));
                }
                foreach ($events as $e) {
                    if (!isset($e['id'])) {
                        continue;
                    }
                    $listed[(int) $e['id']] = ['sport' => $sport, 'list' => $e];
                }
            }
        }

        if ($progress) {
            $progress(sprintf('total unique events: %d', count($listed)));
        }

        $this->fetchAndPersistDetails($listed, $progress);

        return [
            'events' => count($listed),
            'sports' => count($sports),
            'days' => $days,
        ];
    }

    /**
     * Concurrently fetch event-detail for each listed event, then persist.
     *
     * @param array<int, array{sport:string, list:array}> $listed
     */
    private ?Provider $providerCache = null;
    /** @var array<string, EventCategory> */
    private array $categoryCache = [];
    /** @var array<string, Country> */
    private array $countryCache = [];
    /** @var array<string, Poi|null> */
    private array $poiCache = [];
    /** @var array<string, Location> */
    private array $locationCache = [];

    private function fetchAndPersistDetails(array $listed, ?callable $progress): void
    {
        $ids = array_keys($listed);
        $persisted = 0;

        foreach (array_chunk($ids, self::CONCURRENCY) as $batch) {
            $detailReq = [];
            $votesReq = [];
            foreach ($batch as $id) {
                $detailReq[$id] = $this->client->eventDetailRequest($id);
                $votesReq[$id] = $this->client->eventVotesRequest($id);
            }

            $detailData = [];
            $votesData = [];
            foreach ($batch as $id) {
                $detailData[$id] = $this->safeDecode($detailReq[$id], 'event');
                $votesData[$id] = $this->safeDecode($votesReq[$id], 'vote');
            }

            foreach ($batch as $id) {
                $info = $listed[$id];
                $detail = $detailData[$id];
                $venue = $detail['venue'] ?? null;
                if (!is_array($venue)) {
                    // Without a venue we can't build Location → skip event
                    continue;
                }

                $category = $this->findOrCreateCategory($info['sport']);
                $country = $this->findOrCreateCountry($venue['country'] ?? null);
                if (!$country instanceof Country) {
                    continue;
                }
                $poi = $this->findPoi($venue, $country);
                if (!$poi instanceof Poi) {
                    // POI not in curated list — skip this event
                    continue;
                }
                $location = $this->findOrCreateLocation($venue, $poi);
                $provider = $this->findOrCreateProvider();

                $capacity = isset($venue['capacity']) ? (int) $venue['capacity'] : 0;
                $votes = $votesData[$id];
                $totalVotes = is_array($votes)
                    ? (int) ($votes['vote1'] ?? 0) + (int) ($votes['voteX'] ?? 0) + (int) ($votes['vote2'] ?? 0)
                    : 0;
                $projected = $this->projectedAttendance($capacity, $totalVotes);

                $this->upsertEvent($id, $info['list'], $location, $category, $provider, $projected);
                $persisted++;
            }

            $this->em->flush();

            if ($progress) {
                $progress(sprintf('persisted %d (of %d listed)', $persisted, count($ids)));
            }
        }
    }

    /**
     * Heuristic projected attendance = capacity × clamp(total_votes / capacity, 0.05, 1.0).
     * Returns null if capacity is unknown.
     */
    private function projectedAttendance(int $capacity, int $totalVotes): ?int
    {
        if ($capacity <= 0) {
            return null;
        }
        $ratio = $capacity > 0 ? $totalVotes / $capacity : 0.0;
        $ratio = max(0.05, min(1.0, $ratio));
        return (int) round($capacity * $ratio);
    }

    private function findOrCreateProvider(): Provider
    {
        if ($this->providerCache instanceof Provider) {
            return $this->providerCache;
        }
        $provider = $this->providerRepo->findOneBy(['providerName' => self::SOURCE]);
        if (!$provider) {
            $provider = (new Provider())->setProviderName(self::SOURCE);
            $this->em->persist($provider);
        }
        return $this->providerCache = $provider;
    }

    private function findOrCreateCategory(string $sportSlug): EventCategory
    {
        if (isset($this->categoryCache[$sportSlug])) {
            return $this->categoryCache[$sportSlug];
        }
        $category = $this->categoryRepo->findOneBy(['name' => $sportSlug]);
        if (!$category) {
            $category = (new EventCategory())->setName($sportSlug);
            $this->em->persist($category);
        }
        return $this->categoryCache[$sportSlug] = $category;
    }

    private function findOrCreateCountry(?array $countryData): ?Country
    {
        $name = $countryData['name'] ?? null;
        if (!is_string($name) || $name === '') {
            return null;
        }
        if (isset($this->countryCache[$name])) {
            return $this->countryCache[$name];
        }
        $country = $this->countryRepo->findOneBy(['countryName' => $name]);
        if (!$country) {
            $country = (new Country())
                ->setCountryName($name)
                ->setCountryIso1(isset($countryData['alpha2']) ? substr((string) $countryData['alpha2'], 0, 2) : null)
                ->setCountryIso2(isset($countryData['alpha3']) ? substr((string) $countryData['alpha3'], 0, 3) : null);
            $this->em->persist($country);
        }
        return $this->countryCache[$name] = $country;
    }

    /**
     * Resolve a POI for the venue. Crawler never creates POIs (curated externally).
     *
     * Strategy:
     *  1. GPS: if venue has coords, find the closest POI whose radius_km contains them.
     *  2. Name: fall back to (country, city) lookup.
     * Returns null if neither matches.
     */
    private function findPoi(array $venue, Country $country): ?Poi
    {
        $coords = $venue['venueCoordinates'] ?? [];
        $lat = isset($coords['latitude']) ? (float) $coords['latitude'] : 0.0;
        $lon = isset($coords['longitude']) ? (float) $coords['longitude'] : 0.0;

        if ($lat !== 0.0 || $lon !== 0.0) {
            $key = 'gps:' . round($lat, 4) . ',' . round($lon, 4);
            if (array_key_exists($key, $this->poiCache)) {
                return $this->poiCache[$key];
            }
            $poi = $this->poiRepo->findClosestForCoordinates($lat, $lon);
            if ($poi !== null) {
                return $this->poiCache[$key] = $poi;
            }
            // Not in any POI's radius — fall through to name lookup
        }

        $cityName = $venue['city']['name'] ?? $venue['name'] ?? 'Unknown';
        $nameKey = 'name:' . $country->getCountryName() . '|' . $cityName;
        if (array_key_exists($nameKey, $this->poiCache)) {
            return $this->poiCache[$nameKey];
        }
        $poi = $this->poiRepo->findOneBy(['country' => $country, 'poiName' => $cityName]);
        return $this->poiCache[$nameKey] = $poi;
    }

    private function findOrCreateLocation(array $venue, Poi $poi): Location
    {
        $name = $venue['name'] ?? 'Unknown venue';
        $key = $poi->getCountry()->getCountryName() . '|' . $poi->getPoiName() . '|' . $name;
        if (isset($this->locationCache[$key])) {
            return $this->locationCache[$key];
        }
        $coords = $venue['venueCoordinates'] ?? [];
        $lat = (float) ($coords['latitude'] ?? 0);
        $lng = (float) ($coords['longitude'] ?? 0);

        $location = $this->locationRepo->findOneBy(['poi' => $poi, 'locationName' => $name]);
        if (!$location) {
            $location = (new Location())
                ->setPoi($poi)
                ->setLocationName($name)
                ->setLatitude($lat)
                ->setLongitude($lng);
            $this->em->persist($location);
        }
        return $this->locationCache[$key] = $location;
    }

    private function upsertEvent(int $sofascoreId, array $list, Location $location, EventCategory $category, Provider $provider, ?int $projectedAttendance = null): void
    {
        $externalId = self::SOURCE . ':' . $sofascoreId;
        $startsAt = (new \DateTimeImmutable('@' . (int) ($list['startTimestamp'] ?? 0)))
            ->setTimezone(new \DateTimeZone('UTC'));

        $home = (string) ($list['homeTeam']['name'] ?? '');
        $away = (string) ($list['awayTeam']['name'] ?? '');
        $eventName = ($home !== '' && $away !== '') ? $home . ' vs ' . $away : ($home ?: $away ?: null);

        $event = $this->eventRepo->findOneBy(['externalId' => $externalId]) ?? new Event();
        $event
            ->setExternalId($externalId)
            ->setEventName($eventName)
            ->setLocation($location)
            ->setEventCategory($category)
            ->setProvider($provider)
            ->setStartDatetime($startsAt)
            ->setProjectedAttendance($projectedAttendance);
        $this->em->persist($event);
    }

    /**
     * Always consume the response (avoids destructor throws on 4xx),
     * return decoded sub-key on 200 or null on any error.
     */
    private function safeDecode(ResponseInterface $resp, string $key): ?array
    {
        try {
            $code = $resp->getStatusCode();
            $raw = $resp->getContent(false);
            if ($code !== 200) {
                return null;
            }
            $body = json_decode($raw, true);
            return is_array($body) && isset($body[$key]) && is_array($body[$key]) ? $body[$key] : null;
        } catch (\Throwable $t) {
            $this->logger->warning('fetch failed', ['error' => $t->getMessage()]);
            return null;
        }
    }
}
