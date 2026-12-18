<?php

namespace Tests\Controllers;

use CodeIgniter\Config\Factories;
use CodeIgniter\Database\Config;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use App\Models\Item;
use App\Models\Item_kit;
use Config\OSPOS;
use Exception;
use Tests\Support\PageRenderTrait;

class ItemKitsControllerTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use PageRenderTrait;

    protected $migrate = true;
    protected $migrateOnce = true;
    protected $seedOnce = true;
    protected $refresh = false;
    protected $namespace = null;

    private static bool $doneBootstrap = false;

    protected Item $item;
    protected Item_kit $itemKit;

    protected function setUp(): void
    {
        if (self::$doneBootstrap === false) {
            Config::seeder($this->DBGroup)->call('App\Database\Seeds\TestDatabaseBootstrapSeeder');
            Config::connect($this->DBGroup)->close();

            self::$doneBootstrap = true;
        }

        parent::setUp();

        $ospos = new OSPOS();
        $ospos->settings = [
            'company'                   => 'Test Co',
            'barcode_content'           => 'id',
            'barcode_type'              => 'C128',
            'barcode_font'              => 'inconsolata.ttf',
            'barcode_font_size'         => 10,
            'barcode_height'            => 40,
            'barcode_width'             => 2,
            'barcode_first_row'         => 'item_code',
            'barcode_second_row'        => 'none',
            'barcode_third_row'         => 'none',
            'barcode_num_in_row'        => 1,
            'barcode_page_width'        => 8,
            'barcode_page_cellspacing'  => 1,
            'barcode_generate_if_empty' => 0,
            'barcode_formats'           => 'null',
        ];
        Factories::injectMock('config', OSPOS::class, $ospos);

        $this->item = model(Item::class);
        $this->itemKit = model(Item_kit::class);
    }

    protected function tearDown(): void
    {
        Factories::reset();
        parent::tearDown();
    }

    protected function loginAsAdmin(): void
    {
        $this->withSession([
            'person_id'  => 1,
            'menu_group' => 'office'
        ]);
    }

    private function createItemKit(): int
    {
        $itemData = [
            'item_id' => null,
            'name' => 'Kit Base Item',
            'category' => 'Test',
            'cost_price' => 10.00,
            'unit_price' => 20.00,
            'deleted' => 0
        ];
        $this->assertTrue($this->item->save_value($itemData));

        $itemKitData = [
            'name' => 'Test Kit',
            'description' => 'Test Kit Description',
            'item_id' => $itemData['item_id'],
            'kit_discount' => 0,
            'kit_discount_type' => 0,
            'price_option' => 0,
            'print_option' => 0
        ];
        $this->assertTrue($this->itemKit->save_value($itemKitData));

        return (int) $itemKitData['item_kit_id'];
    }

    /**
     * @throws Exception
     */
    public function testGenerateBarcodesDoesNotDecodeTripleEncodedPayload(): void
    {
        $itemKitId = $this->createItemKit();
        $this->loginAsAdmin();

        // <svg onload=alert(document.domain)> URL-encoded three times.
        // The framework's router decodes this twice before routing; the controller used to apply
        // a third urldecode(), turning the remaining %3C.../%3E into a live <svg onload=...> tag.
        // With that urldecode() removed, the value must stay percent-encoded text and never
        // become a raw '<' in the response.
        $payload = $itemKitId . '%25253Csvg%252520onload%25253Dalert%252528document.domain%252529%25253E';

        $response = $this->get('/item_kits/generateBarcodes/' . $payload);
        $response->assertStatus(200);

        $body = $response->getBody();
        $this->assertStringNotContainsString('<svg onload', $body);
        // How many decoding passes the router applies depends on the CodeIgniter version
        // (4.7.5+ decodes once less), so accept any remaining percent-encoding of '<'.
        $this->assertMatchesRegularExpression('/%(25)*3Csvg/', $body);
    }

    public function testGenerateBarcodesWorksForPlainItemKitId(): void
    {
        $itemKitId = $this->createItemKit();
        $this->loginAsAdmin();

        $response = $this->get('/item_kits/generateBarcodes/' . $itemKitId);

        $response->assertStatus(200);
        $this->assertStringContainsString('KIT ' . $itemKitId, $response->getBody());
    }

    public function testGetIndex_RendersModernList(): void
    {
        $this->useStoredSettings();
        $this->loginAsAdmin();

        $body = $this->renderPage('/item_kits');

        $this->assertStringContainsString('css/people_lists.css?v=3', $body);
        $this->assertStringContainsString('class="pl-page"', $body);
        $this->assertStringContainsString(lang('Item_kits.list_subtitle'), $body);
        $this->assertMatchesRegularExpression('/class="btn pl-btn pl-btn-primary modal-dlg"[^>]*data-href="item_kits\/view"/', $body);
        $this->assertStringContainsString('id="generate_barcodes" class="btn pl-btn"', $body);
        $this->assertStringContainsString("uniqueId: 'item_kit_id'", $body);
    }

    public function testGetView_RendersPriceTilesAndKeepsPostedNames(): void
    {
        $itemKitId = $this->createItemKit();
        $this->useStoredSettings();
        $this->loginAsAdmin();

        $response = $this->get('/item_kits/view/' . $itemKitId);
        $response->assertStatus(200);
        $body = $response->response()->getBody();

        $this->assertStringContainsString("$('#item_kit_form').closest('.modal')", $body);
        $this->assertStringContainsString('<div class="col-xs-8 pl-tiles">', $body);
        $this->assertStringContainsString('<span><b>' . lang('Item_kits.kit_only') . '</b><small>' . lang('Item_kits.price_hint_kit') . '</small></span>', $body);
        $this->assertStringContainsString('<span>' . lang('Item_kits.priced_only') . '</span>', $body);
        $this->assertStringContainsString('pl-row-remove', $body);
        // Adding an item that is already in the kit raises its quantity field instead of adding a second row.
        $this->assertStringContainsString("const \$quantity = $('#item_qty_' + ui.item.value);", $body);

        foreach (['item_kit_number', 'name', 'item_name', 'kit_item_id', 'kit_discount_type', 'kit_discount', 'price_option', 'print_option', 'description', 'item'] as $field) {
            $this->assertStringContainsString('name="' . $field . '"', $body, $field);
        }
    }

    private function useStoredSettings(): void
    {
        Factories::reset('config');
        config(OSPOS::class)->update_settings();
    }
}
