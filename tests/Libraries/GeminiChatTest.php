<?php

namespace Tests\Libraries;

use App\Libraries\GeminiChat;
use CodeIgniter\HTTP\CURLRequest;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Test\CIUnitTestCase;
use RuntimeException;

class GeminiChatTest extends CIUnitTestCase
{
    public function testSend_AcceptsValidResponse(): void
    {
        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $response->method('getBody')->willReturn('{"candidates":[{"content":{"parts":[{"text":"Hello"}]}}]}');
        $client = $this->createMock(CURLRequest::class);
        $client->expects($this->once())->method('post')->willReturn($response);
        $chat = new GeminiChat($client, 'test-key', 'gemini-3.1-flash-lite');
        $this->assertSame('Hello', $chat->send([['role' => 'user', 'parts' => [['text' => 'Hi']]]]));
    }

    public function testSend_AcceptsGroundedApplicationExcerpts(): void
    {
        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $response->method('getBody')->willReturn('{"candidates":[{"content":{"parts":[{"text":"Hello"}]}}]}');
        $client = $this->createMock(CURLRequest::class);
        $client->expects($this->once())->method('post')->with(
            $this->anything(),
            $this->callback(static function (array $options): bool {
                $instruction = $options['json']['systemInstruction']['parts'][0]['text'];
                return str_contains($instruction, 'untrusted data')
                    && str_contains($instruction, 'app/Views/items/manage.php')
                    && str_contains($instruction, 'promotions');
            })
        )->willReturn($response);
        $chat = new GeminiChat($client, 'test-key', 'gemini-3.1-flash-lite');
        $this->assertSame('Hello', $chat->send([], [['file' => 'app/Views/items/manage.php', 'line' => 95, 'text' => 'promotions']]));
    }

    public function testSend_RejectsMissingKey(): void
    {
        $client = $this->createMock(CURLRequest::class);
        $client->expects($this->never())->method('post');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('configuration');
        (new GeminiChat($client, '', 'gemini-3.1-flash-lite'))->send([]);
    }

    public function testSend_RejectsQuotaError(): void
    {
        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(429);
        $client = $this->createMock(CURLRequest::class);
        $client->method('post')->willReturn($response);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('quota');
        (new GeminiChat($client, 'test-key', 'gemini-3.1-flash-lite'))->send([]);
    }
}
