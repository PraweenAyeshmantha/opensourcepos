<?php

namespace Tests\Libraries;

use App\Libraries\Sale_lib;
use App\Libraries\Tax_lib;
use App\Models\Customer;
use App\Models\Item_taxes;
use CodeIgniter\Test\CIUnitTestCase;
use ReflectionClass;

/**
 * @internal
 */
final class Tax_libTest extends CIUnitTestCase
{
    public function testGetTaxes_LoadsCurrentItemTaxesInOneQuery(): void
    {
        helper('locale');
        $saleLib = $this->getMockBuilder(Sale_lib::class)->disableOriginalConstructor()->getMock();
        $saleLib->method('get_mode')->willReturn('sale');
        $saleLib->method('get_customer')->willReturn(-1);
        $saleLib->method('get_item_total')->willReturnCallback(static fn (string $quantity): string => bcmul($quantity, '100'));
        $customer = $this->getMockBuilder(Customer::class)->disableOriginalConstructor()->getMock();
        $customer->method('get_info')->willReturn((object) ['taxable' => true]);
        $itemTaxes = $this->getMockBuilder(Item_taxes::class)->disableOriginalConstructor()->getMock();
        $itemTaxes->expects($this->once())->method('getInfoMultiple')->with([1, 2])->willReturn([
            1 => [['name' => 'VAT', 'percent' => '10']],
        ]);
        $itemTaxes->expects($this->never())->method('get_info');
        $reflection = new ReflectionClass(Tax_lib::class);
        $tax = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('sale_lib')->setValue($tax, $saleLib);
        $reflection->getProperty('customer')->setValue($tax, $customer);
        $reflection->getProperty('item_taxes')->setValue($tax, $itemTaxes);
        $reflection->getProperty('config')->setValue($tax, ['use_destination_based_tax' => false, 'tax_included' => false]);
        $cart = [
            ['item_id' => 1, 'line' => 1, 'quantity' => '1', 'price' => '100', 'discount' => '0', 'discount_type' => 0],
            ['item_id' => 2, 'line' => 2, 'quantity' => '1', 'price' => '100', 'discount' => '0', 'discount_type' => 0],
            ['item_id' => 1, 'line' => 3, 'quantity' => '-1', 'price' => '100', 'discount' => '0', 'discount_type' => 0],
        ];

        $oldScale = bcscale(4);
        try {
            $details = $tax->get_taxes($cart);
        } finally {
            bcscale($oldScale);
        }

        $this->assertCount(2, $details[1]);
        $this->assertSame(1, $details[1][0]['line']);
        $this->assertSame(3, $details[1][1]['line']);
        $this->assertEqualsWithDelta(10, (float) $details[1][0]['item_tax_amount'], 0.001);
        $this->assertEqualsWithDelta(-10, (float) $details[1][1]['item_tax_amount'], 0.001);
        $this->assertSame(lang('Sales.nontaxed_ind'), $cart[1]['taxed_flag']);
    }

    public function testGetIncludedTaxSubtractsBillDiscountFromTaxableAmount(): void
    {
        $sale = $this->getMockBuilder(Sale_lib::class)->disableOriginalConstructor()->getMock();
        $sale->method('get_item_total')->willReturn('120.00');
        $reflection = new ReflectionClass(Tax_lib::class);
        $tax        = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('sale_lib')->setValue($tax, $sale);

        $oldScale = bcscale(4);

        try {
            $this->assertEqualsWithDelta(20.0, (float) $tax->get_included_tax('1', '120', '0', 0, '20', 2, 1), 0.0001);
            $this->assertEqualsWithDelta(18.0, (float) $tax->get_included_tax('1', '120', '0', 0, '20', 2, 1, '12'), 0.0001);
        } finally {
            bcscale($oldScale);
        }
    }
}
