<?php

declare(strict_types=1);

namespace App\Service;

final class McpClient
{
    private const SERVER_URL = 'https://mcp.12go.asia/mcp';

    private int $idSeq = 0;

    /**
     * Call a tool on the MCP server via JSON-RPC 2.0 over streamable HTTP.
     *
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed> raw JSON-RPC result
     */
    public function callTool(string $toolName, array $arguments): array
    {
        if (!\function_exists('curl_init')) {
            throw new \RuntimeException('cURL extension is required.');
        }

        $payload = [
            'jsonrpc' => '2.0',
            'id' => ++$this->idSeq,
            'method' => 'tools/call',
            'params' => ['name' => $toolName, 'arguments' => $arguments],
        ];

        $ch = \curl_init(self::SERVER_URL);
        if ($ch === false) {
            throw new \RuntimeException('Failed to initialize cURL.');
        }

        \curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Accept: application/json, text/event-stream',
            ],
            CURLOPT_POSTFIELDS => \json_encode($payload, JSON_THROW_ON_ERROR),
            CURLOPT_TIMEOUT => 30,
            CURLOPT_CONNECTTIMEOUT => 10,
        ]);

        $raw = \curl_exec($ch);
        if ($raw === false) {
            $error = \curl_error($ch);
            \curl_close($ch);
            throw new \RuntimeException('MCP request failed: ' . $error);
        }

        $httpStatus = (int) \curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        \curl_close($ch);

        $decoded = $this->parseRpcResponse((string) $raw);

        if ($httpStatus < 200 || $httpStatus >= 300) {
            throw new \RuntimeException(\sprintf('MCP server returned HTTP %d', $httpStatus));
        }

        if (isset($decoded['error'])) {
            $msg = \is_array($decoded['error'])
                ? ($decoded['error']['message'] ?? \json_encode($decoded['error']))
                : (string) $decoded['error'];
            throw new \RuntimeException('MCP error: ' . $msg);
        }

        /** @var array<string, mixed> */
        return $decoded['result'] ?? [];
    }

    /**
     * Search for available trips between two stations on a given date.
     * Returns the raw text content from the MCP tool response.
     */
    public function searchRoutes(string $from, string $to, ?string $date = null): ?string
    {
        $date ??= (new \DateTimeImmutable('+3 days'))->format('Y-m-d');

        $result = $this->callTool('search', [
            'from' => $from,
            'to' => $to,
            'date' => $date,
            'currency' => 'EUR',
        ]);

        return $this->extractText($result);
    }

    /**
     * @param array<string, mixed> $result
     */
    public function extractText(array $result): ?string
    {
        $content = $result['content'] ?? null;
        if (!\is_array($content)) {
            return null;
        }

        $parts = [];
        foreach ($content as $item) {
            if (\is_array($item) && ($item['type'] ?? null) === 'text' && isset($item['text'])) {
                $parts[] = (string) $item['text'];
            }
        }

        return $parts !== [] ? \implode("\n", $parts) : null;
    }

    /**
     * Handles both plain JSON and SSE (text/event-stream) responses.
     *
     * @return array<string, mixed>
     */
    private function parseRpcResponse(string $raw): array
    {
        $raw = \trim($raw);

        // Plain JSON response
        if (\str_starts_with($raw, '{')) {
            /** @var array<string, mixed> */
            return \json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        }

        // SSE response — extract the last data: line that is valid JSON
        foreach (\array_reverse(\explode("\n", $raw)) as $line) {
            $line = \trim($line);
            if (\str_starts_with($line, 'data:')) {
                $json = \trim(\substr($line, 5));
                if ($json !== '' && $json !== '[DONE]') {
                    try {
                        /** @var array<string, mixed> */
                        return \json_decode($json, true, 512, JSON_THROW_ON_ERROR);
                    } catch (\JsonException) {
                        continue;
                    }
                }
            }
        }

        throw new \RuntimeException('Could not parse MCP response: ' . \substr($raw, 0, 300));
    }
}
