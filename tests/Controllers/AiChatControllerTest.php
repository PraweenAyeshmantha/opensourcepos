<?php

namespace Tests\Controllers;

use CodeIgniter\Database\Config;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use Config\OSPOS;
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

    private function askQuestion(string $question): TestResponse
    {
        return $this->withBodyFormat('json')->post('/ai_chat/send', ['messages' => [['role' => 'user', 'text' => $question]]]);
    }
}
