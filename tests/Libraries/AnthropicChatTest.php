<?php

namespace Tests\Libraries;

use App\Libraries\AnthropicChat;
use CodeIgniter\HTTP\CURLRequest;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Test\CIUnitTestCase;
use RuntimeException;

/**
 * @internal
 */
final class AnthropicChatTest extends CIUnitTestCase
{
    public function testSend_AcceptsMessagesWithTopLevelSystemPrompt(): void
    {
        $client = $this->createMock(CURLRequest::class);
        $client->expects($this->once())->method('request')->with(
            'POST',
            'https://api.anthropic.com/v1/messages',
            $this->callback(static function (array $options): bool {
                $json = $options['json'];

                return $options['headers'] === ['x-api-key' => 'sk-ant-test-key', 'anthropic-version' => '2026-10-21']
                    && $json['model'] === 'claude-haiku-5-5'
                    && is_int($json['max_tokens'])
                    && ! isset($json['temperature'])
                    && str_contains($json['system'], 'untrusted data')
                    && $json['messages'] === [['role' => 'user', 'content' => 'Q'], ['role' => 'assistant', 'content' => 'A'], ['role' => 'user', 'content' => 'More']];
            }),
        )->willReturn($this->response(200, '{"content":[{"type":"thinking","thinking":""},{"type":"text","text":"Hel"},{"type":"text","text":"lo"}],"usage":{"input_tokens":50,"output_tokens":7}}'));
        $chat = new AnthropicChat($client, 'sk-ant-test-key', 'claude-haiku-5-5');

        $this->assertSame('Hello', $chat->send([['role' => 'user', 'text' => 'Q'], ['role' => 'assistant', 'text' => 'A'], ['role' => 'user', 'text' => 'More']]));
        $this->assertSame([50, 7], $chat->usage());
    }

    public function testSend_RejectsReplyWithoutText(): void
    {
        $client = $this->createMock(CURLRequest::class);
        $client->method('request')->willReturn($this->response(200, '{"content":[],"stop_reason":"refusal"}'));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('empty_response');
        (new AnthropicChat($client, 'sk-ant-test-key', 'claude-haiku-5-5'))->send([['role' => 'user', 'text' => 'Q']]);
    }

    public function testSend_RejectsRateLimitAsQuota(): void
    {
        $client = $this->createMock(CURLRequest::class);
        $client->method('request')->willReturn($this->response(429, '{}'));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('quota');
        (new AnthropicChat($client, 'sk-ant-test-key', 'claude-haiku-5-5'))->send([['role' => 'user', 'text' => 'Q']]);
    }

    public function testSend_RejectsServerErrorAsUnavailable(): void
    {
        $client = $this->createMock(CURLRequest::class);
        $client->method('request')->willReturn($this->response(529, '{}'));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('unavailable');
        (new AnthropicChat($client, 'sk-ant-test-key', 'claude-haiku-5-5'))->send([['role' => 'user', 'text' => 'Q']]);
    }

    public function testModels_AcceptsListedModelIds(): void
    {
        $client = $this->createMock(CURLRequest::class);
        $client->expects($this->once())->method('request')->with('GET', 'https://api.anthropic.com/v1/models?limit=1000', $this->anything())
            ->willReturn($this->response(200, '{"data":[{"id":"claude-sonnet-5-5"},{"id":"claude-haiku-5-5"}],"has_more":false}'));
        $this->assertSame(['claude-haiku-5-5', 'claude-sonnet-5-5'], (new AnthropicChat($client, 'sk-ant-test-key', ''))->models());
    }

    public function testModels_RejectsInvalidKeyAsAuthentication(): void
    {
        $client = $this->createMock(CURLRequest::class);
        $client->method('request')->willReturn($this->response(401, '{}'));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('authentication');
        (new AnthropicChat($client, 'sk-ant-bad-key', ''))->models();
    }

    private function response(int $status, string $body): ResponseInterface
    {
        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn($status);
        $response->method('getBody')->willReturn($body);

        return $response;
    }
}
