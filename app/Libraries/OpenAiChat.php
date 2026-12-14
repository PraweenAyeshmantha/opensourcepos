<?php

namespace App\Libraries;

class OpenAiChat extends AiChatClient
{
    private const BASE_URL = 'https://api.openai.com/v1';

    // Reasoning models spend part of this on hidden reasoning, so it is larger than the visible reply needs.
    private const MAX_COMPLETION_TOKENS = 4096;

    public function send(array $messages, array $sources = [], array $navigation = [], array $access = []): string
    {
        $this->requireConfiguration();

        $body = $this->request('POST', self::BASE_URL . '/chat/completions', [
            'headers' => ['Authorization' => 'Bearer ' . $this->apiKey],
            'json'    => [
                'model'                 => $this->model,
                'max_completion_tokens' => self::MAX_COMPLETION_TOKENS,
                'messages'              => array_merge(
                    [['role' => 'system', 'content' => $this->instruction($sources, $navigation, $access)]],
                    array_map(static fn (array $message): array => [
                        'role'    => $message['role'] === 'assistant' ? 'assistant' : 'user',
                        'content' => $message['text'],
                    ], $messages),
                ),
            ],
        ]);

        $this->inputTokens  = $this->nonNegative($body['usage']['prompt_tokens'] ?? null);
        $this->outputTokens = $this->nonNegative($body['usage']['completion_tokens'] ?? null);
        $content            = $body['choices'][0]['message']['content'] ?? '';

        return $this->reply(is_string($content) ? $content : '');
    }

    public function models(): array
    {
        $this->requireConfiguration(false);

        $body = $this->request('GET', self::BASE_URL . '/models', ['headers' => ['Authorization' => 'Bearer ' . $this->apiKey]]);
        $ids  = array_filter(
            array_column($body['data'] ?? [], 'id'),
            static fn ($id): bool => is_string($id)
                && preg_match('/^(gpt-|chatgpt-|o\d)/', $id) === 1
                && preg_match('/(audio|realtime|transcribe|tts|image|search|embedding|instruct|moderation|codex|computer)/', $id) !== 1,
        );

        return $this->sortedModels($ids);
    }
}
