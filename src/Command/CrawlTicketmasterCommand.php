<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\TicketmasterClient;
use App\Service\TicketmasterEvents;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:crawl:ticketmaster', description: 'Crawl Ticketmaster events for every supported country at a given page')]
final class CrawlTicketmasterCommand extends Command
{
    public function __construct(
        private readonly TicketmasterClient $client,
        private readonly TicketmasterEvents $eventsHandler,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('country', null, InputArgument::OPTIONAL, 'Limit to a single ISO country code')
            ->addOption('months', null, InputOption::VALUE_REQUIRED, 'Number of months to look ahead', 6)
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $country = $input->getOption('country');
        $countries = ($country !== null && $country !== '')
            ? [strtoupper((string) $country)]
            : TicketmasterClient::COUNTRIES;

        $months = max(1, (int) $input->getOption('months'));
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $startDate = $now->modify('+2 weeks');
        $endDate = $startDate->modify(sprintf('+%d months', $months));

        $io->title(sprintf(
            'Ticketmaster crawl — %s → %s',
            $startDate->format('Y-m-d'),
            $endDate->format('Y-m-d'),
        ));

        $start = microtime(true);
        $totalEvents = 0;
        $totalPersisted = 0;
        $countriesWithEvents = 0;

        foreach ($countries as $code) {
            $events = $this->client->getEventsForCountry($code, $startDate, $endDate);
            $count = count($events);
            $totalEvents += $count;

            if ($count === 0) {
                $io->writeln(sprintf('  %s: 0 events', $code));
                continue;
            }

            $countriesWithEvents++;
            $result = $this->eventsHandler->importEvents($code, $events);
            $totalPersisted += $result['persisted'];
            $io->writeln(sprintf(
                '  %s: %d events (persisted %d, skipped %d)',
                $code,
                $count,
                $result['persisted'],
                $result['skipped'],
            ));
        }

        $elapsed = microtime(true) - $start;
        $io->success(sprintf(
            'Done in %.1fs — fetched %d events across %d countries, persisted %d',
            $elapsed,
            $totalEvents,
            $countriesWithEvents,
            $totalPersisted,
        ));

        return Command::SUCCESS;
    }
}
