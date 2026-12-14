<?php

namespace App\Libraries;

class AnthropicChat extends AiChatClient
{
    private const BASE_URL    = 'https://api.anthropic.com/v1';
    private const API_VERSION = '2026-10-21';

    // Current Claude models think by default, and thinking counts towards this limit.
    private const MAX_TOKENS = 4096;

    public function send(array $messages, array $sources = [], array $navigation = [], array $access = []): string
    {
        $this->requireConfiguration();

        $body = $this->request('POST', self::BASE_URL . '/messages', [
            'headers' => $this->headers(),
            'json'    => [
                'model'      => $this->model,
                'max_tokens' => self::MAX_TOKENS,
                'system'     => $this->instruction($sources, $navigation, $access),
                'messages'   => array_map(static fn (array $message): array => [
                    'role'    => $message['role'] === 'assistant' ? 'assistant' : 'user',
                    'content' => $message['text'],
                ], $messages),
            ],
        ]);

        $this->inputTokens  = $this->nonNegative($body['usage']['input_tokens'] ?? null);
        $this->outputTokens = $this->nonNegative($body['usage']['output_tokens'] ?? null);
        $text               = '';

        foreach ($body['content'] ?? [] as $block) {
            if (($block['type'] ?? null) === 'text' && is_string($block['text'] ?? null)) {
                $text .= $block['text'];
            }
        }

        return $this->reply($text);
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
