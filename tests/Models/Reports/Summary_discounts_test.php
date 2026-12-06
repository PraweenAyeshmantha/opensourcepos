<?php

namespace Tests\Models\Reports;

use CodeIgniter\Test\CIUnitTestCase;
use App\Models\Reports\Summary_discounts;
use CodeIgniter\Database\Config;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Database;
use Config\OSPOS;
use Tests\Support\EmployeeFixtureTrait;
use Tests\Support\SaleFixtureTrait;
use const PERCENT;

class Summary_discounts_test extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use EmployeeFixtureTrait;
    use SaleFixtureTrait;

    protected $migrate = true;
    protected $migrateOnce = true;
    protected $refresh = false;
    protected $namespace = null;
    private static bool $doneBootstrap = false;

    protected function setUp(): void
    {
        if (!self::$doneBootstrap) {
            Config::seeder($this->DBGroup)->call('App\Database\Seeds\TestDatabaseBootstrapSeeder');
            Config::connect($this->DBGroup)->close();
            self::$doneBootstrap = true;
        }
        parent::setUp();
        config(OSPOS::class)->update_settings();
    }

    public function testGetData_AcceptsAppliedPromotionAsLineDiscount(): void
    {
        $saleId = $this->createSale($this->createEmployee());
        $db = Database::connect();
        $db->table('sales')->where('sale_id', $saleId)->update(['sale_time' => '2036-03-01 12:00:00']);
        $db->table('sales_items')->where('sale_id', $saleId)->update([
            'quantity_purchased' => 2,
            'item_unit_price' => 100,
            'discount' => 10,
            'discount_type' => PERCENT,
        ]);
        $inputs = ['start_date' => '2036-03-01', 'end_date' => '2036-03-01', 'location_id' => 'all', 'sale_type' => 'sales', 'definition_ids' => [], 'discount_type' => PERCENT];

        $rows = model(Summary_discounts::class)->getData($inputs);

        $this->assertCount(1, $rows);
        $this->assertEqualsWithDelta(20, (float) $rows[0]['total'], 0.001);
    }

    public function testCurrencySymbolEscaping(): void
    {
        $maliciousSymbols = [
            '"',
            "'",
            '" + SLEEP(5) + "',
            '", SLEEP(5), "',
            "' + (SELECT * FROM (SELECT(SLEEP(5)))a) + '",
            '"; DROP TABLE ospos_sales_items; --',
            '" OR 1=1 --'
        ];

        foreach ($maliciousSymbols as $symbol) {
            $db = Database::connect();
            $result = $db->query('SELECT ' . $db->escape($symbol) . ' AS symbol')->getRowArray();
            $this->assertSame($symbol, $result['symbol']);
        }
    }

    public function testNormalCurrencySymbolHandling(): void
    {
        $normalSymbols = ['$', '€', '£', '¥', '₹', '₩', '₽', 'kr', 'CHF'];
        
        foreach ($normalSymbols as $symbol) {
            $db = Database::connect();
            $result = $db->query('SELECT ' . $db->escape($symbol) . ' AS symbol')->getRowArray();
            $this->assertSame($symbol, $result['symbol']);
        }
    }

}
