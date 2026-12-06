<?php

namespace App\Libraries;

use CodeIgniter\HTTP\CURLRequest;
use RuntimeException;
use Throwable;

class GeminiChat
{
    public function __construct(private CURLRequest $client, private string $apiKey, private string $model)
    {
    }

    public function send(array $messages): string
    {
        if ($this->apiKey === '' || ! preg_match('/^[a-zA-Z0-9._-]+$/', $this->model)) {
            throw new RuntimeException('configuration');
        }

        try {
            $response = $this->client->post('https://generativelanguage.googleapis.com/v1beta/models/' . $this->model . ':generateContent', [
                'headers' => ['x-goog-api-key' => $this->apiKey],
                'json'    => [
                    'systemInstruction' => ['parts' => [['text' => 'You are an OSPOS assistant. You have no access to store data or the ability to change records. Do not claim otherwise.']]],
                    'contents'          => $messages,
                    'generationConfig'  => ['maxOutputTokens' => 1024],
                ],
                'http_errors'     => false,
                'timeout'         => 30,
                'connect_timeout' => 10,
            ]);
        } catch (Throwable) {
            throw new RuntimeException('unavailable');
        }

        if ($response->getStatusCode() === 429) {
            throw new RuntimeException('quota');
        }
        if ($response->getStatusCode() !== 200) {
            throw new RuntimeException('unavailable');
        }
        $body  = json_decode($response->getBody(), true);
        $parts = $body['candidates'][0]['content']['parts'] ?? [];
        $text  = '';

        foreach ($parts as $part) {
            if (isset($part['text']) && is_string($part['text'])) {
                $text .= $part['text'];
            }
        }
        if (trim($text) === '') {
            throw new RuntimeException('empty_response');
        }

        return $text;
    }
}
