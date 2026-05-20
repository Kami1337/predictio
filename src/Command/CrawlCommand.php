<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\EventCrawlerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

#[AsCommand(name: 'app:crawl', description: 'Run an event crawler by name (e.g. sofascore)')]
class CrawlCommand extends Command
{
    /** @var array<string, EventCrawlerInterface> */
    private array $crawlers = [];

    public function __construct(
        #[AutowireIterator('app.event_crawler')]
        iterable $crawlers,
    ) {
        parent::__construct();
        foreach ($crawlers as $crawler) {
            $this->crawlers[$crawler->getName()] = $crawler;
        }
    }

    protected function configure(): void
    {
        $this
            ->addArgument('source', InputArgument::OPTIONAL, 'Crawler name (omit to list available)')
            ->addOption('days', null, InputOption::VALUE_REQUIRED, 'How many days ahead, starting today', 7)
            ->addOption('sports', null, InputOption::VALUE_REQUIRED, 'Comma-separated sport slugs (sofascore-specific)')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $source = $input->getArgument('source');

        if ($source === null) {
            $io->title('Available crawlers');
            if ($this->crawlers === []) {
                $io->warning('No crawlers registered.');
                return Command::SUCCESS;
            }
            $io->listing(array_keys($this->crawlers));
            $io->writeln('Run: <info>php bin/console app:crawl \<source\></info>');
            return Command::SUCCESS;
        }

        if (!isset($this->crawlers[$source])) {
            $io->error(sprintf('Unknown source "%s". Available: %s', $source, implode(', ', array_keys($this->crawlers)) ?: '(none)'));
            return Command::FAILURE;
        }

        $options = [
            'days' => max(1, (int) $input->getOption('days')),
        ];
        $sportsOpt = $input->getOption('sports');
        if ($sportsOpt !== null && $sportsOpt !== '') {
            $options['sports'] = array_values(array_filter(array_map('trim', explode(',', (string) $sportsOpt))));
        }

        $crawler = $this->crawlers[$source];
        $io->title(sprintf('Crawl: %s', $crawler->getName()));

        $start = microtime(true);
        $result = $crawler->crawl($options, fn (string $msg) => $io->writeln('  ' . $msg));
        $elapsed = microtime(true) - $start;

        $io->success(sprintf('Done in %.1fs — %s', $elapsed, $this->summarize($result)));

        return Command::SUCCESS;
    }

    /** @param array<string, mixed> $result */
    private function summarize(array $result): string
    {
        $parts = [];
        foreach ($result as $k => $v) {
            $parts[] = sprintf('%s=%s', $k, is_scalar($v) ? (string) $v : json_encode($v));
        }
        return implode(' ', $parts);
    }
}
