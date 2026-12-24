<?php

namespace Tests\Libraries;

use App\Libraries\BusinessInsights;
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
        $client->method('request')->willReturn($response);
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
        $client->expects($this->once())->method('request')->willReturn($response);
        $chat = new GeminiChat($client, 'test-key', 'gemini-3.1-flash-lite');
        $this->assertSame('Hello', $chat->send([['role' => 'user', 'text' => 'Hi']]));
    }

    public function testSend_AcceptsGroundedApplicationExcerpts(): void
    {
        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $response->method('getBody')->willReturn('{"candidates":[{"content":{"parts":[{"text":"Hello"}]}}]}');
        $client = $this->createMock(CURLRequest::class);
        $client->expects($this->once())->method('request')->with(
            'POST',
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
        $client->expects($this->once())->method('request')->with(
            'POST',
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
        $client->expects($this->once())->method('request')->with(
            'POST',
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
        $client->expects($this->once())->method('request')->with(
            'POST',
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
        $client->expects($this->never())->method('request');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('configuration');
        (new GeminiChat($client, '', 'gemini-3.1-flash-lite'))->send([]);
    }

    public function testSend_RejectsQuotaError(): void
    {
        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(429);
        $client = $this->createMock(CURLRequest::class);
        $client->method('request')->willReturn($response);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('quota');
        (new GeminiChat($client, 'test-key', 'gemini-3.1-flash-lite'))->send([]);
    }

    public function testSend_AcceptsAssistantTurnsAsModelRole(): void
    {
        $client = $this->createMock(CURLRequest::class);
        $client->expects($this->once())->method('request')->with(
            'POST',
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.1-flash-lite:generateContent',
            $this->callback(static fn (array $options): bool => $options['headers'] === ['x-goog-api-key' => 'test-key']
                && array_column($options['json']['contents'], 'role') === ['user', 'model', 'user']
                && $options['json']['contents'][1]['parts'][0]['text'] === 'Answer')
        )->willReturn($this->response(200, '{"candidates":[{"content":{"parts":[{"text":"Hello"}]}}]}'));
        $chat = new GeminiChat($client, 'test-key', 'gemini-3.1-flash-lite');
        $this->assertSame('Hello', $chat->send([['role' => 'user', 'text' => 'Q'], ['role' => 'assistant', 'text' => 'Answer'], ['role' => 'user', 'text' => 'More']]));
    }

    public function testSend_RejectsRejectedKeyAsAuthentication(): void
    {
        $client = $this->createMock(CURLRequest::class);
        $client->method('request')->willReturn($this->response(403, '{}'));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('authentication');
        (new GeminiChat($client, 'test-key', 'gemini-3.1-flash-lite'))->send([]);
    }

    public function testSend_RejectsModelOutsideThePattern(): void
    {
        $client = $this->createMock(CURLRequest::class);
        $client->expects($this->never())->method('request');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('configuration');
        (new GeminiChat($client, 'test-key', '../models/x'))->send([]);
    }

    public function testModels_AcceptsOnlyModelsThatGenerateContent(): void
    {
        $client = $this->createMock(CURLRequest::class);
        $client->expects($this->once())->method('request')->with('GET', $this->stringContains('/v1beta/models?'), $this->anything())
            ->willReturn($this->response(200, '{"models":[{"name":"models/gemini-3.1-pro","supportedGenerationMethods":["generateContent"]},{"name":"models/text-embedding-004","supportedGenerationMethods":["embedContent"]},{"name":"models/gemini-3.1-flash-lite","supportedGenerationMethods":["countTokens","generateContent"]}]}'));
        $this->assertSame(['gemini-3.1-flash-lite', 'gemini-3.1-pro'], (new GeminiChat($client, 'test-key', ''))->models());
    }

    public function testSend_AcceptsLookupBeforeTheAnswer(): void
    {
        $sent      = [];
        $responses = [
            '{"candidates":[{"content":{"parts":[{"functionCall":{"name":"low_stock_items","args":{}},"thoughtSignature":"sig"}]}}],"usageMetadata":{"promptTokenCount":20,"totalTokenCount":35}}',
            '{"candidates":[{"content":{"parts":[{"text":"Tea is low."}]}}],"usageMetadata":{"promptTokenCount":40,"totalTokenCount":45}}',
        ];
        $client    = $this->createMock(CURLRequest::class);
        $client->method('request')->willReturnCallback(function (string $method, string $url, array $options) use (&$sent, &$responses): ResponseInterface {
            $sent[] = json_decode(json_encode($options['json']));

            return $this->response(200, array_shift($responses));
        });
        $chat = new GeminiChat($client, 'test-key', 'gemini-3.1-flash-lite');

        $this->assertSame('Tea is low.', $chat->send([['role' => 'user', 'text' => 'What is low?']], [], [], [], $this->insights(['rows' => [['item' => 'Tea']]])));
        $this->assertSame([60, 20], $chat->usage());
        $this->assertSame('low_stock_items', $sent[0]->tools[0]->functionDeclarations[0]->name);
        $this->assertSame('AUTO', $sent[0]->toolConfig->functionCallingConfig->mode);
        $this->assertEquals(json_decode('{"role":"model","parts":[{"functionCall":{"name":"low_stock_items","args":{}},"thoughtSignature":"sig"}]}'), $sent[1]->contents[1]);
        $this->assertEquals(json_decode('{"role":"user","parts":[{"functionResponse":{"name":"low_stock_items","response":{"rows":[{"item":"Tea"}]}}}]}'), $sent[1]->contents[2]);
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
