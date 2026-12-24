<?php

namespace Tests\Models;

use App\Database\Migrations\AddLoyaltyRules;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Database;

class LoyaltyRulesMigrationTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace   = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->transBegin();
    }

    protected function tearDown(): void
    {
        $this->db->transRollback();
        parent::tearDown();
    }

    private function migrated(string $rewardsEnabled, string $defaultPackage): array
    {
        $migration = new AddLoyaltyRules(Database::forge('tests'));
        $migration->down();
        $this->db->table('app_config')->replace(['key' => 'customer_reward_enable', 'value' => $rewardsEnabled]);
        $this->db->table('app_config')->replace(['key' => 'loyalty_default_package', 'value' => $defaultPackage]);
        $migration->up();

        return array_column($this->db->table('app_config')->like('key', 'loyalty_', 'after')->get()->getResultArray(), 'value', 'key');
    }

    public function testUp_KeepsRulesOfShopUsingRewards(): void
    {
        $settings = $this->migrated('1', '');

        $this->assertSame('package', $settings['loyalty_earn_mode']);
        $this->assertSame('0', $settings['loyalty_redeem_min_points']);
        $this->assertSame('100', $settings['loyalty_redeem_max_percent']);
        $this->assertSame('0', $settings['loyalty_redeem_approval']);
        $this->assertSame('', $settings['loyalty_default_package']);
    }

    public function testUp_GivesNewRulesToOtherShops(): void
    {
        $settings = $this->migrated('0', '');

        $this->assertSame('amount', $settings['loyalty_earn_mode']);
        $this->assertSame('100', $settings['loyalty_spend_per_point']);
        $this->assertSame('100', $settings['loyalty_redeem_min_points']);
        $this->assertSame('50', $settings['loyalty_redeem_max_percent']);
        $this->assertSame('1', $settings['loyalty_redeem_approval']);
        $this->assertSame('1', $settings['loyalty_default_package']);
    }

    public function testUp_KeepsChosenDefaultPackage(): void
    {
        $this->assertSame('3', $this->migrated('0', '3')['loyalty_default_package']);
    }
}
