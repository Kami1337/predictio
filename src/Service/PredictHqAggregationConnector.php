<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\EventAggregation;
use App\Entity\EventCategory;
use App\Entity\Poi;
use App\Entity\Provider;
use App\Repository\EventAggregationRepository;
use App\Repository\EventCategoryRepository;
use App\Repository\PoiRepository;
use App\Repository\ProviderRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

class PredictHqAggregationConnector
{
    private const SOURCE = 'predicthq';
    private const DEFAULT_START_OFFSET_DAYS = 14; // start +14 days from today
    private const DEFAULT_END_OFFSET_DAYS = 30;   // end +30 days from today

    /**
     * Map of PredictHQ Features API key → our event_category name.
     * For categories without a `phq_spend_*_transportation` counterpart (academic), spend is left null.
     */
    private const ATTENDANCE_FEATURES = [
        'phq_attendance_sports'              => 'sports',
        'phq_attendance_concerts'            => 'concerts',
        'phq_attendance_conferences'         => 'conferences',
        'phq_attendance_festivals'           => 'festivals',
        'phq_attendance_expos'               => 'expos',
        'phq_attendance_community'           => 'community',
        'phq_attendance_performing_arts'     => 'performing-arts',
        'phq_attendance_academic_graduation' => 'academic-graduation',
        'phq_attendance_academic_social'     => 'academic-social',
    ];

    /** Categories that have a corresponding phq_spend_*_transportation feature. */
    private const SPEND_FEATURES = [
        'phq_spend_sports_transportation'           => 'sports',
        'phq_spend_concerts_transportation'         => 'concerts',
        'phq_spend_conferences_transportation'      => 'conferences',
        'phq_spend_festivals_transportation'        => 'festivals',
        'phq_spend_expos_transportation'            => 'expos',
        'phq_spend_community_transportation'        => 'community',
        'phq_spend_performing_arts_transportation'  => 'performing-arts',
    ];

    /** @var array<string, EventCategory> */
    private array $categoryCache = [];
    private ?Provider $providerCache = null;
    private bool $spendUnavailable = false;

    public function __construct(
        private readonly PredictHqClient $client,
        private readonly EntityManagerInterface $em,
        private readonly PoiRepository $poiRepo,
        private readonly EventCategoryRepository $categoryRepo,
        private readonly ProviderRepository $providerRepo,
        private readonly EventAggregationRepository $aggRepo,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * @param array<string, mixed> $options
     * @return array{pois_total:int, pois_done:int, pois_skipped:int, rows_upserted:int, spend_unavailable:bool}
     */
    public function aggregate(array $options, ?callable $progress = null): array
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

        $countryFilter = !empty($options['country']) ? (string) $options['country'] : null;
        $maxPois = isset($options['max_pois']) ? max(1, (int) $options['max_pois']) : PHP_INT_MAX;

        $pois = $this->loadPois($countryFilter, $maxPois);
        $now = new \DateTimeImmutable();

        $poisDone = 0;
        $poisSkipped = 0;
        $rowsUpserted = 0;

        foreach ($pois as $poi) {
            if ($poi->getLatitude() == 0.0 && $poi->getLongitude() == 0.0) {
                $poisSkipped++;
                continue;
            }
            $radiusMeters = max(200, (int) $poi->getRadiusKm() * 1000); // PHQ min radius = 200m
            $radiusMeters = min(60000, $radiusMeters);                  // PHQ max radius = 60000m

            $rows = $this->fetchPoiFeatures($poi, $radiusMeters, $start, $end);
            if ($rows === null) {
                $poisSkipped++;
                if ($progress) {
                    $progress(sprintf('poi %s: skipped', $poi->getPoiName()));
                }
                continue;
            }

            $rowsUpserted += $this->persistRows($poi, $rows, $now);
            $poisDone++;

            if ($progress && $poisDone % 5 === 0) {
                $progress(sprintf('poi %d/%d (%s): rows so far = %d', $poisDone, count($pois), $poi->getPoiName(), $rowsUpserted));
            }
        }

        $this->em->flush();

        return [
            'pois_total' => count($pois),
            'pois_done' => $poisDone,
            'pois_skipped' => $poisSkipped,
            'rows_upserted' => $rowsUpserted,
            'spend_unavailable' => $this->spendUnavailable,
        ];
    }

    /** @return Poi[] */
    private function loadPois(?string $countryFilter, int $max): array
    {
        $qb = $this->poiRepo->createQueryBuilder('p');
        if ($countryFilter !== null) {
            $qb->join('p.country', 'c')
                ->andWhere('c.countryIso1 = :iso OR c.countryName = :name')
                ->setParameter('iso', strtoupper($countryFilter))
                ->setParameter('name', $countryFilter);
        }
        $qb->orderBy('p.id', 'ASC')->setMaxResults($max);
        return $qb->getQuery()->getResult();
    }

    /**
     * Fetch the per-day features for one POI. Returns the raw results[] rows, or null on hard failure.
     *
     * @return array<int, array<string, mixed>>|null
     */
    private function fetchPoiFeatures(Poi $poi, int $radiusMeters, \DateTimeImmutable $start, \DateTimeImmutable $end): ?array
    {
        $body = $this->buildFeaturesBody($poi, $radiusMeters, $start, $end, includeSpend: !$this->spendUnavailable);
        $resp = $this->client->features($body);

        if ($resp['status'] === 403 && !$this->spendUnavailable) {
            // Spend features almost certainly not on the plan — flip flag, retry without spend.
            $this->logger->warning('PredictHQ spend features unavailable; continuing without spend.');
            $this->spendUnavailable = true;
            $body = $this->buildFeaturesBody($poi, $radiusMeters, $start, $end, includeSpend: false);
            $resp = $this->client->features($body);
        }

        if ($resp['status'] !== 200 || !is_array($resp['body'])) {
            $this->logger->warning('Features call failed for POI', [
                'poi' => $poi->getPoiName(), 'status' => $resp['status'], 'error' => $resp['error_text']
            ]);
            return null;
        }

        $rows = $resp['body']['results'] ?? [];
        if (!is_array($rows)) {
            return null;
        }
        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildFeaturesBody(Poi $poi, int $radiusMeters, \DateTimeImmutable $start, \DateTimeImmutable $end, bool $includeSpend): array
    {
        $body = [
            'active' => ['gte' => $start->format('Y-m-d'), 'lte' => $end->format('Y-m-d')],
            'location' => ['geo' => [
                'lat' => $poi->getLatitude(),
                'lon' => $poi->getLongitude(),
                'radius' => $radiusMeters . 'm',
            ]],
        ];
        foreach (self::ATTENDANCE_FEATURES as $key => $_) {
            $body[$key] = true;
        }
        if ($includeSpend) {
            foreach (self::SPEND_FEATURES as $key => $_) {
                $body[$key] = true;
            }
        }
        return $body;
    }

    /**
     * Upsert one EventAggregation row per (POI, date, category). Returns number of rows touched.
     *
     * @param array<int, array<string, mixed>> $rows
     */
    private function persistRows(Poi $poi, array $rows, \DateTimeImmutable $collectedAt): int
    {
        $provider = $this->findOrCreateProvider();
        $touched = 0;

        foreach ($rows as $row) {
            $dateStr = $row['date'] ?? null;
            if (!is_string($dateStr) || $dateStr === '') {
                continue;
            }
            try {
                $date = new \DateTimeImmutable($dateStr, new \DateTimeZone('UTC'));
            } catch (\Throwable) {
                continue;
            }

            foreach (self::ATTENDANCE_FEATURES as $phqKey => $categoryName) {
                $stats = $row[$phqKey]['stats'] ?? null;
                if (!is_array($stats)) {
                    continue;
                }
                $count = (int) ($stats['count'] ?? 0);
                $sum = (int) ($stats['sum'] ?? 0);
                if ($count === 0 && $sum === 0) {
                    // Don't pollute with empty rows
                    continue;
                }

                $spendKey = array_search($categoryName, self::SPEND_FEATURES, true);
                $spendValue = null;
                if ($spendKey !== false && !$this->spendUnavailable) {
                    $spendStats = $row[$spendKey]['stats'] ?? null;
                    if (is_array($spendStats) && isset($spendStats['sum'])) {
                        $spendValue = number_format((float) $spendStats['sum'], 2, '.', '');
                    }
                }

                $category = $this->findOrCreateCategory($categoryName);

                $agg = $this->aggRepo->findOneBy([
                    'poi' => $poi,
                    'eventCategory' => $category,
                    'provider' => $provider,
                    'aggregationDate' => $date,
                ]) ?? new EventAggregation();

                $agg
                    ->setPoi($poi)
                    ->setEventCategory($category)
                    ->setProvider($provider)
                    ->setAggregationDate($date)
                    ->setEventCount($count)
                    ->setAttendanceSum($sum)
                    ->setTransportationSpendUsd($spendValue)
                    ->setCollectedAt($collectedAt);

                $this->em->persist($agg);
                $touched++;
            }
        }

        $this->em->flush();
        return $touched;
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
            $this->em->flush();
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
            $this->em->flush();
        }
        return $this->categoryCache[$name] = $cat;
    }
}
