<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Marker interface for event data sources that consume a structured API
 * (vs. EventCrawlerInterface implementations which scrape HTML).
 *
 * Lives alongside EventCrawlerInterface intentionally: the two abstractions
 * share a similar shape but represent fundamentally different acquisition modes.
 */
interface EventApiConnectorInterface
{
    /**
     * Short identifier used to pick this source from the CLI (e.g. "predicthq").
     */
    public function getName(): string;

    /**
     * Fetch events from the upstream API and persist.
     *
     * @param array<string, mixed> $options  Free-form per-source options. Common keys: "days_forward" (int).
     * @param callable|null        $progress Optional callback receiving human-readable progress strings.
     *
     * @return array<string, mixed> Summary stats.
     */
    public function fetch(array $options, ?callable $progress = null): array;
}
