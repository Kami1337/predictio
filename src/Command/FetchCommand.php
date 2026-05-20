<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\EventApiConnectorInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

#[AsCommand(name: 'app:fetch', description: 'Fetch events from a direct API source (e.g. predicthq)')]
class FetchCommand extends Command
{
    /** @var array<string, EventApiConnectorInterface> */
    private array $connectors = [];

    public function __construct(
        #[AutowireIterator('app.event_api_connector')]
        iterable $connectors,
    ) {
        parent::__construct();
        foreach ($connectors as $c) {
            $this->connectors[$c->getName()] = $c;
        }
    }

    protected function configure(): void
    {
        $this
            ->addArgument('source', InputArgument::OPTIONAL, 'API source name (omit to list available)')
            ->addOption('start-offset-days', null, InputOption::VALUE_REQUIRED, 'Window start: N days ahead of today', 14)
            ->addOption('end-offset-days', null, InputOption::VALUE_REQUIRED, 'Window end: N days ahead of today', 30)
            ->addOption('start-date', null, InputOption::VALUE_REQUIRED, 'YYYY-MM-DD; overrides --start-offset-days')
            ->addOption('end-date', null, InputOption::VALUE_REQUIRED, 'YYYY-MM-DD; overrides --end-offset-days')
            ->addOption('country', null, InputOption::VALUE_REQUIRED, 'ISO-2 country filter (e.g. US, DE)')
            ->addOption('max-pages', null, InputOption::VALUE_REQUIRED, 'Cap on pages fetched (safety limit)')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $source = $input->getArgument('source');

        if ($source === null) {
            $io->title('Available API sources');
            if ($this->connectors === []) {
                $io->warning('No API connectors registered.');
                return Command::SUCCESS;
            }
            $io->listing(array_keys($this->connectors));
            $io->writeln('Run: <info>php bin/console app:fetch \<source\></info>');
            return Command::SUCCESS;
        }

        if (!isset($this->connectors[$source])) {
            $io->error(sprintf('Unknown source "%s". Available: %s', $source, implode(', ', array_keys($this->connectors)) ?: '(none)'));
            return Command::FAILURE;
        }

        $options = [
            'start_offset_days' => (int) $input->getOption('start-offset-days'),
            'end_offset_days' => (int) $input->getOption('end-offset-days'),
        ];
        foreach (['start-date' => 'start_date', 'end-date' => 'end_date', 'country' => 'country', 'max-pages' => 'max_pages'] as $cli => $key) {
            $v = $input->getOption($cli);
            if ($v !== null && $v !== '') {
                $options[$key] = $v;
            }
        }

        $connector = $this->connectors[$source];
        $io->title(sprintf('Fetch: %s', $connector->getName()));

        $start = microtime(true);
        $result = $connector->fetch($options, fn (string $msg) => $io->writeln('  ' . $msg));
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
