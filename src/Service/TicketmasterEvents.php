<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Country;
use App\Entity\Event;
use App\Entity\EventCategory;
use App\Entity\Location;
use App\Entity\Poi;
use App\Entity\Provider;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use App\Repository\PoiRepository;

final class TicketmasterEvents
{
    private const PROVIDER_NAME = 'Ticketmaster';
    private const DEFAULT_POI_RADIUS_KM = 25;
    private const FALLBACK_CATEGORY = 'Music';

    /** @var array<string, Country> */
    private array $countryCache = [];
    /** @var array<string, EventCategory> */
    private array $categoryCache = [];
    /** @var array<string, Poi> */
    private array $poiCache = [];
    /** @var array<string, true> */
    private array $externalIdsCache = [];

    private array $locationsCache = [];
    private ?Provider $provider = null;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly LoggerInterface $logger,
        private readonly PoiRepository $poiRepo,
    ) {
    }

    /**
     * @param list<array<string, mixed>> $events Decoded Ticketmaster event objects.
     * @return array{persisted: int, skipped: int}
     */
    public function importEvents(string $countryIso, array $events): array
    {
        $persisted = 0;
        $skipped = 0;

        foreach ($events as $event) {
            if ($this->persistEvent($countryIso, $event)) {
                $persisted++;
            } else {
                $skipped++;
            }
        }

        $this->em->flush();

        return ['persisted' => $persisted, 'skipped' => $skipped];
    }

    /**
     * @param array<string, mixed> $event
     */
    private function persistEvent(string $countryIso, array $event): bool
    {
        $externalId = $event['id'] ?? null;
        if (!is_string($externalId) || $externalId === '') {
            return false;
        }

        if (isset($this->externalIdsCache[$externalId])) {
            return false;
        }

        if ($eventData = $this->em->getRepository(Event::class)->findOneBy(['externalId' => $externalId]) !== null) {
            $this->externalIdsCache[$externalId] = $eventData;
            return false;
        }

        $startStr = $event['dates']['start']['dateTime'] ?? null;
        if (!is_string($startStr) || $startStr === '') {
            return false;
        }
        $startDatetime = new \DateTimeImmutable($startStr);

        $venue = $event['_embedded']['venues'][0] ?? null;
        if (!is_array($venue)) {
            return false;
        }

        $venueName = $venue['name'] ?? null;
        $venueLat = isset($venue['location']['latitude']) ? (float) $venue['location']['latitude'] : null;
        $venueLng = isset($venue['location']['longitude']) ? (float) $venue['location']['longitude'] : null;
        if (!is_string($venueName) || $venueLat === null || $venueLng === null) {
            return false;
        }

        $countryName = $venue['country']['name'] ?? $countryIso;
        $venueCountryCode = $venue['country']['countryCode'] ?? $countryIso;

        $country = $this->getOrCreateCountry((string) $venueCountryCode, (string) $countryName);
        $poi = $this->findPoi($venue, $country);
        if (!is_array($poi)) {
            return false;
        }
        $location = $this->getOrCreateLocation($poi, $venueName, $venueLat, $venueLng);
        $category = $this->getOrCreateCategory($this->extractCategoryName($event));

        $newEvent = (new Event())
            ->setExternalId($externalId)
            ->setLocation($location)
            ->setEventCategory($category)
            ->setProvider($this->getProvider())
            ->setStartDatetime($startDatetime)
            ->setEventName($event['name'] ?? null);


        $this->em->persist($newEvent);
        $this->externalIdsCache[$externalId] = $newEvent;

        return true;
    }

    private function getOrCreateCountry(string $iso, string $name): Country
    {
        $iso = strtoupper($iso);
        if (isset($this->countryCache[$iso])) {
            return $this->countryCache[$iso];
        }

        $country = $this->em->getRepository(Country::class)->findOneBy(['countryIso1' => $iso]);
        if ($country === null) {
            $country = (new Country())
                ->setCountryName($name)
                ->setCountryIso1($iso);
            $this->em->persist($country);
        }

        return $this->countryCache[$iso] = $country;
    }

    private function findPoi(array $venue, Country $country): ?Poi
    {
        $lat = isset($venue['location']['latitude']) ? (float) $venue['location']['latitude'] : 0.0;
        $lng = isset($venue['location']['longitude']) ? (float) $venue['location']['longitude'] : 0.0;

        if ($lat !== 0.0 || $lng !== 0.0) {
            $key = 'gps:' . round($lat, 4) . ',' . round($lng, 4);
            if (array_key_exists($key, $this->poiCache)) {
                return $this->poiCache[$key];
            }
            $poi = $this->poiRepo->findClosestForCoordinates($lat, $lng);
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

    private function getOrCreateLocation(Poi $poi, string $name, float $lat, float $lng): Location
    {
        $key = sprintf('%s|%s|%s', $name, $lat, $lng ?? '');
        if (isset($this->locationsCache[$key])) {
            return $this->locationsCache[$key];
        }
        $existing = $this->em->getRepository(Location::class)->findOneBy(['poi' => $poi, 'locationName' => $name]);
        if ($existing !== null) {
            return $existing;
        }

        $location = (new Location())
            ->setPoi($poi)
            ->setLocationName($name)
            ->setLatitude($lat)
            ->setLongitude($lng);

        $this->em->persist($location);
        $this->locationsCache[$key] = $location;

        return $location;
    }

    private function getOrCreateCategory(string $name): EventCategory
    {
        if (isset($this->categoryCache[$name])) {
            return $this->categoryCache[$name];
        }

        $category = $this->em->getRepository(EventCategory::class)->findOneBy(['name' => $name]);
        if ($category === null) {
            $category = (new EventCategory())->setName($name);
            $this->em->persist($category);
        }

        return $this->categoryCache[$name] = $category;
    }

    private function getProvider(): Provider
    {
        if ($this->provider !== null) {
            return $this->provider;
        }

        $provider = $this->em->getRepository(Provider::class)->findOneBy(['providerName' => self::PROVIDER_NAME]);
        if ($provider === null) {
            $provider = (new Provider())->setProviderName(self::PROVIDER_NAME);
            $this->em->persist($provider);
        }

        return $this->provider = $provider;
    }

    /**
     * @param array<string, mixed> $event
     */
    private function extractCategoryName(array $event): string
    {
        $name = $event['classifications'][0]['segment']['name'] ?? null;

        return (is_string($name) && $name !== '') ? $name : self::FALLBACK_CATEGORY;
    }
}
