<?php

namespace Tests\Models;

use App\Models\Appconfig;
use App\Models\LoyaltyExpiry;
use App\Models\LoyaltyTransaction;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Database;
use Config\OSPOS;
use Tests\Support\RewardCustomerFixtureTrait;

/**
 * @internal
 */
final class LoyaltyExpiryTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use RewardCustomerFixtureTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace;

    public static function setUpBeforeClass(): void
    {
        Database::seeder('tests')->call('TestDatabaseBootstrapSeeder');
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->settings('12', '2020-01-01');
    }

    protected function tearDown(): void
    {
        $this->settings('0', '');
        parent::tearDown();
    }

    private function settings(string $months, string $from, string $rewards = '1'): void
    {
        model(Appconfig::class)->batch_save(['customer_reward_enable' => $rewards, 'loyalty_expiry_months' => $months, 'loyalty_expiry_from' => $from, 'loyalty_expiry_checked' => '']);
    }

    private function member(string $lastSale, ?string $lastMove = null, int $status = COMPLETED): int
    {
        $customerId = $this->createRewardCustomer(40, 2);
        Database::connect()->table('sales')->insert(['customer_id' => $customerId, 'employee_id' => 1, 'comment' => '', 'sale_status' => $status, 'sale_time' => date('Y-m-d H:i:s', strtotime($lastSale))]);
        if ($lastMove !== null) {
            Database::connect()->table('loyalty_transactions')->insert(['customer_id' => $customerId, 'type' => 'adjust', 'points' => 40, 'balance_after' => 40, 'created_at' => date('Y-m-d H:i:s', strtotime($lastMove))]);
        }

        return $customerId;
    }

    public function testRunDaily_TakesPointsOnlyFromInactiveMembers(): void
    {
        $gone      = $this->member('-13 months');
        $recent    = $this->member('-11 months');
        $corrected = $this->member('-13 months', '-1 month');
        $suspended = $this->member('-1 month', '-13 months', SUSPENDED);

        model(LoyaltyExpiry::class)->runDaily();

        $this->assertSame([0.0, 40.0, 40.0, 0.0], array_map($this->rewardBalance(...), [$gone, $recent, $corrected, $suspended]));
        $this->seeInDatabase('loyalty_transactions', ['customer_id' => $gone, 'type' => LoyaltyTransaction::EXPIRE, 'points' => -40, 'balance_after' => 0]);
    }

    public function testRunDaily_ChecksOnceADay(): void
    {
        model(LoyaltyExpiry::class)->runDaily();
        $late = $this->member('-13 months');

        model(LoyaltyExpiry::class)->runDaily();
        $this->assertSame(40.0, $this->rewardBalance($late));

        model(Appconfig::class)->save(['loyalty_expiry_checked' => date('Y-m-d', strtotime('-1 day'))]);
        model(LoyaltyExpiry::class)->runDaily();
        $this->assertSame(0.0, $this->rewardBalance($late));
    }

    public function testRunDaily_WaitsTheFullTimeAfterTurningOn(): void
    {
        $gone = $this->member('-5 years');

        foreach ([['12', date('Y-m-d')], ['12', date('Y-m-d', strtotime('-11 months'))], ['12', ''], ['0', '2020-01-01']] as [$months, $from]) {
            $this->settings($months, $from);
            model(LoyaltyExpiry::class)->runDaily();
            $this->assertSame(40.0, $this->rewardBalance($gone), "{$months} from {$from}");
        }

        $this->settings('12', '2020-01-01', '0');
        model(LoyaltyExpiry::class)->runDaily();
        $this->assertSame(40.0, $this->rewardBalance($gone));
    }

    public function testRunDaily_KeepsPointsOnTheLastValidDay(): void
    {
        $lastDay = $this->member('2025-01-15');
        $until   = model(LoyaltyExpiry::class)->expiresOn($lastDay);
        $this->assertSame('2026-01-15', $until);

        $this->assertSame('2026-02-28', $this->withMonths('6')->validUntil('2025-08-31 23:59:59'));
        $this->assertSame('2029-02-28', $this->withMonths('12')->validUntil('2028-02-29'));
        $this->assertNull($this->withMonths('0')->expiresOn($lastDay));

        // The first day after the last valid one takes them, the last valid day does not.
        $this->settings('12', '2020-01-01');
        $sameDay = $this->member(date('Y-m-d', strtotime('first day of this month -12 months')));
        $this->assertSame(date('Y-m-01'), model(LoyaltyExpiry::class)->expiresOn($sameDay));
        model(LoyaltyExpiry::class)->runDaily();
        $this->assertSame(date('j') === '1' ? 40.0 : 0.0, $this->rewardBalance($sameDay));
    }

    public function testGetSaleSummary_ShowsExpiryDate(): void
    {
        $customerId = $this->createRewardCustomer(0, 2);
        model(LoyaltyTransaction::class)->record($customerId, LoyaltyTransaction::EARN, 5, 987, 1);

        $this->assertSame(model(LoyaltyExpiry::class)->validUntil(date('Y-m-d')), model(LoyaltyTransaction::class)->getSaleSummary(987, $customerId)['expires']);

        $this->settings('0', '');
        $this->assertArrayNotHasKey('expires', model(LoyaltyTransaction::class)->getSaleSummary(987, $customerId));
    }

    private function withMonths(string $months): LoyaltyExpiry
    {
        config(OSPOS::class)->settings['loyalty_expiry_months'] = $months;

        return model(LoyaltyExpiry::class);
    }
}
