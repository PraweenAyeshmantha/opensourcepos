<?php

namespace App\Libraries;

class AnthropicChat extends AiChatClient
{
    private const BASE_URL    = 'https://api.anthropic.com/v1';
    private const API_VERSION = '2026-10-21';

    // Current Claude models think by default, and thinking counts towards this limit.
    private const MAX_TOKENS = 4096;

    protected function complete(string $instruction, array $turns, array $tools, bool $mayLookUp): array
    {
        $lookups = $tools === [] ? [] : [
            'tools'       => array_map(static fn (array $tool): array => ['name' => $tool['name'], 'description' => $tool['description'], 'input_schema' => $tool['parameters']], $tools),
            'tool_choice' => ['type' => $mayLookUp ? 'auto' : 'none'],
        ];
        $body = $this->request('POST', self::BASE_URL . '/messages', [
            'headers' => $this->headers(),
            'json'    => [
                'model'      => $this->model,
                'max_tokens' => self::MAX_TOKENS,
                'system'     => $instruction,
                'messages'   => $turns,
            ] + $lookups,
        ]);

        $this->addUsage($this->nonNegative($body['usage']['input_tokens'] ?? null), $this->nonNegative($body['usage']['output_tokens'] ?? null));
        $text   = '';
        $calls  = [];
        $blocks = $body['content'] ?? [];

        foreach ($blocks as $index => $block) {
            if (($block['type'] ?? null) === 'tool_use') {
                $arguments = $block['input'] ?? [];
                $calls[]   = ['id' => (string) ($block['id'] ?? ''), 'name' => (string) ($block['name'] ?? ''), 'arguments' => is_array($arguments) ? $arguments : []];

                $blocks[$index]['input'] = $this->jsonObject($arguments);
            }
            if (($block['type'] ?? null) === 'text' && is_string($block['text'] ?? null)) {
                $text .= $block['text'];
            }
        }

        return ['text' => $text, 'calls' => $calls, 'turn' => ['role' => 'assistant', 'content' => $blocks]];
    }

    protected function turns(array $messages): array
    {
        return array_map(static fn (array $message): array => [
            'role'    => $message['role'] === 'assistant' ? 'assistant' : 'user',
            'content' => $message['text'],
        ], $messages);
    }

    protected function resultTurns(array $results): array
    {
        return [['role' => 'user', 'content' => array_map(static fn (array $result): array => [
            'type'        => 'tool_result',
            'tool_use_id' => $result['id'],
            'content'     => json_encode($result['result'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ], $results)]];
    }

    public function models(): array
    {
        $this->requireConfiguration(false);

        $body = $this->request('GET', self::BASE_URL . '/models?limit=1000', ['headers' => $this->headers()]);

        return $this->sortedModels(array_column($body['data'] ?? [], 'id'));
    }

    private function headers(): array
    {
        return ['x-api-key' => $this->apiKey, 'anthropic-version' => self::API_VERSION];
    }
}
