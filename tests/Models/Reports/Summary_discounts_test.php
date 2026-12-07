<?php

declare(strict_types=1);

namespace Tests\Models\Reports;

use App\Models\Reports\Summary_discounts;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Database;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\OsposConfigFixtureTrait;

class Summary_discounts_test extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;
    use OsposConfigFixtureTrait;

    protected $migrate = true;
    protected $migrateOnce = true;
    protected $seedOnce = true;
    protected $refresh = false;
    protected $namespace = 'App';

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();
        parent::setUp();
    }

    public function testGetData_AcceptsCurrencySymbolsAsLiteralText(): void
    {
        $db = Database::connect();
        $db->table('items')->insert(['name' => 'Discount test', 'category' => 'Test', 'supplier_id' => null, 'item_number' => 'DISCOUNT-TEST', 'cost_price' => 10, 'unit_price' => 100, 'tax_category_id' => 1]);
        $itemId = $db->insertID();
        $db->table('sales')->insert(['sale_time' => date('Y-m-d H:i:s'), 'customer_id' => null, 'employee_id' => 1, 'sale_status' => COMPLETED, 'sale_type' => SALE_TYPE_POS]);
        $saleId = $db->insertID();
        $db->table('sales_items')->insert(['sale_id' => $saleId, 'item_id' => $itemId, 'line' => 1, 'item_location' => 1, 'quantity_purchased' => 1, 'item_unit_price' => 100, 'discount' => 10, 'discount_type' => FIXED, 'item_cost_price' => 10]);

        $inputs = ['discount_type' => FIXED, 'start_date' => date('Y-m-d'), 'end_date' => date('Y-m-d'), 'location_id' => 'all', 'sale_type' => 'complete'];
        foreach (['$', '€', "' OR 1=1 -- ", '"; DROP TABLE ospos_sales_items; --'] as $symbol) {
            $this->injectOsposSettings(['currency_symbol' => $symbol]);
            $rows = model(Summary_discounts::class)->getData($inputs);
            self::assertCount(1, $rows);
            self::assertStringStartsWith($symbol, $rows[0]['discount']);
            self::assertTrue($db->tableExists('sales_items'));
        }
    }
}
