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
final class SuppliersControllerTest extends CIUnitTestCase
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
        $body = $this->renderPage('/suppliers');

        $this->assertStringContainsString('css/people_lists.css?v=4', $body);
        $this->assertStringContainsString('class="pl-page"', $body);
        $this->assertStringContainsString(lang('Suppliers.list_subtitle'), $body);
        $this->assertMatchesRegularExpression('/class="btn pl-btn pl-btn-primary modal-dlg"[^>]*data-href="suppliers\/view"/', $body);
        $this->assertStringContainsString(json_encode(lang('Suppliers.contact')), $body);
        $this->assertStringNotContainsString('suppliers/csvImport', $body);
    }

    public function testGetView_KeepsCategorySelectBehindTiles(): void
    {
        $response = $this->get('/suppliers/view');
        $response->assertStatus(200);
        $body = $response->response()->getBody();

        $this->assertMatchesRegularExpression('/<select name="category"[^>]*id="category"/', $body);
        $this->assertStringContainsString('<option value="' . GOODS_SUPPLIER . '"', $body);
        $this->assertStringContainsString('<option value="' . COST_SUPPLIER . '"', $body);
        $this->assertStringContainsString(json_encode([GOODS_SUPPLIER => lang('Suppliers.category_hint_goods'), COST_SUPPLIER => lang('Suppliers.category_hint_cost')]), $body);
        $this->assertStringContainsString('pl-types pl-types-2', $body);
        $this->assertStringContainsString("$('#supplier_form').closest('.modal')", $body);
        $this->assertStringContainsString(lang('Suppliers.contact'), $body);

        foreach (['company_name', 'agency_name', 'first_name', 'last_name', 'email', 'account_number', 'tax_id'] as $field) {
            $this->assertStringContainsString('name="' . $field . '"', $body, $field);
        }
    }
}
