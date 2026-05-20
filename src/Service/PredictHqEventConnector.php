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

class PredictHqEventConnector implements EventApiConnectorInterface
{
    private const SOURCE = 'predicthq';
    private const DEFAULT_START_OFFSET_DAYS = 14; // window starts +14 days from today
    private const DEFAULT_END_OFFSET_DAYS = 30;   // window ends +30 days from today
    private const PAGE_LIMIT = 500;
    private const FLUSH_EVERY = 200;

    private ?Provider $providerCache = null;
    /** @var array<string, EventCategory> */
    private array $categoryCache = [];
    /** @var array<string, Country> */
    private array $countryCache = [];
    /** @var array<string, Poi|null> */
    private array $poiCache = [];
    /** @var array<string, Location> */
    private array $locationCache = [];

    public function __construct(
        private readonly PredictHqClient $client,
        private readonly EntityManagerInterface $em,
        private readonly CountryRepository $countryRepo,
        private readonly EventCategoryRepository $categoryRepo,
        private readonly PoiRepository $poiRepo,
        private readonly LocationRepository $locationRepo,
        private readonly EventRepository $eventRepo,
        private readonly ProviderRepository $providerRepo,
        private readonly LoggerInterface $logger,
    ) {}

    public function getName(): string
    {
        return self::SOURCE;
    }

    /**
     * Options:
     *  - start_offset_days (int, default 14) — window start = today + N days
     *  - end_offset_days   (int, default 30) — window end   = today + N days
     *  - start_date        (string YYYY-MM-DD, overrides start_offset_days)
     *  - end_date          (string YYYY-MM-DD, overrides end_offset_days)
     *  - country           (string ISO2, optional filter)
     *  - max_pages         (int, optional cap for safety)
     *
     * @param array<string, mixed> $options
     * @return array{events:int, pages:int, skipped:int}
     */
    public function fetch(array $options, ?callable $progress = null): array
    {
        $today = new \DateTimeImmutable('today', new \DateTimeZone('UTC'));
        $startOffset = isset($options['start_offset_days']) ? max(0, (int) $options['start_offset_days']) : self::DEFAULT_START_OFFSET_DAYS;
        $endOffset = isset($options['end_offset_days']) ? max($startOffset, (int) $options['end_offset_days']) : self::DEFAULT_END_OFFSET_DAYS;
        $start = isset($options['start_date'])
            ? new \DateTimeImmutable((string) $options['start_date'])
            : $today->modify('+' . $startOffset . ' days');
        $end = isset($options['end_date'])
            ? new \DateTimeImmutable((string) $options['end_date'])
            : $today->modify('+' . $endOffset . ' days');

        $query = [
            // start.gte/lte = filter on event start date (strict window),
            // vs active.gte/lte which would also include long-running events
            // that merely intersect the window.
            'start.gte' => $start->format('Y-m-d'),
            'start.lte' => $end->format('Y-m-d'),
            'limit' => self::PAGE_LIMIT,
            'sort' => 'start',
        ];
        if (!empty($options['country'])) {
            $query['country'] = (string) $options['country'];
        }

        $maxPages = isset($options['max_pages']) ? max(1, (int) $options['max_pages']) : PHP_INT_MAX;

        $page = $this->client->eventsPage($query);
        if ($page === null) {
            return ['events' => 0, 'pages' => 0, 'skipped' => 0];
        }

        $persisted = 0;
        $skipped = 0;
        $pageNum = 0;
        $sinceLastFlush = 0;

        while ($page !== null && $pageNum < $maxPages) {
            $pageNum++;
            $results = $page['results'] ?? [];
            foreach ($results as $row) {
                if ($this->ingest($row)) {
                    $persisted++;
                    $sinceLastFlush++;
                    if ($sinceLastFlush >= self::FLUSH_EVERY) {
                        $this->em->flush();
                        $sinceLastFlush = 0;
                    }
                } else {
                    $skipped++;
                }
            }

            if ($progress) {
                $progress(sprintf('page %d: %d events; persisted=%d skipped=%d', $pageNum, count($results), $persisted, $skipped));
            }

            $next = $page['next'] ?? null;
            if (!is_string($next) || $next === '') {
                break;
            }
            $page = $this->client->fetchNext($next);
        }

        $this->em->flush();

        return [
            'events' => $persisted,
            'pages' => $pageNum,
            'skipped' => $skipped,
        ];
    }

    /**
     * @param array<string, mixed> $row One element of /v1/events/ "results".
     * @return bool true if persisted, false if skipped
     */
    private function ingest(array $row): bool
    {
        $id = $row['id'] ?? null;
        $startStr = $row['start'] ?? null;
        $location = $row['location'] ?? null; // [lon, lat]
        $geo = $row['geo'] ?? [];
        $address = is_array($geo['address'] ?? null) ? $geo['address'] : $geo;
        $countryIso2 = $row['country'] ?? ($address['country_code'] ?? null) ?? ($geo['country_code'] ?? null);
        $city = $address['locality'] ?? $address['region'] ?? $geo['locality'] ?? null;
        $category = $row['category'] ?? null;

        if (!is_string($id) || $id === '') return false;
        if (!is_string($startStr) || $startStr === '') return false;
        if (!is_array($location) || count($location) < 2) return false;
        if (!is_string($countryIso2) || $countryIso2 === '') return false;
        if (!is_string($city) || $city === '') return false;
        if (!is_string($category) || $category === '') return false;

        try {
            $startsAt = (new \DateTimeImmutable($startStr))->setTimezone(new \DateTimeZone('UTC'));
        } catch (\Throwable) {
            return false;
        }

        $lon = (float) $location[0];
        $lat = (float) $location[1];

        $venueName = $this->pickVenueName($row, $city);

        $countryEntity = $this->findOrCreateCountry(strtoupper($countryIso2));
        $poiEntity = $this->findPoi($city, $countryEntity, $lat, $lon);
        if (!$poiEntity instanceof Poi) {
            // POI not in curated list — skip this event
            return false;
        }
        $locationEntity = $this->findOrCreateLocation($venueName, $lat, $lon, $poiEntity);
        $categoryEntity = $this->findOrCreateCategory($category);
        $providerEntity = $this->findOrCreateProvider();

        $attendance = isset($row['phq_attendance']) ? (int) $row['phq_attendance'] : null;
        $title = isset($row['title']) && is_string($row['title']) && $row['title'] !== '' ? $row['title'] : null;
        $this->upsertEvent($id, $title, $startsAt, $locationEntity, $categoryEntity, $providerEntity, $attendance);

        return true;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function pickVenueName(array $row, string $cityFallback): string
    {
        $entities = $row['entities'] ?? [];
        if (is_array($entities)) {
            foreach ($entities as $e) {
                if (is_array($e) && ($e['type'] ?? null) === 'venue' && !empty($e['name'])) {
                    return (string) $e['name'];
                }
            }
        }
        $title = $row['title'] ?? null;
        return is_string($title) && $title !== '' ? $title : $cityFallback;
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

    private function findOrCreateCategory(string $name): EventCategory
    {
        if (isset($this->categoryCache[$name])) {
            return $this->categoryCache[$name];
        }
        $cat = $this->categoryRepo->findOneBy(['name' => $name]);
        if (!$cat) {
            $cat = (new EventCategory())->setName($name);
            $this->em->persist($cat);
        }
        return $this->categoryCache[$name] = $cat;
    }

    private function findOrCreateCountry(string $iso2): Country
    {
        if (isset($this->countryCache[$iso2])) {
            return $this->countryCache[$iso2];
        }
        // Prefer to match an existing row via ISO alpha-2 (sofascore inserts those when known).
        $country = $this->countryRepo->findOneBy(['countryIso1' => $iso2])
            ?? $this->countryRepo->findOneBy(['countryName' => $iso2]);
        if (!$country) {
            $country = (new Country())
                ->setCountryName($iso2) // best-effort; could be backfilled later with a real name
                ->setCountryIso1($iso2);
            $this->em->persist($country);
        }
        return $this->countryCache[$iso2] = $country;
    }

    /**
     * Resolve a POI for the event. Connector never creates POIs (curated externally).
     *
     * Strategy:
     *  1. GPS: closest POI whose radius_km contains the event coords.
     *  2. Name: fall back to (country, city) lookup.
     */
    private function findPoi(string $cityName, Country $country, float $lat, float $lon): ?Poi
    {
        if ($lat !== 0.0 || $lon !== 0.0) {
            $gpsKey = 'gps:' . round($lat, 4) . ',' . round($lon, 4);
            if (array_key_exists($gpsKey, $this->poiCache)) {
                return $this->poiCache[$gpsKey];
            }
            $poi = $this->poiRepo->findClosestForCoordinates($lat, $lon);
            if ($poi !== null) {
                return $this->poiCache[$gpsKey] = $poi;
            }
        }

        $nameKey = 'name:' . $country->getCountryName() . '|' . $cityName;
        if (array_key_exists($nameKey, $this->poiCache)) {
            return $this->poiCache[$nameKey];
        }
        $poi = $this->poiRepo->findOneBy(['country' => $country, 'poiName' => $cityName]);
        return $this->poiCache[$nameKey] = $poi;
    }

    private function findOrCreateLocation(string $name, float $lat, float $lon, Poi $poi): Location
    {
        $key = $poi->getCountry()->getCountryName() . '|' . $poi->getPoiName() . '|' . $name;
        if (isset($this->locationCache[$key])) {
            return $this->locationCache[$key];
        }
        $loc = $this->locationRepo->findOneBy(['poi' => $poi, 'locationName' => $name]);
        if (!$loc) {
            $loc = (new Location())
                ->setPoi($poi)
                ->setLocationName($name)
                ->setLatitude($lat)
                ->setLongitude($lon);
            $this->em->persist($loc);
        }
        return $this->locationCache[$key] = $loc;
    }

    private function upsertEvent(
        string $phqId,
        ?string $eventName,
        \DateTimeImmutable $startsAt,
        Location $location,
        EventCategory $category,
        Provider $provider,
        ?int $attendance,
    ): void {
        $externalId = self::SOURCE . ':' . $phqId;
        $event = $this->eventRepo->findOneBy(['externalId' => $externalId]) ?? new Event();
        $event
            ->setExternalId($externalId)
            ->setEventName($eventName)
            ->setLocation($location)
            ->setEventCategory($category)
            ->setProvider($provider)
            ->setStartDatetime($startsAt)
            ->setProjectedAttendance($attendance);
        $this->em->persist($event);
    }
}
