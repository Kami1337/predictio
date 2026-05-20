<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\ClaudeCurlService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:poi:routes', description: 'List all routes arriving at a given POI via the 12go MCP server')]
final class PoiRoutesCommand extends Command
{
    public function __construct(private readonly ClaudeCurlService $claude)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('poi', InputArgument::REQUIRED, 'POI name or destination (e.g. "Bangkok", "Chiang Mai")');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $poi = \trim((string) $input->getArgument('poi'));

        if ($poi === '') {
            $io->error('POI argument cannot be empty.');
            return Command::FAILURE;
        }

        $io->title(\sprintf('Routes arriving at "%s"', $poi));
        $io->note('Querying 12go MCP server via Claude — this may take a few seconds…');

        try {
            $response = $this->claude->messagesWithMcp([
                [
                    'role' => 'user',
                    'content' => \sprintf(
                        'Use the available tools to find all transportation routes that arrive at "%s". '
                        . 'For each route list: origin, destination, transport type (bus/train/ferry/flight/etc.), '
                        . 'and operator name where available. Format the output as a clear, readable list.',
                        $poi,
                    ),
                ],
            ]);
        } catch (\Throwable $e) {
            $io->error('Request failed: ' . $e->getMessage());
            return Command::FAILURE;
        }

        $text = $this->extractText($response);

        if ($text !== null) {
            $io->writeln($text);
        } else {
            $io->warning('No text response received. Raw JSON:');
            $io->writeln(\json_encode($response, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}');
        }

        return Command::SUCCESS;
    }

    /**
     * @param array<string, mixed> $response
     */
    private function extractText(array $response): ?string
    {
        $content = $response['content'] ?? null;
        if (!\is_array($content)) {
            return null;
        }

        $parts = [];
        foreach ($content as $block) {
            if (!\is_array($block)) {
                continue;
            }
            if (($block['type'] ?? null) === 'text' && isset($block['text']) && \is_string($block['text'])) {
                $parts[] = $block['text'];
            }
        }

        return $parts !== [] ? \trim(\implode("\n", $parts)) : null;
    }
}
