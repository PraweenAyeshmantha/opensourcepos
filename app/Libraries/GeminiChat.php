<?php

namespace App\Libraries;

class GeminiChat extends AiChatClient
{
    private const BASE_URL = 'https://generativelanguage.googleapis.com/v1beta/models';

    protected function complete(string $instruction, array $turns, array $tools, bool $mayLookUp): array
    {
        $lookups = $tools === [] ? [] : [
            'tools'      => [['functionDeclarations' => $tools]],
            'toolConfig' => ['functionCallingConfig' => ['mode' => $mayLookUp ? 'AUTO' : 'NONE']],
        ];
        $body = $this->request('POST', self::BASE_URL . '/' . $this->model . ':generateContent', [
            'headers' => ['x-goog-api-key' => $this->apiKey],
            'json'    => [
                'systemInstruction' => ['parts' => [['text' => $instruction]]],
                'contents'          => $turns,
                'generationConfig'  => ['maxOutputTokens' => self::MAX_OUTPUT_TOKENS],
            ] + $lookups,
        ]);

        $input = $this->nonNegative($body['usageMetadata']['promptTokenCount'] ?? null);
        $total = $this->nonNegative($body['usageMetadata']['totalTokenCount'] ?? null);
        $this->addUsage($input, $total !== null && $input !== null && $total >= $input ? $total - $input : null);
        $text  = '';
        $calls = [];
        $parts = $body['candidates'][0]['content']['parts'] ?? [];

        foreach ($parts as $index => $part) {
            if (is_string($part['functionCall']['name'] ?? null)) {
                $arguments = $part['functionCall']['args'] ?? [];
                $calls[]   = ['id' => (string) ($part['functionCall']['id'] ?? ''), 'name' => $part['functionCall']['name'], 'arguments' => is_array($arguments) ? $arguments : []];

                $parts[$index]['functionCall']['args'] = $this->jsonObject($arguments);
            }
            if (isset($part['text']) && is_string($part['text'])) {
                $text .= $part['text'];
            }
        }

        return ['text' => $text, 'calls' => $calls, 'turn' => ['role' => 'model', 'parts' => $parts]];
    }

    protected function turns(array $messages): array
    {
        return array_map(static fn (array $message): array => [
            'role'  => $message['role'] === 'assistant' ? 'model' : 'user',
            'parts' => [['text' => $message['text']]],
        ], $messages);
    }

    protected function resultTurns(array $results): array
    {
        return [['role' => 'user', 'parts' => array_map(static fn (array $result): array => [
            'functionResponse' => ($result['id'] === '' ? [] : ['id' => $result['id']]) + ['name' => $result['name'], 'response' => $result['result']],
        ], $results)]];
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
