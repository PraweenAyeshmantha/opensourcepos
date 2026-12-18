<?php

namespace Tests\Controllers;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;

/**
 * Hosted shops get their own writable folder, which may lack the customer CSV template.
 * The configuration page must still open and report the file as missing.
 */
class ConfigMissingUploadsTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace   = null;

    private string $template;
    private string $hidden;

    protected function setUp(): void
    {
        parent::setUp();
        $this->template = WRITEPATH . 'uploads/importCustomers.csv';
        $this->hidden = $this->template . '.hidden-by-test';
        if (is_file($this->template)) {
            rename($this->template, $this->hidden);
        }
    }

    protected function tearDown(): void
    {
        if (is_file($this->hidden)) {
            rename($this->hidden, $this->template);
        }
        parent::tearDown();
    }

    public function testConfigPageOpensWhenCustomerTemplateIsMissing(): void
    {
        $this->assertFileDoesNotExist($this->template);
        // Set by the web server; the System Info tab prints them.
        $_SERVER['SERVER_SOFTWARE'] ??= 'Apache';
        $_SERVER['SERVER_PORT'] ??= '80';
        $_SERVER['HTTP_USER_AGENT'] ??= 'PHPUnit';

        $response = $this->withSession(['person_id' => 1, 'menu_group' => 'office'])->get('/config');

        $response->assertStatus(200);
        $response->assertSee('[importCustomers.csv]');
        $response->assertSee('Missing');
    }
}
