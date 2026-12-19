<?php

namespace Tests\Libraries;

use App\Libraries\Sale_lib;
use App\Models\Attribute;
use App\Models\Customer;
use App\Models\Dinner_table;
use App\Models\Item;
use App\Models\Item_kit_items;
use App\Models\Item_quantity;
use App\Models\Item_taxes;
use App\Models\Promotion;
use App\Models\Sale;
use App\Models\Stock_location;
use CodeIgniter\Config\Factories;
use CodeIgniter\Database\ResultInterface;
use CodeIgniter\Test\CIUnitTestCase;
use Config\OSPOS;
use const FIXED;
use const PERCENT;

class Sale_libPaymentTest extends CIUnitTestCase
{
    private Sale_lib $saleLib;

    public function testApplyPromotionToItem_AcceptsCategoryDiscount(): void
    {
        bcscale(4);
        $item = $this->createMock(Item::class);
        $item->method('get_info')->willReturn((object) ['category' => 'Grocery']);
        $promotion = $this->createMock(Promotion::class);
        $promotion->method('findPercent')->willReturn('10');
        Factories::injectMock('models', Item::class, $item);
        Factories::injectMock('models', Promotion::class, $promotion);
        $saleLib = new Sale_lib();
        $saleLib->set_cart([1 => ['item_id' => 123, 'quantity' => '2', 'price' => '100', 'discount' => '0', 'discount_type' => PERCENT]]);

        $saleLib->applyPromotionToItem(123);

        $line = $saleLib->get_cart()[1];
        $this->assertSame('10', $line['discount']);
        $this->assertSame('180.0000', $line['discounted_total']);
    }

    public function testApplyCustomerDiscount_AcceptsLargerCustomerDiscount(): void
    {
        bcscale(4);
        $this->saleLib->set_cart([1 => ['item_id' => 123, 'quantity' => '1', 'price' => '100', 'discount' => '10', 'discount_type' => PERCENT, 'promotion_percent' => '10']]);

        $this->saleLib->apply_customer_discount('15', FIXED);

        $line = $this->saleLib->get_cart()[1];
        $this->assertSame('15', $line['discount']);
        $this->assertSame(FIXED, $line['discount_type']);
        $this->assertSame('85.0000', $line['discounted_total']);
    }

    public function testApplyPromotionToItem_RejectsReturnMode(): void
    {
        $this->saleLib->set_mode('return');
        $this->saleLib->set_cart([1 => ['item_id' => 123, 'discount' => '7']]);

        $this->saleLib->applyPromotionToItem(123);

        $this->assertSame('7', $this->saleLib->get_cart()[1]['discount']);
    }

    protected int $priorBcscale;

    protected function setUp(): void
    {
        parent::setUp();

        // The app sets a global bcscale() from app config on config load
        // (see app/Events/Load_config.php), and whichever value a prior test
        // class triggered leaks into bcadd/bcmul here. Pin a known scale so the
        // accumulation math in these tests is deterministic regardless of suite
        // order; restore it in tearDown.
        $this->priorBcscale = bcscale();
        bcscale(0);

        // Inject mock OSPOS config so Sale_lib constructor and helpers don't need real settings
        $ospos           = new OSPOS();
        $ospos->settings = [
            'cash_rounding_code' => '',
            'cash_decimals'      => 2,
            'currency_decimals'  => 2,
            'tax_decimals'       => 2,
            'quantity_decimals'  => 2,
            'multi_pack_enabled' => false,
        ];
        Factories::injectMock('config', OSPOS::class, $ospos);

        // Inject stub models so model() calls in Sale_lib::__construct() skip DB
        $stubMethods = ['__construct'];
        foreach ([
            Attribute::class,
            Customer::class,
            Dinner_table::class,
            Item::class,
            Item_kit_items::class,
            Item_quantity::class,
            Item_taxes::class,
            Sale::class,
            Stock_location::class,
        ] as $modelClass) {
            $mock = $this->getMockBuilder($modelClass)
                ->disableOriginalConstructor()
                ->getMock();
            Factories::injectMock('models', $modelClass, $mock);
        }

        session()->destroy();
        $this->saleLib = new Sale_lib();
    }

    protected function tearDown(): void
    {
        bcscale($this->priorBcscale);
        Factories::reset();
        parent::tearDown();
    }

    public function testAddItem_RespectsSeparateSaleLinesSetting(): void
    {
        foreach ([false, true] as $separateLines) {
            $item = $this->getMockBuilder(Item::class)->disableOriginalConstructor()->getMock();
            $itemInfo = (object) [
                'item_id' => '1', 'item_type' => ITEM, 'stock_type' => HAS_STOCK,
                'unit_price' => '10', 'cost_price' => '5', 'name' => 'Item',
                'item_number' => '123', 'description' => '', 'allow_alt_description' => 0,
                'is_serialized' => 0, 'allow_separate_sale_lines' => $separateLines,
                'hsn_code' => '', 'tax_category_id' => null, 'deleted' => 0,
            ];
            $item->method('get_info_by_id_or_number')->willReturn($itemInfo);
            $item->method('get_info')->willReturn($itemInfo);
            Factories::injectMock('models', Item::class, $item);
            $result = $this->createMock(ResultInterface::class);
            $result->method('getRowObject')->willReturn((object) ['attribute_values' => null, 'attribute_dtvalues' => null]);
            $attribute = $this->getMockBuilder(Attribute::class)->disableOriginalConstructor()->getMock();
            $attribute->method('get_link_values')->willReturn($result);
            Factories::injectMock('models', Attribute::class, $attribute);
            $quantity = $this->getMockBuilder(Item_quantity::class)->disableOriginalConstructor()->getMock();
            $quantity->method('get_item_quantity')->willReturn((object) ['quantity' => '10']);
            Factories::injectMock('models', Item_quantity::class, $quantity);
            $this->saleLib = new Sale_lib();
            $this->saleLib->set_cart([]);
            $itemId = '1';
            $discount = '0';
            $this->assertTrue($this->saleLib->add_item($itemId, 1, '1', $discount));
            $this->assertTrue($this->saleLib->add_item($itemId, 1, '1', $discount, selectedItemId: 1));
            $cart = $this->saleLib->get_cart();
            $this->assertCount($separateLines ? 2 : 1, $cart);
            $this->assertEquals($separateLines ? '1' : '2', $cart[1]['quantity']);
            $this->assertEquals('2', $this->saleLib->get_quantity_already_added(1, 1));
        }
    }
    public function testEditItem_UpdatesOnlySelectedSaleLineName(): void
    {
        $cart = [
            1 => ['name' => 'First', 'quantity' => '1', 'discount' => '0', 'discount_type' => 0, 'price' => '10', 'discounted_total' => '10'],
            2 => ['name' => 'Second', 'quantity' => '1', 'discount' => '0', 'discount_type' => 0, 'price' => '10', 'discounted_total' => '10'],
        ];
        $this->saleLib->set_cart($cart);

        $this->saleLib->edit_item('1', '', '', '1', '0', '0', '10', null, 'Changed');

        $this->assertSame('Changed', $this->saleLib->get_cart()[1]['name']);
        $this->assertSame('Second', $this->saleLib->get_cart()[2]['name']);
    }

    public function testGetTotals_SubtractsBillDiscountBeforePayments(): void
    {
        $this->saleLib->set_cart([
            1 => ['stock_type' => HAS_NO_STOCK, 'quantity' => '1', 'price' => '100', 'discount' => '0', 'discount_type' => 0, 'bill_discount' => '10'],
        ]);
        $this->saleLib->addPayment('credit', '50');

        $totals = $this->saleLib->get_totals([['tax_type' => '1', 'sale_tax_amount' => '9']]);

        $this->assertEquals(90, $this->saleLib->get_subtotal(true));
        $this->assertEquals(10, $this->saleLib->get_discount());
        $this->assertEquals(99, $totals['total']);
        $this->assertEquals(49, $totals['amount_due']);
        $this->assertFalse($totals['payments_cover_total']);
    }

    public function testApplyBillDiscount_AllocatesFixedAmountAndClearsPayments(): void
    {
        $this->saleLib->set_cart([
            1 => ['quantity' => '1', 'price' => '100', 'discount' => '0', 'discount_type' => 0],
            2 => ['quantity' => '1', 'price' => '100', 'discount' => '0', 'discount_type' => 0],
        ]);
        $this->saleLib->addPayment('credit', '10');

        $this->saleLib->applyBillDiscount('fixed', '25');

        $this->assertSame('12.50', $this->saleLib->get_cart()[1]['bill_discount']);
        $this->assertSame('12.50', $this->saleLib->get_cart()[2]['bill_discount']);
        $this->assertSame([], $this->saleLib->getPayments());
    }

    public function testApplyBillDiscount_AllocatesPercentage(): void
    {
        $this->saleLib->set_cart([
            1 => ['quantity' => '1', 'price' => '100', 'discount' => '0', 'discount_type' => 0],
            2 => ['quantity' => '1', 'price' => '100', 'discount' => '0', 'discount_type' => 0],
        ]);

        $this->saleLib->applyBillDiscount('percent', '12.5');

        $this->assertSame('12.50', $this->saleLib->get_cart()[1]['bill_discount']);
        $this->assertSame('12.50', $this->saleLib->get_cart()[2]['bill_discount']);
    }

    public function testApplyBillDiscount_RejectsExcessFixedAmountWithoutChangingCart(): void
    {
        $cart = [1 => ['quantity' => '1', 'price' => '100', 'discount' => '0', 'discount_type' => 0]];
        $this->saleLib->set_cart($cart);
        try {
            $this->saleLib->applyBillDiscount('fixed', '101');
            $this->fail('An excessive discount must be rejected.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertSame($cart, $this->saleLib->get_cart());
        }
    }

    public function testSetCart_ClearsBillDiscountWhenPriceChanges(): void
    {
        $cart = [1 => ['item_id' => 1, 'quantity' => '1', 'price' => '100', 'discount' => '0', 'discount_type' => 0]];
        $this->saleLib->set_cart($cart);
        $this->saleLib->applyBillDiscount('fixed', '10');
        $this->saleLib->addPayment('credit', '10');
        $cart = $this->saleLib->get_cart();
        $cart[1]['price'] = '90';

        $this->saleLib->set_cart($cart);

        $this->assertSame('0', $this->saleLib->get_cart()[1]['bill_discount']);
        $this->assertSame([], $this->saleLib->getPayments());
    }

    public function testSetCart_PreservesBillDiscountWhenNameChanges(): void
    {
        $cart = [1 => ['item_id' => 1, 'name' => 'Original', 'quantity' => '1', 'price' => '100', 'discount' => '0', 'discount_type' => 0]];
        $this->saleLib->set_cart($cart);
        $this->saleLib->applyBillDiscount('fixed', '10');
        $cart = $this->saleLib->get_cart();
        $cart[1]['name'] = 'Sale name';

        $this->saleLib->set_cart($cart);

        $this->assertSame('10.00', $this->saleLib->get_cart()[1]['bill_discount']);
    }

    public function testSetCart_PreservesBillDiscountWhenOnlyNumberFormatChanges(): void
    {
        $cart = [1 => ['item_id' => '1', 'item_location' => '1', 'quantity' => '1.000', 'price' => '100.00', 'discount' => '0.00', 'discount_type' => '0']];
        $this->saleLib->set_cart($cart);
        $this->saleLib->applyBillDiscount('fixed', '10');
        $this->saleLib->addPayment('credit', '10');
        $payments = $this->saleLib->getPayments();
        $cart = $this->saleLib->get_cart();
        $cart[1] = array_merge($cart[1], ['item_id' => 1, 'item_location' => 1, 'quantity' => '1', 'price' => 100.0, 'discount' => 0, 'discount_type' => 0]);

        $this->saleLib->set_cart($cart);

        $this->assertSame('10.00', $this->saleLib->get_cart()[1]['bill_discount']);
        $this->assertSame($payments, $this->saleLib->getPayments());
    }

    // ========== getPayments / setPayments ==========

    public function testGetPaymentsReturnsEmptyArrayInitially(): void
    {
        $payments = $this->saleLib->getPayments();
        $this->assertIsArray($payments);
        $this->assertEmpty($payments);
    }

    public function testSetPaymentsPersistsToSession(): void
    {
        $data = [
            'cash' => [
                'payment_type'    => 'cash',
                'payment_amount'  => '10.00',
                'cash_refund'     => 0,
                'cash_adjustment' => CASH_ADJUSTMENT_FALSE,
                'reference_code'  => null,
            ]
        ];
        $this->saleLib->setPayments($data);
        $this->assertSame($data, $this->saleLib->getPayments());
    }

    // ========== addPayment ==========

    public function testAddPaymentCreatesNewEntry(): void
    {
        $this->saleLib->addPayment('credit', '25.00', 'ABC123');

        $payments = $this->saleLib->getPayments();
        $this->assertArrayHasKey('credit', $payments);
        $this->assertSame('credit', $payments['credit']['payment_type']);
        $this->assertSame('25.00', $payments['credit']['payment_amount']);
        $this->assertSame(0, $payments['credit']['cash_refund']);
        $this->assertSame(CASH_ADJUSTMENT_FALSE, $payments['credit']['cash_adjustment']);
    }

    public function testAddPaymentStoresReferenceCode(): void
    {
        $this->saleLib->addPayment('debit', '50.00', 'REF9876');

        $payments = $this->saleLib->getPayments();
        $this->assertSame('REF9876', $payments['debit']['reference_code']);
    }

    public function testAddPaymentNullReferenceCodeStoredAsNull(): void
    {
        $this->saleLib->addPayment('cash', '15.00');

        $payments = $this->saleLib->getPayments();
        $this->assertNull($payments['cash']['reference_code']);
    }

    public function testAddPaymentAccumulatesAmountForExistingId(): void
    {
        $this->saleLib->addPayment('credit', '10.00', 'REF001');
        $this->saleLib->addPayment('credit', '5.00', 'REF001');

        $payments = $this->saleLib->getPayments();
        // bcadd strips trailing zeros: '10.00' + '5.00' = '15'
        $this->assertSame('15', $payments['credit']['payment_amount']);
    }

    public function testAddPaymentCashAdjustmentFlagStored(): void
    {
        $this->saleLib->addPayment('cash_adjustment', '0.05', null, CASH_ADJUSTMENT_TRUE);

        $payments = $this->saleLib->getPayments();
        $this->assertSame(CASH_ADJUSTMENT_TRUE, $payments['cash_adjustment']['cash_adjustment']);
    }

    public function testAddPaymentMultipleDistinctTypesAllStored(): void
    {
        $this->saleLib->addPayment('credit', '30.00', 'REF1');
        $this->saleLib->addPayment('debit', '20.00', 'REF2');

        $payments = $this->saleLib->getPayments();
        $this->assertCount(2, $payments);
        $this->assertArrayHasKey('credit', $payments);
        $this->assertArrayHasKey('debit', $payments);
    }

    // ========== edit_payment ==========

    public function testEditPaymentUpdatesAmount(): void
    {
        $this->saleLib->addPayment('credit', '10.00', 'REF001');
        $result = $this->saleLib->edit_payment('credit', 99.99);

        $this->assertTrue($result);
        $payments = $this->saleLib->getPayments();
        $this->assertSame(99.99, $payments['credit']['payment_amount']);
    }

    public function testEditPaymentReturnsFalseForMissingId(): void
    {
        $result = $this->saleLib->edit_payment('nonexistent', 10.00);
        $this->assertFalse($result);
    }

    // ========== delete_payment ==========

    public function testDeletePaymentRemovesEntry(): void
    {
        $this->saleLib->addPayment('credit', '25.00', 'REF999');
        $this->saleLib->delete_payment('credit');

        $payments = $this->saleLib->getPayments();
        $this->assertArrayNotHasKey('credit', $payments);
    }

    public function testDeletePaymentLeavesOtherEntriesIntact(): void
    {
        $this->saleLib->addPayment('credit', '25.00', 'REF1');
        $this->saleLib->addPayment('debit', '10.00', 'REF2');
        $this->saleLib->delete_payment('credit');

        $payments = $this->saleLib->getPayments();
        $this->assertArrayNotHasKey('credit', $payments);
        $this->assertArrayHasKey('debit', $payments);
    }
}
