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
}
