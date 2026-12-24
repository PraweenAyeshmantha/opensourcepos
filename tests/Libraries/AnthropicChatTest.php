<?php

namespace Tests\Libraries;

use App\Libraries\AnthropicChat;
use App\Libraries\BusinessInsights;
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

    public function testSend_AcceptsLookupBeforeTheAnswer(): void
    {
        $sent      = [];
        $responses = [
            '{"content":[{"type":"thinking","thinking":"","signature":"s1"},{"type":"tool_use","id":"tu_1","name":"low_stock_items","input":{}}],"usage":{"input_tokens":50,"output_tokens":7}}',
            '{"content":[{"type":"text","text":"Tea is low."}],"usage":{"input_tokens":80,"output_tokens":9}}',
        ];
        $client    = $this->createMock(CURLRequest::class);
        $client->method('request')->willReturnCallback(function (string $method, string $url, array $options) use (&$sent, &$responses): ResponseInterface {
            $sent[] = json_decode(json_encode($options['json']));

            return $this->response(200, array_shift($responses));
        });
        $chat = new AnthropicChat($client, 'sk-ant-test-key', 'claude-haiku-5-5');

        $this->assertSame('Tea is low.', $chat->send([['role' => 'user', 'text' => 'What is low?']], [], [], [], $this->insights(['rows' => [['item' => 'Tea']]])));
        $this->assertSame([130, 16], $chat->usage());
        $this->assertSame('low_stock_items', $sent[0]->tools[0]->name);
        $this->assertSame('object', $sent[0]->tools[0]->input_schema->type);
        $this->assertStringContainsString('Today is Monday.', $sent[0]->system);
        $this->assertStringNotContainsString('no access to live store records', $sent[0]->system);
        $this->assertEquals(json_decode('{"role":"assistant","content":[{"type":"thinking","thinking":"","signature":"s1"},{"type":"tool_use","id":"tu_1","name":"low_stock_items","input":{}}]}'), $sent[1]->messages[1]);
        $this->assertEquals([(object) ['type' => 'tool_result', 'tool_use_id' => 'tu_1', 'content' => '{"rows":[{"item":"Tea"}]}']], $sent[1]->messages[2]->content);
    }

    public function testSend_RejectsEndlessLookups(): void
    {
        $sent   = [];
        $client = $this->createMock(CURLRequest::class);
        $client->method('request')->willReturnCallback(function (string $method, string $url, array $options) use (&$sent): ResponseInterface {
            $sent[] = $options['json']['tool_choice']['type'];

            return $this->response(200, '{"content":[{"type":"text","text":"Still looking."},{"type":"tool_use","id":"tu","name":"low_stock_items","input":{"limit":1}}]}');
        });

        $this->assertSame('Still looking.', (new AnthropicChat($client, 'sk-ant-test-key', 'claude-haiku-5-5'))->send([['role' => 'user', 'text' => 'Q']], [], [], [], $this->insights([])));
        $this->assertSame(['auto', 'auto', 'auto', 'none'], $sent);
    }

    public function testSend_RejectsToolsWithoutInsights(): void
    {
        $client = $this->createMock(CURLRequest::class);
        $client->expects($this->once())->method('request')->with('POST', $this->anything(), $this->callback(static fn (array $options): bool => ! isset($options['json']['tools'])
            && ! isset($options['json']['tool_choice'])
            && str_contains($options['json']['system'], 'no access to live store records')))->willReturn($this->response(200, '{"content":[{"type":"text","text":"Hi"}]}'));

        $this->assertSame('Hi', (new AnthropicChat($client, 'sk-ant-test-key', 'claude-haiku-5-5'))->send([['role' => 'user', 'text' => 'Q']]));
    }

    private function insights(array $result): BusinessInsights
    {
        $insights = $this->createMock(BusinessInsights::class);
        $insights->method('instruction')->willReturn('Today is Monday.');
        $insights->method('definitions')->willReturn([['name' => 'low_stock_items', 'description' => 'Low stock.', 'parameters' => ['type' => 'object', 'properties' => ['limit' => ['type' => 'integer']]]]]);
        $insights->method('run')->willReturn($result);

        return $insights;
    }

    private function response(int $status, string $body): ResponseInterface
    {
        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn($status);
        $response->method('getBody')->willReturn($body);

        return $response;
    }
}
