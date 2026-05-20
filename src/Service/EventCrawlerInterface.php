<?php

declare(strict_types=1);

namespace App\Service;

interface EventCrawlerInterface
{
    /**
     * Short identifier used to pick this crawler from the CLI (e.g. "sofascore", "eventbrite").
     */
    public function getName(): string;

    /**
     * Run the crawl.
     *
     * @param array<string, mixed> $options  Free-form per-crawler options. Common keys: "days" (int).
     *                                       Implementations should validate / default what they need.
     * @param callable|null        $progress Optional callback receiving human-readable progress strings.
     *
     * @return array<string, mixed> Summary stats. Common keys: "events", "days". Crawler may add more.
     */
    public function crawl(array $options, ?callable $progress = null): array;
}
