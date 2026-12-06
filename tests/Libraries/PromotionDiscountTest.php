<?php

namespace Tests\Libraries;

use App\Libraries\PromotionDiscount;
use CodeIgniter\Test\CIUnitTestCase;
use InvalidArgumentException;
use const FIXED;
use const PERCENT;

class PromotionDiscountTest extends CIUnitTestCase
{
    public function testChoose_AcceptsLargerPromotion(): void
    {
        $this->assertSame(['value' => '15', 'type' => PERCENT], PromotionDiscount::choose('100', '10', PERCENT, '15'));
    }

    public function testChoose_AcceptsLargerFixedCustomerDiscount(): void
    {
        $this->assertSame(['value' => '20', 'type' => FIXED], PromotionDiscount::choose('100', '20', FIXED, '15'));
    }

    public function testChoose_AcceptsExistingDiscountOnTie(): void
    {
        $this->assertSame(['value' => '15', 'type' => FIXED], PromotionDiscount::choose('100', '15', FIXED, '15'));
    }

    public function testChoose_RejectsPromotionAboveHundredPercent(): void
    {
        $this->expectException(InvalidArgumentException::class);
        PromotionDiscount::choose('100', '0', PERCENT, '101');
    }

    public function testChoose_RejectsNegativeDiscount(): void
    {
        $this->expectException(InvalidArgumentException::class);
        PromotionDiscount::choose('100', '0', PERCENT, '-1');
    }
}
