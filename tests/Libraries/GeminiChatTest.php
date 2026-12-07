<?php

namespace Tests\Libraries;

use App\Libraries\GeminiChat;
use CodeIgniter\HTTP\CURLRequest;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Test\CIUnitTestCase;
use RuntimeException;

class GeminiChatTest extends CIUnitTestCase
{
    public function testUsage_AcceptsProviderTokenCounts(): void
    {
        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $response->method('getBody')->willReturn('{"candidates":[{"content":{"parts":[{"text":"Hello"}]}}],"usageMetadata":{"promptTokenCount":20,"totalTokenCount":35}}');
        $client = $this->createMock(CURLRequest::class);
        $client->method('post')->willReturn($response);
        $chat = new GeminiChat($client, 'test-key', 'gemini-3.1-flash-lite');
        $chat->send([]);
        $this->assertSame([20, 15], $chat->usage());
    }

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
                    && str_contains($instruction, 'promotions')
                    && str_contains($instruction, '"Items" is opened by clicking its icon');
            })
        )->willReturn($response);
        $chat = new GeminiChat($client, 'test-key', 'gemini-3.1-flash-lite');
        $this->assertSame('Hello', $chat->send([], [['file' => 'app/Views/items/manage.php', 'line' => 95, 'text' => 'promotions']], ['"Items" is opened by clicking its icon.']));
    }

    public function testSend_RequiresAccessRulesInInstruction(): void
    {
        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $response->method('getBody')->willReturn('{"candidates":[{"content":{"parts":[{"text":"Hello"}]}}]}');
        $client = $this->createMock(CURLRequest::class);
        $client->expects($this->once())->method('post')->with(
            $this->anything(),
            $this->callback(static function (array $options): bool {
                $instruction = $options['json']['systemInstruction']['parts'][0]['text'];
                return str_contains($instruction, "Access rules for this user:\n- This user can open only these modules: \"Sales\".")
                    && str_contains($instruction, 'does not have access to it');
            })
        )->willReturn($response);
        $chat = new GeminiChat($client, 'test-key', 'gemini-3.1-flash-lite');
        $this->assertSame('Hello', $chat->send([], [], [], ['This user can open only these modules: "Sales".']));
    }

    public function testSend_RejectsAllModulesWithoutAccessRules(): void
    {
        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $response->method('getBody')->willReturn('{"candidates":[{"content":{"parts":[{"text":"Hello"}]}}]}');
        $client = $this->createMock(CURLRequest::class);
        $client->expects($this->once())->method('post')->with(
            $this->anything(),
            $this->callback(static fn (array $options): bool => str_contains($options['json']['systemInstruction']['parts'][0]['text'], "Access rules for this user:\n- This user cannot open any module."))
        )->willReturn($response);
        $chat = new GeminiChat($client, 'test-key', 'gemini-3.1-flash-lite');
        $this->assertSame('Hello', $chat->send([]));
    }

    public function testSend_RejectsSourceFileReferencesInInstruction(): void
    {
        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $response->method('getBody')->willReturn('{"candidates":[{"content":{"parts":[{"text":"Hello"}]}}]}');
        $client = $this->createMock(CURLRequest::class);
        $client->expects($this->once())->method('post')->with(
            $this->anything(),
            $this->callback(static function (array $options): bool {
                $instruction = $options['json']['systemInstruction']['parts'][0]['text'];
                return ! str_contains($instruction, 'app/Views/employees/form.php')
                    && str_contains($instruction, 'not software developers')
                    && str_contains($instruction, 'Never mention source code, file names');
            })
        )->willReturn($response);
        $chat = new GeminiChat($client, 'test-key', 'gemini-3.1-flash-lite');
        $chat->send([], [['file' => 'app/Views/employees/form.php', 'line' => 1, 'text' => '"Permissions"']]);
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
