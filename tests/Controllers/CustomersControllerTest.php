<?php

namespace Tests\Controllers;

use CodeIgniter\Database\Config;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\OSPOS;
use Tests\Support\PageRenderTrait;

/**
 * @internal
 */
final class CustomersControllerTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use PageRenderTrait;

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
        $this->withSession(['person_id' => 1, 'menu_group' => 'office']);
    }

    public function testGetIndex_KeepsSharedPeopleList(): void
    {
        $body = $this->renderPage('/customers');

        $this->assertStringContainsString('data-href="customers/view"', $body);
        $this->assertStringContainsString('glyphicon-user', $body);
        $this->assertStringNotContainsString('class="pl-page"', $body);
        $this->assertStringNotContainsString('css/people_lists.css', $body);
    }
}
