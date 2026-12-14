<?php

namespace Tests\Controllers;

use App\Models\Appconfig;
use CodeIgniter\Database\Config;
use CodeIgniter\HTTP\CURLRequest;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use Config\OSPOS;
use Config\Services;
use Tests\Support\EmployeeFixtureTrait;

/**
 * @internal
 */
final class AiChatControllerTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use EmployeeFixtureTrait;
    use FeatureTestTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace;
    private static bool $doneBootstrap = false;
    private string $encryptionKey      = '';

    protected function setUp(): void
    {
        if (! self::$doneBootstrap) {
            Config::seeder($this->DBGroup)->call('App\Database\Seeds\TestDatabaseBootstrapSeeder');
            Config::connect($this->DBGroup)->close();
            self::$doneBootstrap = true;
        }
        parent::setUp();
        config(OSPOS::class)->update_settings();
        service('language')->setLocale('en');
        $employeeId = $this->createEmployee(grants: [
            ['permission_id' => 'sales', 'menu_group' => 'home'],
            ['permission_id' => 'reports', 'menu_group' => 'home'],
            ['permission_id' => 'reports_sales', 'menu_group' => '--'],
        ]);
        $this->withSession(['person_id' => $employeeId, 'menu_group' => 'home']);
    }

    public function testGetIndex_AcceptsEmployeeWithoutConfigurationAccess(): void
    {
        $response = $this->get('/ai_chat');
        $response->assertStatus(200);
        $this->assertStringContainsString('data-ai-launcher', (string) $response->getBody());
    }

    public function testGetIndex_AcceptsNoticeAsFirstScrollingMessage(): void
    {
        $response = $this->get('/ai_chat');
        $response->assertStatus(200);
        $this->assertMatchesRegularExpression('/data-ai-messages>\s*<p class="ai-chat-notice" data-ai-notice>/', (string) $response->getBody());
    }

    public function testPostSend_RejectsReportWithoutGrant(): void
    {
        $response = $this->askQuestion('How do I open the inventory summary report?');
        $response->assertStatus(200);
        $this->assertSame(lang('Ai.no_access'), json_decode((string) $response->getJSON(), true)['reply']);
    }

    public function testPostSend_RejectsScreenWithoutPermission(): void
    {
        $response = $this->askQuestion('How do I add a new employee?');
        $response->assertStatus(200);
        $this->assertSame(lang('Ai.no_access'), json_decode((string) $response->getJSON(), true)['reply']);
    }

    public function testPostSend_AcceptsGrantedReportQuestion(): void
    {
        $response = $this->askQuestion('How do I open the sales summary report?');
        // Passing the access check reaches Gemini, which has no API key in the test environment.
        $response->assertStatus(503);
        $this->assertSame(lang('Ai.configuration'), json_decode((string) $response->getJSON(), true)['message']);
    }

    protected function tearDown(): void
    {
        if ($this->encryptionKey !== '') {
            model(Appconfig::class)->batch_save(['ai_chat_mode' => 'system', 'ai_chat_api_key' => '', 'ai_chat_key_hint' => '', 'ai_chat_fallback' => '0', 'ai_chat_key_error' => '']);
            config('Encryption')->key = $this->encryptionKey === '-' ? '' : $this->encryptionKey;
            Services::resetSingle('encrypter');
        }
        Services::resetSingle('curlrequest');
        unset($_SERVER['gemini.apiKey']);
        parent::tearDown();
    }

    public function testPostSend_AcceptsAnswerFromOwnKeyAndClearsKeyWarning(): void
    {
        $this->useOwnKey(['ai_chat_key_error' => '2026-12-14 09:42']);
        $client = $this->createMock(CURLRequest::class);
        $client->expects($this->once())->method('request')->with(
            'POST',
            'https://api.anthropic.com/v1/messages',
            $this->callback(static fn (array $options): bool => $options['headers']['x-api-key'] === 'sk-ant-store-key-0123456789'
                && $options['json']['model'] === 'claude-haiku-5-5')
        )->willReturn($this->providerResponse(200, '{"content":[{"type":"text","text":"Open Reports."}],"usage":{"input_tokens":10,"output_tokens":3}}'));
        Services::injectMock('curlrequest', $client);

        $response = $this->askQuestion('How do I open the sales summary report?');

        $response->assertStatus(200);
        $this->assertSame('Open Reports.', json_decode((string) $response->getJSON(), true)['reply']);
        $this->assertSame('', config(OSPOS::class)->settings['ai_chat_key_error']);
    }

    public function testPostSend_RejectsRejectedOwnKeyWithoutDetailsForEmployees(): void
    {
        $this->useOwnKey();
        $this->rejectingProvider();

        $response = $this->askQuestion('How do I open the sales summary report?');

        $response->assertStatus(503);
        $this->assertSame(lang('Ai.key_rejected'), json_decode((string) $response->getJSON(), true)['message']);
        $this->assertNotSame('', config(OSPOS::class)->settings['ai_chat_key_error']);
    }

    public function testPostSend_AcceptsProviderNameInRejectedKeyMessageForAdmins(): void
    {
        $this->useOwnKey();
        $this->rejectingProvider();
        $this->withSession(['person_id' => 1, 'menu_group' => 'office']);

        $response = $this->askQuestion('How do I open the sales summary report?');

        $response->assertStatus(503);
        $this->assertSame(lang('Ai.key_rejected_admin', ['Anthropic']), json_decode((string) $response->getJSON(), true)['message']);
    }

    public function testPostSend_AcceptsSystemDefaultWhenOwnKeyFailsAndFallbackIsOn(): void
    {
        $this->useOwnKey(['ai_chat_fallback' => '1']);
        $_SERVER['gemini.apiKey'] = 'system-key';
        $urls   = [];
        $client = $this->createMock(CURLRequest::class);
        $client->expects($this->exactly(2))->method('request')->willReturnCallback(function (string $method, string $url) use (&$urls): ResponseInterface {
            $urls[] = $url;

            return str_contains($url, 'anthropic.com')
                ? $this->providerResponse(401, '{}')
                : $this->providerResponse(200, '{"candidates":[{"content":{"parts":[{"text":"From the system AI."}]}}]}');
        });
        Services::injectMock('curlrequest', $client);

        $response = $this->askQuestion('How do I open the sales summary report?');

        $response->assertStatus(200);
        $this->assertSame('From the system AI.', json_decode((string) $response->getJSON(), true)['reply']);
        $this->assertStringContainsString('generativelanguage.googleapis.com', $urls[1]);
        $this->assertNotSame('', config(OSPOS::class)->settings['ai_chat_key_error']);
    }

    public function testGetIndex_AcceptsOwnKeyProviderInPrivacyNotice(): void
    {
        $this->useOwnKey();

        $response = $this->get('/ai_chat');

        $response->assertStatus(200);
        $this->assertStringContainsString(esc(lang('Ai.provider_notice', ['Anthropic'])), $response->getBody());
    }

    private function useOwnKey(array $overrides = []): void
    {
        $this->encryptionKey      = (string) config('Encryption')->key ?: '-';
        config('Encryption')->key = bin2hex(random_bytes(32));
        Services::resetSingle('encrypter');
        model(Appconfig::class)->batch_save($overrides + [
            'ai_chat_mode'      => 'own_key',
            'ai_chat_provider'  => 'anthropic',
            'ai_chat_api_key'   => Services::encrypter()->encrypt('sk-ant-store-key-0123456789'),
            'ai_chat_key_hint'  => '6789',
            'ai_chat_model'     => 'claude-haiku-5-5',
            'ai_chat_fallback'  => '0',
            'ai_chat_key_error' => '',
        ]);
    }

    private function rejectingProvider(): void
    {
        $client = $this->createMock(CURLRequest::class);
        $client->expects($this->once())->method('request')->willReturn($this->providerResponse(401, '{"error":{"type":"authentication_error"}}'));
        Services::injectMock('curlrequest', $client);
    }

    private function providerResponse(int $status, string $body): ResponseInterface
    {
        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn($status);
        $response->method('getBody')->willReturn($body);

        return $response;
    }

    private function askQuestion(string $question): TestResponse
    {
        return $this->withBodyFormat('json')->post('/ai_chat/send', ['messages' => [['role' => 'user', 'text' => $question]]]);
    }
}
