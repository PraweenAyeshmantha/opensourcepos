<?php

namespace Tests\Libraries;

use App\Libraries\LoyaltyRules;
use CodeIgniter\Test\CIUnitTestCase;

class LoyaltyRulesTest extends CIUnitTestCase
{
    private const SHOP = [
        'loyalty_earn_mode'          => 'amount',
        'loyalty_spend_per_point'    => '100',
        'loyalty_point_value'        => '1',
        'loyalty_redeem_min_points'  => '100',
        'loyalty_redeem_max_percent' => '50',
        'loyalty_redeem_approval'    => '1',
    ];

    private function rules(array $changes = []): LoyaltyRules
    {
        return new LoyaltyRules($changes + self::SHOP, 2);
    }

    public function testPointsEarned_UsesAmountSpent(): void
    {
        $this->assertSame(1.55, $this->rules()->pointsEarned(155, 10));
        $this->assertSame(-1.55, $this->rules()->pointsEarned(-155, 10));
    }

    public function testMultiplierOn_IncludesFirstAndLastDay(): void
    {
        $rules = $this->rules(['loyalty_double_from' => '2026-12-30', 'loyalty_double_to' => '2027-01-02']);

        foreach (['2026-12-29 23:59:59' => 1, '2026-12-30 00:00:00' => 2, '2027-01-02 23:59:59' => 2, '2027-01-03 00:00:00' => 1] as $time => $expected) {
            $this->assertSame($expected, $rules->multiplierOn($time), $time);
        }
        $this->assertSame(1, $this->rules()->multiplierOn('2026-12-30'));
        $this->assertSame(1, $this->rules(['loyalty_double_from' => '2026-12-30', 'loyalty_double_to' => ''])->multiplierOn('2026-12-30'));
        $this->assertSame(3.1, $rules->pointsEarned(155, 10, 2));
    }

    public function testPointsEarned_UsesPackagePercent(): void
    {
        $this->assertSame(15.5, $this->rules(['loyalty_earn_mode' => 'package'])->pointsEarned(155, 10));
    }

    public function testMissingSettings_KeepEarlierBehaviour(): void
    {
        $rules = new LoyaltyRules([], 2);

        $this->assertSame(15.5, $rules->pointsEarned(155, 10));
        $this->assertSame(40.0, $rules->redeemable(40, 100, 100));
        $this->assertSame(100.0, $rules->redeemable(400, 100, 100));
        $this->assertFalse($rules->approvalRequired());
    }

    public function testRedeemable_LimitsShareOfBill(): void
    {
        $this->assertSame(500.0, $this->rules()->redeemable(800, 1000, 1000));
        $this->assertSame(300.0, $this->rules()->redeemable(800, 1000, 1000, 200));
        $this->assertSame(0.0, $this->rules()->redeemable(800, 1000, 500, 500));
    }

    public function testRedeemable_LimitsToAmountDueAndBalance(): void
    {
        $this->assertSame(250.0, $this->rules()->redeemable(250, 1000, 1000));
        $this->assertSame(120.0, $this->rules()->redeemable(800, 1000, 120));
    }

    public function testRedeemable_RequiresMinimumPoints(): void
    {
        $this->assertSame(0.0, $this->rules()->redeemable(99.99, 1000, 1000));
        $this->assertSame(100.0, $this->rules()->redeemable(100, 1000, 1000));
        $this->assertSame(0.0, $this->rules()->redeemable(800, 150, 150));
    }

    public function testPointValue_NeverTakesMoreThanBalance(): void
    {
        $rules = $this->rules(['loyalty_point_value' => '0.3', 'loyalty_redeem_min_points' => '0']);

        $this->assertSame(30.0, $rules->valueOf(100));
        $this->assertSame(3.33, $rules->valueOf(11.11));
        $this->assertSame(100.0, $rules->pointsFor(30));

        foreach ([0.01, 0.05, 1.67, 11.11, 99.99, 123.45] as $balance) {
            $this->assertLessThanOrEqual($balance, $rules->pointsFor($rules->valueOf($balance)));
        }
    }

    public function testRedeemLimit_RejectsMoreThanBill(): void
    {
        $this->assertSame(80.0, $this->rules(['loyalty_redeem_max_percent' => '250'])->redeemLimit(80));
        $this->assertSame(0.29, $this->rules(['loyalty_redeem_max_percent' => '100'])->redeemLimit(0.29));
        $this->assertSame(0.0, $this->rules()->redeemLimit(-80));
    }

    public function testPointsEarned_AddsTierBonusOnlyWithTiers(): void
    {
        $rules = ['loyalty_earn_mode' => 'amount', 'loyalty_spend_per_point' => '100'];

        $this->assertSame(10.0, (new LoyaltyRules($rules, 2))->pointsEarned(1000, 20));
        $this->assertSame(12.0, (new LoyaltyRules($rules + ['loyalty_tiers' => '1'], 2))->pointsEarned(1000, 20));
        $this->assertSame(200.0, (new LoyaltyRules(['loyalty_earn_mode' => 'package', 'loyalty_tiers' => '1'], 2))->pointsEarned(1000, 20));
    }
}
