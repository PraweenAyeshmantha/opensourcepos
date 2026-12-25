<?php

namespace Tests\Models;

use App\Models\Promotion;
use CodeIgniter\Database\Config;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

class PromotionTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate = true;
    protected $migrateOnce = true;
    protected $refresh = false;
    protected $namespace = 'App';
    private static bool $doneBootstrap = false;

    protected function setUp(): void
    {
        if (!self::$doneBootstrap) {
            Config::seeder($this->DBGroup)->call('App\Database\Seeds\TestDatabaseBootstrapSeeder');
            Config::connect($this->DBGroup)->close();
            self::$doneBootstrap = true;
        }
        parent::setUp();
        $this->db->table('promotion_items')->truncate();
        $this->db->table('promotion_categories')->truncate();
        $this->db->table('promotions')->truncate();
    }

    public function testFindPercent_AcceptsFutureItemsInCategory(): void
    {
        $promotion = model(Promotion::class);
        $this->assertTrue($promotion->createWithTargets('Grocery', '10', null, null, 'categories', ['Grocery'], 1));
        $this->assertSame('10.0000', $promotion->findPercent(123, 'Grocery', '2026-12-06'));
        $this->assertSame('10.0000', $promotion->findPercent(456, 'Grocery', '2026-12-06'));
    }

    public function testBonusPoints_FollowTargetsDatesAndPriority(): void
    {
        $items = [];
        foreach (['Tea', 'Tea', 'Soap'] as $category) {
            $this->db->table('items')->insert(['name' => 'Points item', 'category' => $category, 'supplier_id' => null, 'item_number' => null, 'description' => '', 'cost_price' => 1, 'unit_price' => 1, 'reorder_level' => 0, 'receiving_quantity' => 1, 'pic_filename' => null, 'allow_alt_description' => 0, 'is_serialized' => 0]);
            $items[] = (int) $this->db->insertID();
        }
        [$first, $second, $soap] = $items;
        $promotion = model(Promotion::class);
        $promotion->createWithTargets('Tea points', '0', '2026-12-01', '2026-12-31', 'categories', ['Tea'], 1, '20');
        $promotion->createWithTargets('Lower', '0', null, null, 'categories', ['Tea'], 1, '7.5');
        $promotion->createWithTargets('This tea', '0', null, null, 'items', [(string) $second], 1, '5');
        $promotion->createWithTargets('Discount only', '10', null, null, 'items', [(string) $soap], 1);

        $this->assertEquals([$first => 20.0, $second => 5.0], $promotion->bonusPoints($items, '2026-12-31'));
        $this->assertEquals([$first => 7.5, $second => 5.0], $promotion->bonusPoints($items, '2027-01-01'));
        $this->assertSame([], $promotion->bonusPoints([], '2026-12-31'));
        $this->assertNull($promotion->findPercent($first, 'Tea', '2026-12-06'));
        $this->assertSame('10% · +5 points', Promotion::offer('10.0000', '5.00'));
    }

    public function testFindPercent_IgnoresPointsOnlyPromotions(): void
    {
        $promotion = model(Promotion::class);
        $promotion->createWithTargets('Discount', '10', null, null, 'categories', ['Grocery'], 1);
        $promotion->createWithTargets('Points', '0', null, null, 'items', ['123'], 1, '20');
        $this->assertSame('10.0000', $promotion->findPercent(123, 'Grocery', '2026-12-06'));
    }

    public function testFindPercent_AcceptsItemSpecificPriority(): void
    {
        $promotion = model(Promotion::class);
        $promotion->createWithTargets('Category', '20', null, null, 'categories', ['Grocery'], 1);
        $promotion->createWithTargets('Item', '5', null, null, 'items', ['123'], 1);
        $this->assertSame('5.0000', $promotion->findPercent(123, 'Grocery', '2026-12-06'));
    }

    public function testFindPercent_RejectsOutsideScheduledDates(): void
    {
        $promotion = model(Promotion::class);
        $promotion->createWithTargets('Scheduled', '10', '2026-12-07', '2026-12-08', 'items', ['123'], 1);
        $this->assertNull($promotion->findPercent(123, 'Grocery', '2026-12-06'));
        $this->assertSame('10.0000', $promotion->findPercent(123, 'Grocery', '2026-12-08'));
        $this->assertNull($promotion->findPercent(123, 'Grocery', '2026-12-09'));
    }

    public function testUpdateWithTargets_AcceptsNewDetailsAndReplacesTargets(): void
    {
        $promotion = model(Promotion::class);
        $promotion->createWithTargets('Grocery', '10', null, null, 'categories', ['Grocery'], 1);
        $id = (int) $promotion->getInsertID();

        $this->assertTrue($promotion->updateWithTargets($id, 'Single item', '15', '2026-12-01', '2026-12-31', 'items', ['123']));

        $updated = $promotion->find($id);
        $this->assertSame('Single item', $updated['name']);
        $this->assertSame('2026-12-31', $updated['ends_on']);
        $this->assertSame('1', (string) $updated['active']);
        $this->assertSame('15.0000', $promotion->findPercent(123, 'Grocery', '2026-12-06'));
        $this->assertNull($promotion->findPercent(456, 'Grocery', '2026-12-06'));
        $this->assertSame(0, $this->db->table('promotion_categories')->where('promotion_id', $id)->countAllResults());
    }
}
