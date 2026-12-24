<?php

namespace App\Libraries;

class OpenAiChat extends AiChatClient
{
    private const BASE_URL = 'https://api.openai.com/v1';

    // Reasoning models spend part of this on hidden reasoning, so it is larger than the visible reply needs.
    private const MAX_COMPLETION_TOKENS = 4096;

    protected function complete(string $instruction, array $turns, array $tools, bool $mayLookUp): array
    {
        $lookups = $tools === [] ? [] : [
            'tools'       => array_map(static fn (array $tool): array => ['type' => 'function', 'function' => $tool], $tools),
            'tool_choice' => $mayLookUp ? 'auto' : 'none',
        ];
        $body = $this->request('POST', self::BASE_URL . '/chat/completions', [
            'headers' => ['Authorization' => 'Bearer ' . $this->apiKey],
            'json'    => [
                'model'                 => $this->model,
                'max_completion_tokens' => self::MAX_COMPLETION_TOKENS,
                'messages'              => [['role' => 'system', 'content' => $instruction], ...$turns],
            ] + $lookups,
        ]);

        $this->addUsage($this->nonNegative($body['usage']['prompt_tokens'] ?? null), $this->nonNegative($body['usage']['completion_tokens'] ?? null));
        $message   = $body['choices'][0]['message'] ?? [];
        $content   = $message['content'] ?? '';
        $toolCalls = $message['tool_calls'] ?? [];
        $calls     = [];

        foreach (is_array($toolCalls) ? $toolCalls : [] as $call) {
            $arguments = json_decode((string) ($call['function']['arguments'] ?? ''), true);
            $calls[]   = ['id' => (string) ($call['id'] ?? ''), 'name' => (string) ($call['function']['name'] ?? ''), 'arguments' => is_array($arguments) ? $arguments : []];
        }

        return [
            'text'  => is_string($content) ? $content : '',
            'calls' => $calls,
            'turn'  => ['role' => 'assistant', 'content' => $content, 'tool_calls' => $toolCalls],
        ];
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
        return array_map(static fn (array $result): array => [
            'role'         => 'tool',
            'tool_call_id' => $result['id'],
            'content'      => json_encode($result['result'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ], $results);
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
