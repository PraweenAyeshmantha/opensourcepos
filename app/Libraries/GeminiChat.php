<?php

namespace App\Libraries;

class GeminiChat extends AiChatClient
{
    private const BASE_URL = 'https://generativelanguage.googleapis.com/v1beta/models';

    public function send(array $messages, array $sources = [], array $navigation = [], array $access = []): string
    {
        $this->requireConfiguration();

        $body = $this->request('POST', self::BASE_URL . '/' . $this->model . ':generateContent', [
            'headers' => ['x-goog-api-key' => $this->apiKey],
            'json'    => [
                'systemInstruction' => ['parts' => [['text' => $this->instruction($sources, $navigation, $access)]]],
                'contents'          => array_map(static fn (array $message): array => [
                    'role'  => $message['role'] === 'assistant' ? 'model' : 'user',
                    'parts' => [['text' => $message['text']]],
                ], $messages),
                'generationConfig' => ['maxOutputTokens' => self::MAX_OUTPUT_TOKENS],
            ],
        ]);

        $this->inputTokens  = $this->nonNegative($body['usageMetadata']['promptTokenCount'] ?? null);
        $total              = $this->nonNegative($body['usageMetadata']['totalTokenCount'] ?? null);
        $this->outputTokens = $total !== null && $this->inputTokens !== null && $total >= $this->inputTokens ? $total - $this->inputTokens : null;
        $text               = '';

        foreach ($body['candidates'][0]['content']['parts'] ?? [] as $part) {
            if (isset($part['text']) && is_string($part['text'])) {
                $text .= $part['text'];
            }
        }

        return $this->reply($text);
    }

    public function models(): array
    {
        $this->requireConfiguration(false);

        $body = $this->request('GET', self::BASE_URL . '?pageSize=1000', ['headers' => ['x-goog-api-key' => $this->apiKey]]);
        $ids  = [];

        foreach ($body['models'] ?? [] as $model) {
            if (in_array('generateContent', $model['supportedGenerationMethods'] ?? [], true) && is_string($model['name'] ?? null)) {
                $ids[] = preg_replace('#^models/#', '', $model['name']);
            }
        }

        return $this->sortedModels($ids);
    }
}
