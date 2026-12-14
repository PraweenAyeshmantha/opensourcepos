<?php

namespace Tests\Libraries;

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

    private function response(int $status, string $body): ResponseInterface
    {
        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn($status);
        $response->method('getBody')->willReturn($body);

        return $response;
    }
}
