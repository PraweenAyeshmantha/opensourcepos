<?php

namespace Tests\Controllers;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\OSPOS;
use Tests\Support\PageRenderTrait;

/**
 * Hosted shops get their own writable folder, which may lack the customer CSV template.
 * The configuration page must still open and report the file as missing.
 */
class ConfigMissingUploadsTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use PageRenderTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace   = null;

    private string $template;
    private string $hidden;

    protected function setUp(): void
    {
        parent::setUp();
        config(OSPOS::class)->update_settings();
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

        $page = $this->withSession(['person_id' => 1, 'menu_group' => 'office'])->renderPage('/config');

        $this->assertStringContainsString('[importCustomers.csv]', $page);
        $this->assertStringContainsString('Missing', $page);
    }
}
