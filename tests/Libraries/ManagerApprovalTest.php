<?php

namespace Tests\Libraries;

use App\Libraries\ManagerApproval;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class ManagerApprovalTest extends CIUnitTestCase
{
    private const ON = [
        'approvals_enabled'         => '1',
        'approval_discount'         => '1',
        'approval_discount_percent' => '10',
        'approval_discount_amount'  => '0',
        'approval_returns'          => 'off',
        'approval_return_amount'    => '0',
    ];

    public function testEnabled_RequiresMasterSwitch(): void
    {
        $this->assertFalse((new ManagerApproval(['approvals_enabled' => '0'] + self::ON, 2))->enabled());
        $this->assertTrue((new ManagerApproval(self::ON, 2))->enabled());
    }

    public function testEnabled_RequiresARule(): void
    {
        $this->assertFalse((new ManagerApproval(['approval_discount' => '0'] + self::ON, 2))->enabled());
    }

    public function testRequests_AcceptsDiscountWithinLimit(): void
    {
        $this->assertSame([], $this->requests(self::ON, [$this->line('1', '100', '10', \PERCENT)]));
    }

    public function testRequests_RequiresApprovalAbovePercentLimit(): void
    {
        $requests = $this->requests(self::ON, [$this->line('2', '100', '15', \PERCENT)]);

        $this->assertCount(1, $requests);
        $this->assertSame(ManagerApproval::ACTION_DISCOUNT, $requests[0]['action']);
        $this->assertSame('30.00', $requests[0]['amount']);
        $this->assertSame('15.00', $requests[0]['detail']['percent']);
    }

    public function testRequests_RequiresApprovalAboveAmountLimit(): void
    {
        $config = ['approval_discount_percent' => '0', 'approval_discount_amount' => '20'] + self::ON;

        $this->assertSame([], $this->requests($config, [$this->line('1', '100', '20', \FIXED)]));
        $this->assertSame('21.00', $this->requests($config, [$this->line('1', '100', '21', \FIXED)])[0]['amount']);
    }

    public function testRequests_RequiresApprovalForAnyDiscountWithoutLimits(): void
    {
        $config = ['approval_discount_percent' => '0', 'approval_discount_amount' => '0'] + self::ON;

        $this->assertCount(1, $this->requests($config, [$this->line('1', '100', '1', \PERCENT)]));
        $this->assertSame([], $this->requests($config, [$this->line('1', '100', '0', \PERCENT)]));
    }

    public function testRequests_AcceptsCustomerDiscountAboveLimit(): void
    {
        $this->assertSame([], $this->requests(self::ON, [$this->line('1', '100', '25', \PERCENT)], '25', \PERCENT));
    }

    public function testRequests_CountsOnlyDiscountAboveCustomerDiscount(): void
    {
        $requests = $this->requests(self::ON, [$this->line('1', '100', '40', \PERCENT)], '25', \PERCENT);

        $this->assertSame('15.00', $requests[0]['amount']);
    }

    public function testRequests_AcceptsPromotionDiscountAboveLimit(): void
    {
        $this->assertSame([], $this->requests(self::ON, [$this->line('1', '100', '30', \PERCENT)], '0', \PERCENT, '30'));
    }

    public function testRequests_CountsBillDiscount(): void
    {
        $requests = $this->requests(self::ON, [$this->line('1', '100', '0', \PERCENT, '12')]);

        $this->assertSame('12.00', $requests[0]['amount']);
        $this->assertSame('12.00', $requests[0]['detail']['percent']);
    }

    public function testRequests_IgnoresDiscountsOnReturnLines(): void
    {
        $this->assertSame([], $this->requests(self::ON, [$this->line('-1', '100', '50', \PERCENT, '-10')]));
    }

    public function testRequests_RequiresApprovalForEveryReturn(): void
    {
        $config   = ['approval_discount' => '0', 'approval_returns' => ManagerApproval::RETURNS_ALL] + self::ON;
        $requests = $this->requests($config, [$this->line('-2', '50', '10', \PERCENT, '-5')]);

        $this->assertSame(ManagerApproval::ACTION_RETURN, $requests[0]['action']);
        $this->assertSame('85.00', $requests[0]['amount']);
    }

    public function testRequests_AcceptsReturnWithReceipt(): void
    {
        $config = ['approval_discount' => '0', 'approval_returns' => ManagerApproval::RETURNS_NO_RECEIPT] + self::ON;
        $line   = $this->line('-2', '50', '0', \PERCENT) + ['return_receipt' => ['sale_id' => 7, 'quantity' => '2']];

        $this->assertSame([], $this->requests($config, [$line]));
    }

    public function testRequests_RequiresApprovalForQuantityBeyondReceipt(): void
    {
        $config   = ['approval_discount' => '0', 'approval_returns' => ManagerApproval::RETURNS_NO_RECEIPT] + self::ON;
        $line     = $this->line('-3', '50', '0', \PERCENT) + ['return_receipt' => ['sale_id' => 7, 'quantity' => '2']];
        $requests = $this->requests($config, [$line]);

        $this->assertSame('50.00', $requests[0]['amount']);
        $this->assertTrue($requests[0]['detail']['without_receipt']);
        $this->assertSame([7], $requests[0]['detail']['receipts']);
    }

    public function testRequests_AcceptsReturnAtOrBelowAmountLimit(): void
    {
        $config = ['approval_discount' => '0', 'approval_returns' => ManagerApproval::RETURNS_ALL, 'approval_return_amount' => '100'] + self::ON;

        $this->assertSame([], $this->requests($config, [$this->line('-2', '50', '0', \PERCENT)]));
        $this->assertCount(1, $this->requests($config, [$this->line('-3', '50', '0', \PERCENT)]));
    }

    public function testRequests_AcceptsEverythingWhenSwitchedOff(): void
    {
        $config = ['approvals_enabled' => '0', 'approval_returns' => ManagerApproval::RETURNS_ALL] + self::ON;

        $this->assertSame([], $this->requests($config, [$this->line('1', '100', '90', \PERCENT), $this->line('-1', '100', '0', \PERCENT)]));
    }

    private function requests(array $config, array $cart, string $base = '0', int $baseType = \PERCENT, ?string $promotion = null): array
    {
        return (new ManagerApproval($config, 2))->requests($cart, $base, $baseType, static fn (array $line): ?string => $promotion);
    }

    private function line(string $quantity, string $price, string $discount, int $discountType, string $billDiscount = '0'): array
    {
        return ['item_id' => 1, 'quantity' => $quantity, 'price' => $price, 'discount' => $discount, 'discount_type' => $discountType, 'bill_discount' => $billDiscount];
    }
}
