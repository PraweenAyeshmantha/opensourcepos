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
final class Expenses_categoriesControllerTest extends CIUnitTestCase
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

    public function testGetIndex_RendersModernList(): void
    {
        $body = $this->renderPage('/expenses_categories');

        $this->assertStringContainsString('css/people_lists.css', $body);
        $this->assertStringContainsString('<div class="pl-page">', $body);
        $this->assertStringContainsString('id="pl-count"', $body);
        $this->assertStringContainsString(lang('Expenses_categories.list_subtitle'), $body);
        $this->assertStringContainsString('data-href="expenses_categories/view"', $body);
        $this->assertStringContainsString("uniqueId: 'expense_category_id'", $body);
        $this->assertStringNotContainsString('glyphicon-list', $body);
    }

    public function testGetView_RendersNarrowModernDialog(): void
    {
        $response = $this->get('/expenses_categories/view');

        $response->assertStatus(200);
        $body = $response->response()->getBody();

        $this->assertStringContainsString('id="expense_category_edit_form"', $body);
        $this->assertStringContainsString('name="category_name"', $body);
        $this->assertStringContainsString("addClass('pl-dialog pl-dialog-narrow')", $body);
        $this->assertStringContainsString(json_encode(lang('Datepicker.cancel')), $body);
    }
}
