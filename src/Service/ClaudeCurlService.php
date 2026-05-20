<?php

declare(strict_types=1);

namespace App\Service;

final class ClaudeCurlService
{
    private const API_URL = 'https://api.anthropic.com/v1/messages';
    private const MCP_SERVER_URL = 'https://mcp.12go.asia/mcp';
    private const MCP_SERVER_LABEL = '12go';

    public function __construct(
        private readonly string $apiKey,
    ) {}

    /**
     * @param array<int, array{role:string, content:string}> $messages
     *
     * @return array<string, mixed>
     */
    public function messages(
        array $messages,
        string $model = 'claude-sonnet-4-20250514',
        int $maxTokens = 256,
        string $apiVersion = '2023-06-01',
    ): array {
        return $this->doRequest([
            'model' => $model,
            'max_tokens' => $maxTokens,
            'messages' => $messages,
        ], $apiVersion, timeout: 30);
    }

    /**
     * Send a message to Claude with the 12go MCP server attached as a tool source.
     * Anthropic's infrastructure handles the MCP tool-call loop; a single API call
     * returns the final assistant response.
     *
     * @param array<int, array{role:string, content:string}> $messages
     *
     * @return array<string, mixed>
     */
    public function messagesWithMcp(
        array $messages,
        string $model = 'claude-sonnet-4-20250514',
        int $maxTokens = 4096,
        string $apiVersion = '2023-06-01',
    ): array {
        return $this->doRequest([
            'model' => $model,
            'max_tokens' => $maxTokens,
            'tools' => [
                [
                    'type' => 'mcp',
                    'server_label' => self::MCP_SERVER_LABEL,
                    'server_url' => self::MCP_SERVER_URL,
                ],
            ],
            'messages' => $messages,
        ], $apiVersion, betaFeatures: ['mcp-client-2025-04-04'], timeout: 60);
    }

    /**
     * Send a message to Claude with the built-in web search tool enabled.
     * Anthropic's infrastructure handles the search loop server-side.
     *
     * @param array<int, array{role:string, content:string}> $messages
     *
     * @return array<string, mixed>
     */
    public function messagesWithWebSearch(
        array $messages,
        string $model = 'claude-sonnet-4-20250514',
        int $maxTokens = 1024,
        string $apiVersion = '2023-06-01',
    ): array {
        return $this->doRequest([
            'model' => $model,
            'max_tokens' => $maxTokens,
            'tools' => [
                ['type' => 'web_search_20250305', 'name' => 'web_search'],
            ],
            'messages' => $messages,
        ], $apiVersion, betaFeatures: ['web-search-2025-03-05'], timeout: 60);
    }

    /**
     * @param array<string, mixed> $payload
     * @param string[]             $betaFeatures
     *
     * @return array<string, mixed>
     */
    private function doRequest(
        array $payload,
        string $apiVersion,
        array $betaFeatures = [],
        int $timeout = 30,
    ): array {
        if ($this->apiKey === '') {
            throw new \RuntimeException('CLAUDE_API_KEY is empty. Set it in `.env.local`.');
        }

        if (!\function_exists('curl_init')) {
            throw new \RuntimeException('The cURL extension is required to call Claude API.');
        }

        if (($payload['max_tokens'] ?? 1) < 1) {
            throw new \InvalidArgumentException('maxTokens must be at least 1.');
        }

        $headers = [
            'x-api-key: ' . $this->apiKey,
            'anthropic-version: ' . $apiVersion,
            'content-type: application/json',
        ];

        if ($betaFeatures !== []) {
            $headers[] = 'anthropic-beta: ' . \implode(',', $betaFeatures);
        }

        $ch = \curl_init(self::API_URL);
        if ($ch === false) {
            throw new \RuntimeException('Failed to initialize cURL.');
        }

        \curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => \json_encode($payload, JSON_THROW_ON_ERROR),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
        ]);

        $raw = \curl_exec($ch);
        if ($raw === false) {
            $error = \curl_error($ch);
            \curl_close($ch);
            throw new \RuntimeException('Claude cURL request failed: ' . $error);
        }

        $status = (int) \curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        \curl_close($ch);

        /** @var array<string, mixed> $decoded */
        $decoded = \json_decode((string) $raw, true, 512, JSON_THROW_ON_ERROR);

        if ($status < 200 || $status >= 300) {
            $message = isset($decoded['error']) ? \json_encode($decoded['error']) : $raw;
            throw new \RuntimeException(\sprintf('Claude API returned HTTP %d: %s', $status, $message));
        }

        return $decoded;
    }
}
