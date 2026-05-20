<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\ClaudeCurlService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:claude:test', description: 'Send a test prompt to Claude API via ClaudeCurlService')]
final class ClaudeTestCommand extends Command
{
    public function __construct(private readonly ClaudeCurlService $claude)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('prompt', null, InputOption::VALUE_REQUIRED, 'Prompt to send to Claude', 'Reply with: API key works')
            ->addOption('model', null, InputOption::VALUE_REQUIRED, 'Claude model name', 'claude-sonnet-4-20250514')
            ->addOption('max-tokens', null, InputOption::VALUE_REQUIRED, 'Maximum output tokens', 128)
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $prompt = (string) $input->getOption('prompt');
        $model = (string) $input->getOption('model');
        $maxTokens = max(1, (int) $input->getOption('max-tokens'));

        try {
            $response = $this->claude->messages([
                ['role' => 'user', 'content' => $prompt],
            ], $model, $maxTokens);
        } catch (\Throwable $e) {
            $io->error('Claude request failed: ' . $e->getMessage());
            return Command::FAILURE;
        }

        $text = $this->extractText($response);

        $io->success('Claude API request succeeded.');
        if ($text !== null) {
            $io->writeln($text);
        } else {
            $io->note('No text block found in response. Full JSON below.');
            $io->writeln(json_encode($response, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}');
        }

        return Command::SUCCESS;
    }

    /**
     * @param array<string, mixed> $response
     */
    private function extractText(array $response): ?string
    {
        $content = $response['content'] ?? null;
        if (!is_array($content)) {
            return null;
        }

        $parts = [];
        foreach ($content as $block) {
            if (!is_array($block)) {
                continue;
            }
            if (($block['type'] ?? null) === 'text' && isset($block['text']) && is_string($block['text'])) {
                $parts[] = $block['text'];
            }
        }

        if ($parts === []) {
            return null;
        }

        return trim(implode("\n", $parts));
    }
}

