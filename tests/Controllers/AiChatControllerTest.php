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
use Config\Database;
use Config\OSPOS;
use Config\Services;
use Tests\Support\BusinessFiguresFixtureTrait;
use Tests\Support\EmployeeFixtureTrait;

/**
 * @internal
 */
final class AiChatControllerTest extends CIUnitTestCase
{
    use BusinessFiguresFixtureTrait;
    use DatabaseTestTrait;
    use EmployeeFixtureTrait;
    use FeatureTestTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace;
    private static bool $doneBootstrap = false;
    private static bool $doneFigures   = false;
    private string $encryptionKey      = '';
    private int $managerId;
    private array $sent = [];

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
            model(Appconfig::class)->batch_save(['ai_chat_mode' => 'system', 'ai_chat_api_key' => '', 'ai_chat_key_hint' => '', 'ai_chat_fallback' => '0', 'ai_chat_insights' => '0', 'ai_chat_key_error' => '']);
            config('Encryption')->key = $this->encryptionKey === '-' ? '' : $this->encryptionKey;
            Services::resetSingle('encrypter');
        }
        Services::resetSingle('curlrequest');
        unset($_SERVER['gemini.apiKey'], $_SERVER['aiChat.dailyUserLimit']);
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

    public function testPostSend_RejectsBusinessQuestionsUnlessSwitchedOn(): void
    {
        $this->useOwnKey();
        $this->answeringProvider(['{"content":[{"type":"text","text":"I can only explain OSPOS."}]}']);
        $this->signInManager(['reports_sales', 'reports_customers']);

        $this->assertSame(lang('Ai.out_of_scope'), $this->reply($this->askQuestion('What was our revenue in March 2024?'))['reply']);
        $this->assertSame([], $this->sent);

        $body = $this->reply($this->askQuestion('What were our sales in March 2024?'));
        $this->assertArrayNotHasKey('figures', $body);
        $this->assertCount(1, $this->sent);
        $this->assertStringNotContainsString('"tools"', $this->sent[0]);
        $this->assertStringNotContainsString('sales_summary', $this->sent[0]);
    }

    public function testPostSend_AcceptsBusinessQuestionsForTheSystemDefault(): void
    {
        $this->useOwnKey(['ai_chat_mode' => 'system', 'ai_chat_insights' => '1']);
        $_SERVER['gemini.apiKey'] = 'system-key';
        $this->answeringProvider([
            '{"candidates":[{"content":{"parts":[{"functionCall":{"name":"sales_summary","args":{"start_date":"2024-03-01","end_date":"2024-03-31"}}}]}}]}',
            '{"candidates":[{"content":{"parts":[{"text":"Sales were 210.00."}]}}]}',
        ]);
        $this->signInManager(['reports_sales']);

        $this->assertCount(1, $this->reply($this->askQuestion('What were our sales in March 2024?'))['figures']);
        $this->assertStringContainsString('sales_summary', $this->sent[0]);
        $this->assertStringContainsString('functionResponse', $this->sent[1]);
    }

    public function testPostSend_RejectsBusinessQuestionsForTheSystemDefaultWhenSwitchedOff(): void
    {
        $this->useOwnKey(['ai_chat_mode' => 'system', 'ai_chat_insights' => '0']);
        $_SERVER['gemini.apiKey'] = 'system-key';
        $this->answeringProvider(['{"candidates":[{"content":{"parts":[{"text":"I cannot see figures."}]}}]}']);
        $this->signInManager(['reports_sales']);

        $this->assertArrayNotHasKey('figures', $this->reply($this->askQuestion('What were our sales in March 2024?')));
        $this->assertStringNotContainsString('sales_summary', $this->sent[0]);
    }

    public function testPostSend_AcceptsAnswerFromReportDataWithoutPersonalDataInThePayload(): void
    {
        $this->useOwnKey(['ai_chat_insights' => '1']);
        $this->signInManager(['reports_sales', 'reports_customers', 'reports_employees', 'reports_payments', 'reports_items', 'reports_categories', 'reports_inventory']);
        $march = ['start_date' => '2024-03-01', 'end_date' => '2024-03-31'];
        $this->answeringProvider([
            $this->lookups(['sales_summary' => $march, 'customer_purchase_totals' => $march, 'sales_by_employee' => $march]),
            $this->lookups(['sales_by_payment_type' => $march, 'top_items' => $march, 'low_stock_items' => []]),
            '{"content":[{"type":"text","text":"From 1 to 31 March 2024, CUST-' . $this->janeId . ' bought 210.00."}],"usage":{"input_tokens":10,"output_tokens":3}}',
        ]);
        $before = $this->requestsToday();

        $body = $this->reply($this->askQuestion('Who were our top customers in March 2024?'));

        $this->assertStringContainsString('CUST-' . $this->janeId, $body['reply']);
        $this->assertSame('Jane Qwertyson', $body['names']['CUST-' . $this->janeId]);
        $this->assertCount(6, $body['figures']);
        $this->assertStringContainsString('reports/summary_customers/2024-03-01/2024-03-31/complete/', $body['figures'][1]['links'][0]['url']);
        $this->assertSame([], $body['references']);
        $this->assertCount(3, $this->sent);
        $this->assertStringContainsString('"total\\":210', $this->sent[2]);

        foreach ($this->sent as $payload) {
            foreach (self::PERSONAL_DATA as $value) {
                $this->assertStringNotContainsString($value, $payload);
            }
        }
        $this->assertSame($before + 7, $this->requestsToday());
        $question = Database::connect()->table('ai_chat_requests')->where('id', $body['requestId'])->get()->getRow();
        $this->assertSame([30, 9], [(int) $question->input_tokens, (int) $question->output_tokens]);
    }

    public function testPostSend_RejectsFiguresWithoutTheReportGrant(): void
    {
        $this->useOwnKey(['ai_chat_insights' => '1']);
        $this->signInManager(['reports_sales']);
        $this->answeringProvider([
            $this->lookups(['customer_purchase_totals' => ['start_date' => '2024-03-01', 'end_date' => '2024-03-31']]),
            '{"content":[{"type":"text","text":"Your account does not have access to customer totals."}]}',
        ]);

        $body = $this->reply($this->askQuestion('Who were our top customers in March 2024?'));

        $this->assertSame([], $body['figures']);
        $this->assertStringContainsString('no_permission', $this->sent[1]);
        $this->assertStringNotContainsString('CUST-' . $this->janeId, $this->sent[1]);
    }

    public function testPostSend_RejectsLookupsBeyondTheDailyLimit(): void
    {
        $this->useOwnKey(['ai_chat_insights' => '1']);
        $this->signInManager(['reports_sales']);
        $_SERVER['aiChat.dailyUserLimit'] = '2';
        $march = ['start_date' => '2024-03-01', 'end_date' => '2024-03-31'];
        $this->answeringProvider([
            $this->lookups(['sales_summary' => $march]),
            $this->lookups(['sales_summary' => $march]),
            '{"content":[{"type":"text","text":"The request limit was reached."}]}',
        ]);

        $this->assertCount(1, $this->reply($this->askQuestion('How much did we sell in March 2024?'))['figures']);
        $this->assertStringContainsString('limit_reached', $this->sent[2]);
        $this->askQuestion('How much did we sell in April 2024?')->assertStatus(429);
    }

    public function testPostSend_RejectsLookupsBeyondThePerMinuteLimit(): void
    {
        $this->useOwnKey(['ai_chat_insights' => '1']);
        $this->signInManager(['reports_sales']);
        $march = ['start_date' => '2024-03-01', 'end_date' => '2024-03-31'];

        for ($question = 1; $question <= 5; $question++) {
            $this->answeringProvider([$this->lookups(['sales_summary' => $march]), '{"content":[{"type":"text","text":"Sold 460.00."}]}']);
            $this->assertCount(1, $this->reply($this->askQuestion('How much did we sell in March 2024?'))['figures']);
        }

        $this->askQuestion('How much did we sell in March 2024?')->assertStatus(429);
    }

    public function testPostSend_RejectsEarlierFiguresWhenFallingBackToTheSystemDefault(): void
    {
        $this->useOwnKey(['ai_chat_insights' => '1', 'ai_chat_fallback' => '1']);
        $this->signInManager(['reports_sales']);
        $_SERVER['gemini.apiKey'] = 'system-key';
        $client = $this->createMock(CURLRequest::class);
        $client->method('request')->willReturnCallback(function (string $method, string $url, array $options): ResponseInterface {
            $this->sent[] = json_encode($options['json']);

            return str_contains($url, 'anthropic.com')
                ? $this->providerResponse(401, '{}')
                : $this->providerResponse(200, '{"candidates":[{"content":{"parts":[{"text":"I cannot see figures."}]}}]}');
        });
        Services::injectMock('curlrequest', $client);

        $body = $this->reply($this->withBodyFormat('json')->post('/ai_chat/send', ['messages' => [
            ['role' => 'user', 'text' => 'How much did we sell in March 2024?'],
            ['role' => 'model', 'text' => 'You sold 460.00.'],
            ['role' => 'user', 'text' => 'And in April?'],
        ]]));

        $this->assertArrayNotHasKey('figures', $body);
        $this->assertStringContainsString('460.00', $this->sent[0]);
        $this->assertStringContainsString('And in April?', $this->sent[1]);
        $this->assertStringNotContainsString('460.00', $this->sent[1]);
        $this->assertStringNotContainsString('sales_summary', $this->sent[1]);
    }

    public function testGetIndex_AcceptsFiguresNoticeOnlyWhenSwitchedOn(): void
    {
        $this->useOwnKey();
        $this->assertStringNotContainsString(esc(lang('Ai.figures_notice', ['Anthropic'])), $this->get('/ai_chat')->getBody());

        model(Appconfig::class)->batch_save(['ai_chat_insights' => '1']);
        $body = $this->get('/ai_chat')->getBody();
        $this->assertStringContainsString(esc(lang('Ai.figures_notice', ['Anthropic'])), $body);
        $this->assertStringContainsString('data-answers-figures="1"', $body);
    }

    /**
     * @param list<string> $reports
     */
    private function signInManager(array $reports): void
    {
        if (! self::$doneFigures) {
            $this->seedBusinessFigures();
            self::$doneFigures = true;
        }
        $this->janeId    = (int) Database::connect()->table('people')->where('last_name', 'Qwertyson')->get()->getRow()->person_id;
        $this->managerId = $this->createEmployee(grants: $this->grants(['reports', ...$reports, 'sales', 'sales_stock', 'sales_Kandy', 'items', 'items_stock', 'items_Kandy']));
        $this->withSession(['person_id' => $this->managerId, 'menu_group' => 'home']);
    }

    /**
     * @param array<string, array> $lookups Arguments keyed by tool name
     */
    private function lookups(array $lookups): string
    {
        return json_encode([
            'content' => array_map(static fn (string $name, array $arguments): array => ['type' => 'tool_use', 'id' => 'tu_' . $name, 'name' => $name, 'input' => (object) $arguments], array_keys($lookups), $lookups),
            'usage'   => ['input_tokens' => 10, 'output_tokens' => 3],
        ]);
    }

    /**
     * @param list<string> $bodies
     */
    private function answeringProvider(array $bodies): void
    {
        $client = $this->createMock(CURLRequest::class);
        $client->method('request')->willReturnCallback(function (string $method, string $url, array $options) use (&$bodies): ResponseInterface {
            $this->sent[] = json_encode($options['json']);

            return $this->providerResponse(200, (string) array_shift($bodies));
        });
        Services::injectMock('curlrequest', $client);
    }

    private function requestsToday(): int
    {
        return (int) (Database::connect()->table('ai_chat_daily_usage')->where(['usage_date' => date('Y-m-d'), 'person_id' => $this->managerId])->get()->getRow()->requests ?? 0);
    }

    private function reply(TestResponse $response): array
    {
        $response->assertStatus(200);

        return json_decode((string) $response->getJSON(), true);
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
