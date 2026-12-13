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
final class AttributesControllerTest extends CIUnitTestCase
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
        $body = $this->renderPage('/attributes');

        $this->assertStringContainsString('css/people_lists.css', $body);
        $this->assertStringContainsString('<div class="pl-page">', $body);
        $this->assertStringContainsString('id="pl-count"', $body);
        $this->assertStringContainsString(lang('Attributes.list_subtitle'), $body);
        $this->assertStringContainsString('data-href="attributes/view"', $body);
        $this->assertStringContainsString("uniqueId: 'definition_id'", $body);
        $this->assertStringContainsString('definition_type: function(value)', $body);
        $this->assertStringNotContainsString('glyphicon-star', $body);
    }

    public function testGetView_RendersTypeTilesAndFlagChips(): void
    {
        $response = $this->get('/attributes/view/0');

        $response->assertStatus(200);
        $body = $response->response()->getBody();

        $this->assertStringContainsString('name="definition_type"', $body);
        $this->assertStringContainsString('id="definition_flags"', $body);
        $this->assertStringContainsString('class="pl-types"', $body);
        $this->assertStringContainsString('class="pl-flag-chips"', $body);

        foreach (['group', 'dropdown', 'decimal', 'text', 'date', 'checkbox'] as $type) {
            $this->assertStringContainsString(json_encode(lang("Attributes.type_hint_{$type}")), $body);
        }
        $this->assertStringContainsString("addClass('pl-dialog')", $body);
        $this->assertStringContainsString(json_encode(lang('Datepicker.cancel')), $body);
    }
}
