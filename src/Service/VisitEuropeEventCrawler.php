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
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Contracts\HttpClient\ResponseInterface;

class VisitEuropeEventCrawler implements EventCrawlerInterface
{
    private const SOURCE = 'visit_europe';
    private const CATEGORY = 'festival';
    private const MAX_PAGES = 1;
    private const DETAIL_CONCURRENCY = 10;

    public function __construct(
        private readonly VisitEuropeClient $client,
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

    private ?Provider $providerCache = null;
    private ?EventCategory $categoryCache = null;
    /** @var array<string, Country> */
    private array $countryCache = [];
    /** @var array<string, Poi|null> */
    private array $poiCache = [];
    /** @var array<string, Location> */
    private array $locationCache = [];

    /**
     * Options:
     *  - max_pages (int, default = self::MAX_PAGES): listing pagination cap
     *
     * @param array<string, mixed> $options
     * @return array{events:int,pages:int}
     */
    public function crawl(array $options, ?callable $progress = null): array
    {
        $maxPages = max(1, (int) ($options['max_pages'] ?? self::MAX_PAGES));

        $listed = [];
        $pagesScanned = 0;
        for ($page = 0; $page < $maxPages; $page++) {
            $html = $this->client->getEventsPage($page);
            if ($html === null) {
                break;
            }
            $cards = $this->parseCards($html);
            $pagesScanned++;
            if ($progress) {
                $progress(sprintf('page %d: %d cards', $page, count($cards)));
            }
            if (count($cards) === 0) {
                break;
            }
            foreach ($cards as $card) {
                $listed[$card['slug']] = $card;
            }
        }

        if ($progress) {
            $progress(sprintf('total unique events: %d', count($listed)));
        }

        $persisted = $this->fetchDetailsAndPersist($listed, $progress);

        return [
            'events' => $persisted,
            'pages' => $pagesScanned,
        ];
    }

    /**
     * Parse one listing page; return rows of [slug, path, title, city, country].
     * @return list<array{slug:string,path:string,title:string,city:string,country:string}>
     */
    private function parseCards(string $html): array
    {
        $crawler = new Crawler($html);
        $cards = [];
        $crawler->filter('article.c-node--type-event')->each(function (Crawler $node) use (&$cards) {
            $link = $node->filter('a[href]')->first();
            if (!$link->count()) {
                return;
            }
            $path = (string) $link->attr('href');
            if (!str_starts_with($path, '/event/')) {
                return;
            }
            $slug = substr($path, strlen('/event/'));
            if ($slug === '') {
                return;
            }
            $title = $this->firstText($node, 'h2.c-node__title .c-field--name-title');
            $city = $this->firstText($node, '.c-field--name-field-title');
            $country = $this->firstText($node, '.c-field--name-field-country');
            $cards[] = [
                'slug' => $slug,
                'path' => $path,
                'title' => $title,
                'city' => $city,
                'country' => $country,
            ];
        });
        return $cards;
    }

    private function firstText(Crawler $scope, string $selector): string
    {
        $hit = $scope->filter($selector)->first();
        return $hit->count() ? trim($hit->text('')) : '';
    }

    /**
     * @param array<string, array{slug:string,path:string,title:string,city:string,country:string}> $listed
     */
    private function fetchDetailsAndPersist(array $listed, ?callable $progress): int
    {
        $persisted = 0;
        $entries = array_values($listed);

        foreach (array_chunk($entries, self::DETAIL_CONCURRENCY) as $batch) {
            $requests = [];
            foreach ($batch as $i => $card) {
                $requests[$i] = $this->client->eventDetailRequest($card['path']);
            }
            $datetimes = [];
            foreach ($batch as $i => $card) {
                $datetimes[$i] = $this->parseDetailDatetime($requests[$i]);
            }

            foreach ($batch as $i => $card) {
                $startsAt = $datetimes[$i];
                if (!$startsAt instanceof \DateTimeImmutable) {
                    continue;
                }
                if ($card['country'] === '' || $card['city'] === '' || $card['title'] === '') {
                    continue;
                }
                $country = $this->findOrCreateCountry($card['country']);
                $poi = $this->findPoi($card['city'], $country);
                if (!$poi instanceof Poi) {
                    // POI not in curated list — skip this event
                    continue;
                }
                $location = $this->findOrCreateLocation($card['title'], $poi);
                $this->upsertEvent($card['slug'], $card['title'], $startsAt, $location);
                $persisted++;
            }

            $this->em->flush();

            if ($progress) {
                $progress(sprintf('persisted %d / %d', $persisted, count($listed)));
            }
        }

        return $persisted;
    }

    private function parseDetailDatetime(ResponseInterface $resp): ?\DateTimeImmutable
    {
        try {
            $code = $resp->getStatusCode();
            $body = $resp->getContent(false);
            if ($code !== 200) {
                return null;
            }
            $crawler = new Crawler($body);
            $time = $crawler->filter('.c-field--name-field-start-date time[datetime]')->first();
            if (!$time->count()) {
                return null;
            }
            $iso = (string) $time->attr('datetime');
            if ($iso === '') {
                return null;
            }
            return new \DateTimeImmutable($iso);
        } catch (\Throwable $t) {
            $this->logger->warning('visit_europe detail parse failed', ['error' => $t->getMessage()]);
            return null;
        }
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

    private function findOrCreateCategory(): EventCategory
    {
        if ($this->categoryCache instanceof EventCategory) {
            return $this->categoryCache;
        }
        $category = $this->categoryRepo->findOneBy(['name' => self::CATEGORY]);
        if (!$category) {
            $category = (new EventCategory())->setName(self::CATEGORY);
            $this->em->persist($category);
        }
        return $this->categoryCache = $category;
    }

    private function findOrCreateCountry(string $name): Country
    {
        if (isset($this->countryCache[$name])) {
            return $this->countryCache[$name];
        }
        $country = $this->countryRepo->findOneBy(['countryName' => $name]);
        if (!$country) {
            $country = (new Country())->setCountryName($name);
            $this->em->persist($country);
        }
        return $this->countryCache[$name] = $country;
    }

    /**
     * Look up an existing POI; crawler does NOT create POIs (curated externally).
     */
    private function findPoi(string $city, Country $country): ?Poi
    {
        $key = $country->getCountryName() . '|' . $city;
        if (array_key_exists($key, $this->poiCache)) {
            return $this->poiCache[$key];
        }
        $poi = $this->poiRepo->findOneBy(['country' => $country, 'poiName' => $city]);
        return $this->poiCache[$key] = $poi;
    }

    private function findOrCreateLocation(string $name, Poi $poi): Location
    {
        $key = $poi->getCountry()->getCountryName() . '|' . $poi->getPoiName() . '|' . $name;
        if (isset($this->locationCache[$key])) {
            return $this->locationCache[$key];
        }
        $location = $this->locationRepo->findOneBy(['poi' => $poi, 'locationName' => $name]);
        if (!$location) {
            $location = (new Location())
                ->setPoi($poi)
                ->setLocationName($name)
                ->setLatitude(0.0)
                ->setLongitude(0.0);
            $this->em->persist($location);
        }
        return $this->locationCache[$key] = $location;
    }

    private function upsertEvent(string $slug, string $eventName, \DateTimeImmutable $startsAt, Location $location): void
    {
        $externalId = self::SOURCE . ':' . $slug;
        $event = $this->eventRepo->findOneBy(['externalId' => $externalId]) ?? new Event();
        $event
            ->setExternalId($externalId)
            ->setEventName($eventName !== '' ? $eventName : null)
            ->setLocation($location)
            ->setEventCategory($this->findOrCreateCategory())
            ->setProvider($this->findOrCreateProvider())
            ->setStartDatetime($startsAt->setTimezone(new \DateTimeZone('UTC')));
        $this->em->persist($event);
    }
}
