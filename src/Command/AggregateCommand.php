<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\PredictHqAggregationConnector;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:aggregate', description: 'Populate event_aggregation from an aggregated-demand API (e.g. predicthq)')]
class AggregateCommand extends Command
{
    public function __construct(
        private readonly PredictHqAggregationConnector $predicthq,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('source', InputArgument::OPTIONAL, 'Source name (currently only "predicthq")')
            ->addOption('start-offset-days', null, InputOption::VALUE_REQUIRED, 'Window start: N days ahead of today', 14)
            ->addOption('end-offset-days', null, InputOption::VALUE_REQUIRED, 'Window end: N days ahead of today', 30)
            ->addOption('start-date', null, InputOption::VALUE_REQUIRED, 'YYYY-MM-DD; overrides --start-offset-days')
            ->addOption('end-date', null, InputOption::VALUE_REQUIRED, 'YYYY-MM-DD; overrides --end-offset-days')
            ->addOption('country', null, InputOption::VALUE_REQUIRED, 'ISO country filter (e.g. US, DE)')
            ->addOption('max-pois', null, InputOption::VALUE_REQUIRED, 'Cap POIs queried (default: all)')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $source = $input->getArgument('source');

        if ($source === null) {
            $io->title('Available aggregation sources');
            $io->listing(['predicthq']);
            $io->writeln('Run: <info>php bin/console app:aggregate \<source\></info>');
            return Command::SUCCESS;
        }

        if ($source !== 'predicthq') {
            $io->error(sprintf('Unknown source "%s". Available: predicthq', $source));
            return Command::FAILURE;
        }

        $options = [
            'start_offset_days' => (int) $input->getOption('start-offset-days'),
            'end_offset_days' => (int) $input->getOption('end-offset-days'),
        ];
        foreach (['start-date' => 'start_date', 'end-date' => 'end_date', 'country' => 'country', 'max-pois' => 'max_pois'] as $cli => $key) {
            $v = $input->getOption($cli);
            if ($v !== null && $v !== '') {
                $options[$key] = $v;
            }
        }

        $io->title('Aggregate: predicthq');

        $start = microtime(true);
        $result = $this->predicthq->aggregate($options, fn (string $msg) => $io->writeln('  ' . $msg));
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
