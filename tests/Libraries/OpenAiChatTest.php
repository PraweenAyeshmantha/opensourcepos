<?php

namespace Tests\Libraries;

use App\Libraries\BusinessInsights;
use App\Libraries\OpenAiChat;
use CodeIgniter\HTTP\CURLRequest;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Test\CIUnitTestCase;
use RuntimeException;

/**
 * @internal
 */
final class OpenAiChatTest extends CIUnitTestCase
{
    public function testSend_AcceptsChatCompletionWithSystemInstruction(): void
    {
        $client = $this->createMock(CURLRequest::class);
        $client->expects($this->once())->method('request')->with(
            'POST',
            'https://api.openai.com/v1/chat/completions',
            $this->callback(static function (array $options): bool {
                $messages = $options['json']['messages'];

                return $options['headers'] === ['Authorization' => 'Bearer sk-test-key']
                    && $options['json']['model'] === 'gpt-5-mini'
                    && $options['http_errors'] === false
                    && array_column($messages, 'role') === ['system', 'user', 'assistant', 'user']
                    && str_contains($messages[0]['content'], "Access rules for this user:\n- This user can open only these modules: \"Sales\".")
                    && $messages[2]['content'] === 'Answer';
            }),
        )->willReturn($this->response(200, '{"choices":[{"message":{"content":"Hello"}}],"usage":{"prompt_tokens":40,"completion_tokens":12}}'));
        $chat = new OpenAiChat($client, 'sk-test-key', 'gpt-5-mini');

        $this->assertSame('Hello', $chat->send(
            [['role' => 'user', 'text' => 'Q'], ['role' => 'assistant', 'text' => 'Answer'], ['role' => 'user', 'text' => 'More']],
            [],
            [],
            ['This user can open only these modules: "Sales".'],
        ));
        $this->assertSame([40, 12], $chat->usage());
    }

    public function testSend_RejectsEmptyContent(): void
    {
        $client = $this->createMock(CURLRequest::class);
        $client->method('request')->willReturn($this->response(200, '{"choices":[{"message":{"content":null}}]}'));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('empty_response');
        (new OpenAiChat($client, 'sk-test-key', 'gpt-5-mini'))->send([['role' => 'user', 'text' => 'Q']]);
    }

    public function testSend_RejectsInvalidKeyAsAuthentication(): void
    {
        $client = $this->createMock(CURLRequest::class);
        $client->method('request')->willReturn($this->response(401, '{"error":{"message":"Incorrect API key"}}'));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('authentication');
        (new OpenAiChat($client, 'sk-bad-key', 'gpt-5-mini'))->send([['role' => 'user', 'text' => 'Q']]);
    }

    public function testSend_RejectsTransportFailureAsUnavailable(): void
    {
        $client = $this->createMock(CURLRequest::class);
        $client->method('request')->willThrowException(new RuntimeException('timeout'));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('unavailable');
        (new OpenAiChat($client, 'sk-test-key', 'gpt-5-mini'))->send([['role' => 'user', 'text' => 'Q']]);
    }

    public function testModels_AcceptsChatModelsOnly(): void
    {
        $client = $this->createMock(CURLRequest::class);
        $client->expects($this->once())->method('request')->with('GET', 'https://api.openai.com/v1/models', $this->anything())
            ->willReturn($this->response(200, '{"data":[{"id":"gpt-5-mini"},{"id":"text-embedding-3-small"},{"id":"gpt-4o-realtime-preview"},{"id":"o4-mini"},{"id":"dall-e-3"},{"id":"gpt-5"},{"id":"whisper-1"}]}'));
        $this->assertSame(['gpt-5', 'gpt-5-mini', 'o4-mini'], (new OpenAiChat($client, 'sk-test-key', ''))->models());
    }

    public function testModels_RejectsMissingKey(): void
    {
        $client = $this->createMock(CURLRequest::class);
        $client->expects($this->never())->method('request');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('configuration');
        (new OpenAiChat($client, '', ''))->models();
    }

    public function testSend_AcceptsLookupBeforeTheAnswer(): void
    {
        $sent      = [];
        $responses = [
            '{"choices":[{"message":{"content":null,"tool_calls":[{"id":"call_1","type":"function","function":{"name":"low_stock_items","arguments":"{\"limit\":2}"}}]}}],"usage":{"prompt_tokens":40,"completion_tokens":12}}',
            '{"choices":[{"message":{"content":"Tea is low."}}],"usage":{"prompt_tokens":60,"completion_tokens":5}}',
        ];
        $client    = $this->createMock(CURLRequest::class);
        $client->method('request')->willReturnCallback(function (string $method, string $url, array $options) use (&$sent, &$responses): ResponseInterface {
            $sent[] = json_decode(json_encode($options['json']));

            return $this->response(200, array_shift($responses));
        });
        $insights = $this->insights(['rows' => [['item' => 'Tea']]]);
        $insights->expects($this->once())->method('run')->with('low_stock_items', ['limit' => 2]);
        $chat = new OpenAiChat($client, 'sk-test-key', 'gpt-5-mini');

        $this->assertSame('Tea is low.', $chat->send([['role' => 'user', 'text' => 'What is low?']], [], [], [], $insights));
        $this->assertSame([100, 17], $chat->usage());
        $this->assertSame('function', $sent[0]->tools[0]->type);
        $this->assertSame('low_stock_items', $sent[0]->tools[0]->function->name);
        $this->assertSame(['system', 'user', 'assistant', 'tool'], array_column($sent[1]->messages, 'role'));
        $this->assertSame('call_1', $sent[1]->messages[2]->tool_calls[0]->id);
        $this->assertSame('call_1', $sent[1]->messages[3]->tool_call_id);
        $this->assertSame('{"rows":[{"item":"Tea"}]}', $sent[1]->messages[3]->content);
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
