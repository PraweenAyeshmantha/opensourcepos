<?php

namespace Tests\Models;

use App\Models\LoyaltyTransaction;
use App\Models\Promotion;
use App\Models\Sale;
use CodeIgniter\Database\Config;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Database;
use Config\OSPOS;
use Tests\Support\EmployeeFixtureTrait;
use Tests\Support\FailedQueryConnectionTrait;
use Tests\Support\ItemFixtureTrait;
use App\Models\LoyaltyTier;
use Tests\Support\RewardCustomerFixtureTrait;

/**
 * Regression tests: Sale::save_value() must reject
 * (and roll back) a payment that would overdraw a gift card or a customer's
 * reward points, instead of silently applying a stale/negative balance.
 */
class SaleTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use EmployeeFixtureTrait;
    use FailedQueryConnectionTrait;
    use ItemFixtureTrait;
    use RewardCustomerFixtureTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $seedOnce    = true;
    protected $refresh     = false;
    protected $namespace   = null;

    private static bool $doneBootstrap = false;

    private const LOCATION_ID = 1;

    protected function setUp(): void
    {
        if (self::$doneBootstrap === false) {
            Config::seeder($this->DBGroup)->call('App\Database\Seeds\TestDatabaseBootstrapSeeder');
            Config::connect($this->DBGroup)->close();

            self::$doneBootstrap = true;
        }

        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
    }

    protected function createGiftcard(float $value): int
    {
        $giftcardNumber = random_int(1000000, 9999999);

        \Config\Database::connect()->table('giftcards')->insert([
            'giftcard_number' => $giftcardNumber,
            'value'           => $value,
            'deleted'         => 0,
            'person_id'       => null,
        ]);

        return $giftcardNumber;
    }

    protected function createCustomerWithPoints(int $points): int
    {
        $db = \Config\Database::connect();

        $db->table('people')->insert([
            'first_name'   => 'Reward',
            'last_name'    => 'Customer',
            'phone_number' => '555-0300',
            'email'        => 'customer-' . uniqid() . '@test.com',
            'address_1'    => '',
            'address_2'    => '',
            'city'         => '',
            'state'        => '',
            'zip'          => '',
            'country'      => '',
            'comments'     => '',
        ]);
        $personId = (int) $db->insertID();

        $db->table('customers')->insert([
            'person_id'   => $personId,
            'employee_id' => 1,
            'points'      => $points,
        ]);

        return $personId;
    }

    protected function buildCartLine(int $itemId, float $quantity, float $price): array
    {
        return [
            0 => [
                'item_id'       => $itemId,
                'line'          => 0,
                'description'   => 'Test Item',
                'serialnumber'  => '',
                'quantity'      => $quantity,
                'discount'      => 0,
                'discount_type' => 0,
                'cost_price'    => 1.00,
                'price'         => $price,
                'item_location' => self::LOCATION_ID,
                'print_option'  => 0,
            ],
        ];
    }

    protected function countSalesRows(): int
    {
        return \Config\Database::connect()->table('sales')->countAllResults();
    }

    protected function getGiftcardValue(int $giftcardNumber): float
    {
        $row = \Config\Database::connect()->table('giftcards')
            ->where('giftcard_number', $giftcardNumber)
            ->get()
            ->getRow();

        return (float) $row->value;
    }

    protected function getCustomerPoints(int $personId): int
    {
        $row = \Config\Database::connect()->table('customers')
            ->where('person_id', $personId)
            ->get()
            ->getRow();

        return (int) $row->points;
    }

    public function testSaveValueSucceedsWithSufficientGiftcardBalance(): void
    {
        $employeeId     = $this->createEmployee();
        $giftcardNumber = $this->createGiftcard(100.00);
        $itemId         = $this->createTestItem(HAS_NO_STOCK);

        $saleModel  = model(Sale::class);
        $saleStatus = COMPLETED;
        $items      = $this->buildCartLine($itemId, 1, 60.00);
        $payments   = [
            0 => [
                'payment_type'    => lang('Sales.giftcard') . ':' . $giftcardNumber,
                'payment_amount'  => 60.00,
                'cash_refund'     => 0,
                'cash_adjustment' => 0,
                'reference_code'  => null,
            ],
        ];
        $salesTaxes = [[], []];

        $result = $saleModel->save_value(
            NEW_ENTRY,
            $saleStatus,
            $items,
            NEW_ENTRY,
            $employeeId,
            'test sale',
            null,
            null,
            null,
            SALE_TYPE_POS,
            $payments,
            null,
            $salesTaxes
        );

        $this->assertGreaterThan(0, $result);
        $this->assertEqualsWithDelta(40.00, $this->getGiftcardValue($giftcardNumber), 0.001);
    }

    public function testSaveValueDoesNotMatchGiftcardSinkOnSubstringOnly(): void
    {
        $employeeId     = $this->createEmployee();
        $giftcardNumber = $this->createGiftcard(100.00);
        $itemId         = $this->createTestItem(HAS_NO_STOCK);

        $saleModel  = model(Sale::class);
        $saleStatus = COMPLETED;
        $items      = $this->buildCartLine($itemId, 1, 60.00);
        $payments   = [
            0 => [
                'payment_type'    => 'Foo ' . lang('Sales.giftcard') . ':' . $giftcardNumber,
                'payment_amount'  => 60.00,
                'cash_refund'     => 0,
                'cash_adjustment' => 0,
                'reference_code'  => null,
            ],
        ];
        $salesTaxes = [[], []];

        $result = $saleModel->save_value(
            NEW_ENTRY,
            $saleStatus,
            $items,
            NEW_ENTRY,
            $employeeId,
            'test sale',
            null,
            null,
            null,
            SALE_TYPE_POS,
            $payments,
            null,
            $salesTaxes
        );

        $this->assertGreaterThan(0, $result);
        $this->assertEqualsWithDelta(100.00, $this->getGiftcardValue($giftcardNumber), 0.001);
    }

    public function testSaveValueReturnsInsufficientGiftcardBalanceSentinel(): void
    {
        $employeeId     = $this->createEmployee();
        $giftcardNumber = $this->createGiftcard(50.00);
        $itemId         = $this->createTestItem(HAS_NO_STOCK);

        $salesCountBefore = $this->countSalesRows();

        $saleModel  = model(Sale::class);
        $saleStatus = COMPLETED;
        $items      = $this->buildCartLine($itemId, 1, 60.00);
        $payments   = [
            0 => [
                'payment_type'    => lang('Sales.giftcard') . ':' . $giftcardNumber,
                'payment_amount'  => 60.00,
                'cash_refund'     => 0,
                'cash_adjustment' => 0,
                'reference_code'  => null,
            ],
        ];
        $salesTaxes = [[], []];

        $result = $saleModel->save_value(
            NEW_ENTRY,
            $saleStatus,
            $items,
            NEW_ENTRY,
            $employeeId,
            'test sale',
            null,
            null,
            null,
            SALE_TYPE_POS,
            $payments,
            null,
            $salesTaxes
        );

        $this->assertSame(INSUFFICIENT_GIFTCARD_BALANCE, $result);
        $this->assertEqualsWithDelta(50.00, $this->getGiftcardValue($giftcardNumber), 0.001);
        $this->assertSame($salesCountBefore, $this->countSalesRows());
    }

    public function testSaveValueReturnsInsufficientRewardPointsSentinel(): void
    {
        $employeeId = $this->createEmployee();
        $customerId = $this->createCustomerWithPoints(20);
        $itemId     = $this->createTestItem(HAS_NO_STOCK);

        $salesCountBefore = $this->countSalesRows();

        $saleModel  = model(Sale::class);
        $saleStatus = COMPLETED;
        $items      = $this->buildCartLine($itemId, 1, 60.00);
        $payments   = [
            0 => [
                'payment_type'    => lang('Sales.rewards'),
                'payment_amount'  => 40.00,
                'cash_refund'     => 0,
                'cash_adjustment' => 0,
                'reference_code'  => null,
            ],
        ];
        $salesTaxes = [[], []];

        $result = $saleModel->save_value(
            NEW_ENTRY,
            $saleStatus,
            $items,
            $customerId,
            $employeeId,
            'test sale',
            null,
            null,
            null,
            SALE_TYPE_POS,
            $payments,
            null,
            $salesTaxes
        );

        $this->assertSame(INSUFFICIENT_REWARD_POINTS, $result);
        $this->assertSame(20, $this->getCustomerPoints($customerId));
        $this->assertSame($salesCountBefore, $this->countSalesRows());
    }

    public function testSaveValueDecrementsStockOnCompletedSale(): void
    {
        $employeeId = $this->createEmployee();
        $itemId     = $this->createTestItem(HAS_STOCK);

        \Config\Database::connect()->table('item_quantities')->insert([
            'item_id'     => $itemId,
            'location_id' => self::LOCATION_ID,
            'quantity'    => 10,
        ]);

        $saleModel  = model(Sale::class);
        $saleStatus = COMPLETED;
        $items      = $this->buildCartLine($itemId, 3, 5.00);
        $payments   = [
            0 => [
                'payment_type'    => lang('Sales.cash'),
                'payment_amount'  => 15.00,
                'cash_refund'     => 0,
                'cash_adjustment' => 0,
                'reference_code'  => null,
            ],
        ];
        $salesTaxes = [[], []];

        $result = $saleModel->save_value(
            NEW_ENTRY,
            $saleStatus,
            $items,
            NEW_ENTRY,
            $employeeId,
            'test sale',
            null,
            null,
            null,
            SALE_TYPE_POS,
            $payments,
            null,
            $salesTaxes
        );

        $this->assertGreaterThan(0, $result);
        $this->assertEqualsWithDelta(7.0, $this->getItemQuantity($itemId, self::LOCATION_ID), 0.001);
    }

    public function testSaveValueDecrementsStockOnCompletedSaleWhenNoQuantityRowExists(): void
    {
        $employeeId = $this->createEmployee();
        $itemId     = $this->createTestItem(HAS_STOCK);

        // Deliberately no item_quantities row inserted for this item/location.

        $saleModel  = model(Sale::class);
        $saleStatus = COMPLETED;
        $items      = $this->buildCartLine($itemId, 3, 5.00);
        $payments   = [
            0 => [
                'payment_type'    => lang('Sales.cash'),
                'payment_amount'  => 15.00,
                'cash_refund'     => 0,
                'cash_adjustment' => 0,
                'reference_code'  => null,
            ],
        ];
        $salesTaxes = [[], []];

        $result = $saleModel->save_value(
            NEW_ENTRY,
            $saleStatus,
            $items,
            NEW_ENTRY,
            $employeeId,
            'test sale',
            null,
            null,
            null,
            SALE_TYPE_POS,
            $payments,
            null,
            $salesTaxes
        );

        $this->assertGreaterThan(0, $result);
        $this->assertEqualsWithDelta(-3.0, $this->getItemQuantity($itemId, self::LOCATION_ID), 0.001);
    }

    public function testDeleteRestoresStockOnCanceledSale(): void
    {
        $employeeId = $this->createEmployee();
        $itemId     = $this->createTestItem(HAS_STOCK);

        \Config\Database::connect()->table('item_quantities')->insert([
            'item_id'     => $itemId,
            'location_id' => self::LOCATION_ID,
            'quantity'    => 10,
        ]);

        $saleModel  = model(Sale::class);
        $saleStatus = COMPLETED;
        $items      = $this->buildCartLine($itemId, 3, 5.00);
        $payments   = [
            0 => [
                'payment_type'    => lang('Sales.cash'),
                'payment_amount'  => 15.00,
                'cash_refund'     => 0,
                'cash_adjustment' => 0,
                'reference_code'  => null,
            ],
        ];
        $salesTaxes = [[], []];

        $saleId = $saleModel->save_value(
            NEW_ENTRY,
            $saleStatus,
            $items,
            NEW_ENTRY,
            $employeeId,
            'test sale',
            null,
            null,
            null,
            SALE_TYPE_POS,
            $payments,
            null,
            $salesTaxes
        );

        $this->assertGreaterThan(0, $saleId);
        $this->assertEqualsWithDelta(7.0, $this->getItemQuantity($itemId, self::LOCATION_ID), 0.001);

        $deleteResult = $saleModel->delete($saleId, false, true, $employeeId);

        $this->assertTrue($deleteResult);
        $this->assertEqualsWithDelta(10.0, $this->getItemQuantity($itemId, self::LOCATION_ID), 0.001);
    }

    public function testGetAllSuspended_ReturnsEmptyArrayWhenQueryFails(): void
    {
        $model = $this->modelWithFailingQuery(Sale::class);

        // Exercises both the NEW_ENTRY branch and the customer-id branch.
        $this->assertSame([], $model->get_all_suspended());
        $this->assertSame([], $model->get_all_suspended(NEW_ENTRY));
        $this->assertSame([], $model->get_all_suspended(123));
    }
    public function testSaveValue_PersistsAllocatedBillDiscount(): void
    {
        $employeeId = $this->createEmployee();
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $model = model(Sale::class);
        $saleStatus = COMPLETED;
        $items = $this->buildCartLine($itemId, 1, 5.00);
        $items[0]['bill_discount'] = '1.25';
        $payments = [];
        $taxes = [[], []];

        $saleId = $model->save_value(
            NEW_ENTRY, $saleStatus, $items, NEW_ENTRY, $employeeId, '', null, null, null,
            SALE_TYPE_POS, $payments, null, $taxes, ['type' => 'percent', 'value' => '25.0000']
        );

        $this->assertGreaterThan(0, $saleId);
        $this->assertEqualsWithDelta(1.25, (float) $model->get_sale_items_ordered($saleId)->getRow()->bill_discount, 0.00001);
        $settings = $model->getBillDiscountSettings($saleId);
        $this->assertSame('percent', $settings['type']);
        $this->assertEqualsWithDelta(25.0, (float) $settings['value'], 0.00001);
        $this->assertEqualsWithDelta(3.75, (float) $model->get_info($saleId)->getRowArray()['amount_due'], 0.00001);
    }

    public function testSaveValue_PreservesSaleNameWithoutRenamingItem(): void
    {
        $employeeId = $this->createEmployee();
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $model = model(Sale::class);
        $saleStatus = COMPLETED;
        $items = $this->buildCartLine($itemId, 1, 5.00);
        $items[0]['name'] = 'Sale-specific name';
        $payments = [];
        $taxes = [[], []];

        $saleId = $model->save_value(
            NEW_ENTRY, $saleStatus, $items, NEW_ENTRY, $employeeId, '', null, null, null,
            SALE_TYPE_POS, $payments, null, $taxes
        );

        $this->assertGreaterThan(0, $saleId);
        $this->assertSame('Sale-specific name', $model->get_sale_items_ordered($saleId)->getRow()->name);
        $item = \Config\Database::connect()->table('items')->where('item_id', $itemId)->get()->getRow();
        $this->assertSame('Test Item', $item->name);

        \Config\Database::connect()->table('items')->where('item_id', $itemId)->update(['name' => 'Renamed inventory item']);
        $this->assertSame('Sale-specific name', $model->get_sale_items_ordered($saleId)->getRow()->name);

        \Config\Database::connect()->table('sales_items')->where('sale_id', $saleId)->update(['sale_item_name' => null]);
        $this->assertSame('Renamed inventory item', $model->get_sale_items_ordered($saleId)->getRow()->name);
    }


    public function testSaveValue_RejectsCompletingSaleThatIsNoLongerSuspended(): void
    {
        $employeeId = $this->createEmployee();
        $giftcardNumber = $this->createGiftcard(100.00);
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $saleModel = model(Sale::class);
        $saleStatus = SUSPENDED;
        $items = $this->buildCartLine($itemId, 1, 30.00);
        $salesTaxes = [[], []];
        $payments = [
            [
                'payment_type' => lang('Sales.giftcard') . ':' . $giftcardNumber,
                'payment_amount' => 30.00,
                'cash_refund' => 0,
                'cash_adjustment' => 0,
                'reference_code' => null,
            ],
        ];

        $saleId = $saleModel->save_value(
            NEW_ENTRY,
            $saleStatus,
            $items,
            NEW_ENTRY,
            $employeeId,
            'test suspended sale',
            null,
            null,
            null,
            SALE_TYPE_POS,
            [],
            null,
            $salesTaxes
        );

        $this->assertGreaterThan(0, $saleId);
        $this->assertEqualsWithDelta(100.00, $this->getGiftcardValue($giftcardNumber), 0.001);

        $saleStatus = COMPLETED;
        $result = $saleModel->save_value(
            $saleId,
            $saleStatus,
            $items,
            NEW_ENTRY,
            $employeeId,
            'test completed sale',
            null,
            null,
            null,
            SALE_TYPE_POS,
            $payments,
            null,
            $salesTaxes
        );

        $this->assertSame($saleId, $result);
        $balanceAfterCompletion = $this->getGiftcardValue($giftcardNumber);
        $this->assertEqualsWithDelta(70.00, $balanceAfterCompletion, 0.001);

        $db = Database::connect();
        $paymentColumns = 'sale_id, payment_type, payment_amount, cash_refund, cash_adjustment, employee_id, reference_code';
        $paymentsAfterCompletion = $db->table('sales_payments')->select($paymentColumns)->where('sale_id', $saleId)->orderBy('payment_id', 'ASC')->get()->getResultArray();
        $itemsAfterCompletion = $db->table('sales_items')->where('sale_id', $saleId)->orderBy('line', 'ASC')->get()->getResultArray();
        $statusAfterCompletion = (int) $db->table('sales')->where('sale_id', $saleId)->get()->getRow()->sale_status;
        $this->assertCount(1, $paymentsAfterCompletion);
        $this->assertCount(1, $itemsAfterCompletion);
        $this->assertSame(COMPLETED, $statusAfterCompletion);

        $result = $saleModel->save_value(
            $saleId,
            $saleStatus,
            $items,
            NEW_ENTRY,
            $employeeId,
            'test completed sale',
            null,
            null,
            null,
            SALE_TYPE_POS,
            $payments,
            null,
            $salesTaxes
        );

        $this->assertSame(-1, $result);
        $this->assertEqualsWithDelta($balanceAfterCompletion, $this->getGiftcardValue($giftcardNumber), 0.001);
        $this->assertSame($paymentsAfterCompletion, $db->table('sales_payments')->select($paymentColumns)->where('sale_id', $saleId)->orderBy('payment_id', 'ASC')->get()->getResultArray());
        $this->assertSame($itemsAfterCompletion, $db->table('sales_items')->where('sale_id', $saleId)->orderBy('line', 'ASC')->get()->getResultArray());
        $this->assertSame($statusAfterCompletion, (int) $db->table('sales')->where('sale_id', $saleId)->get()->getRow()->sale_status);
    }

    public function testSaveValue_AcceptsResuspendingSuspendedSale(): void
    {
        $employeeId = $this->createEmployee();
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $saleModel = model(Sale::class);
        $saleStatus = SUSPENDED;
        $items = $this->buildCartLine($itemId, 1, 30.00);
        $salesTaxes = [[], []];

        $saleId = $saleModel->save_value(
            NEW_ENTRY,
            $saleStatus,
            $items,
            NEW_ENTRY,
            $employeeId,
            'test suspended sale',
            null,
            null,
            null,
            SALE_TYPE_POS,
            [],
            null,
            $salesTaxes
        );

        $this->assertGreaterThan(0, $saleId);

        $items = $this->buildCartLine($itemId, 2.5, 12.00);
        $payments = [
            [
                'payment_type' => lang('Sales.cash'),
                'payment_amount' => 30.00,
                'cash_refund' => 0,
                'cash_adjustment' => 0,
                'reference_code' => null,
            ],
        ];

        $result = $saleModel->save_value(
            $saleId,
            $saleStatus,
            $items,
            NEW_ENTRY,
            $employeeId,
            'test suspended sale',
            null,
            null,
            null,
            SALE_TYPE_POS,
            $payments,
            null,
            $salesTaxes
        );

        $this->assertSame($saleId, $result);

        $db = Database::connect($this->DBGroup);
        $this->assertSame(SUSPENDED, (int) $db->table('sales')->where('sale_id', $saleId)->get()->getRow()->sale_status);
        $savedItems = $db->table('sales_items')->where('sale_id', $saleId)->get()->getResultArray();
        $savedPayments = $db->table('sales_payments')->where('sale_id', $saleId)->get()->getResultArray();
        $this->assertCount(1, $savedItems);
        $this->assertCount(1, $savedPayments);
        $this->assertSame($items[0]['item_id'], (int) $savedItems[0]['item_id']);
        $this->assertSame($items[0]['quantity'], (float) $savedItems[0]['quantity_purchased']);
        $this->assertSame($items[0]['price'], (float) $savedItems[0]['item_unit_price']);
        $this->assertSame($payments[0]['payment_type'], $savedPayments[0]['payment_type']);
        $this->assertSame($payments[0]['payment_amount'], (float) $savedPayments[0]['payment_amount']);
    }

    public function testSaveValue_RejectsUnknownSaleId(): void
    {
        $employeeId = $this->createEmployee();
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $saleModel = model(Sale::class);
        $saleStatus = COMPLETED;
        $items = $this->buildCartLine($itemId, 1, 30.00);
        $salesTaxes = [[], []];
        $payments = [
            [
                'payment_type' => lang('Sales.cash'),
                'payment_amount' => 30.00,
                'cash_refund' => 0,
                'cash_adjustment' => 0,
                'reference_code' => null,
            ],
        ];
        $db = Database::connect($this->DBGroup);
        $unknownSaleId = (int) $db->table('sales')->selectMax('sale_id')->get()->getRow()->sale_id + 1;
        $salesBefore = $this->countSalesRows();
        $itemsBefore = $db->table('sales_items')->countAllResults();
        $paymentsBefore = $db->table('sales_payments')->countAllResults();

        $result = $saleModel->save_value(
            $unknownSaleId,
            $saleStatus,
            $items,
            NEW_ENTRY,
            $employeeId,
            'test unknown sale',
            null,
            null,
            null,
            SALE_TYPE_POS,
            $payments,
            null,
            $salesTaxes
        );

        $this->assertSame(-1, $result);
        $this->assertSame($salesBefore, $this->countSalesRows());
        $this->assertSame($itemsBefore, $db->table('sales_items')->countAllResults());
        $this->assertSame($paymentsBefore, $db->table('sales_payments')->countAllResults());
        $this->assertSame(0, $db->transDepth);
    }

    public function testSaveValue_CommitsValidSaleOnSameConnectionAfterRejectedSave(): void
    {
        $employeeId = $this->createEmployee();
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $saleModel = model(Sale::class);
        $saleStatus = COMPLETED;
        $items = $this->buildCartLine($itemId, 1, 30.00);
        $salesTaxes = [[], []];
        $payments = [
            [
                'payment_type' => lang('Sales.cash'),
                'payment_amount' => 30.00,
                'cash_refund' => 0,
                'cash_adjustment' => 0,
                'reference_code' => null,
            ],
        ];

        $saleId = $saleModel->save_value(
            NEW_ENTRY,
            $saleStatus,
            $items,
            NEW_ENTRY,
            $employeeId,
            'test completed sale',
            null,
            null,
            null,
            SALE_TYPE_POS,
            $payments,
            null,
            $salesTaxes
        );

        $this->assertGreaterThan(0, $saleId);

        $result = $saleModel->save_value(
            $saleId,
            $saleStatus,
            $items,
            NEW_ENTRY,
            $employeeId,
            'test rejected sale',
            null,
            null,
            null,
            SALE_TYPE_POS,
            $payments,
            null,
            $salesTaxes
        );

        $this->assertSame(-1, $result);

        $db = Database::connect($this->DBGroup);
        $this->assertSame(0, $db->transDepth);
        $newSaleId = $saleModel->save_value(
            NEW_ENTRY,
            $saleStatus,
            $items,
            NEW_ENTRY,
            $employeeId,
            'test sale after rejected save',
            null,
            null,
            null,
            SALE_TYPE_POS,
            $payments,
            null,
            $salesTaxes
        );

        $this->assertGreaterThan(0, $newSaleId);
        $this->assertNotSame($saleId, $newSaleId);
        $this->assertSame(0, $db->transDepth);
        $otherConnection = Database::connect($this->DBGroup, false);

        try {
            $committedSale = $otherConnection->table('sales')->where('sale_id', $newSaleId)->get()->getRowArray();
            $this->assertNotNull($committedSale);
            $this->assertSame($newSaleId, (int) $committedSale['sale_id']);
            $this->assertSame(COMPLETED, (int) $committedSale['sale_status']);
        } finally {
            $otherConnection->transRollback();
            $otherConnection->close();
        }
    }

    private const BRONZE_TEN_PERCENT = 2;

    /**
     * @param array<string, float> $payments amount by payment type
     */
    private function saveRewardSale(int $customerId, int $status, array $payments, int $saleId = NEW_ENTRY, array $rules = ['loyalty_earn_mode' => 'package'], ?int $receipt = null): int
    {
        $rules += ['loyalty_double_from' => '', 'loyalty_double_to' => '', 'loyalty_tiers' => '0', 'loyalty_spend_per_point' => '100', 'loyalty_point_value' => '1', 'customer_reward_enable' => 1];
        config(OSPOS::class)->settings = $rules + config(OSPOS::class)->settings;

        $saleStatus = (string) $status;
        $items      = $this->buildCartLine($this->createTestItem(HAS_NO_STOCK), array_sum($payments) < 0 ? -1 : 1, 100.00);
        $salesTaxes = [[], []];
        $lines      = [];

        if ($receipt !== null) {
            $items[array_key_first($items)]['return_receipt'] = ['sale_id' => $receipt, 'quantity' => '1'];
        }

        foreach ($payments as $type => $amount) {
            $lines[] = ['payment_type' => $type, 'payment_amount' => $amount, 'cash_refund' => 0, 'cash_adjustment' => 0, 'reference_code' => null];
        }

        return model(Sale::class)->save_value(
            $saleId, $saleStatus, $items, $customerId, $this->createEmployee(), 'reward sale',
            null, null, null, SALE_TYPE_POS, $lines, null, $salesTaxes
        );
    }

    public function testSaveValue_AddsPointsForNewCustomer(): void
    {
        $customerId = $this->createRewardCustomer(null, self::BRONZE_TEN_PERCENT);

        $saleId = $this->saveRewardSale($customerId, COMPLETED, [lang('Sales.cash') => 155.00]);

        $this->assertGreaterThan(0, $saleId);
        $this->assertSame(15.5, $this->rewardBalance($customerId));
    }

    public function testSaveValue_AddsPointsForAmountSpent(): void
    {
        $customerId = $this->createRewardCustomer(null, self::BRONZE_TEN_PERCENT);

        $this->saveRewardSale($customerId, COMPLETED, [lang('Sales.cash') => 155.00], rules: ['loyalty_earn_mode' => 'amount']);

        $this->assertSame(1.55, $this->rewardBalance($customerId));
    }

    public function testSaveValue_TakesPointsByTheirValue(): void
    {
        $customerId = $this->createRewardCustomer(100, self::BRONZE_TEN_PERCENT);
        $rules      = ['loyalty_earn_mode' => 'amount', 'loyalty_point_value' => '0.5'];

        $saleId = $this->saveRewardSale($customerId, COMPLETED, [lang('Sales.rewards') => 40.00, lang('Sales.cash') => 60.00], rules: $rules);

        $this->assertSame(20.6, $this->rewardBalance($customerId));
        $used = Database::connect()->table('sales_reward_points')->where('sale_id', $saleId)->get()->getRow()->used;
        $this->assertSame(80.0, (float) $used);

        $refused = $this->saveRewardSale($customerId, COMPLETED, [lang('Sales.rewards') => 11.00, lang('Sales.cash') => 89.00], rules: $rules);
        $this->assertSame(INSUFFICIENT_REWARD_POINTS, $refused);
        $this->assertSame(20.6, $this->rewardBalance($customerId));
    }

    private const AMOUNT_RULE = ['loyalty_earn_mode' => 'amount'];

    private function earnedOnSale(int $saleId): float
    {
        return (float) Database::connect()->table('sales_reward_points')->where('sale_id', $saleId)->get()->getRow()->earned;
    }

    public function testUpdate_MovesEarnedPointsToNewCustomer(): void
    {
        $first  = $this->createRewardCustomer(10, self::BRONZE_TEN_PERCENT);
        $second = $this->createRewardCustomer(0, self::BRONZE_TEN_PERCENT);
        $saleId = $this->saveRewardSale($first, COMPLETED, [lang('Sales.cash') => 500.00], rules: self::AMOUNT_RULE);
        config(OSPOS::class)->settings['loyalty_spend_per_point'] = '50';

        $this->assertTrue(model(Sale::class)->update($saleId, ['customer_id' => $second], 1));
        $this->assertSame([10.0, 5.0, 5.0], [$this->rewardBalance($first), $this->rewardBalance($second), $this->earnedOnSale($saleId)]);

        model(Sale::class)->update($saleId, ['customer_id' => $second, 'comment' => 'same customer'], 1);
        $this->assertSame(5.0, $this->rewardBalance($second));

        model(Sale::class)->update($saleId, ['customer_id' => $first], 1);
        model(Sale::class)->delete($saleId, false, true, 1);
        $this->assertSame([10.0, 0.0], [$this->rewardBalance($first), $this->rewardBalance($second)]);
    }

    public function testUpdate_AddsPointsForCustomerAddedLater(): void
    {
        $customerId = $this->createRewardCustomer(0, self::BRONZE_TEN_PERCENT);
        $saleId     = $this->saveRewardSale(NEW_ENTRY, COMPLETED, [lang('Sales.cash') => 500.00], rules: self::AMOUNT_RULE);

        model(Sale::class)->update($saleId, ['customer_id' => $customerId], 1);
        $this->assertSame(5.0, $this->rewardBalance($customerId));

        model(Sale::class)->update($saleId, ['customer_id' => null], 1);
        $this->assertSame(0.0, $this->rewardBalance($customerId));
    }

    public function testUpdate_NeverGivesSpentPointsTwice(): void
    {
        $first  = $this->createRewardCustomer(0, self::BRONZE_TEN_PERCENT);
        $second = $this->createRewardCustomer(0, self::BRONZE_TEN_PERCENT);
        $saleId = $this->saveRewardSale($first, COMPLETED, [lang('Sales.cash') => 500.00], rules: self::AMOUNT_RULE);
        model(LoyaltyTransaction::class)->record($first, LoyaltyTransaction::REDEEM, -3, null, 1);

        model(Sale::class)->update($saleId, ['customer_id' => null], 1);
        model(Sale::class)->update($saleId, ['customer_id' => $second], 1);

        $this->assertSame([0.0, 2.0], [$this->rewardBalance($first), $this->rewardBalance($second)]);
    }

    public function testUpdate_EarnsOnPaymentAddedLater(): void
    {
        $customerId = $this->createRewardCustomer(0, self::BRONZE_TEN_PERCENT);
        $saleId     = $this->saveRewardSale($customerId, COMPLETED, [lang('Sales.cash') => 100.00], rules: self::AMOUNT_RULE);
        $payment    = ['payment_id' => NEW_ENTRY, 'payment_type' => lang('Sales.debit'), 'payment_amount' => 300, 'cash_refund' => 0, 'cash_adjustment' => 0, 'employee_id' => 1];

        model(Sale::class)->update($saleId, ['customer_id' => $customerId, 'payments' => [$payment]], 1);

        $this->assertSame([4.0, 4.0], [$this->rewardBalance($customerId), $this->earnedOnSale($saleId)]);
    }

    public function testUpdate_KeepsPointsWhileRewardsOffOrWithoutHistory(): void
    {
        $first  = $this->createRewardCustomer(0, self::BRONZE_TEN_PERCENT);
        $second = $this->createRewardCustomer(0, self::BRONZE_TEN_PERCENT);
        $saleId = $this->saveRewardSale($first, COMPLETED, [lang('Sales.cash') => 500.00], rules: self::AMOUNT_RULE);

        config(OSPOS::class)->settings['customer_reward_enable'] = 0;
        model(Sale::class)->update($saleId, ['customer_id' => $second], 1);
        config(OSPOS::class)->settings['customer_reward_enable'] = 1;
        $this->assertSame([5.0, 0.0], [$this->rewardBalance($first), $this->rewardBalance($second)]);

        Database::connect()->table('loyalty_transactions')->where('sale_id', $saleId)->delete();
        model(Sale::class)->update($saleId, ['customer_id' => $first], 1);
        model(Sale::class)->update($saleId, ['customer_id' => $second], 1);
        $this->assertSame([5.0, 0.0], [$this->rewardBalance($first), $this->rewardBalance($second)]);
    }

    public function testUpdate_MovesRefundToNewCustomer(): void
    {
        $first  = $this->createRewardCustomer(20, self::BRONZE_TEN_PERCENT);
        $second = $this->createRewardCustomer(20, self::BRONZE_TEN_PERCENT);
        $saleId = $this->saveRewardSale($first, COMPLETED, [lang('Sales.cash') => -500.00], rules: self::AMOUNT_RULE);
        $this->assertSame(15.0, $this->rewardBalance($first));

        model(Sale::class)->update($saleId, ['customer_id' => $second], 1);

        $this->assertSame([20.0, 15.0], [$this->rewardBalance($first), $this->rewardBalance($second)]);
    }

    public function testSaveValue_EarnsNothingOnPointsSpent(): void
    {
        $customerId = $this->createRewardCustomer(40, self::BRONZE_TEN_PERCENT);

        $this->saveRewardSale($customerId, COMPLETED, [lang('Sales.rewards') => 40.00, lang('Sales.cash') => 60.00]);

        $this->assertSame(6.0, $this->rewardBalance($customerId));
    }

    public function testSaveValue_MovesPointsOnceForSuspendedSale(): void
    {
        $customerId = $this->createRewardCustomer(40, self::BRONZE_TEN_PERCENT);
        $payments   = [lang('Sales.rewards') => 40.00, lang('Sales.cash') => 60.00];

        $saleId = $this->saveRewardSale($customerId, SUSPENDED, $payments);
        $this->assertSame(40.0, $this->rewardBalance($customerId));

        $this->assertSame($saleId, $this->saveRewardSale($customerId, COMPLETED, $payments, $saleId));
        $this->assertSame(6.0, $this->rewardBalance($customerId));
        $this->assertSame(1, Database::connect()->table('sales_reward_points')->where('sale_id', $saleId)->countAllResults());
    }

    public function testSaveValue_TakesPointsBackOnRefundWithoutGoingBelowZero(): void
    {
        $customerId = $this->createRewardCustomer(4, self::BRONZE_TEN_PERCENT);

        $saleId = $this->saveRewardSale($customerId, COMPLETED, [lang('Sales.cash') => -100.00]);

        $this->assertGreaterThan(0, $saleId);
        $this->assertSame(0.0, $this->rewardBalance($customerId));
    }

    public function testDelete_ReturnsSpentPointsAndTakesBackEarnedPoints(): void
    {
        $customerId = $this->createRewardCustomer(40, self::BRONZE_TEN_PERCENT);
        $saleId     = $this->saveRewardSale($customerId, COMPLETED, [lang('Sales.rewards') => 40.00, lang('Sales.cash') => 60.00]);

        $this->assertTrue(model(Sale::class)->delete($saleId, false, true, 1));
        $this->assertTrue(model(Sale::class)->delete($saleId, false, true, 1));

        $this->assertSame(40.0, $this->rewardBalance($customerId));
    }

    private function doubleRule(string $from = 'today', string $to = 'today'): array
    {
        return self::AMOUNT_RULE + ['loyalty_double_from' => date('Y-m-d', strtotime($from)), 'loyalty_double_to' => date('Y-m-d', strtotime($to))];
    }

    public function testDoublePoints_ApplyOnlyBetweenTheDates(): void
    {
        $customerId = $this->createRewardCustomer(0, self::BRONZE_TEN_PERCENT);
        $cash       = [lang('Sales.cash') => 500.00];

        $saleId = $this->saveRewardSale($customerId, COMPLETED, $cash, rules: $this->doubleRule());
        $this->assertSame(10.0, $this->rewardBalance($customerId));
        $this->assertSame(['earned' => 10.0, 'used' => 0.0, 'balance' => 10.0, 'double' => true], model(LoyaltyTransaction::class)->getSaleSummary($saleId, $customerId));

        $saleId = $this->saveRewardSale($customerId, COMPLETED, $cash, rules: $this->doubleRule('-3 days', '-1 day'));
        $this->saveRewardSale($customerId, COMPLETED, $cash, rules: $this->doubleRule('+1 day', '+3 days'));
        $this->assertSame(20.0, $this->rewardBalance($customerId));
        $this->assertArrayNotHasKey('double', model(LoyaltyTransaction::class)->getSaleSummary($saleId, $customerId));
    }

    public function testDoublePoints_AreTakenBackAtTheRateOfTheReceipt(): void
    {
        $customerId = $this->createRewardCustomer(100, self::BRONZE_TEN_PERCENT);
        $cash       = [lang('Sales.cash') => 500.00];
        $refund     = [lang('Sales.cash') => -500.00];

        $double = $this->saveRewardSale($customerId, COMPLETED, $cash, rules: $this->doubleRule());
        $this->saveRewardSale($customerId, COMPLETED, $refund, rules: self::AMOUNT_RULE, receipt: $double);
        $this->assertSame(100.0, $this->rewardBalance($customerId));

        $single = $this->saveRewardSale($customerId, COMPLETED, $cash, rules: self::AMOUNT_RULE);
        $this->saveRewardSale($customerId, COMPLETED, $refund, rules: $this->doubleRule(), receipt: $single);
        $this->assertSame(100.0, $this->rewardBalance($customerId));

        $this->saveRewardSale($customerId, COMPLETED, $refund, rules: $this->doubleRule());
        $this->assertSame(90.0, $this->rewardBalance($customerId));
    }

    public function testDoublePoints_FollowTheDayOfAnEditedSale(): void
    {
        $first  = $this->createRewardCustomer(0, self::BRONZE_TEN_PERCENT);
        $second = $this->createRewardCustomer(0, self::BRONZE_TEN_PERCENT);
        $cash   = [lang('Sales.cash') => 500.00];
        $saleId = $this->saveRewardSale($first, COMPLETED, $cash, rules: $this->doubleRule());
        $nobody = $this->saveRewardSale(NEW_ENTRY, COMPLETED, $cash, rules: $this->doubleRule());
        Database::connect()->table('sales')->where('sale_id', $nobody)->update(['sale_time' => date('Y-m-d H:i:s', strtotime('-5 days'))]);

        // The dates have moved on: the first sale keeps its rate, the one without a customer uses its own day.
        config(OSPOS::class)->settings = $this->doubleRule('-6 days', '-4 days') + config(OSPOS::class)->settings;
        model(Sale::class)->update($saleId, ['customer_id' => $second], 1);
        $this->assertSame([0.0, 10.0], [$this->rewardBalance($first), $this->rewardBalance($second)]);

        model(Sale::class)->update($nobody, ['customer_id' => $first], 1);
        $this->assertSame(10.0, $this->rewardBalance($first));
        $this->assertEquals(2, Database::connect()->table('sales_reward_points')->where('sale_id', $saleId)->get()->getRow()->multiplier);
    }

    public function testExtraPoints_AreGivenPerUnitAndTakenBackByReceipt(): void
    {
        $customerId = $this->createRewardCustomer(100, self::BRONZE_TEN_PERCENT);
        $itemId     = $this->createTestItem(HAS_NO_STOCK);
        $promotion  = model(Promotion::class);
        $promotion->createWithTargets('Points', '0', null, null, 'items', [(string) $itemId], 1, '20');
        $promotionId = $promotion->getInsertID();
        config(OSPOS::class)->settings = $this->doubleRule() + ['loyalty_tiers' => '0', 'loyalty_spend_per_point' => '100', 'customer_reward_enable' => 1, 'loyalty_expiry_months' => '0'] + config(OSPOS::class)->settings;
        $sell = function (int $customerId, float $quantity, array $line = []) use ($itemId): int {
            $status     = (string) COMPLETED;
            $items      = $this->buildCartLine($itemId, $quantity, 100.00);
            $items[0]   = $line + $items[0];
            $salesTaxes = [[], []];

            return model(Sale::class)->save_value(NEW_ENTRY, $status, $items, $customerId, $this->createEmployee(), '', null, null, null, SALE_TYPE_POS,
                [['payment_type' => lang('Sales.cash'), 'payment_amount' => $quantity * 100, 'cash_refund' => 0, 'cash_adjustment' => 0, 'reference_code' => null]], null, $salesTaxes);
        };

        // 300 earns 3 points, doubled to 6; the extra 60 are not doubled.
        $saleId = $sell($customerId, 3);
        $this->assertSame(166.0, $this->rewardBalance($customerId));
        $this->assertSame(['earned' => 66.0, 'used' => 0.0, 'balance' => 166.0, 'double' => true, 'extra' => 60.0], model(LoyaltyTransaction::class)->getSaleSummary($saleId, $customerId));

        $withoutCustomer = $sell(NEW_ENTRY, 1);
        $promotion->update($promotionId, ['active' => 0]);

        // The promotion has ended: a return by receipt still takes back 20 each, one without a receipt does not.
        $sell($customerId, -1, ['return_receipt' => ['sale_id' => $saleId, 'quantity' => '3']]);
        $this->assertSame(144.0, $this->rewardBalance($customerId));
        $sell($customerId, -1);
        $this->assertSame(142.0, $this->rewardBalance($customerId));

        // A customer added later gets what the items gave on the day of the sale.
        model(Sale::class)->update($withoutCustomer, ['customer_id' => $customerId], 1);
        $this->assertSame(164.0, $this->rewardBalance($customerId));
    }

    private const TIER_RULE = ['loyalty_earn_mode' => 'amount', 'loyalty_tiers' => '1'];

    /**
     * Default from 0, Bronze from 1,000 and Silver from 5,000. Gold and Premium stay without an amount.
     */
    private function setTiers(): void
    {
        $packages = Database::connect()->table('customers_packages');
        foreach ([1 => 0, 2 => 1000, 3 => 5000] as $packageId => $spend) {
            $packages->where('package_id', $packageId)->update(['tier_spend' => $spend]);
        }
    }

    private function packageOf(int $customerId): int
    {
        return (int) Database::connect()->table('customers')->where('person_id', $customerId)->get()->getRow()->package_id;
    }

    public function testTiers_MoveMemberUpAfterTheSaleThatReachesOne(): void
    {
        $this->setTiers();
        $customerId = $this->createRewardCustomer(0, 1);

        $this->saveRewardSale($customerId, COMPLETED, [lang('Sales.cash') => 999.99], rules: self::TIER_RULE);
        $this->assertSame(1, $this->packageOf($customerId));

        $this->saveRewardSale($customerId, COMPLETED, [lang('Sales.cash') => 0.01], rules: self::TIER_RULE);
        $this->assertSame(2, $this->packageOf($customerId));

        // Bronze is 10 percent: 100 now earns 1.1 points instead of 1.
        $before = $this->rewardBalance($customerId);
        $this->saveRewardSale($customerId, COMPLETED, [lang('Sales.cash') => 100.00], rules: self::TIER_RULE);
        $this->assertEqualsWithDelta(1.1, $this->rewardBalance($customerId) - $before, 0.001);

        // One large sale can skip a tier.
        $other = $this->createRewardCustomer(0, 1);
        $saleId = $this->saveRewardSale($other, COMPLETED, [lang('Sales.cash') => 6000.00], rules: self::TIER_RULE);
        $this->assertSame(3, $this->packageOf($other));
        $this->seeInDatabase('loyalty_transactions', ['customer_id' => $other, 'type' => 'tier', 'points' => 0, 'balance_after' => 60, 'note' => 'Default → Silver', 'sale_id' => null]);
        $this->assertSame(['earned' => 60.0, 'used' => 0.0, 'balance' => 60.0], model(LoyaltyTransaction::class)->getSaleSummary($saleId, $other));
    }

    public function testTiers_MoveMemberDownWhenSpendingIsOldOrUndone(): void
    {
        $this->setTiers();
        $customerId = $this->createRewardCustomer(0, 1);
        $old = $this->saveRewardSale($customerId, COMPLETED, [lang('Sales.cash') => 5000.00], rules: self::TIER_RULE);
        $this->assertSame(3, $this->packageOf($customerId));

        Database::connect()->table('sales')->where('sale_id', $old)->update(['sale_time' => date('Y-m-d H:i:s', strtotime('-12 months -1 day'))]);
        $recent = $this->saveRewardSale($customerId, COMPLETED, [lang('Sales.cash') => 1500.00], rules: self::TIER_RULE);
        $this->assertSame(2, $this->packageOf($customerId));

        model(Sale::class)->delete($recent, false, false, 1);
        $this->assertSame(1, $this->packageOf($customerId));
    }

    public function testTiers_IgnoreSpendingPaidWithPointsAndRefunds(): void
    {
        $this->setTiers();
        $customerId = $this->createRewardCustomer(5000, 1);

        $this->saveRewardSale($customerId, COMPLETED, [lang('Sales.rewards') => 600.00, lang('Sales.cash') => 900.00], rules: self::TIER_RULE);
        $this->assertSame(900.0, model(LoyaltyTier::class)->spending($customerId));
        $this->assertSame(1, $this->packageOf($customerId));

        $this->saveRewardSale($customerId, COMPLETED, [lang('Sales.cash') => 200.00], rules: self::TIER_RULE);
        $this->assertSame(2, $this->packageOf($customerId));

        $this->saveRewardSale($customerId, COMPLETED, [lang('Sales.cash') => -200.00], rules: self::TIER_RULE);
        $this->assertSame(1, $this->packageOf($customerId));
    }

    public function testTiers_LeaveSuspendedSalesAndOtherPackagesAlone(): void
    {
        $this->setTiers();
        $byHand = $this->createRewardCustomer(0, 5);
        $this->saveRewardSale($byHand, COMPLETED, [lang('Sales.cash') => 6000.00], rules: self::TIER_RULE);
        $this->assertSame(5, $this->packageOf($byHand));

        $none = $this->createRewardCustomer(0, null);
        $this->saveRewardSale($none, COMPLETED, [lang('Sales.cash') => 6000.00], rules: self::TIER_RULE);
        $this->assertSame(0, $this->packageOf($none));

        $member = $this->createRewardCustomer(0, 1);
        $this->saveRewardSale($member, SUSPENDED, [lang('Sales.cash') => 6000.00], rules: self::TIER_RULE);
        $this->assertSame(1, $this->packageOf($member));

        $this->saveRewardSale($member, COMPLETED, [lang('Sales.cash') => 6000.00], rules: ['loyalty_tiers' => '0'] + self::TIER_RULE);
        $this->assertSame(1, $this->packageOf($member));
    }

    public function testTiers_FollowSaleGivenToAnotherCustomer(): void
    {
        $this->setTiers();
        $first  = $this->createRewardCustomer(0, 1);
        $second = $this->createRewardCustomer(0, 1);
        $saleId = $this->saveRewardSale($first, COMPLETED, [lang('Sales.cash') => 5000.00], rules: self::TIER_RULE);

        model(Sale::class)->update($saleId, ['customer_id' => $second], 1);

        $this->assertSame([1, 3], [$this->packageOf($first), $this->packageOf($second)]);
    }
}
