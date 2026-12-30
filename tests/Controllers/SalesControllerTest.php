<?php

namespace Tests\Controllers;

use App\Controllers\Sales;
use App\Libraries\Sale_lib;
use App\Libraries\Tax_lib;
use App\Models\Customer;
use App\Models\LoyaltyTransaction;
use App\Models\Enums\Rounding_mode;
use App\Models\Reports\Detailed_item_sales;
use App\Models\Reports\Detailed_sales;
use App\Models\Reports\Summary_discounts;
use App\Models\Reports\Summary_payments;
use App\Models\Reports\Summary_sales;
use App\Models\Reports\Summary_taxes;
use CodeIgniter\Database\Config;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\I18n\Time;
use CodeIgniter\Test\TestResponse;
use ReflectionMethod;
use CodeIgniter\Test\CIUnitTestCase;
use App\Models\Appconfig;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Config\Services;
use App\Models\Employee;
use App\Models\Promotion;
use App\Models\Stock_location;
use Config\Database;
use Config\OSPOS;
use DOMDocument;
use DOMXPath;
use ReflectionClass;
use Tests\Support\ItemFixtureTrait;
use Tests\Support\EmployeeFixtureTrait;
use Tests\Support\FakeSmsClient;
use Tests\Support\RewardCustomerFixtureTrait;
use Tests\Support\SaleFixtureTrait;

/**
 * Regression tests for the Sales per-endpoint access-control bypass.
 *
 * A cashier holding only the base "sales" grant (no "reports_sales") must
 * not be able to reach the per-sale endpoints that getManage() gates
 * behind reports_sales: getSearch, getRow, getEdit, postSave, getReceipt,
 * getInvoice, getSendPdf, getSendReceipt.
 *
 * Also covers: getSearch() (the AJAX endpoint that
 * supplies every row of the Sales Takings list) was the one sibling that
 * returned the full ledger and was missing the reports_sales check.
 */
class SalesControllerTest extends CIUnitTestCase
{
    use RewardCustomerFixtureTrait;
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use ItemFixtureTrait;
    use EmployeeFixtureTrait;
    use SaleFixtureTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $seedOnce    = true;
    protected $refresh     = false;
    protected $namespace   = null;

    private static bool $doneBootstrap = false;

    public function testSearchCartForItemId_AcceptsIntegerAndStringIds(): void
    {
        $controller = (new ReflectionClass(Sales::class))->newInstanceWithoutConstructor();
        $cart = [2 => ['item_id' => '42'], 5 => ['item_id' => 43]];

        $this->assertSame(2, $controller->search_cart_for_item_id(42, $cart));
        $this->assertSame(5, $controller->search_cart_for_item_id(43, $cart));
        $this->assertNull($controller->search_cart_for_item_id(44, $cart));
    }

    protected function setUp(): void
    {
        if (self::$doneBootstrap === false) {
            Config::seeder($this->DBGroup)->call('App\Database\Seeds\TestDatabaseBootstrapSeeder');
            Config::connect($this->DBGroup)->close();

            self::$doneBootstrap = true;
        }

        parent::setUp();

        // The shared renderer keeps view data of earlier requests; a real request starts without it.
        Services::resetSingle('renderer');
    }

    protected function tearDown(): void
    {
        parent::tearDown();
    }

    /**
     * Cashier with bare "sales" + "sales_stock" grants. "sales_stock" is
     * required alongside "sales": Employee::has_module_grant('sales', ...)
     * treats the bare "sales" grant as insufficient once any sales_*
     * submodule permission exists in the permissions table (see
     * has_subpermissions()). Deliberately NOT "reports_sales" — that is the
     * grant this test exercises the gate on.
     */
    protected function createCashierEmployee(): int
    {
        return $this->createEmployee(
            first_name: 'Cashier',
            last_name:  'NoReports',
            email:      'cashier.' . uniqid() . '@test.com',
            username:   'cashier_' . uniqid(),
            grants: [
                ['permission_id' => 'sales', 'menu_group' => 'home'],
                ['permission_id' => 'sales_stock', 'menu_group' => 'home'],
            ],
        );
    }

    protected function createReportsSalesEmployee(): int
    {
        return $this->createEmployee(
            first_name: 'Supervisor',
            last_name:  'WithReports',
            email:      'supervisor.' . uniqid() . '@test.com',
            username:   'supervisor_' . uniqid(),
            grants: [
                ['permission_id' => 'sales', 'menu_group' => 'home'],
                ['permission_id' => 'sales_stock', 'menu_group' => 'home'],
                ['permission_id' => 'reports_sales', 'menu_group' => 'home'],
            ],
        );
    }

    protected function createCashierWithoutChangePriceGrant(): int
    {
        return $this->createEmployee(
            first_name: 'Cashier',
            last_name:  'NoChangePrice',
            email:      'cashier-nochangeprice.' . uniqid() . '@test.com',
            username:   'cashier_nochangeprice_' . uniqid(),
            grants: [
                ['permission_id' => 'sales', 'menu_group' => 'home'],
                ['permission_id' => 'sales_stock', 'menu_group' => 'home'],
            ],
        );
    }

    protected function createCashierWithChangePriceGrant(): int
    {
        return $this->createEmployee(
            first_name: 'Cashier',
            last_name:  'ChangePrice',
            email:      'cashier-changeprice.' . uniqid() . '@test.com',
            username:   'cashier_changeprice_' . uniqid(),
            grants: [
                ['permission_id' => 'sales', 'menu_group' => 'home'],
                ['permission_id' => 'sales_stock', 'menu_group' => 'home'],
                ['permission_id' => 'sales_change_price', 'menu_group' => 'home'],
            ],
        );
    }

    protected function loginAs(int $personId): void
    {
        $this->withSession([
            'person_id'  => $personId,
            'menu_group' => 'home',
        ]);
    }

    /**
     * Seeds a single cart line directly in the session, mirroring the shape
     * Sale_lib::add_item() produces, so tests can target postEditItem's
     * authorization branch without exercising the full add-item flow.
     */
    protected function seedCartLine(int $line, string $price, int $itemId): void
    {
        $this->withSession(array_merge($this->session, [
            'sales_cart' => [
                $line => [
                    'item_id'               => $itemId,
                    'item_location'         => 1,
                    'stock_name'            => 'Test Location',
                    'line'                  => $line,
                    'name'                  => 'Test Item',
                    'item_number'           => 'TEST-1',
                    'attribute_values'      => null,
                    'attribute_dtvalues'    => null,
                    'description'           => 'Test Item',
                    'serialnumber'          => '',
                    'allow_alt_description' => false,
                    'is_serialized'         => false,
                    'quantity'              => '1',
                    'discount'              => '0',
                    'discount_type'         => 0,
                    'in_stock'              => '10',
                    'price'                 => $price,
                    'cost_price'            => '1.00',
                    'total'                 => $price,
                    'discounted_total'      => $price,
                    'print_option'          => PRINT_YES,
                    'stock_type'            => HAS_NO_STOCK,
                    'item_type'             => ITEM,
                    'hsn_code'              => null,
                    'tax_category_id'       => null,
                ],
            ],
        ]));
    }

    public function testCashierWithoutReportsSalesCannotGetRow(): void
    {
        $cashierId = $this->createCashierEmployee();
        $saleId = $this->createSale($cashierId);
        $this->loginAs($cashierId);

        $response = $this->get('/sales/row/' . $saleId);

        $response->assertStatus(403);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
    }

    public function testCashierWithoutReportsSalesCannotGetSearch(): void
    {
        $cashierId = $this->createCashierEmployee();
        $this->createSale($cashierId);
        $this->loginAs($cashierId);

        $response = $this->get('/sales/search');

        $response->assertStatus(403);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
        $this->assertSame(lang('Sales.not_authorized'), $result['message']);
    }

    public function testCashierWithoutReportsSalesCannotGetEdit(): void
    {
        $cashierId = $this->createCashierEmployee();
        $saleId = $this->createSale($cashierId);
        $this->loginAs($cashierId);

        $response = $this->get('/sales/edit/' . $saleId);

        $response->assertRedirect();
        $this->assertStringContainsString('no_access', $response->getRedirectUrl());
    }

    public function testCashierWithoutReportsSalesCannotGetReceipt(): void
    {
        $cashierId = $this->createCashierEmployee();
        $saleId = $this->createSale($cashierId);
        $this->loginAs($cashierId);

        $response = $this->get('/sales/receipt/' . $saleId);

        $response->assertRedirect();
        $this->assertStringContainsString('no_access', $response->getRedirectUrl());
    }

    public function testCashierWithoutReportsSalesCannotGetInvoice(): void
    {
        $cashierId = $this->createCashierEmployee();
        $saleId = $this->createSale($cashierId);
        $this->loginAs($cashierId);

        $response = $this->get('/sales/invoice/' . $saleId);

        $response->assertRedirect();
        $this->assertStringContainsString('no_access', $response->getRedirectUrl());
    }

    public function testCashierWithoutReportsSalesCannotSendPdf(): void
    {
        $cashierId = $this->createCashierEmployee();
        $saleId = $this->createSale($cashierId);
        $this->loginAs($cashierId);

        $response = $this->get('/sales/sendpdf/' . $saleId);

        $response->assertStatus(403);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
    }

    public function testCashierWithoutReportsSalesCannotSendReceipt(): void
    {
        $cashierId = $this->createCashierEmployee();
        $saleId = $this->createSale($cashierId);
        $this->loginAs($cashierId);

        $response = $this->get('/sales/sendreceipt/' . $saleId);

        $response->assertStatus(403);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
    }

    public function testCashierWithoutReportsSalesCannotPostSave(): void
    {
        $cashierId = $this->createCashierEmployee();
        $saleId = $this->createSale($cashierId);
        $this->loginAs($cashierId);

        $response = $this->post('/sales/save/' . $saleId, [
            'date'              => date('m/d/Y H:i:s'),
            'customer_id'       => '',
            'employee_id'       => $cashierId,
            'comment'           => 'tampered',
            'invoice_number'    => '',
            'number_of_payments'=> 0,
            'payment_type_new'  => '--',
            'payment_amount_new'=> ''
        ]);

        $response->assertStatus(403);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
        $this->assertSame(lang('Sales.not_authorized'), $result['message']);
    }

    public function testEmployeeWithReportsSalesCanGetSearch(): void
    {
        $supervisorId = $this->createReportsSalesEmployee();
        $this->createSale($supervisorId);
        $this->loginAs($supervisorId);

        $response = $this->get('/sales/search');

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertArrayNotHasKey('success', $result);
        $this->assertArrayHasKey('total', $result);
        $this->assertArrayHasKey('rows', $result);
        $this->assertArrayHasKey('payment_summary', $result);
    }

    public function testEmployeeWithReportsSalesCanGetRow(): void
    {
        $supervisorId = $this->createReportsSalesEmployee();
        $saleId = $this->createSale($supervisorId);
        $this->loginAs($supervisorId);

        $response = $this->get('/sales/row/' . $saleId);

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertArrayNotHasKey('success', $result);
    }

    public function testEmployeeWithReportsSalesCanGetEdit(): void
    {
        $supervisorId = $this->createReportsSalesEmployee();
        $saleId = $this->createSale($supervisorId);
        $this->loginAs($supervisorId);

        $response = $this->get('/sales/edit/' . $saleId);

        $response->assertStatus(200);
    }

    public function testCashierWithoutGrantCannotChangePrice(): void
    {
        $cashierId = $this->createCashierWithoutChangePriceGrant();
        $this->loginAs($cashierId);
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->seedCartLine(1, '5.00', $itemId);

        $response = $this->post('/sales/editItem/1', [
            'description'  => 'Test Item',
            'serialnumber' => '',
            'price'        => '0.01',
            'quantity'     => '1',
            'discount'     => '0',
            'location'     => '1',
        ]);

        $response->assertStatus(200);
        $response->assertSee(lang('Sales.not_authorized'));

        $session = Services::session();
        $cart = $session->get('sales_cart');
        $this->assertEquals('5.00', $cart[1]['price']);
    }

    public function testCashierWithoutGrantCanEditQuantityAtSamePrice(): void
    {
        $cashierId = $this->createCashierWithoutChangePriceGrant();
        $this->loginAs($cashierId);
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->seedCartLine(1, '5.00', $itemId);

        $response = $this->post('/sales/editItem/1', [
            'description'  => 'Test Item',
            'serialnumber' => '',
            'price'        => '5.00',
            'quantity'     => '3',
            'discount'     => '0',
            'location'     => '1',
        ]);

        $response->assertStatus(200);

        $session = Services::session();
        $cart = $session->get('sales_cart');
        $this->assertEquals('3', $cart[1]['quantity']);
        $this->assertEquals('5.00', $cart[1]['price']);
    }

    public function testCashierWithGrantCanChangePrice(): void
    {
        $cashierId = $this->createCashierWithChangePriceGrant();
        $this->loginAs($cashierId);
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->seedCartLine(1, '5.00', $itemId);

        $response = $this->post('/sales/editItem/1', [
            'description'  => 'Test Item',
            'serialnumber' => '',
            'price'        => '0.01',
            'quantity'     => '1',
            'discount'     => '0',
            'location'     => '1',
        ]);

        $response->assertStatus(200);

        $session = Services::session();
        $cart = $session->get('sales_cart');
        $this->assertEquals('0.01', $cart[1]['price']);
    }

    public function testPostAddPaymentRejectsNegativeAmountTendered(): void
    {
        $cashierId = $this->createCashierWithoutChangePriceGrant();
        $this->loginAs($cashierId);
        $itemId = $this->createTestItem();
        $this->seedCartLine(1, '1.00', $itemId);

        $forgedPaymentType = lang('Sales.giftcard') . ':AUDIT-100';

        $response = $this->post('/sales/addPayment', [
            'payment_type'    => $forgedPaymentType,
            'amount_tendered' => '-500',
        ]);

        $response->assertStatus(200);
        $response->assertSee(lang('Sales.must_enter_numeric'));

        // ... and the negative payment must NOT have been added to the cart.
        $session  = Services::session();
        $payments = $session->get('sales_payments');
        $this->assertArrayNotHasKey($forgedPaymentType, (array) $payments);
    }

    public function testPostAddPaymentRejectsMalformedAmountTendered(): void
    {
        $cashierId = $this->createCashierWithoutChangePriceGrant();
        $this->loginAs($cashierId);
        $itemId = $this->createTestItem();
        $this->seedCartLine(1, '1.00', $itemId);

        $response = $this->post('/sales/addPayment', [
            'payment_type'    => lang('Sales.cash'),
            'amount_tendered' => 'ABC123',
        ]);

        $response->assertStatus(200);
        $response->assertSee(lang('Sales.must_enter_numeric'));

        $session  = Services::session();
        $payments = $session->get('sales_payments');
        $this->assertArrayNotHasKey(lang('Sales.cash'), (array) $payments);
    }

    public function testCashierWithoutReportsSalesCannotUnsuspend(): void
    {
        $victimId = $this->createReportsSalesEmployee();
        $saleId = $this->createSuspendedSale($victimId);

        $cashierId = $this->createCashierEmployee();
        $this->loginAs($cashierId);

        $response = $this->post('/sales/unsuspend', [
            'suspended_sale_id' => $saleId,
        ]);

        $response->assertStatus(403);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);

        $session = Services::session();
        $this->assertNotEquals($saleId, $session->get('sale_id'));
    }

    public function testEmployeeWithReportsSalesCannotUnsuspendCompletedSale(): void
    {
        $victimId = $this->createReportsSalesEmployee();
        $saleId = $this->createSale($victimId);

        $supervisorId = $this->createReportsSalesEmployee();
        $this->loginAs($supervisorId);

        $this->post('/sales/unsuspend', [
            'suspended_sale_id' => $saleId,
        ]);

        $session = Services::session();
        $this->assertNotEquals($saleId, $session->get('sale_id'));
    }

    public function testEmployeeWithReportsSalesCanUnsuspendSale(): void
    {
        $ownerId = $this->createReportsSalesEmployee();
        $saleId = $this->createSuspendedSale($ownerId);

        $supervisorId = $this->createReportsSalesEmployee();
        $this->loginAs($supervisorId);

        $this->post('/sales/unsuspend', [
            'suspended_sale_id' => $saleId,
        ]);

        $session = Services::session();
        $this->assertEquals($saleId, $session->get('sale_id'));
    }

    protected function createGiftcard(float $value): int
    {
        $giftcardNumber = random_int(1000000, 9999999);

        Database::connect()->table('giftcards')->insert([
            'giftcard_number' => $giftcardNumber,
            'value'           => $value,
            'deleted'         => 0,
            'person_id'       => null,
        ]);

        return $giftcardNumber;
    }

    protected function getGiftcardValue(int $giftcardNumber): float
    {
        $row = Database::connect()->table('giftcards')
            ->where('giftcard_number', $giftcardNumber)
            ->get()
            ->getRow();

        return (float) $row->value;
    }

    public function testCashierCannotForgeGiftcardPaymentTypeWithNegativeAmount(): void
    {
        $cashierId = $this->createCashierEmployee();
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $giftcardNumber = $this->createGiftcard(100.00);
        $this->loginAs($cashierId);
        $this->seedCartLine(1, '1.00', $itemId);

        $this->post('/sales/addPayment', [
            'payment_type'    => lang('Sales.giftcard') . ':' . $giftcardNumber,
            'amount_tendered' => '-500',
        ]);

        $payments = Services::session()->get('sales_payments');
        $this->assertEmpty($payments);
        $this->assertEqualsWithDelta(100.00, $this->getGiftcardValue($giftcardNumber), 0.001);
    }

    public function testCashierCanUseLegitimateGiftcardPayment(): void
    {
        $cashierId = $this->createCashierEmployee();
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $giftcardNumber = $this->createGiftcard(100.00);
        $this->loginAs($cashierId);
        $this->seedCartLine(1, '1.00', $itemId);

        $this->post('/sales/addPayment', [
            'payment_type'    => lang('Sales.giftcard'),
            'amount_tendered' => (string) $giftcardNumber,
        ]);

        $payments = Services::session()->get('sales_payments');
        $this->assertNotEmpty($payments);
        $this->assertArrayHasKey(lang('Sales.giftcard') . ':' . $giftcardNumber, $payments);
    }

    public function testCashierCannotSubmitNegativeAmountForReferenceCodePayment(): void
    {
        $cashierId = $this->createCashierEmployee();
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->loginAs($cashierId);
        $this->seedCartLine(1, '1.00', $itemId);

        $this->post('/sales/addPayment', [
            'payment_type'    => lang('Sales.debit'),
            'amount_tendered' => '-25',
            'reference_code'  => 'ABC123',
        ]);

        $payments = Services::session()->get('sales_payments');
        $this->assertEmpty($payments);
    }

    public function testCashierCanUseLegitimateReferenceCodePayment(): void
    {
        $cashierId = $this->createCashierEmployee();
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->loginAs($cashierId);
        $this->seedCartLine(1, '1.00', $itemId);

        $this->post('/sales/addPayment', [
            'payment_type'    => lang('Sales.debit'),
            'amount_tendered' => '25.00',
            'reference_code'  => 'ABC123',
        ]);

        $payments = Services::session()->get('sales_payments');
        $this->assertNotEmpty($payments);
        $this->assertArrayHasKey(lang('Sales.debit'), $payments);
        $this->assertSame('ABC123', $payments[lang('Sales.debit')]['reference_code']);
    }

    public function testCashierCannotSubmitNegativeAmountForCashPayment(): void
    {
        $cashierId = $this->createCashierEmployee();
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->loginAs($cashierId);
        $this->seedCartLine(1, '1.00', $itemId);

        $this->post('/sales/addPayment', [
            'payment_type'    => lang('Sales.cash'),
            'amount_tendered' => '-10',
        ]);

        $payments = Services::session()->get('sales_payments');
        $this->assertEmpty($payments);
    }

    public function testCashierCanUseLegitimateCashPayment(): void
    {
        $cashierId = $this->createCashierEmployee();
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->loginAs($cashierId);
        $this->seedCartLine(1, '1.00', $itemId);

        $this->post('/sales/addPayment', [
            'payment_type'    => lang('Sales.cash'),
            'amount_tendered' => '10.00',
        ]);

        $payments = Services::session()->get('sales_payments');
        $this->assertNotEmpty($payments);
        $this->assertArrayHasKey(lang('Sales.cash'), $payments);
    }

    public function testPostCompleteRejectsSaleWithInsufficientPayments(): void
    {
        $cashierId = $this->createCashierEmployee();
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->loginAs($cashierId);
        $this->seedCartLine(1, '100.00', $itemId);
        $this->withSession(array_merge($this->session, ['sale_id' => NEW_ENTRY]));

        $salesCountBefore = Database::connect()->table('sales')->countAllResults();

        $this->post('/sales/complete');

        $salesCountAfter = Database::connect()->table('sales')->countAllResults();
        $this->assertSame($salesCountBefore, $salesCountAfter);
    }

    public function testPostCompleteAllowsZeroPaymentQuoteCompletion(): void
    {
        $cashierId = $this->createCashierEmployee();
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->loginAs($cashierId);
        $this->seedCartLine(1, '100.00', $itemId);
        $this->withSession(array_merge($this->session, ['sale_id' => NEW_ENTRY, 'sales_mode' => 'sale_quote']));

        $salesCountBefore = Database::connect()->table('sales')->countAllResults();

        $response = $this->post('/sales/complete');

        $salesCountAfter = Database::connect()->table('sales')->countAllResults();
        $this->assertSame($salesCountBefore + 1, $salesCountAfter);
        $response->assertDontSee(lang('Sales.amount_due_not_covered'));
    }

    public function testPostCompleteAllowsZeroPaymentInvoiceCompletion(): void
    {
        $cashierId = $this->createCashierEmployee();
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->loginAs($cashierId);
        $this->seedCartLine(1, '100.00', $itemId);
        $this->withSession(array_merge($this->session, ['sale_id' => NEW_ENTRY, 'sales_mode' => 'sale_invoice']));

        $salesCountBefore = Database::connect()->table('sales')->countAllResults();

        $response = $this->post('/sales/complete');

        $salesCountAfter = Database::connect()->table('sales')->countAllResults();
        $this->assertSame($salesCountBefore + 1, $salesCountAfter);
        $response->assertDontSee(lang('Sales.amount_due_not_covered'));
    }

    public function testRegisterEscapesMaliciousTaxName(): void
    {
        $cashierId = $this->createCashierEmployee();
        $itemId = $this->createTestItem();

        Database::connect()->table('items_taxes')->insert([
            'item_id' => $itemId,
            'name'    => '<svg onload=alert(1)>',
            'percent' => 5,
        ]);

        $this->loginAs($cashierId);
        $this->seedCartLine(1, '5.00', $itemId);

        $response = $this->get('/sales');

        $response->assertStatus(200);
        $body = $response->getBody();
        $this->assertStringNotContainsString('<svg onload', $body);
        $this->assertStringContainsString('&lt;svg', $body);
    }

    public function testPostUnsuspendRejectsNonSuspendedSaleWithoutClearingActiveCart(): void
    {
        $employeeId = $this->createReportsSalesEmployee();
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $notSuspendedSaleId = $this->createSale($employeeId);
        $this->loginAs($employeeId);
        $this->seedCartLine(1, '1.00', $itemId);
        $this->withSession(array_merge($this->session, ['sale_id' => NEW_ENTRY]));

        $this->post('/sales/unsuspend', [
            'suspended_sale_id' => (string) $notSuspendedSaleId,
        ]);

        $cart = Services::session()->get('sales_cart');
        $this->assertNotEmpty($cart);
        $this->assertArrayHasKey(1, $cart);
        $this->assertSame($itemId, $cart[1]['item_id']);
        $this->assertSame(NEW_ENTRY, Services::session()->get('sale_id'));
    }

    public function testPostUnsuspendReplacesCartForValidSuspendedSale(): void
    {
        $employeeId = $this->createReportsSalesEmployee();
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $suspendedSaleId = $this->createSuspendedSale($employeeId);
        $this->loginAs($employeeId);
        $this->seedCartLine(1, '1.00', $itemId);

        $this->post('/sales/unsuspend', [
            'suspended_sale_id' => (string) $suspendedSaleId,
        ]);

        $this->assertSame($suspendedSaleId, Services::session()->get('sale_id'));
        $cart = Services::session()->get('sales_cart');
        $this->assertNotEmpty($cart);
        $this->assertNotSame($itemId, array_values($cart)[0]['item_id']);
    }
    public function testPostApplyBillDiscount_AppliesPercentage(): void
    {
        $employeeId = $this->createCashierEmployee();
        $this->loginAs($employeeId);
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->seedCartLine(1, '5.00', $itemId);

        $response = $this->post('/sales/applyBillDiscount', [
            'bill_discount_value' => '20',
            'bill_discount_type' => 'percent',
        ]);

        $response->assertStatus(200);
        $cart = Services::session()->get('sales_cart');
        $this->assertEqualsWithDelta(1.0, (float) $cart[1]['bill_discount'], 0.00001);
    }

    public function testPostApplyBillDiscount_RejectsExcessAmount(): void
    {
        $employeeId = $this->createCashierEmployee();
        $this->loginAs($employeeId);
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->seedCartLine(1, '5.00', $itemId);

        $response = $this->post('/sales/applyBillDiscount', [
            'bill_discount_value' => '6',
            'bill_discount_type' => 'fixed',
        ]);

        $response->assertStatus(200);
        $response->assertSee(lang('Sales.bill_discount_invalid'));
        $cart = Services::session()->get('sales_cart');
        $this->assertEmpty($cart[1]['bill_discount'] ?? null);
    }

    public function testGetReceipt_HidesCashAndChangeOnlyWhenConfigured(): void
    {
        $config = config(OSPOS::class)->settings;
        $data = [
            'config' => $config,
            'transaction_time' => '2026-12-04',
            'sale_id' => 'POS 1',
            'employee' => 'Test',
            'cart' => [],
            'discount' => 0,
            'bill_discount' => 0,
            'subtotal' => 10,
            'taxes' => [],
            'total' => 10,
            'payments' => [
                ['payment_type' => lang('Sales.cash'), 'payment_amount' => 7],
                ['payment_type' => lang('Sales.credit'), 'payment_amount' => 5],
            ],
            'amount_change' => 2,
            'barcode' => '',
        ];
        foreach (['receipt_default', 'receipt_short', 'receipt_email'] as $template) {
            $data['config']['hide_cash_change'] = false;
            $visible = view('sales/' . $template, $data);
            $this->assertStringContainsString(lang('Sales.cash'), $visible);
            $this->assertStringContainsString(lang('Sales.change_due'), $visible);

            $data['config']['hide_cash_change'] = true;
            $hidden = view('sales/' . $template, $data);
            $this->assertStringNotContainsString(lang('Sales.cash'), $hidden);
            $this->assertStringNotContainsString(lang('Sales.change_due'), $hidden);
            $this->assertStringContainsString(lang('Sales.credit'), $hidden);

            $data['amount_change'] = -2;
            $due = view('sales/' . $template, $data);
            $this->assertStringContainsString(lang('Sales.amount_due'), $due);
            $data['amount_change'] = 2;
        }
    }

    public function testPostComplete_SavesAndPrintsBillDiscount(): void
    {
        $employeeId = $this->createReportsSalesEmployee();
        $this->loginAs($employeeId);
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->seedCartLine(1, '5.00', $itemId);
        $cart = $this->session['sales_cart'];
        $cart[1]['bill_discount'] = '1.00';
        $cart[1]['name'] = 'Receipt sale name';
        $this->withSession(array_merge($this->session, [
            'sale_id' => NEW_ENTRY,
            'sales_cart' => $cart,
            'sales_payments' => [lang('Sales.cash') => [
                'payment_type' => lang('Sales.cash'),
                'payment_amount' => '4.00',
                'cash_refund' => 0,
                'cash_adjustment' => 0,
                'reference_code' => null,
            ]],
        ]));

        $response = $this->post('/sales/complete');

        $response->assertStatus(200);
        $response->assertSee(lang('Sales.discount'));
        $response->assertDontSee(lang('Sales.bill_discount'));
        $saved = Database::connect()->table('sales_items')->where('item_id', $itemId)->get()->getRow();
        $this->assertNotNull($saved);
        $this->assertEqualsWithDelta(1.0, (float) $saved->bill_discount, 0.00001);
        $this->assertEqualsWithDelta(4.0, (float) model(\App\Models\Sale::class)->get_info((int) $saved->sale_id)->getRowArray()['amount_due'], 0.00001);
        $response->assertSee('Receipt sale name');
        $receiptDocument = new DOMDocument();
        @$receiptDocument->loadHTML($response->getBody());
        $receiptXpath = new DOMXPath($receiptDocument);
        $subtotalRow = $receiptXpath->query('//table[@id="receipt_items"]//tr[td[contains(normalize-space(.), "Subtotal")]]')->item(0);
        $this->assertNotNull($subtotalRow);
        $this->assertSame(to_currency('5.00'), trim($receiptXpath->query('./td[last()]', $subtotalRow)->item(0)->textContent));


        $db = Database::connect();
        foreach (['sales_items_taxes_temp', 'sales_payments_temp', 'sales_items_temp'] as $table) {
            $db->query('DROP TEMPORARY TABLE IF EXISTS ' . $db->prefixTable($table));
        }
        $this->withSession(['person_id' => $employeeId, 'menu_group' => 'home']);
        $reprint = $this->get('/sales/receipt/' . $saved->sale_id);
        $reprint->assertStatus(200);
        $reprint->assertSee(lang('Sales.discount'));
        $reprint->assertDontSee(lang('Sales.bill_discount'));
        $reprint->assertSee('Receipt sale name');
    }

    public function testPostComplete_CombinesItemAndBillDiscountOnReceipt(): void
    {
        $config = config(OSPOS::class);
        $previous = $config->settings['receipt_show_total_discount'];
        $previousTaxes = $config->settings['receipt_show_taxes'];
        try {
            $config->settings['receipt_show_total_discount'] = '1';
            $config->settings['receipt_show_taxes'] = '0';
            $employeeId = $this->createCashierEmployee();
            $this->loginAs($employeeId);
            $itemId = $this->createTestItem(HAS_NO_STOCK);
            $this->seedCartLine(1, '5.00', $itemId);
            $cart = $this->session['sales_cart'];
            $cart[1]['discount'] = '10';
            $cart[1]['discount_type'] = PERCENT;
            $cart[1]['discounted_total'] = '4.50';
            $cart[1]['bill_discount'] = '0.50';
            $this->withSession(array_merge($this->session, [
                'sale_id' => NEW_ENTRY, 'sales_cart' => $cart,
                'sales_payments' => [lang('Sales.cash') => [
                    'payment_type' => lang('Sales.cash'), 'payment_amount' => '4.00',
                    'cash_refund' => 0, 'cash_adjustment' => 0, 'reference_code' => null,
                ]],
            ]));
            $response = $this->post('/sales/complete');
            $response->assertStatus(200);
            $document = new DOMDocument();
            @$document->loadHTML($response->getBody());
            $xpath = new DOMXPath($document);
            $rows = $xpath->query('//table[@id="receipt_items"]//tr[td[contains(@class,"total-value") and contains(normalize-space(.), "Discount:")]]');
            $this->assertSame(1, $rows->length);
            $this->assertSame(to_currency('-1.00'), trim($xpath->query('./td[last()]', $rows->item(0))->item(0)->textContent));
            $this->assertStringNotContainsString(lang('Sales.bill_discount'), $response->getBody());
        } finally {
            $config->settings['receipt_show_total_discount'] = $previous;
            $config->settings['receipt_show_taxes'] = $previousTaxes;
        }
    }

    public function testPostComplete_ChargesTaxAfterBillDiscount(): void
    {
        $employeeId = $this->createCashierEmployee();
        $this->loginAs($employeeId);
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        Database::connect()->table('items_taxes')->insert(['item_id' => $itemId, 'name' => 'VAT', 'percent' => 10]);
        $this->seedCartLine(1, '10.00', $itemId);
        $cart = $this->session['sales_cart'];
        $cart[1]['bill_discount'] = '1.00';
        $this->withSession(array_merge($this->session, [
            'sale_id' => NEW_ENTRY,
            'sales_cart' => $cart,
            'sales_payments' => [lang('Sales.cash') => [
                'payment_type' => lang('Sales.cash'), 'payment_amount' => '9.90',
                'cash_refund' => 0, 'cash_adjustment' => 0, 'reference_code' => null,
            ]],
        ]));

        $response = $this->post('/sales/complete');

        $response->assertStatus(200);
        $response->assertSee(lang('Sales.discount'));
        $response->assertDontSee(lang('Sales.bill_discount'));
        $saved = Database::connect()->table('sales_items')->where('item_id', $itemId)->get()->getRow();
        $this->assertNotNull($saved);
        $tax = Database::connect()->table('sales_items_taxes')->where('sale_id', $saved->sale_id)->get()->getRow();
        $this->assertNotNull($tax);
        $this->assertEqualsWithDelta(0.90, (float) $tax->item_tax_amount, 0.00001);
        // Feature tests share one connection; production requests get fresh temporary tables.
        $db = Database::connect();
        foreach (['sales_items_taxes_temp', 'sales_payments_temp', 'sales_items_temp'] as $table) {
            $db->query('DROP TEMPORARY TABLE IF EXISTS ' . $db->prefixTable($table));
        }
        $this->assertEqualsWithDelta(9.90, (float) model(\App\Models\Sale::class)->get_info((int) $saved->sale_id)->getRowArray()['amount_due'], 0.00001);
    }

    public function testPostEditItem_ChangesSaleNameWithoutRenamingInventory(): void
    {
        $employeeId = $this->createCashierEmployee();
        $this->loginAs($employeeId);
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->seedCartLine(1, '5.00', $itemId);

        $response = $this->post('/sales/editItem/1', [
            'name' => 'Custom sale name', 'description' => 'Test Item', 'serialnumber' => '',
            'price' => '5.00', 'quantity' => '1', 'discount' => '0', 'discount_type' => '0', 'location' => '1',
        ]);

        $response->assertStatus(200);
        $cart = Services::session()->get('sales_cart');
        $this->assertSame('Custom sale name', $cart[1]['name']);
        $item = Database::connect()->table('items')->where('item_id', $itemId)->get()->getRow();
        $this->assertSame('Test Item', $item->name);
    }

    public function testGetIndex_OrdersItemDetailFieldsWithinEachLine(): void
    {
        $config = config(OSPOS::class);
        $previous = $config->settings['receipt_show_description'];
        $config->settings['receipt_show_description'] = '1';
        try {
            $this->loginAs($this->createCashierWithChangePriceGrant());
            $itemId = $this->createTestItem(HAS_NO_STOCK);
            $this->seedCartLine(1, '5.00', $itemId);
            $cart = $this->session['sales_cart'];
            $cart[1]['allow_alt_description'] = true;
            $cart[1]['is_serialized'] = true;
            $cart[2] = $cart[1];
            $cart[2]['line'] = 2;
            $this->withSession(array_merge($this->session, ['sales_cart' => $cart]));

            $response = $this->get('/sales');
            $response->assertStatus(200);
            $document = new DOMDocument();
            @$document->loadHTML($response->getBody());
            $xpath = new DOMXPath($document);
            $discount = $xpath->query('//input[@form="cart_2" and @name="discount"]')->item(0);
            $description = $xpath->query('//input[@form="cart_2" and @name="description"]')->item(0);
            $serial = $xpath->query('//input[@form="cart_2" and @name="serialnumber"]')->item(0);
            $nextName = $xpath->query('//input[@form="cart_1" and @name="name"]')->item(0);
            $this->assertNotNull($discount);
            $this->assertNotNull($description);
            $this->assertNotNull($serial);
            $this->assertNotNull($nextName);
            $this->assertLessThan((int) $description->getAttribute('tabindex'), (int) $discount->getAttribute('tabindex'));
            $this->assertLessThan((int) $serial->getAttribute('tabindex'), (int) $description->getAttribute('tabindex'));
            $this->assertLessThan((int) $nextName->getAttribute('tabindex'), (int) $serial->getAttribute('tabindex'));
        } finally {
            $config->settings['receipt_show_description'] = $previous;
        }
    }

    public function testGetIndex_UsesPlaceholderForItemSearchHint(): void
    {
        $this->loginAs($this->createCashierEmployee());

        $response = $this->get('/sales');
        $response->assertStatus(200);
        $document = new DOMDocument();
        @$document->loadHTML($response->getBody());
        $input = (new DOMXPath($document))->query('//input[@id="item"]')->item(0);

        $this->assertNotNull($input);
        $this->assertSame(lang('Sales.start_typing_item_name'), $input->getAttribute('placeholder'));
        $this->assertSame('', $input->getAttribute('value'));
    }

    public function testPostEditItem_ReturnsAjaxFragmentForValidEdit(): void
    {
        $this->loginAs($this->createCashierWithChangePriceGrant());
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->seedCartLine(1, '5.00', $itemId);

        $response = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->post('/sales/editItem/1', [
            'name' => 'Custom name', 'description' => 'Test Item', 'serialnumber' => '',
            'price' => '8.00', 'quantity' => '1', 'discount' => '1', 'discount_type' => '1',
            'location' => '1', 'register_fragment' => '1',
        ]);

        $response->assertStatus(200);
        $data = json_decode($response->getJSON(), true);
        $this->assertNull($data['error']);
        $this->assertStringContainsString('id="sales-register"', $data['register']);
        $line = Services::session()->get('sales_cart')[1];
        $this->assertSame('Custom name', $line['name']);
        $this->assertEqualsWithDelta(8, (float) $line['price'], 0.001);
        $this->assertSame(1, (int) $line['discount_type']);
    }

    public function testPostEditItem_ReturnsAjaxValidationErrorWithoutChangingCart(): void
    {
        $this->loginAs($this->createCashierEmployee());
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->seedCartLine(1, '5.00', $itemId);

        $response = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->post('/sales/editItem/1', [
            'name' => '', 'description' => 'Test Item', 'serialnumber' => '',
            'price' => '5.00', 'quantity' => '1', 'discount' => '0', 'discount_type' => '0',
            'location' => '1', 'register_fragment' => '1',
        ]);

        $response->assertStatus(200);
        $data = json_decode($response->getJSON(), true);
        $this->assertNotEmpty($data['error']);
        $this->assertStringContainsString('alert-danger', $data['register']);
        $this->assertSame('Test Item', Services::session()->get('sales_cart')[1]['name']);
    }

    public function testPostComplete_HandlesIncludedTaxAfterBillDiscount(): void
    {
        $config = config(OSPOS::class);
        $prior = $config->settings['tax_included'];
        $config->settings['tax_included'] = '1';
        try {
            $employeeId = $this->createCashierEmployee();
            $this->loginAs($employeeId);
            $itemId = $this->createTestItem(HAS_NO_STOCK);
            Database::connect()->table('items_taxes')->insert(['item_id' => $itemId, 'name' => 'VAT', 'percent' => 10]);
            $this->seedCartLine(1, '11.00', $itemId);
            $cart = $this->session['sales_cart'];
            $cart[1]['bill_discount'] = '1.10';
            $this->withSession(array_merge($this->session, [
                'sale_id' => NEW_ENTRY,
                'sales_cart' => $cart,
                'sales_payments' => [lang('Sales.cash') => [
                    'payment_type' => lang('Sales.cash'), 'payment_amount' => '9.90',
                    'cash_refund' => 0, 'cash_adjustment' => 0, 'reference_code' => null,
                ]],
            ]));

            $response = $this->post('/sales/complete');

            $response->assertStatus(200);
            $response->assertSee(lang('Sales.discount'));
        $response->assertDontSee(lang('Sales.bill_discount'));
            $saved = Database::connect()->table('sales_items')->where('item_id', $itemId)->get()->getRow();
            $this->assertNotNull($saved);
            $tax = Database::connect()->table('sales_items_taxes')->where('sale_id', $saved->sale_id)->get()->getRow();
            $this->assertNotNull($tax);
            $this->assertEqualsWithDelta(0.90, (float) $tax->item_tax_amount, 0.0001);
        } finally {
            $config->settings['tax_included'] = $prior;
        }
    }

    public function testPostApplyBillDiscount_AppliesFixedAmount(): void
    {
        $employeeId = $this->createCashierEmployee();
        $this->loginAs($employeeId);
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->seedCartLine(1, '5.00', $itemId);

        $response = $this->post('/sales/applyBillDiscount', [
            'bill_discount_value' => '1.25', 'bill_discount_type' => 'fixed',
        ]);

        $response->assertStatus(200);
        $cart = Services::session()->get('sales_cart');
        $this->assertEqualsWithDelta(1.25, (float) $cart[1]['bill_discount'], 0.00001);
    }

    public function testPostComplete_HandlesMultipleTaxRatesAndSplitPayment(): void
    {
        $employeeId = $this->createCashierEmployee();
        $this->loginAs($employeeId);
        $firstItem = $this->createTestItem(HAS_NO_STOCK);
        $secondItem = $this->createTestItem(HAS_NO_STOCK);
        $db = Database::connect();
        $db->table('items_taxes')->insert(['item_id' => $firstItem, 'name' => 'VAT5', 'percent' => 5]);
        $db->table('items_taxes')->insert(['item_id' => $secondItem, 'name' => 'VAT10', 'percent' => 10]);
        $this->seedCartLine(1, '10.00', $firstItem);
        $cart = $this->session['sales_cart'];
        $cart[2] = $cart[1];
        $cart[2]['line'] = 2;
        $cart[2]['item_id'] = $secondItem;
        $this->withSession(array_merge($this->session, ['sale_id' => NEW_ENTRY, 'sales_cart' => $cart]));

        $apply = $this->post('/sales/applyBillDiscount', ['bill_discount_value' => '10', 'bill_discount_type' => 'percent']);
        $apply->assertStatus(200);
        $cart = Services::session()->get('sales_cart');
        $this->assertEqualsWithDelta(1, (float) $cart[1]['bill_discount'], 0.0001);
        $this->assertEqualsWithDelta(1, (float) $cart[2]['bill_discount'], 0.0001);
        $this->withSession(array_merge($this->session, [
            'sale_id' => NEW_ENTRY,
            'sales_cart' => $cart,
            'sales_payments' => [
                lang('Sales.cash') => ['payment_type' => lang('Sales.cash'), 'payment_amount' => '10', 'cash_refund' => 0, 'cash_adjustment' => 0, 'reference_code' => null],
                lang('Sales.debit') => ['payment_type' => lang('Sales.debit'), 'payment_amount' => '9.35', 'cash_refund' => 0, 'cash_adjustment' => 0, 'reference_code' => null],
            ],
        ]));

        $response = $this->post('/sales/complete');

        $response->assertStatus(200);
        $response->assertSee(lang('Sales.discount'));
        $response->assertDontSee(lang('Sales.bill_discount'));
        $line = $db->table('sales_items')->where('item_id', $firstItem)->get()->getRow();
        $this->assertNotNull($line);
        $taxes = $db->table('sales_items_taxes')->selectSum('item_tax_amount')->where('sale_id', $line->sale_id)->get()->getRow();
        $this->assertEqualsWithDelta(1.35, (float) $taxes->item_tax_amount, 0.0001);
        $payments = $db->table('sales_payments')->selectSum('payment_amount')->where('sale_id', $line->sale_id)->get()->getRow();
        $this->assertEqualsWithDelta(19.35, (float) $payments->payment_amount, 0.0001);
    }

    public function testPostItemEditor_PreviewsWithoutChangingCart(): void
    {
        $employeeId = $this->createCashierEmployee();
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->loginAs($employeeId);
        $this->seedCartLine(1, '5.00', $itemId);
        $before = $this->session['sales_cart'];
        $response = $this->post('/sales/itemEditor', ['item' => (string) $itemId]);
        $response->assertStatus(200);
        $this->assertSame('Test Item', json_decode($response->getJSON(), true)['name']);
        $this->assertSame($before, Services::session()->get('sales_cart'));
    }

    public function testPostAdd_AcceptsEditedNameQuantityAndDiscount(): void
    {
        $config = config(OSPOS::class);
        $previous = $config->settings['sale_item_editor'] ?? null;
        $config->settings['sale_item_editor'] = '1';
        try {
            $employeeId = $this->createCashierEmployee();
            $itemId = $this->createTestItem(HAS_NO_STOCK);
            $this->loginAs($employeeId);
            $response = $this->post('/sales/add', ['item' => (string) $itemId, 'editor_confirmed' => '1', 'editor_name' => 'Sale name', 'editor_price' => '5.00', 'editor_quantity' => '2', 'editor_discount' => '10', 'editor_discount_type' => '0']);
            $response->assertStatus(200);
            $cart = array_values(Services::session()->get('sales_cart'));
            $this->assertCount(1, $cart);
            $this->assertSame('Sale name', $cart[0]['name']);
            $this->assertEquals(2, $cart[0]['quantity']);
            $this->assertEquals(10, $cart[0]['discount']);
            $this->assertSame('Test Item', Database::connect()->table('items')->where('item_id', $itemId)->get()->getRow()->name);
        } finally {
            if ($previous === null) unset($config->settings['sale_item_editor']); else $config->settings['sale_item_editor'] = $previous;
        }
    }

    public function testPostAdd_RejectsUnauthorizedEditorPriceWithoutChangingCart(): void
    {
        $config = config(OSPOS::class);
        $previous = $config->settings['sale_item_editor'] ?? null;
        $config->settings['sale_item_editor'] = '1';
        try {
            $employeeId = $this->createCashierEmployee();
            $itemId = $this->createTestItem(HAS_NO_STOCK);
            $this->loginAs($employeeId);
            $this->seedCartLine(1, '5.00', $itemId);
            $before = $this->session['sales_cart'];
            $response = $this->post('/sales/add', ['item' => (string) $itemId, 'editor_confirmed' => '1', 'editor_name' => 'Test Item', 'editor_price' => '1.00', 'editor_quantity' => '1', 'editor_discount' => '0', 'editor_discount_type' => '0']);
            $response->assertStatus(200);
            $this->assertSame($before, Services::session()->get('sales_cart'));
        } finally {
            if ($previous === null) unset($config->settings['sale_item_editor']); else $config->settings['sale_item_editor'] = $previous;
        }
    }

    public function testPostAdd_RejectsExcessiveEditorDiscount(): void
    {
        $config = config(OSPOS::class);
        $previous = $config->settings['sale_item_editor'] ?? null;
        $config->settings['sale_item_editor'] = '1';
        try {
            $employeeId = $this->createCashierEmployee();
            $itemId = $this->createTestItem(HAS_NO_STOCK);
            $this->loginAs($employeeId);
            $response = $this->post('/sales/add', ['item' => (string) $itemId, 'editor_confirmed' => '1', 'editor_name' => 'Test Item', 'editor_price' => '5.00', 'editor_quantity' => '1', 'editor_discount' => '101', 'editor_discount_type' => '0']);
            $response->assertStatus(200);
            $this->assertEmpty(Services::session()->get('sales_cart'));
        } finally {
            if ($previous === null) unset($config->settings['sale_item_editor']); else $config->settings['sale_item_editor'] = $previous;
        }
    }

    public function testPostAdd_IgnoresEditorFieldsWhenDisabled(): void
    {
        $config = config(OSPOS::class);
        $previous = $config->settings['sale_item_editor'] ?? null;
        $config->settings['sale_item_editor'] = '0';
        try {
            $employeeId = $this->createCashierEmployee();
            $itemId = $this->createTestItem(HAS_NO_STOCK);
            $this->loginAs($employeeId);
            $response = $this->post('/sales/add', ['item' => (string) $itemId, 'editor_confirmed' => '1', 'editor_name' => 'Ignored', 'editor_price' => '1', 'editor_quantity' => '3', 'editor_discount' => '90', 'editor_discount_type' => '0']);
            $response->assertStatus(200);
            $cart = array_values(Services::session()->get('sales_cart'));
            $this->assertSame('Test Item', $cart[0]['name']);
            $this->assertEquals(1, $cart[0]['quantity']);
            $this->assertEquals(5, $cart[0]['price']);
        } finally {
            if ($previous === null) unset($config->settings['sale_item_editor']); else $config->settings['sale_item_editor'] = $previous;
        }
    }

    public function testPostAdd_ClearsBillDiscountWhenAddingEditedLine(): void
    {
        $config = config(OSPOS::class);
        $previous = $config->settings['sale_item_editor'] ?? null;
        $config->settings['sale_item_editor'] = '1';
        try {
            $employeeId = $this->createCashierEmployee();
            $itemId = $this->createTestItem(HAS_NO_STOCK);
            $this->loginAs($employeeId);
            $this->seedCartLine(1, '5.00', $itemId);
            $this->session['sales_cart'][1]['bill_discount'] = '0.50';
            $this->withSession(array_merge($this->session, ['sales_bill_discount' => ['type' => 'fixed', 'value' => '0.50']]));
            $response = $this->post('/sales/add', ['item' => (string) $itemId, 'editor_confirmed' => '1', 'editor_name' => 'Different name', 'editor_price' => '5.00', 'editor_quantity' => '1', 'editor_discount' => '0', 'editor_discount_type' => '0']);
            $response->assertStatus(200);
            $cart = array_values(Services::session()->get('sales_cart'));
            $this->assertCount(2, $cart);
            $this->assertEquals(0, $cart[0]['bill_discount']);
            $this->assertEmpty(Services::session()->get('sales_bill_discount'));
        } finally {
            if ($previous === null) unset($config->settings['sale_item_editor']); else $config->settings['sale_item_editor'] = $previous;
        }
    }

    public function testPostAdd_RestoresDiscountAndNameForReturn(): void
    {
        $employeeId = $this->createCashierEmployee();
        $saleId = $this->createSale($employeeId);
        Database::connect()->table('sales_items')->where('sale_id', $saleId)->update([
            'sale_item_name' => 'Original receipt name',
            'bill_discount' => '0.25',
        ]);
        $this->loginAs($employeeId);
        $this->withSession(array_merge($this->session, ['sales_mode' => 'return', 'sale_id' => NEW_ENTRY]));

        $response = $this->post('/sales/add', ['item' => 'POS ' . $saleId]);

        $response->assertStatus(200);
        $cart = array_values(Services::session()->get('sales_cart'));
        $this->assertCount(1, $cart);
        $this->assertSame('Original receipt name', $cart[0]['name']);
        $this->assertEqualsWithDelta(-1, (float) $cart[0]['quantity'], 0.0001);
        $this->assertEqualsWithDelta(-0.25, (float) $cart[0]['bill_discount'], 0.0001);
    }

    public function testPostUnsuspend_RestoresBillDiscountSettings(): void
    {
        $employeeId = $this->createReportsSalesEmployee();
        $this->loginAs($employeeId);
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->seedCartLine(1, '5.00', $itemId);
        $this->withSession(array_merge($this->session, ['sale_id' => NEW_ENTRY]));
        $apply = $this->post('/sales/applyBillDiscount', ['bill_discount_value' => '10', 'bill_discount_type' => 'percent']);
        $apply->assertStatus(200);
        $cart = Services::session()->get('sales_cart');
        $settings = Services::session()->get('sales_bill_discount');
        $this->withSession(array_merge($this->session, [
            'sale_id' => NEW_ENTRY, 'sales_cart' => $cart, 'sales_bill_discount' => $settings,
        ]));

        $suspend = $this->post('/sales/suspend');
        $suspend->assertStatus(200);
        $line = Database::connect()->table('sales_items')->where('item_id', $itemId)->get()->getRow();
        $this->assertNotNull($line);
        $this->withSession(['person_id' => $employeeId, 'menu_group' => 'home']);
        $resume = $this->post('/sales/unsuspend', ['suspended_sale_id' => (string) $line->sale_id]);

        $resume->assertStatus(200);
        $restored = array_values(Services::session()->get('sales_cart'));
        $this->assertEqualsWithDelta(0.5, (float) $restored[0]['bill_discount'], 0.0001);
        $restoredSettings = Services::session()->get('sales_bill_discount');
        $this->assertSame('percent', $restoredSettings['type']);
        $this->assertEqualsWithDelta(10, (float) $restoredSettings['value'], 0.0001);
    }

    public function testGetRegister_HidesDescriptionWhenDisabled(): void
    {
        $config = config(OSPOS::class);
        $previous = $config->settings['receipt_show_description'];
        $config->settings['receipt_show_description'] = '0';
        try {
            $employeeId = $this->createCashierEmployee();
            $this->loginAs($employeeId);
            $itemId = $this->createTestItem(HAS_NO_STOCK);
            $this->seedCartLine(1, '5.00', $itemId);
            $cart = $this->session['sales_cart'];
            $cart[1]['description'] = 'Distinct hidden description';
            $this->withSession(array_merge($this->session, ['sales_cart' => $cart]));

            $response = $this->get('/sales');

            $response->assertStatus(200);
            $document = new DOMDocument();
            @$document->loadHTML($response->getBody());
            $xpath = new DOMXPath($document);
            $this->assertSame(0, $xpath->query('//td[contains(normalize-space(.), "Distinct hidden description")]')->length);
            $hidden = $xpath->query('//input[@type="hidden" and @name="description"]')->item(0);
            $this->assertNotNull($hidden);
            $this->assertSame('Distinct hidden description', $hidden->getAttribute('value'));
            $this->assertSame(8, $xpath->query('//tr[contains(@class, "register-item-row")]/td')->length);
            $this->assertSame(1, $xpath->query('//tr[contains(@class, "register-item-row")]/td[1][contains(@class, "register-row-text")]')->length);
            $this->assertSame(1, $xpath->query('//tr[contains(@class, "register-item-row")]/td[2][contains(@class, "register-row-text")]')->length);
            $this->assertSame(1, $xpath->query('//tr[contains(@class, "register-item-spacer")]/td[@colspan="8"]')->length);
        } finally {
            $config->settings['receipt_show_description'] = $previous;
        }
    }

    public function testGetRegister_ShowsDescriptionWhenEnabled(): void
    {
        $config = config(OSPOS::class);
        $previous = $config->settings['receipt_show_description'];
        $config->settings['receipt_show_description'] = '1';
        try {
            $employeeId = $this->createCashierEmployee();
            $this->loginAs($employeeId);
            $itemId = $this->createTestItem(HAS_NO_STOCK);
            $this->seedCartLine(1, '5.00', $itemId);
            $cart = $this->session['sales_cart'];
            $cart[1]['description'] = 'Distinct visible description';
            $this->withSession(array_merge($this->session, ['sales_cart' => $cart]));

            $response = $this->get('/sales');

            $response->assertStatus(200);
            $document = new DOMDocument();
            @$document->loadHTML($response->getBody());
            $xpath = new DOMXPath($document);
            $this->assertGreaterThan(0, $xpath->query('//td[contains(normalize-space(.), "Distinct visible description")]')->length);
            $detailRow = $xpath->query('//tr[contains(@class, "register-item-row")]/following-sibling::tr[1]')->item(0);
            $this->assertNotNull($detailRow);
            $columns = 0;
            foreach ($xpath->query('./td', $detailRow) as $cell) {
                $columns += max(1, (int) $cell->getAttribute('colspan'));
            }
            $this->assertSame(8, $columns);
        } finally {
            $config->settings['receipt_show_description'] = $previous;
        }
    }

    public function testGetRegister_PreservesSerialInputWhenDescriptionDisabled(): void
    {
        $config = config(OSPOS::class);
        $previous = $config->settings['receipt_show_description'];
        $config->settings['receipt_show_description'] = '0';
        try {
            $employeeId = $this->createCashierEmployee();
            $this->loginAs($employeeId);
            $itemId = $this->createTestItem(HAS_NO_STOCK);
            $this->seedCartLine(1, '5.00', $itemId);
            $cart = $this->session['sales_cart'];
            $cart[1]['is_serialized'] = true;
            $cart[1]['serialnumber'] = 'SERIAL-42';
            $this->withSession(array_merge($this->session, ['sales_cart' => $cart]));

            $response = $this->get('/sales');

            $response->assertStatus(200);
            $document = new DOMDocument();
            @$document->loadHTML($response->getBody());
            $xpath = new DOMXPath($document);
            $serial = $xpath->query('//input[@name="serialnumber" and not(@type="hidden")]')->item(0);
            $this->assertNotNull($serial);
            $this->assertSame('SERIAL-42', $serial->getAttribute('value'));
        } finally {
            $config->settings['receipt_show_description'] = $previous;
        }
    }

    public function testPostEditItem_PreservesHiddenDescription(): void
    {
        $config = config(OSPOS::class);
        $previous = $config->settings['receipt_show_description'];
        $config->settings['receipt_show_description'] = '0';
        try {
            $employeeId = $this->createCashierEmployee();
            $this->loginAs($employeeId);
            $itemId = $this->createTestItem(HAS_NO_STOCK);
            $this->seedCartLine(1, '5.00', $itemId);
            $cart = $this->session['sales_cart'];
            $cart[1]['description'] = 'Keep this description';
            $this->withSession(array_merge($this->session, ['sales_cart' => $cart]));

            $response = $this->post('/sales/editItem/1', [
                'name' => 'Updated sale name', 'description' => 'Keep this description', 'serialnumber' => '',
                'price' => '5.00', 'quantity' => '1', 'discount' => '0', 'discount_type' => '0', 'location' => '1',
            ]);

            $response->assertStatus(200);
            $savedCart = Services::session()->get('sales_cart');
            $this->assertSame('Keep this description', $savedCart[1]['description']);
            $this->assertSame('Updated sale name', $savedCart[1]['name']);
        } finally {
            $config->settings['receipt_show_description'] = $previous;
        }
    }

    public function testPostComplete_HidesInvoiceDescriptionWhenDisabled(): void
    {
        $config = config(OSPOS::class);
        $previous = $config->settings['receipt_show_description'];
        $previousInvoice = $config->settings['invoice_type'];
        $config->settings['receipt_show_description'] = '0';
        $config->settings['invoice_type'] = 'invoice';
        try {
            $employeeId = $this->createCashierEmployee();
            $this->loginAs($employeeId);
            $itemId = $this->createTestItem(HAS_NO_STOCK);
            $this->seedCartLine(1, '5.00', $itemId);
            $cart = $this->session['sales_cart'];
            $cart[1]['name'] = 'Invoice item name';
            $cart[1]['description'] = 'Hidden invoice description';
            $cart[1]['allow_alt_description'] = true;
            $this->withSession(array_merge($this->session, [
                'sale_id' => NEW_ENTRY, 'sales_mode' => 'sale_invoice', 'sales_cart' => $cart,
            ]));

            $response = $this->post('/sales/complete');

            $response->assertStatus(200);
            $response->assertSee('Invoice item name');
            $response->assertDontSee('Hidden invoice description');
        } finally {
            $config->settings['receipt_show_description'] = $previous;
            $config->settings['invoice_type'] = $previousInvoice;
        }
    }

    public function testPostComplete_HidesTaxInvoiceDescriptionWhenDisabled(): void
    {
        $config = config(OSPOS::class);
        $previousDescription = $config->settings['receipt_show_description'];
        $previousInvoice = $config->settings['invoice_type'];
        $config->settings['receipt_show_description'] = '0';
        $config->settings['invoice_type'] = 'tax_invoice';
        try {
            $employeeId = $this->createCashierEmployee();
            $this->loginAs($employeeId);
            $itemId = $this->createTestItem(HAS_NO_STOCK);
            $this->seedCartLine(1, '5.00', $itemId);
            $cart = $this->session['sales_cart'];
            $cart[1]['name'] = 'Tax invoice item';
            $cart[1]['description'] = 'Hidden tax invoice description';
            $cart[1]['allow_alt_description'] = true;
            $this->withSession(array_merge($this->session, [
                'sale_id' => NEW_ENTRY, 'sales_mode' => 'sale_invoice', 'sales_cart' => $cart,
            ]));

            $response = $this->post('/sales/complete');

            $response->assertStatus(200);
            $response->assertSee('Tax invoice item');
            $response->assertDontSee('Hidden tax invoice description');
        } finally {
            $config->settings['receipt_show_description'] = $previousDescription;
            $config->settings['invoice_type'] = $previousInvoice;
        }
    }

    public function testPostComplete_PreservesWorkOrderSerialWhenDescriptionDisabled(): void
    {
        $config = config(OSPOS::class);
        $previous = $config->settings['receipt_show_description'];
        $config->settings['receipt_show_description'] = '0';
        try {
            $employeeId = $this->createCashierEmployee();
            $this->loginAs($employeeId);
            $itemId = $this->createTestItem(HAS_NO_STOCK);
            $this->seedCartLine(1, '5.00', $itemId);
            $cart = $this->session['sales_cart'];
            $cart[1]['description'] = 'Hidden work order description';
            $cart[1]['is_serialized'] = true;
            $cart[1]['serialnumber'] = 'WORK-SERIAL-42';
            $this->withSession(array_merge($this->session, [
                'sale_id' => NEW_ENTRY, 'sales_mode' => 'sale_work_order', 'sales_cart' => $cart,
                'sales_payments' => [lang('Sales.cash') => [
                    'payment_type' => lang('Sales.cash'), 'payment_amount' => '5.00',
                    'cash_refund' => 0, 'cash_adjustment' => 0, 'reference_code' => null,
                ]],
            ]));

            $response = $this->post('/sales/complete');

            $response->assertStatus(200);
            $response->assertSee('WORK-SERIAL-42');
            $response->assertDontSee('Hidden work order description');
        } finally {
            $config->settings['receipt_show_description'] = $previous;
        }
    }

    public function testGetRegister_ShowsSubtotalBeforeBillDiscount(): void
    {
        $employeeId = $this->createCashierEmployee();
        $this->loginAs($employeeId);
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->seedCartLine(1, '5.00', $itemId);
        $cart = $this->session['sales_cart'];
        $cart[1]['bill_discount'] = '1.00';
        $this->withSession(array_merge($this->session, ['sales_cart' => $cart]));

        $response = $this->get('/sales');
        $response->assertStatus(200);
        $document = new DOMDocument();
        @$document->loadHTML($response->getBody());
        $xpath = new DOMXPath($document);
        $rows = $xpath->query('//table[@id="sale_totals"]/tr');
        $this->assertSame(to_currency('5.00'), trim($xpath->query('./th[2]', $rows->item(1))->item(0)->textContent));
        $this->assertSame('-' . to_currency('1.00'), trim($xpath->query('./th[2]', $rows->item(2))->item(0)->textContent));
        $this->assertSame(to_currency('4.00'), trim($xpath->query('./th[2]', $rows->item(3))->item(0)->textContent));
    }

    public function testGetRegister_ShowsStockAndDescriptionInSeparateDetailColumns(): void
    {
        $config = config(OSPOS::class);
        $previous = $config->settings['receipt_show_description'];
        $config->settings['receipt_show_description'] = '1';
        try {
            $employeeId = $this->createCashierEmployee();
            $this->loginAs($employeeId);
            $itemId = $this->createTestItem(HAS_STOCK);
            $this->seedCartLine(1, '5.00', $itemId);
            $cart = $this->session['sales_cart'];
            $cart[1]['description'] = 'Description for this item';
            $cart[1]['stock_type'] = '0';
            $cart[1]['in_stock'] = '14';
            $cart[1]['stock_name'] = 'stock';
            $this->withSession(array_merge($this->session, ['sales_cart' => $cart]));
            $response = $this->get('/sales');
            $response->assertStatus(200);
            $document = new DOMDocument();
            @$document->loadHTML($response->getBody());
            $xpath = new DOMXPath($document);
            $this->assertSame(1, $xpath->query('//tr[contains(@class,"register-item-details")]/td[3][contains(.,"Description for this item")]')->length);
            $this->assertSame(1, $xpath->query('//tr[contains(@class,"register-item-details")]/td[4][contains(.,"14 in stock")]')->length);
        } finally {
            $config->settings['receipt_show_description'] = $previous;
        }
    }

    public function testReports_UseBillDiscountAndSaleSpecificNames(): void
    {
        $employeeId = $this->createReportsSalesEmployee();
        $db = Database::connect();
        $saleId = $this->createSale($employeeId);
        $line = $db->table('sales_items')->where('sale_id', $saleId)->get()->getRowArray();
        $db->table('sales')->where('sale_id', $saleId)->update([
            'sale_time' => '2035-04-03 00:00:00', 'bill_discount_type' => 'percent', 'bill_discount_value' => '10.0000',
        ]);
        $db->table('sales_items')->where('sale_id', $saleId)->update([
            'item_unit_price' => '100', 'bill_discount' => '10', 'sale_item_name' => 'First sale name',
        ]);
        $line['line'] = 2;
        $line['item_unit_price'] = '50';
        $line['bill_discount'] = '5';
        $line['sale_item_name'] = 'Second sale name';
        $db->table('sales_items')->insert($line);
        $inputs = ['start_date' => '2035-04-03', 'end_date' => '2035-04-03', 'location_id' => 'all', 'sale_type' => 'sales', 'definition_ids' => [], 'discount_type' => PERCENT];
        foreach (['sales_items_taxes_temp', 'sales_payments_temp', 'sales_items_temp', 'sales_report_payments_temp', 'sumpay_taxes_temp', 'sumpay_items_temp', 'sumpay_payments_temp'] as $table) {
            $db->query('DROP TEMPORARY TABLE IF EXISTS ' . $db->prefixTable($table));
        }
        try {
            $summary = model(\App\Models\Reports\Summary_sales::class)->getSummaryData($inputs);
        } catch (\Throwable $e) {
            throw new \RuntimeException((string) $db->getLastQuery(), 0, $e);
        }
        $this->assertEqualsWithDelta(135, (float) $summary['total'], 0.001, (string) $db->getLastQuery());
        $this->assertEqualsWithDelta(133, (float) $summary['profit'], 0.001);
        $details = model(\App\Models\Reports\Detailed_sales::class);
        $details->create($inputs);
        $data = $details->getData($inputs);
        $this->assertCount(2, $data['details'][0]);
        $this->assertEqualsCanonicalizing(['First sale name', 'Second sale name'], array_column($data['details'][0], 'name'));
        $this->assertEqualsWithDelta(135, (float) $data['summary'][0]['total'], 0.001);
        $discounts = model(\App\Models\Reports\Summary_discounts::class)->getData($inputs);
        $bill = array_values(array_filter($discounts, static fn ($row) => str_contains($row['discount'], lang('Sales.bill_discount'))));
        $this->assertCount(1, $bill);
        $this->assertEqualsWithDelta(15, (float) $bill[0]['total'], 0.001);
        $this->assertSame(1, (int) $bill[0]['count']);
        $payments = model(\App\Models\Reports\Summary_payments::class)->getData($inputs);
        $this->assertEqualsWithDelta(135, (float) $payments[0]['trans_amount'], 0.001);
        $itemReport = model(\App\Models\Reports\Detailed_item_sales::class)->getData($inputs);
        $this->assertCount(2, $itemReport);
        $this->assertEqualsWithDelta(15, array_sum(array_column($itemReport, 'bill_discount')), 0.001);
        $inputs['discount'] = '10';
        $specific = model(\App\Models\Reports\Specific_discount::class)->getData($inputs);
        $this->assertCount(1, $specific['summary']);
        $this->assertEqualsWithDelta(135, (float) $specific['summary'][0]['total'], 0.001);

        foreach ([1 => '9.00', 2 => '4.50'] as $lineNumber => $tax) {
            $db->table('sales_items_taxes')->insert([
                'sale_id' => $saleId, 'item_id' => $line['item_id'], 'line' => $lineNumber,
                'name' => 'VAT', 'percent' => '10', 'tax_type' => 1, 'item_tax_amount' => $tax,
            ]);
        }
        $taxReport = model(\App\Models\Reports\Summary_taxes::class)->getData($inputs);
        $this->assertEqualsWithDelta(135, (float) $taxReport[0]['subtotal'], 0.001);
        $this->assertEqualsWithDelta(13.5, (float) $taxReport[0]['tax'], 0.001);
        $this->assertEqualsWithDelta(148.5, (float) $taxReport[0]['total'], 0.001);
        $config = config(OSPOS::class);
        $previousTaxIncluded = $config->settings['tax_included'];
        $config->settings['tax_included'] = '1';
        try {
            $inclusiveTaxes = (new \App\Models\Reports\Summary_taxes())->getData($inputs);
            $this->assertEqualsWithDelta(121.5, (float) $inclusiveTaxes[0]['subtotal'], 0.001);
            $this->assertEqualsWithDelta(135, (float) $inclusiveTaxes[0]['total'], 0.001);
        } finally {
            $config->settings['tax_included'] = $previousTaxIncluded;
        }

        $db->table('sales')->where('sale_id', $saleId)->update(['sale_type' => SALE_TYPE_RETURN]);
        $db->query('UPDATE ' . $db->prefixTable('sales_items') . ' SET quantity_purchased = -quantity_purchased, bill_discount = -bill_discount WHERE sale_id = ?', [$saleId]);
        $db->query('UPDATE ' . $db->prefixTable('sales_items_taxes') . ' SET item_tax_amount = -item_tax_amount WHERE sale_id = ?', [$saleId]);
        foreach (['sales_items_taxes_temp', 'sales_report_payments_temp'] as $table) {
            $db->query('DROP TEMPORARY TABLE IF EXISTS ' . $db->prefixTable($table));
        }
        $inputs['sale_type'] = 'returns';
        $returnSummary = model(\App\Models\Reports\Summary_sales::class)->getSummaryData($inputs);
        $this->assertEqualsWithDelta(-148.5, (float) $returnSummary['total'], 0.001);
        $returnDiscounts = model(\App\Models\Reports\Summary_discounts::class)->getData($inputs);
        $this->assertEqualsWithDelta(-15, (float) $returnDiscounts[0]['total'], 0.001);
        $db->table('sales')->where('sale_id', $saleId)->update(['bill_discount_type' => null, 'bill_discount_value' => null]);
        $inputs['discount_type'] = FIXED;
        $returnDiscounts = model(\App\Models\Reports\Summary_discounts::class)->getData($inputs);
        $this->assertEqualsWithDelta(-15, (float) $returnDiscounts[0]['total'], 0.001);

    }

    public function testGetRegister_ShowsFixedBillDiscountToggle(): void
    {
        $employeeId = $this->createCashierEmployee();
        $this->loginAs($employeeId);
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->seedCartLine(1, '5.00', $itemId);

        $response = $this->get('/sales');

        $response->assertStatus(200);
        $document = new DOMDocument();
        @$document->loadHTML($response->getBody());
        $xpath = new DOMXPath($document);
        $this->assertSame(1, $xpath->query('//form[@id="bill_discount_form"]//input[@id="bill_discount_toggle" and @type="checkbox" and @checked]')->length);
        $this->assertSame(1, $xpath->query('//form[@id="bill_discount_form"]//input[@name="bill_discount_type" and @value="fixed"]')->length);
        $this->assertSame(0, $xpath->query('//form[@id="bill_discount_form"]//select | //form[@id="bill_discount_form"]//input[@type="submit"] | //form[@id="bill_discount_form"]//button[@type="submit"]')->length);
    }

    public function testGetRegister_RestoresPercentageBillDiscountToggle(): void
    {
        $employeeId = $this->createCashierEmployee();
        $this->loginAs($employeeId);
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->seedCartLine(1, '5.00', $itemId);
        $cart = $this->session['sales_cart'];
        $cart[1]['bill_discount'] = '0.50';
        $this->withSession(array_merge($this->session, [
            'sales_cart' => $cart,
            'sales_bill_discount' => ['type' => 'percent', 'value' => '10.0000'],
        ]));

        $response = $this->get('/sales');

        $response->assertStatus(200);
        $document = new DOMDocument();
        @$document->loadHTML($response->getBody());
        $xpath = new DOMXPath($document);
        $this->assertSame(1, $xpath->query('//form[@id="bill_discount_form"]//input[@id="bill_discount_toggle" and not(@checked)]')->length);
        $this->assertSame(1, $xpath->query('//form[@id="bill_discount_form"]//input[@name="bill_discount_type" and @value="percent"]')->length);
        $input = $xpath->query('//form[@id="bill_discount_form"]//input[@name="bill_discount_value"]')->item(0);
        $this->assertNotNull($input);
        $this->assertEqualsWithDelta(10, (float) $input->getAttribute('value'), 0.0001);
    }

    public function testGetItemSearch_RanksMatchesBeforeApplyingLimit(): void
    {
        $config = config(OSPOS::class);
        $previous = [$config->settings['suggestions_first_column'], $config->settings['suggestions_second_column'], $config->settings['suggestions_third_column']];
        $config->settings['suggestions_first_column'] = 'name';
        $config->settings['suggestions_second_column'] = '';
        $config->settings['suggestions_third_column'] = '';
        try {
            $term = 'rank' . uniqid();
            $db = Database::connect();
            for ($index = 0; $index < 26; ++$index) {
                $id = $this->createTestItem();
                $db->table('items')->where('item_id', $id)->update(['name' => 'A ' . $term . ' ' . $index]);
            }
            $prefixId = $this->createTestItem();
            $barcodeId = $this->createTestItem();
            $db->table('items')->where('item_id', $prefixId)->update(['name' => $term . ' prefix']);
            $db->table('items')->where('item_id', $barcodeId)->update(['name' => 'Hidden barcode match', 'item_number' => $term]);
            $this->loginAs($this->createCashierEmployee());

            $response = $this->get('/sales/itemSearch?term=' . $term);
            $response->assertStatus(200);
            $suggestions = json_decode($response->getJSON(), true);

            $this->assertCount(25, $suggestions);
            $this->assertSame($barcodeId, (int) $suggestions[0]['value']);
            $this->assertSame($prefixId, (int) $suggestions[1]['value']);
        } finally {
            [$config->settings['suggestions_first_column'], $config->settings['suggestions_second_column'], $config->settings['suggestions_third_column']] = $previous;
        }
    }

    public function testGetItemMatches_ReturnsDuplicateBarcodesWithLocationStock(): void
    {
        $first = $this->createTestItem();
        $second = $this->createTestItem();
        $barcode = 'MATCH-' . uniqid();
        $db = Database::connect();
        $db->table('items')->whereIn('item_id', [$first, $second])->update(['item_number' => $barcode]);
        $db->table('item_quantities')->where('item_id', $first)->where('location_id', 1)->delete();
        $db->table('item_quantities')->insert(['item_id' => $first, 'location_id' => 1, 'quantity' => 17]);
        $this->loginAs($this->createCashierEmployee());
        $this->withSession(array_merge($this->session, ['sales_location' => 1]));
        $response = $this->get('/sales/itemMatches?term=' . $barcode);
        $response->assertStatus(200);
        $matches = json_decode($response->getJSON(), true);
        $this->assertCount(2, $matches);
        $byId = array_column($matches, null, 'id');
        $this->assertSame($barcode, $byId[$first]['barcode']);
        $this->assertEquals(17, (float) $byId[$first]['stock']);
        $this->assertArrayHasKey('price', $byId[$second]);
    }

    public function testPostItemEditor_AcceptsPromotionAndPostAddAppliesIt(): void
    {
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $employeeId = $this->createCashierEmployee();
        Database::connect()->table('items')->where('item_id', $itemId)->update(['unit_price' => '100', 'category' => 'Promotion test']);
        $this->assertTrue(model(Promotion::class)->createWithTargets('Promotion', '10', null, null, 'categories', ['Promotion test'], $employeeId));
        $this->loginAs($employeeId);

        $preview = $this->post('/sales/itemEditor', ['item' => (string) $itemId, 'selected_item_id' => (string) $itemId]);
        $preview->assertStatus(200);
        $previewData = json_decode($preview->getJSON(), true);
        $this->assertEqualsWithDelta(10, (float) $previewData['discount'], 0.001);

        $response = $this->post('/sales/add', ['item' => (string) $itemId, 'selected_item_id' => (string) $itemId]);
        $response->assertStatus(200);
        $cart = array_values(Services::session()->get('sales_cart'));
        $this->assertCount(1, $cart);
        $this->assertEqualsWithDelta(10, (float) $cart[0]['discount'], 0.001);
        $this->assertEqualsWithDelta(90, (float) $cart[0]['discounted_total'], 0.001);
    }

    public function testPostAdd_AcceptsItemPromotionThroughAjaxScan(): void
    {
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $employeeId = $this->createCashierEmployee();
        $barcode = 'PROMO-' . uniqid();
        Database::connect()->table('items')->where('item_id', $itemId)->update(['unit_price' => '100', 'item_number' => $barcode, 'name' => $barcode]);
        $this->assertTrue(model(Promotion::class)->createWithTargets('Item offer', '10', null, null, 'items', [(string) $itemId], $employeeId));
        $this->loginAs($employeeId);

        $response = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->post('/sales/add', [
            'item' => $barcode, 'match_and_add' => '1', 'suggested_item_id' => (string) $itemId, 'register_fragment' => '1',
        ]);
        $response->assertStatus(200);
        $cart = array_values(Services::session()->get('sales_cart'));
        $this->assertCount(1, $cart);
        $this->assertEqualsWithDelta(10, (float) $cart[0]['discount'], 0.001);
        $this->assertSame(PERCENT, (int) $cart[0]['discount_type']);
        $this->assertEqualsWithDelta(90, (float) $cart[0]['discounted_total'], 0.001);
        $register = json_decode($response->getJSON(), true)['register'];
        $document = new DOMDocument();
        @$document->loadHTML($register);
        $xpath = new DOMXPath($document);
        $toggle = $xpath->query('//input[@name="discount_toggle"]')->item(0);
        $this->assertNotNull($toggle);
        $this->assertTrue($toggle->hasAttribute('checked'));
        $this->assertEqualsWithDelta(10, (float) $xpath->query('//input[@name="discount"]')->item(0)->getAttribute('value'), 0.001);
    }

    public function testPostAdd_KeepsPacketsWithTheirOwnPriceApart(): void
    {
        $config   = config(OSPOS::class);
        $previous = $config->settings;
        $config->settings['barcode_formats'] = json_encode(['20{I:5}{P:5}']);

        try {
            $itemId = $this->createTestItem(HAS_NO_STOCK);
            Database::connect()->table('items')->where('item_id', $itemId)->update(['unit_price' => '900', 'item_number' => '54321']);
            $this->loginAs($this->createCashierEmployee());

            foreach (['2054321004505', '2054321006202', '2054321004505', '54321', '54321'] as $barcode) {
                $this->post('/sales/add', ['item' => $barcode])->assertStatus(200);
                // Each request of a test starts a new session, so the open sale is carried over.
                $this->withSession($_SESSION);
            }

            $lines = array_map(static fn (array $line): array => [(float) $line['quantity'], (float) $line['price'], (float) $line['total']], array_values(Services::session()->get('sales_cart')));
            $this->assertSame([
                [1.0, 450.0, 450.0],
                [1.0, 620.0, 620.0],
                [1.0, 450.0, 450.0],
                // Pieces without a price of their own are still counted together.
                [2.0, 900.0, 1800.0],
            ], $lines);
        } finally {
            $config->settings = $previous;
        }
    }

    public function testPostAdd_UsesSelectedIdWhenBarcodeMatchesAnotherId(): void
    {
        $barcodeOwner = $this->createTestItem(HAS_NO_STOCK);
        $selected = $this->createTestItem(HAS_NO_STOCK);
        Database::connect()->table('items')->where('item_id', $barcodeOwner)->update(['item_number' => (string) $selected, 'name' => 'Barcode owner']);
        Database::connect()->table('items')->where('item_id', $selected)->update(['name' => 'Selected item']);
        $this->loginAs($this->createCashierEmployee());
        $preview = $this->post('/sales/itemEditor', ['item' => (string) $selected, 'selected_item_id' => (string) $selected]);
        $preview->assertStatus(200);
        $this->assertSame('Selected item', json_decode($preview->getJSON(), true)['name']);
        $response = $this->post('/sales/add', ['item' => (string) $selected, 'selected_item_id' => (string) $selected]);
        $response->assertStatus(200);
        $cart = array_values(Services::session()->get('sales_cart'));
        $this->assertCount(1, $cart);
        $this->assertSame($selected, (int) $cart[0]['item_id']);
    }

    public function testPostAdd_AcceptsEditorValuesForSelectedId(): void
    {
        $config = config(OSPOS::class);
        $previous = $config->settings['sale_item_editor'] ?? null;
        $config->settings['sale_item_editor'] = '1';
        try {
            $first = $this->createTestItem(HAS_NO_STOCK);
            $selected = $this->createTestItem(HAS_NO_STOCK);
            Database::connect()->table('items')->where('item_id', $first)->update(['item_number' => (string) $selected]);
            $this->loginAs($this->createCashierEmployee());
            $response = $this->post('/sales/add', [
                'item' => (string) $selected, 'selected_item_id' => (string) $selected,
                'editor_confirmed' => '1', 'editor_name' => 'Edited selection', 'editor_price' => '5.00',
                'editor_quantity' => '2', 'editor_discount' => '0', 'editor_discount_type' => '0',
            ]);
            $response->assertStatus(200);
            $cart = array_values(Services::session()->get('sales_cart'));
            $this->assertCount(1, $cart);
            $this->assertSame($selected, (int) $cart[0]['item_id']);
            $this->assertSame('Edited selection', $cart[0]['name']);
            $this->assertEquals(2, $cart[0]['quantity']);
        } finally {
            if ($previous === null) unset($config->settings['sale_item_editor']); else $config->settings['sale_item_editor'] = $previous;
        }
    }

    public function testPostAdd_ReturnsRegisterFragmentForAjax(): void
    {
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->loginAs($this->createCashierEmployee());

        $response = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->post('/sales/add', [
            'item' => (string) $itemId,
            'selected_item_id' => (string) $itemId,
            'register_fragment' => '1',
        ]);

        $response->assertStatus(200);
        $html = json_decode($response->getJSON(), true)['register'];
        $this->assertStringContainsString('id="sales-register"', $html);
        $this->assertStringContainsString('Test Item', $html);
        $this->assertStringNotContainsString('<!doctype html>', $html);
        $this->assertStringNotContainsString('id="footer"', $html);
        $cart = array_values(Services::session()->get('sales_cart'));
        $this->assertCount(1, $cart);
        $this->assertSame($itemId, (int) $cart[0]['item_id']);
    }

    public function testPostAdd_AssociatesCartControlsWithEachForm(): void
    {
        $firstItemId = $this->createTestItem(HAS_NO_STOCK);
        $secondItemId = $this->createTestItem(HAS_NO_STOCK);
        $this->loginAs($this->createCashierEmployee());
        $this->seedCartLine(1, '5.00', $firstItemId);

        $response = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->post('/sales/add', [
            'item' => (string) $secondItemId,
            'selected_item_id' => (string) $secondItemId,
            'register_fragment' => '1',
        ]);

        $response->assertStatus(200);
        $html = json_decode($response->getJSON(), true)['register'];
        $document = new DOMDocument();
        @$document->loadHTML($html);
        $xpath = new DOMXPath($document);
        foreach ([1, 2] as $line) {
            $formId = 'cart_' . $line;
            $this->assertSame(1, $xpath->query('//form[@id="' . $formId . '" and not(ancestor::table)]')->length);
            foreach (['item_id', 'location', 'name', 'price', 'quantity', 'discount', 'discount_toggle', 'description', 'serialnumber'] as $name) {
                $this->assertGreaterThanOrEqual(1, $xpath->query('//input[@form="' . $formId . '" and @name="' . $name . '"]')->length, $name);
            }
        }
    }

    public function testPostAdd_PreservesFullPageForNonAjax(): void
    {
        $this->loginAs($this->createCashierEmployee());

        $response = $this->post('/sales/add', ['item' => '', 'register_fragment' => '1']);

        $response->assertStatus(200);
        $this->assertStringContainsString('<!doctype html>', $response->response()->getBody());
        $response->assertSee(lang('Sales.unable_to_add_item'));
    }

    public function testPostAdd_ReturnsValidationErrorInAjaxFragment(): void
    {
        $this->loginAs($this->createCashierEmployee());

        $response = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->post('/sales/add', [
            'item' => '', 'register_fragment' => '1',
        ]);

        $response->assertStatus(200);
        $html = json_decode($response->getJSON(), true)['register'];
        $this->assertStringContainsString('alert-danger', $html);
        $this->assertStringContainsString(esc(lang('Sales.unable_to_add_item')), $html);
        $this->assertEmpty(Services::session()->get('sales_cart'));
    }

    public function testGetIndex_ReturnsRecoveryFragmentWithoutAddingItem(): void
    {
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->loginAs($this->createCashierEmployee());
        $this->seedCartLine(1, '5.00', $itemId);

        $response = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->get('/sales?register_fragment=1');

        $response->assertStatus(200);
        $html = json_decode($response->getJSON(), true)['register'];
        $this->assertStringContainsString('id="sales-register"', $html);
        $this->assertStringNotContainsString('<!doctype html>', $html);
        $cart = array_values(Services::session()->get('sales_cart'));
        $this->assertCount(1, $cart);
        $this->assertSame($itemId, (int) $cart[0]['item_id']);
        $this->assertEquals(1, $cart[0]['quantity']);
    }

    public function testPostAdd_AddsUniqueMatchInOneRequest(): void
    {
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $barcode = 'FAST-' . uniqid();
        Database::connect()->table('items')->where('item_id', $itemId)->update(['item_number' => $barcode]);
        $this->loginAs($this->createCashierEmployee());

        $response = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->post('/sales/add', [
            'item' => $barcode, 'match_and_add' => '1', 'register_fragment' => '1',
        ]);

        $response->assertStatus(200);
        $this->assertArrayHasKey('register', json_decode($response->getJSON(), true));
        $cart = array_values(Services::session()->get('sales_cart'));
        $this->assertCount(1, $cart);
        $this->assertSame($itemId, (int) $cart[0]['item_id']);
    }

    public function testPostAdd_RequiresSelectionForDuplicateMatches(): void
    {
        $first = $this->createTestItem(HAS_NO_STOCK);
        $second = $this->createTestItem(HAS_NO_STOCK);
        $barcode = 'FAST-' . uniqid();
        Database::connect()->table('items')->whereIn('item_id', [$first, $second])->update(['item_number' => $barcode]);
        $this->loginAs($this->createCashierEmployee());

        $response = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->post('/sales/add', [
            'item' => $barcode, 'match_and_add' => '1', 'register_fragment' => '1',
        ]);

        $response->assertStatus(200);
        $this->assertEqualsCanonicalizing([$first, $second], array_column(json_decode($response->getJSON(), true)['matches'], 'id'));
        $this->assertEmpty(Services::session()->get('sales_cart'));
    }

    public function testGetItemMatches_UsesPartialTypedTextAndExactSelectedItem(): void
    {
        $first = $this->createTestItem();
        $sameName = $this->createTestItem();
        $sameBarcode = $this->createTestItem();
        $other = $this->createTestItem();
        $db = Database::connect();
        $name = 'Atlas A4 ' . uniqid();
        $barcode = 'BAR-' . uniqid();
        $db->table('items')->where('item_id', $first)->update(['name' => $name, 'item_number' => $barcode]);
        $db->table('items')->where('item_id', $sameName)->update(['name' => $name]);
        $db->table('items')->where('item_id', $sameBarcode)->update(['name' => 'Other barcode match', 'item_number' => $barcode]);
        $db->table('items')->where('item_id', $other)->update(['name' => 'Atlas unrelated']);
        $this->loginAs($this->createCashierEmployee());
        $partial = $this->get('/sales/itemMatches?term=Atlas');
        $partial->assertStatus(200);
        $this->assertEqualsCanonicalizing([$first, $sameName, $other], array_column(json_decode($partial->getJSON(), true), 'id'));
        $noMatch = $this->get('/sales/itemMatches?term=UnmatchedSearchTerm');
        $this->assertSame([], json_decode($noMatch->getJSON(), true));
        $partialBarcode = $this->get('/sales/itemMatches?term=' . rawurlencode(substr($barcode, 0, -3)));
        $this->assertEqualsCanonicalizing([$first, $sameBarcode], array_column(json_decode($partialBarcode->getJSON(), true), 'id'));
        $byName = $this->get('/sales/itemMatches?term=' . rawurlencode($name));
        $this->assertEqualsCanonicalizing([$first, $sameName], array_column(json_decode($byName->getJSON(), true), 'id'));
        $byBarcode = $this->get('/sales/itemMatches?term=' . rawurlencode($barcode));
        $this->assertEqualsCanonicalizing([$first, $sameBarcode], array_column(json_decode($byBarcode->getJSON(), true), 'id'));
        $selected = $this->get('/sales/itemMatches?term=Atlas&item_id=' . $first);
        $this->assertEqualsCanonicalizing([$first, $sameName, $sameBarcode], array_column(json_decode($selected->getJSON(), true), 'id'));
        $unique = $this->get('/sales/itemMatches?term=Atlas&item_id=' . $other);
        $this->assertSame([$other], array_column(json_decode($unique->getJSON(), true), 'id'));
    }

    public function testGetItemMatches_AcceptsExactMatchesFirstWithCategories(): void
    {
        $term = 'Zq' . uniqid();
        $ids = [];
        foreach (['Green ' . $term => 'Tea', $term . 'pot' => 'Kitchen', $term => 'Tea', $term . ' Cup' => 'Kitchen'] as $name => $category) {
            $ids[$name] = $this->createTestItem();
            Database::connect()->table('items')->where('item_id', $ids[$name])->update(['name' => $name, 'category' => $category]);
        }
        $this->loginAs($this->createCashierEmployee());

        $matches = json_decode($this->get('/sales/itemMatches?term=' . rawurlencode($term))->getJSON(), true);

        $this->assertSame([$ids[$term], $ids[$term . ' Cup'], $ids[$term . 'pot'], $ids['Green ' . $term]], array_column($matches, 'id'));
        $this->assertSame(['Tea', 'Kitchen', 'Kitchen', 'Tea'], array_column($matches, 'category'));
    }

    private function withPosUi(?string $posUi, callable $test): void
    {
        $config = config(OSPOS::class);
        $hadSetting = array_key_exists('pos_ui', $config->settings);
        $previous = $config->settings['pos_ui'] ?? null;
        if ($posUi === null) {
            unset($config->settings['pos_ui']);
        } else {
            $config->settings['pos_ui'] = $posUi;
        }
        try {
            $test();
        } finally {
            if ($hadSetting) {
                $config->settings['pos_ui'] = $previous;
            } else {
                unset($config->settings['pos_ui']);
            }
        }
    }

    private function setStock(int $itemId, string $quantity): void
    {
        $db = Database::connect();
        $db->table('item_quantities')->where('item_id', $itemId)->delete();
        foreach ($db->table('stock_locations')->select('location_id')->get()->getResult() as $location) {
            $db->table('item_quantities')->insert(['item_id' => $itemId, 'location_id' => $location->location_id, 'quantity' => $quantity]);
        }
    }

    public function testGetIndex_RendersTraditionalRegisterWhenPosUiIsMissing(): void
    {
        $this->withPosUi(null, function (): void {
            $this->loginAs($this->createCashierEmployee());

            $response = $this->get('/sales');

            $response->assertStatus(200);
            $body = $response->getBody();
            $this->assertStringContainsString('<div id="sales-register">', $body);
            $this->assertStringContainsString('id="add_item_form"', $body);
            $this->assertStringNotContainsString('pm-config', $body);
            $this->assertStringNotContainsString('pos_modern.css', $body);
            $this->assertStringNotContainsString('pos_modern.js', $body);
            $this->assertMatchesRegularExpression('/<div id="item-selection"[\s\S]*id="item-selection-search"[\s\S]*id="item-selection-category"[\s\S]*id="item-selection-rows"/', $body);
            $this->assertStringContainsString('<th>' . lang('Items.category') . '</th>', $body);
            $this->assertStringContainsString('const autoCollapse = true;', $body);
        });
    }

    public function testGetIndex_RendersTouchRegisterWithCartLineData(): void
    {
        $this->withPosUi(POS_UI_MODERN, function (): void {
            $this->loginAs($this->createCashierEmployee());
            $itemId = $this->createTestItem(HAS_NO_STOCK);
            $this->seedCartLine(1, '5.00', $itemId);

            $response = $this->get('/sales');

            $response->assertStatus(200);
            $body = $response->getBody();
            $this->assertStringContainsString('<div id="sales-register" class="pm pm-touch">', $body);
            $this->assertStringContainsString('css/pos_modern.css', $body);
            $this->assertStringContainsString('js/pos_modern.js', $body);
            $this->assertStringNotContainsString('id="add_item_form"', $body);
            $xpath = $this->registerXpath($body);
            $config = json_decode($xpath->query('//script[contains(@class, "pm-config")]')->item(0)->textContent, true);
            $this->assertSame('touch', $config['layout']);
            $this->assertSame(1, $config['cartCount']);
            $this->assertSame(lang('Sales.catalog_kits'), $config['lang']['catalogKits']);
            foreach (['pm-add-form', 'item', 'customer', 'pm-mode-form', 'pm-buttons-form', 'pm-payment-form', 'amount_tendered', 'finish_sale_button', 'pm-line-editor', 'pm-bill-discount'] as $id) {
                $this->assertSame(1, $xpath->query('//*[@id="' . $id . '"]')->length, $id);
            }
            $this->assertNotNull($xpath->query('//div[contains(@class, "pm-grid")]')->item(0));
            $line = json_decode($xpath->query('//tr[contains(@class, "pm-line") and @data-line="1"]')->item(0)->getAttribute('data-item'), true);
            $this->assertSame($itemId, (int) $line['itemId']);
            $this->assertSame(to_currency_no_money('5.00'), $line['price']);
            $this->assertSame(to_quantity_decimals('1'), $line['quantity']);
            $this->assertNotNull($xpath->query('//button[@data-pm-action="checkout" and not(@disabled)]')->item(0));
        });
    }

    public function testGetIndex_RendersTouchRegisterInsideTheApplicationShell(): void
    {
        $this->withPosUi(POS_UI_MODERN, function (): void {
            $this->loginAs($this->createCashierEmployee());

            $body = $this->get('/sales')->getBody();

            $this->assertStringContainsString('css/app_rail.css', $body);
            $this->assertStringContainsString('css/app_shell.css', $body);
            $xpath = $this->registerXpath($body);
            $this->assertSame(0, $xpath->query('//div[@id="sales-register"]//nav[@id="app-rail"]')->length);
            $this->assertNotNull($xpath->query('//div[contains(@class, "topbar")]')->item(0));
            $this->assertNotNull($xpath->query('//div[@id="footer"]')->item(0));
            $rail = $xpath->query('//template[@id="app-shell-rail"]//nav[@id="app-rail"]')->item(0);
            $this->assertNotNull($rail);
            $toggle = $xpath->query('.//button[@data-rail-toggle]', $rail)->item(0);
            $this->assertSame('false', $toggle->getAttribute('aria-expanded'));
            $this->assertSame(lang('Common.rail_expand'), $toggle->getAttribute('aria-label'));
            $this->assertSame(lang('Common.rail_collapse'), $toggle->getAttribute('data-label-collapse'));
            $active = $xpath->query('.//a[@aria-current="page"]', $rail)->item(0);
            $this->assertSame(base_url('sales'), $active->getAttribute('href'));
            $this->assertSame(lang('Module.sales'), trim($xpath->query('.//span[@class="app-rail-text"]', $active)->item(0)->textContent));
            $this->assertStringContainsString('const autoCollapse = true;', $body);
        });
    }

    public function testGetIndex_RendersScannerRegisterWithModesAndFunctionKeys(): void
    {
        $this->withPosUi(POS_UI_SCANNER, function (): void {
            $this->loginAs($this->createCashierEmployee());

            $response = $this->get('/sales');

            $response->assertStatus(200);
            $body = $response->getBody();
            $this->assertStringContainsString('<div id="sales-register" class="pm pm-scanner">', $body);
            $xpath = $this->registerXpath($body);
            $config = json_decode($xpath->query('//script[contains(@class, "pm-config")]')->item(0)->textContent, true);
            $this->assertSame('scanner', $config['layout']);
            $this->assertSame(0, $xpath->query('//header[contains(@class, "pm-bar")]')->length);
            $this->assertNotNull($xpath->query('//template[@id="app-shell-rail"]//nav[@id="app-rail"]//a[@aria-current="page" and @href="' . base_url('sales') . '"]')->item(0));
            $row   = $xpath->query('//div[contains(@class, "pm-scan-row")]')->item(0);
            $this->assertNotNull($xpath->query('.//form[@id="pm-add-form"]/input[@id="item"]', $row)->item(0));
            $modes = array_map(static fn ($node) => $node->getAttribute('data-pm-mode'), iterator_to_array($xpath->query('.//ul[contains(@class, "pm-menu")]/li/a[@data-pm-mode]', $row)));
            $this->assertContains('sale', $modes);
            $this->assertContains('return', $modes);
            $this->assertSame('active', $xpath->query('.//li[a[@data-pm-mode="sale"]]', $row)->item(0)->getAttribute('class'));
            foreach (['F1', 'F4', 'F6', 'F8', 'F12'] as $key) {
                $this->assertSame(1, $xpath->query('//*[@data-pm-key="' . $key . '"]')->length, $key);
            }
            $this->assertNotNull($xpath->query('//button[@data-pm-key="F12" and @disabled]')->item(0));
        });
    }

    public function testGetIndex_RendersModernCheckoutWithBackendPaymentOptions(): void
    {
        $this->withPosUi(POS_UI_MODERN, function (): void {
            $this->loginAs($this->createCashierEmployee());
            $this->seedCartLine(1, '5.00', $this->createTestItem(HAS_NO_STOCK));

            $body = $this->get('/sales')->getBody();

            $xpath = $this->registerXpath($body);
            $methods = array_map(static fn ($node) => $node->getAttribute('data-pm-method'), iterator_to_array($xpath->query('//button[@data-pm-method]')));
            $this->assertContains(lang('Sales.cash'), $methods);
            $this->assertContains(lang('Sales.giftcard'), $methods);
            $this->assertSame(to_currency_no_money('5.00'), $xpath->query('//input[@id="amount_tendered"]')->item(0)->getAttribute('value'));
            $this->assertNull($xpath->query('//button[@id="finish_sale_button" and @disabled]')->item(0));
        });
    }

    public function testGetIndex_RendersModernRegisterFragmentWithoutAssetTags(): void
    {
        $this->withPosUi(POS_UI_SCANNER, function (): void {
            $this->loginAs($this->createCashierEmployee());

            $response = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->get('/sales?register_fragment=1');

            $response->assertStatus(200);
            $register = json_decode($response->getJSON(), true)['register'];
            $this->assertStringContainsString('<div id="sales-register" class="pm pm-scanner">', $register);
            $this->assertStringContainsString('pm-config', $register);
            $this->assertStringNotContainsString('pos_modern.css', $register);
            $this->assertStringNotContainsString('<script src=', $register);
        });
    }

    private function registerXpath(string $body): DOMXPath
    {
        $document = new DOMDocument();
        @$document->loadHTML($body);

        return new DOMXPath($document);
    }
    public function testGetCatalog_ReturnsSaleableItemsWithStockAtSaleLocation(): void
    {
        $itemId = $this->createTestItem();
        $barcode = 'CAT-' . uniqid();
        Database::connect()->table('items')->where('item_id', $itemId)->update(['item_number' => $barcode, 'name' => 'Catalog <b>Tea</b>', 'reorder_level' => 2]);
        $this->setStock($itemId, '7');
        $this->loginAs($this->createCashierEmployee());

        $response = $this->get('/sales/catalog?term=' . rawurlencode($barcode));

        $response->assertStatus(200);
        $catalog = json_decode($response->getJSON(), true);
        $this->assertCount(1, $catalog['items']);
        $item = $catalog['items'][0];
        $this->assertSame((string) $itemId, $item['value']);
        $this->assertStringStartsWith('Catalog <b>Tea</b>', $item['name']);
        $this->assertSame(to_currency(5), $item['price']);
        $this->assertSame(to_quantity_decimals(7), $item['stock']);
        $this->assertFalse($item['low']);
        $this->assertFalse($catalog['more']);
        $this->assertContains('Test Category', $catalog['categories']);
        $this->assertIsBool($catalog['hasKits']);
    }

    public function testGetCatalog_FlagsLowStockAndOmitsStockForNonStockItems(): void
    {
        $category = 'Catalog ' . uniqid();
        $lowId = $this->createTestItem();
        $serviceId = $this->createTestItem(HAS_NO_STOCK);
        Database::connect()->table('items')->whereIn('item_id', [$lowId, $serviceId])->update(['category' => $category, 'reorder_level' => 5]);
        $this->setStock($lowId, '3');
        $this->loginAs($this->createCashierEmployee());

        $catalog = json_decode($this->get('/sales/catalog?category=' . rawurlencode($category))->getJSON(), true);

        $items = array_column($catalog['items'], null, 'value');
        $this->assertEqualsCanonicalizing([(string) $lowId, (string) $serviceId], array_keys($items));
        $this->assertTrue($items[(string) $lowId]['low']);
        $this->assertNull($items[(string) $serviceId]['stock']);
        $this->assertFalse($items[(string) $serviceId]['low']);
    }

    public function testGetCatalog_RejectsDeletedItemsAndOtherCategories(): void
    {
        $category = 'Catalog ' . uniqid();
        $keptId = $this->createTestItem(HAS_NO_STOCK);
        $deletedId = $this->createTestItem(HAS_NO_STOCK);
        $otherId = $this->createTestItem(HAS_NO_STOCK);
        $db = Database::connect();
        $db->table('items')->whereIn('item_id', [$keptId, $deletedId])->update(['category' => $category]);
        $db->table('items')->where('item_id', $deletedId)->update(['deleted' => 1]);
        $this->loginAs($this->createCashierEmployee());

        $catalog = json_decode($this->get('/sales/catalog?category=' . rawurlencode($category))->getJSON(), true);

        $this->assertSame([(string) $keptId], array_column($catalog['items'], 'value'));
        $this->assertNotContains((string) $otherId, array_column($catalog['items'], 'value'));
    }

    public function testGetCatalog_AcceptsOffsetForFurtherPages(): void
    {
        $category = 'Catalog ' . uniqid();
        $ids = [];
        for ($index = 0; $index < 50; $index++) {
            $ids[] = $this->createTestItem(HAS_NO_STOCK);
        }
        Database::connect()->table('items')->whereIn('item_id', $ids)->update(['category' => $category]);
        $this->loginAs($this->createCashierEmployee());

        $first = json_decode($this->get('/sales/catalog?category=' . rawurlencode($category))->getJSON(), true);
        $second = json_decode($this->get('/sales/catalog?offset=48&category=' . rawurlencode($category))->getJSON(), true);

        $this->assertCount(48, $first['items']);
        $this->assertTrue($first['more']);
        $this->assertCount(2, $second['items']);
        $this->assertFalse($second['more']);
        $this->assertArrayNotHasKey('categories', $second);
        $this->assertEqualsCanonicalizing(array_map('strval', $ids), array_merge(array_column($first['items'], 'value'), array_column($second['items'], 'value')));
    }

    public function testGetCatalog_ReturnsItemKitsAsKitSuggestions(): void
    {
        $db = Database::connect();
        $name = 'Catalog kit ' . uniqid();
        $db->table('item_kits')->insert(['name' => $name, 'description' => '', 'item_kit_number' => null]);
        $kitId = (int) $db->insertID();
        $this->loginAs($this->createCashierEmployee());

        $catalog = json_decode($this->get('/sales/catalog?kits=1&term=' . rawurlencode($name))->getJSON(), true);

        $this->assertSame([['value' => 'KIT ' . $kitId, 'name' => $name, 'price' => '', 'stock' => null, 'low' => false, 'pinned' => false]], $catalog['items']);
        $this->assertTrue($catalog['hasKits']);
    }

    public function testGetCatalog_AcceptsExactMatchesFirstForSearches(): void
    {
        $term = 'Rk' . substr(uniqid(), -6);
        $names = ['contains' => 'Ab' . $term . 'c', 'word' => 'Green ' . $term, 'prefix' => $term . ' Cup', 'exact' => $term];
        $ids = [];
        $db = Database::connect();
        foreach ($names as $kind => $name) {
            $ids[$kind] = $this->createTestItem(HAS_NO_STOCK);
            $db->table('items')->where('item_id', $ids[$kind])->update(['name' => $name]);
        }
        $ids['number'] = $this->createTestItem(HAS_NO_STOCK);
        $db->table('items')->where('item_id', $ids['number'])->update(['name' => 'Zz numbered', 'item_number' => $term]);
        $this->loginAs($this->createCashierEmployee());

        $catalog = json_decode($this->get('/sales/catalog?term=' . rawurlencode($term))->getJSON(), true);

        $values = array_column($catalog['items'], 'value');
        $this->assertSame([(string) $ids['exact'], (string) $ids['number']], array_slice($values, 0, 2));
        $this->assertSame([(string) $ids['prefix'], (string) $ids['word'], (string) $ids['contains']], array_slice($values, 2));
    }

    public function testPostPinCatalogItem_AcceptsPinnedItemsFirstWhenBrowsing(): void
    {
        $category = 'Pins ' . uniqid();
        $db = Database::connect();
        $firstId = $this->createTestItem(HAS_NO_STOCK);
        $lastId = $this->createTestItem(HAS_NO_STOCK);
        $db->table('items')->where('item_id', $firstId)->update(['category' => $category, 'name' => 'Aa pinned test']);
        $db->table('items')->where('item_id', $lastId)->update(['category' => $category, 'name' => 'Zz pinned test']);
        $this->loginAs($this->createCashierEmployee());

        try {
            $response = $this->post('/sales/pinCatalogItem', ['item' => (string) $lastId, 'pinned' => '1']);

            $this->assertTrue(json_decode($response->getJSON(), true)['success']);
            $browse = json_decode($this->get('/sales/catalog?category=' . rawurlencode($category))->getJSON(), true);
            $this->assertSame([(string) $lastId, (string) $firstId], array_column($browse['items'], 'value'));
            $this->assertSame([true, false], array_column($browse['items'], 'pinned'));
        } finally {
            $this->post('/sales/pinCatalogItem', ['item' => (string) $lastId, 'pinned' => '0']);
        }
    }

    public function testPostPinCatalogItem_AcceptsSearchOrderThatIgnoresPins(): void
    {
        $term = 'Pq' . substr(uniqid(), -6);
        $db = Database::connect();
        $exactId = $this->createTestItem(HAS_NO_STOCK);
        $pinnedId = $this->createTestItem(HAS_NO_STOCK);
        $db->table('items')->where('item_id', $exactId)->update(['name' => $term]);
        $db->table('items')->where('item_id', $pinnedId)->update(['name' => 'Aa ' . $term]);
        $this->loginAs($this->createCashierEmployee());

        try {
            $this->post('/sales/pinCatalogItem', ['item' => (string) $pinnedId, 'pinned' => '1']);

            $search = json_decode($this->get('/sales/catalog?term=' . rawurlencode($term))->getJSON(), true);
            $this->assertSame([(string) $exactId, (string) $pinnedId], array_column($search['items'], 'value'));
            $this->assertSame([false, true], array_column($search['items'], 'pinned'));
        } finally {
            $this->post('/sales/pinCatalogItem', ['item' => (string) $pinnedId, 'pinned' => '0']);
        }
    }

    public function testPostPinCatalogItem_AcceptsUnpin(): void
    {
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->loginAs($this->createCashierEmployee());
        $this->post('/sales/pinCatalogItem', ['item' => (string) $itemId, 'pinned' => '1']);

        $response = $this->post('/sales/pinCatalogItem', ['item' => (string) $itemId, 'pinned' => '0']);

        $this->assertTrue(json_decode($response->getJSON(), true)['success']);
        $pins = json_decode(model(Appconfig::class)->get_value('pos_pinned_items'), true);
        $this->assertNotContains((string) $itemId, $pins);
    }

    public function testPostPinCatalogItem_RejectsUnknownAndDeletedItems(): void
    {
        $deletedId = $this->createTestItem(HAS_NO_STOCK);
        Database::connect()->table('items')->where('item_id', $deletedId)->update(['deleted' => 1]);
        $this->loginAs($this->createCashierEmployee());
        $before = model(Appconfig::class)->get_value('pos_pinned_items');

        foreach (['abc', '0', '999999999', (string) $deletedId, 'KIT 999999999'] as $value) {
            $response = $this->post('/sales/pinCatalogItem', ['item' => $value, 'pinned' => '1']);
            $this->assertFalse(json_decode($response->getJSON(), true)['success'], $value);
        }
        $this->assertSame($before, model(Appconfig::class)->get_value('pos_pinned_items'));
    }

    public function testPostAdd_AcceptsCatalogTileSelectionByName(): void
    {
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $name = 'Tile item ' . uniqid();
        Database::connect()->table('items')->where('item_id', $itemId)->update(['name' => $name]);
        $this->loginAs($this->createCashierEmployee());

        $response = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->post('/sales/add', [
            'item' => $name, 'match_and_add' => '1', 'suggested_item_id' => (string) $itemId, 'register_fragment' => '1',
        ]);

        $response->assertStatus(200);
        $cart = array_values(Services::session()->get('sales_cart'));
        $this->assertCount(1, $cart);
        $this->assertSame($itemId, (int) $cart[0]['item_id']);
    }

    private function insertItemForChange(string $itemNumber, int $itemType): int
    {
        $db = Database::connect();
        $db->table('items')->insert([
            'name'        => 'Change ' . $itemNumber,
            'category'    => 'Test',
            'description' => 'Original description',
            'cost_price'  => 1,
            'unit_price'  => 1,
            'item_number' => $itemNumber,
            'item_type'   => $itemType,
        ]);

        return (int) $db->insertID();
    }

    public function testPostChangeItemNumber_RejectsCashierWithoutItemsGrant(): void
    {
        $itemId = $this->insertItemForChange('STAND-' . uniqid(), ITEM);
        $this->loginAs($this->createCashierEmployee());

        $response = $this->post('/sales/changeItemNumber', ['item_id' => $itemId, 'item_number' => 'CHANGED']);

        $this->assertFalse(json_decode($response->getJSON(), true)['success']);
        $row = Database::connect()->table('items')->where('item_id', $itemId)->get()->getRowArray();
        $this->assertNotSame('CHANGED', $row['item_number']);
    }

    public function testPostChangeItemDescription_RejectsCashierWithoutItemsGrant(): void
    {
        $itemId = $this->insertItemForChange('STAND-' . uniqid(), ITEM);
        $this->loginAs($this->createCashierEmployee());

        $response = $this->post('/sales/changeItemDescription', ['item_id' => $itemId, 'item_description' => 'Tampered']);

        $this->assertFalse(json_decode($response->getJSON(), true)['success']);
        $row = Database::connect()->table('items')->where('item_id', $itemId)->get()->getRowArray();
        $this->assertSame('Original description', $row['description']);
    }

    public function testPostChangeItemDescription_AcceptsCashierForTemporaryItemInCart(): void
    {
        $itemId = $this->insertItemForChange('TEMP-' . uniqid(), ITEM_TEMP);
        $this->loginAs($this->createCashierEmployee());
        $this->seedCartLine(1, '1.00', $itemId);

        $response = $this->post('/sales/changeItemDescription', ['item_id' => $itemId, 'item_description' => 'Typed at till']);

        $this->assertTrue(json_decode($response->getJSON(), true)['success']);
        $row = Database::connect()->table('items')->where('item_id', $itemId)->get()->getRowArray();
        $this->assertSame('Typed at till', $row['description']);
    }

    public function testPostApplyBillDiscount_AcceptsManualReturnWithReversedAllocation(): void
    {
        $employeeId = $this->createBillDiscountEmployee();
        $first = $this->createPricedItem();
        $second = $this->createPricedItem();
        $this->buildBillCart($employeeId, 'return', [[$first, '19.99', '-1'], [$second, '7.49', '-3']]);

        $this->postBillDiscount('2', 'fixed');
        $cart = Services::session()->get('sales_cart');
        $this->assertSame('-0.94', $cart[1]['bill_discount']);
        $this->assertSame('-1.06', $cart[2]['bill_discount']);

        $this->postBillDiscount('7.5', 'percent');
        $cart = Services::session()->get('sales_cart');
        $this->assertSame('-1.50', $cart[1]['bill_discount']);
        $this->assertSame('-1.68', $cart[2]['bill_discount']);
        $this->assertSame(['type' => 'percent', 'value' => '7.5000'], Services::session()->get('sales_bill_discount'));
        $this->withPosUi(POS_UI_MODERN, function (): void {
            $this->get('/sales')->assertSee('+' . to_currency('3.18'));
            $this->withSession();
        });

        [$html, $saleId] = $this->completeBillSale([lang('Sales.cash') => $this->billAmountDue()], '2041-02-01');

        $this->assertSame(to_currency('-39.28'), $this->documentTotal($html));
        $reports = $this->assertReportsMatchDocument($this->documentTotal($html), '2041-02-01', 'returns');
        $this->assertSame(to_currency('-3.18'), to_currency($reports['bill_discount']));
        $saved = Database::connect()->table('sales')->where('sale_id', $saleId)->get()->getRowArray();
        $this->assertSame('percent', $saved['bill_discount_type']);
        $this->assertSame(SALE_TYPE_RETURN, (int) $saved['sale_type']);
    }

    public function testPostApplyBillDiscount_RejectsStackingOnReceiptReturn(): void
    {
        $employeeId = $this->createBillDiscountEmployee();
        $first = $this->createPricedItem();
        $second = $this->createPricedItem();
        $this->buildBillCart($employeeId, 'sale', [[$first, '19.99', '1'], [$second, '7.49', '3']]);
        $this->postBillDiscount('7.5', 'percent');
        [$saleHtml, $saleId] = $this->completeBillSale([lang('Sales.cash') => $this->billAmountDue()], '2041-02-02');
        $this->assertSame(to_currency('39.28'), $this->documentTotal($saleHtml));

        $this->startReceiptReturn($employeeId, $saleId);
        $response = $this->postBillDiscount('10', 'percent');

        $response->assertSee(lang('Sales.bill_discount_receipt_return'));
        $cart = Services::session()->get('sales_cart');
        $this->assertSame(0, bccomp((string) $cart[1]['bill_discount'], '-1.50', 4));
        $this->assertSame(0, bccomp((string) $cart[2]['bill_discount'], '-1.68', 4));
        $this->assertSame([], Services::session()->get('sales_bill_discount') ?? []);
        [$html] = $this->completeBillSale([lang('Sales.cash') => $this->billAmountDue()], '2041-02-20');
        $this->assertSame(to_currency('-39.28'), $this->documentTotal($html));
        $this->assertReportsMatchDocument($this->documentTotal($html), '2041-02-20', 'returns');

        $undiscountedSale = $this->createSale($employeeId);
        $this->startReceiptReturn($employeeId, $undiscountedSale);
        $this->postBillDiscount('10', 'percent')->assertSee(lang('Sales.bill_discount_receipt_return'));
        $this->assertSame(0, bccomp((string) array_values(Services::session()->get('sales_cart'))[0]['bill_discount'], '0', 4));
    }

    public function testPostApplyBillDiscount_RejectsMixedSaleAndReturnLines(): void
    {
        $employeeId = $this->createBillDiscountEmployee();
        $returned = $this->createPricedItem();
        $sold = $this->createPricedItem();
        $this->buildBillCart($employeeId, 'return', [[$returned, '10.00', '-1'], [$sold, '4.00', '2']]);

        $response = $this->postBillDiscount('10', 'percent');

        $response->assertSee(lang('Sales.bill_discount_mixed'));
        foreach (Services::session()->get('sales_cart') as $line) {
            $this->assertSame(0, bccomp((string) $line['bill_discount'], '0', 4));
        }
        $register = $this->get('/sales');
        $register->assertSee(lang('Sales.bill_discount_mixed'));
        $this->assertStringNotContainsString('id="bill_discount_form"', $register->getBody());
    }

    public function testPostEditItem_ProratesPartialReceiptReturn(): void
    {
        $employeeId = $this->createBillDiscountEmployee();
        $first = $this->createPricedItem();
        $second = $this->createPricedItem();
        $this->buildBillCart($employeeId, 'sale', [[$first, '3.33', '7'], [$second, '5.00', '1']]);
        $this->postBillDiscount('10', 'percent');
        $cart = Services::session()->get('sales_cart');
        $this->assertSame('2.33', $cart[1]['bill_discount']);
        $this->assertSame('0.50', $cart[2]['bill_discount']);
        [, $saleId] = $this->completeBillSale([lang('Sales.cash') => $this->billAmountDue()], '2041-02-03');

        $this->startReceiptReturn($employeeId, $saleId);
        $this->editBillLine(1, ['quantity' => '-3'])->assertDontSee(lang('Sales.bill_discount_cleared'));

        $cart = Services::session()->get('sales_cart');
        $this->assertSame('-1.00', $cart[1]['bill_discount']);
        $this->assertSame(0, bccomp((string) $cart[2]['bill_discount'], '-0.50', 4));
        $this->editBillLine(1, ['price' => '3.00'])->assertSee(lang('Sales.bill_discount_receipt_line'));
        $this->editBillLine(1, ['quantity' => '-8'])->assertSee(lang('Sales.bill_discount_receipt_line'));
        $this->editBillLine(1, ['quantity' => '2'])->assertSee(lang('Sales.bill_discount_receipt_line'));
        $this->assertSame('-3', rtrim(rtrim((string) Services::session()->get('sales_cart')[1]['quantity'], '0'), '.'));
        $this->get('/sales/deleteItem/2')->assertStatus(200);
        $this->withSession();
        $cart = Services::session()->get('sales_cart');
        $this->assertCount(1, $cart);
        $this->assertSame('-1.00', $cart[1]['bill_discount']);

        [$html] = $this->completeBillSale([lang('Sales.cash') => $this->billAmountDue()], '2041-02-04');

        $this->assertSame(to_currency('-8.99'), $this->documentTotal($html));
        $reports = $this->assertReportsMatchDocument($this->documentTotal($html), '2041-02-04', 'returns');
        $this->assertSame(to_currency('-1.00'), to_currency($reports['bill_discount']));
    }

    public function testPostComplete_ReconcilesReceiptReturnWithSplitRefund(): void
    {
        $employeeId = $this->createBillDiscountEmployee();
        $first = $this->createPricedItem(['VAT' => '10']);
        $second = $this->createPricedItem(['VAT' => '10']);
        $this->buildBillCart($employeeId, 'sale', [[$first, '12.00', '2'], [$second, '8.00', '1']]);
        $this->postBillDiscount('4', 'fixed');
        $this->assertSame('20.8', bcsub($this->billAmountDue(), '10', 1));
        [$saleHtml, $saleId] = $this->completeBillSale([lang('Sales.cash') => '10.00', lang('Sales.debit') => '20.80'], '2041-02-05');
        $this->assertSame(to_currency('30.80'), $this->documentTotal($saleHtml));
        $this->assertReportsMatchDocument($this->documentTotal($saleHtml), '2041-02-05', 'sales');

        $this->startReceiptReturn($employeeId, $saleId);
        [$html] = $this->completeBillSale([lang('Sales.cash') => '-10.00', lang('Sales.debit') => '-20.80'], '2041-02-06');

        $this->assertSame(to_currency('-30.80'), $this->documentTotal($html));
        $reports = $this->assertReportsMatchDocument($this->documentTotal($html), '2041-02-06', 'returns');
        $this->assertSame(to_currency('-2.80'), to_currency($reports['tax']));
        $this->assertSame(to_currency('-4.00'), to_currency($reports['bill_discount']));
    }

    public function testPostComplete_ReconcilesDestinationCascadingTaxWithBillDiscount(): void
    {
        [$taxCodeId, $categoryId] = $this->createCascadingTaxCode();
        $settings = [
            'use_destination_based_tax' => '1', 'default_tax_code' => (string) $taxCodeId,
            'default_tax_category' => (string) $categoryId, 'tax_included' => '0', 'receipt_show_taxes' => '1',
        ];
        $this->withSettings($settings, function () use ($categoryId): void {
            // A walk-in sale and a customer without a tax code both fall back to the default tax code.
            foreach (['2041-02-07' => false, '2041-02-21' => true] as $date => $withCustomer) {
                $employeeId = $this->createBillDiscountEmployee();
                $first = $this->createPricedItem([], $categoryId);
                $second = $this->createPricedItem([], $categoryId);
                $session = $withCustomer ? ['sales_customer' => $this->createAddressedCustomer()] : [];
                $this->buildBillCart($employeeId, 'sale', [[$first, '19.99', '1'], [$second, '7.49', '3']], $session);

                $this->postBillDiscount('7.5', 'percent');
                [$html, $saleId] = $this->completeBillSale([lang('Sales.cash') => $this->billAmountDue()], $date);

                $this->assertSame(to_currency('45.36'), $this->documentTotal($html));
                $reports = $this->assertReportsMatchDocument($this->documentTotal($html), $date, 'sales', oneTaxPerLine: false);
                $this->assertSame(to_currency('6.08'), to_currency($reports['tax']));
                $taxes = Database::connect()->table('sales_taxes')->where('sale_id', $saleId)->orderBy('print_sequence')->get()->getResultArray();
                $this->assertSame(['1.96', '4.12'], array_map(static fn (array $tax): string => bcadd((string) $tax['sale_tax_amount'], '0', 2), $taxes));
            }
        });
    }

    public function testPostComplete_ReconcilesInclusiveAndExclusiveTaxWithBillDiscount(): void
    {
        foreach (['0' => ['2041-02-08', '25.98'], '1' => ['2041-02-09', '23.83']] as $taxIncluded => [$date, $expectedTotal]) {
            $this->withSettings(['tax_included' => (string) $taxIncluded, 'receipt_show_taxes' => '1'], function () use ($date, $expectedTotal): void {
                $employeeId = $this->createBillDiscountEmployee();
                $first = $this->createPricedItem(['VAT10' => '10']);
                $second = $this->createPricedItem(['VAT5' => '5']);
                $this->buildBillCart($employeeId, 'sale', [[$first, '10.99', '2'], [$second, '5.25', '1']]);

                $this->postBillDiscount('12.5', 'percent');
                $cart = Services::session()->get('sales_cart');
                $this->assertSame('2.74', $cart[1]['bill_discount']);
                $this->assertSame('0.66', $cart[2]['bill_discount']);
                [$html] = $this->completeBillSale([lang('Sales.cash') => $this->billAmountDue()], $date);

                $this->assertSame(to_currency($expectedTotal), $this->documentTotal($html));
                $this->assertReportsMatchDocument($this->documentTotal($html), $date, 'sales');
            });
        }
    }

    public function testApplyBillDiscount_AcceptsZeroAndThreeDecimalCurrencies(): void
    {
        $this->withSettings(['currency_decimals' => '0', 'tax_decimals' => '0', 'tax_included' => '0'], function (): void {
            $employeeId = $this->createBillDiscountEmployee();
            $first = $this->createPricedItem(['VAT' => '10']);
            $second = $this->createPricedItem();
            $this->buildBillCart($employeeId, 'sale', [[$first, '1999', '1'], [$second, '749', '3']]);

            $this->postBillDiscount('333.5', 'fixed')->assertSee(lang('Sales.bill_discount_invalid'));
            $this->postBillDiscount('7.5', 'percent');
            $cart = Services::session()->get('sales_cart');
            $this->assertSame('150', $cart[1]['bill_discount']);
            $this->assertSame('168', $cart[2]['bill_discount']);
            [$html] = $this->completeBillSale([lang('Sales.cash') => $this->billAmountDue()], '2041-02-10');

            $this->assertSame(to_currency('4113'), $this->documentTotal($html));
            $this->assertReportsMatchDocument($this->documentTotal($html), '2041-02-10', 'sales');
        });
        $this->withSettings(['currency_decimals' => '3', 'tax_decimals' => '3', 'tax_included' => '0'], function (): void {
            $employeeId = $this->createBillDiscountEmployee();
            $first = $this->createPricedItem(['VAT' => '10']);
            $second = $this->createPricedItem();
            $this->buildBillCart($employeeId, 'sale', [[$first, '1.23', '1'], [$second, '0.49', '3']]);

            $this->postBillDiscount('0.125', 'fixed');
            $cart = Services::session()->get('sales_cart');
            $this->assertSame('0.057', $cart[1]['bill_discount']);
            $this->assertSame('0.068', $cart[2]['bill_discount']);
            $this->postBillDiscount('3.3333', 'percent');
            $cart = Services::session()->get('sales_cart');
            $this->assertSame('0.041', $cart[1]['bill_discount']);
            $this->assertSame('0.049', $cart[2]['bill_discount']);
            [$html] = $this->completeBillSale([lang('Sales.cash') => $this->billAmountDue()], '2041-02-11');

            $this->assertSame(to_currency('2.729'), $this->documentTotal($html));
            // Upstream stores payment amounts with two decimals, so a 3-decimal tender is saved rounded.
            $this->assertReportsMatchDocument($this->documentTotal($html), '2041-02-11', 'sales', paymentTotal: to_currency('2.730'));
        });
    }

    public function testPostComplete_ReconcilesEveryDocumentTemplateWithBillDiscount(): void
    {
        $cases = [
            'receipt_default' => ['sale', ['receipt_template' => 'receipt_default'], 'sales', 'receipt', 'receipt_email'],
            'receipt_short'   => ['sale', ['receipt_template' => 'receipt_short'], 'sales', 'receipt', 'receipt_email'],
            'invoice'         => ['sale_invoice', ['invoice_type' => 'invoice'], 'sales', 'invoice', 'invoice_email'],
            'tax_invoice'     => ['sale_invoice', ['invoice_type' => 'tax_invoice'], 'sales', 'invoice', 'invoice_email'],
            'quote'           => ['sale_quote', [], 'quotes', null, 'quote_email'],
            'work_order'      => ['sale_work_order', [], 'work_orders', null, 'work_order_email'],
        ];
        $day = 11;
        foreach ($cases as $template => [$mode, $settings, $reportType, $reprint, $emailView]) {
            $date = '2041-03-' . str_pad((string) ++$day, 2, '0', STR_PAD_LEFT);
            $this->withSettings($settings + ['tax_included' => '0', 'receipt_show_taxes' => '1'], function () use ($template, $mode, $reportType, $reprint, $emailView, $date): void {
                $employeeId = $this->createBillDiscountEmployee();
                $first = $this->createPricedItem(['VAT' => '10']);
                $second = $this->createPricedItem();
                $numbers = [
                    'sales_invoice_number' => 'BD-INV-' . uniqid(), 'sales_quote_number' => 'BD-Q-' . uniqid(),
                    'sales_work_order_number' => 'BD-WO-' . uniqid(), 'sales_price_work_orders' => '1',
                ];
                $this->buildBillCart($employeeId, $mode, [[$first, '19.99', '1'], [$second, '7.49', '3']], $numbers);
                $this->postBillDiscount('7.5', 'percent');
                $payments = $mode === 'sale_quote' ? [] : [lang('Sales.cash') => $this->billAmountDue()];

                [$html, $saleId] = $this->completeBillSale($payments, $date);

                $total = $this->documentTotal($html);
                $this->assertSame(to_currency('41.13'), $total, $template);
                $this->assertReportsMatchDocument($total, $date, $reportType, completed: $reprint !== null);
                if ($reprint !== null) {
                    $this->dropSaleTempTables();
                    $this->withSession(['person_id' => $employeeId, 'menu_group' => 'home']);
                    $this->assertSame($total, $this->documentTotal($this->get("/sales/$reprint/$saleId")->getBody()), "$template reprint");
                }
                $this->assertSame($total, $this->documentTotal($this->renderStoredDocument($employeeId, $saleId, $emailView)), "$template $emailView");
            });
        }
    }

    public function testPostEditItem_ConfirmsAndOffersReapplyOfClearedBillDiscount(): void
    {
        $employeeId = $this->createBillDiscountEmployee();
        $itemId = $this->createPricedItem();
        $this->buildBillCart($employeeId, 'sale', [[$itemId, '10.00', '2']]);
        $this->postBillDiscount('10', 'percent');
        $this->withPosUi(POS_UI_TRADITIONAL, function (): void {
            $this->assertStringContainsString('let billDiscountConfirm = true;', $this->get('/sales')->getBody());
            $this->withSession();
        });
        $this->withPosUi(POS_UI_MODERN, function (): void {
            $this->assertTrue($this->modernRegisterConfig($this->get('/sales')->getBody())['clearsBillDiscount']);
            $this->withSession();
        });

        $this->editBillLine(1, ['quantity' => '3'])->assertSee(lang('Sales.bill_discount_cleared'));

        $this->assertSame(0, bccomp((string) Services::session()->get('sales_cart')[1]['bill_discount'], '0', 4));
        $label = lang('Sales.bill_discount_reapply', ['10%']);
        $this->withPosUi(POS_UI_TRADITIONAL, function () use ($label): void {
            $register = $this->get('/sales');
            $this->withSession();
            $register->assertSee($label);
            $this->assertStringContainsString('let billDiscountConfirm = false;', $register->getBody());
        });
        $this->withPosUi(POS_UI_MODERN, function () use ($label): void {
            $modern = $this->get('/sales');
            $this->withSession();
            $modern->assertSee($label);
            $this->assertStringContainsString('data-pm-action="bill-discount-reapply" data-value="10" data-type="percent"', $modern->getBody());
        });
        $this->postBillDiscount('10', 'percent');
        $this->assertSame('3.00', Services::session()->get('sales_cart')[1]['bill_discount']);
        $this->assertNull(Services::session()->get('sales_bill_discount_reapply'));
        $this->get('/sales')->assertDontSee($label);
    }

    public function testPostEditItem_KeepsBillDiscountAndPaymentsWhenAmountsAreUnchanged(): void
    {
        foreach (['sale' => '1', 'return' => '-1'] as $mode => $quantity) {
            $employeeId = $this->createBillDiscountEmployee();
            $this->buildBillCart($employeeId, $mode, [[$this->createPricedItem(), '10.00', $quantity], [$this->createPricedItem(), '5.00', $quantity]]);
            $this->postBillDiscount('10', 'percent');
            $allocations = array_column(Services::session()->get('sales_cart'), 'bill_discount', 'line');
            $payments = ['Cash' => ['payment_type' => 'Cash', 'payment_amount' => bcmul('13.50', $quantity, 2), 'cash_refund' => 0, 'cash_adjustment' => 0]];

            foreach ([
                'other decimals' => ['quantity' => $quantity . '.000', 'price' => '10', 'discount' => '0.00'],
                'short decimals' => ['quantity' => $quantity, 'price' => '10.0', 'discount' => '0'],
                'name only'      => ['name' => 'Renamed line'],
                'description'    => ['description' => 'Gift wrapped'],
            ] as $case => $changes) {
                $this->withSession(array_merge($_SESSION, ['sales_payments' => $payments]));
                $response = $this->editBillLine(1, $changes);

                $session = Services::session();
                $response->assertDontSee(lang('Sales.bill_discount_cleared'));
                $this->assertSame($allocations, array_column($session->get('sales_cart'), 'bill_discount', 'line'), "$mode $case");
                $this->assertSame($payments, $session->get('sales_payments'), "$mode $case");
                $this->assertSame(0, bccomp((string) ($session->get('sales_bill_discount')['value'] ?? '0'), '10', 4), "$mode $case");
                $this->assertNull($session->get('sales_bill_discount_reapply'), "$mode $case");
            }
            $this->assertSame('Renamed line', Services::session()->get('sales_cart')[1]['name']);
        }
    }

    public function testPostEditItem_ClearsBillDiscountAndPaymentsWhenAnAmountChanges(): void
    {
        foreach ([['quantity' => '1.001'], ['price' => '10.01'], ['discount' => '1'], ['discount' => '1', 'discount_type' => (string) FIXED]] as $changes) {
            $employeeId = $this->createBillDiscountEmployee();
            $this->buildBillCart($employeeId, 'sale', [[$this->createPricedItem(), '10.00', '1']]);
            $this->postBillDiscount('10', 'percent');
            $this->withSession(array_merge($_SESSION, ['sales_payments' => ['Cash' => ['payment_type' => 'Cash', 'payment_amount' => '9.00', 'cash_refund' => 0, 'cash_adjustment' => 0]]]));

            $this->editBillLine(1, $changes)->assertSee(lang('Sales.bill_discount_cleared'));

            $session = Services::session();
            $this->assertSame(0, bccomp((string) $session->get('sales_cart')[1]['bill_discount'], '0', 4), json_encode($changes));
            $this->assertEmpty($session->get('sales_payments'), json_encode($changes));
        }
    }

    public function testPostEditItem_ClearsPaymentsWithoutBillDiscount(): void
    {
        $this->buildBillCart($this->createBillDiscountEmployee(), 'sale', [[$this->createPricedItem(), '10.00', '1']]);
        $this->withSession(array_merge($_SESSION, ['sales_payments' => ['Cash' => ['payment_type' => 'Cash', 'payment_amount' => '10.00', 'cash_refund' => 0, 'cash_adjustment' => 0]]]));

        $this->editBillLine(1, ['quantity' => '2']);

        $this->assertEmpty(Services::session()->get('sales_payments'));
    }

    private const APPROVALS_ON = [
        'approvals_enabled'         => '1',
        'approval_discount'         => '1',
        'approval_discount_percent' => '10',
        'approval_discount_amount'  => '0',
        'approval_returns'          => 'no_receipt',
        'approval_return_amount'    => '0',
    ];

    public function testPostComplete_AcceptsDiscountWhenApprovalsOff(): void
    {
        $this->withSettings(['approvals_enabled' => '0'] + self::APPROVALS_ON, function (): void {
            $cashierId = $this->createBillDiscountEmployee();
            $this->buildDiscountedCart($cashierId, '50');

            $this->completeBillSale([lang('Sales.cash') => $this->billAmountDue()], '2041-03-01');

            $this->assertSame(0, Database::connect()->table('approval_log')->where('requested_by', $cashierId)->countAllResults());
        });
    }

    public function testPostComplete_RequiresApprovalAboveDiscountLimit(): void
    {
        $this->withSettings(self::APPROVALS_ON, function (): void {
            $cashierId = $this->createBillDiscountEmployee();
            $this->buildDiscountedCart($cashierId, '20');

            [$response, $saleId] = $this->postApprovalComplete([]);

            $this->assertNull($saleId);
            $response->assertSee(lang('Approvals.title'));
            $response->assertSee('approval_username');
            $this->assertCount(1, Services::session()->get('sales_cart'));
        });
    }

    public function testPostComplete_AcceptsDiscountWithinLimit(): void
    {
        $this->withSettings(self::APPROVALS_ON, function (): void {
            $cashierId = $this->createBillDiscountEmployee();
            $this->buildDiscountedCart($cashierId, '10');

            $this->completeBillSale([lang('Sales.cash') => $this->billAmountDue()], '2041-03-02');

            $this->assertSame(0, Database::connect()->table('approval_log')->where('requested_by', $cashierId)->countAllResults());
        });
    }

    public function testPostComplete_AcceptsManagerApproval(): void
    {
        $this->withSettings(self::APPROVALS_ON, function (): void {
            $cashierId = $this->createBillDiscountEmployee();
            [$managerId, $managerName] = $this->createApprover();
            $this->buildDiscountedCart($cashierId, '20');

            [, $saleId] = $this->postApprovalComplete(['approval_username' => $managerName, 'approval_password' => 'password123', 'approval_reason' => 'Damaged box']);

            $this->assertNotNull($saleId);
            $row = Database::connect()->table('approval_log')->where('sale_id', $saleId)->get()->getRowArray();
            $this->assertSame('discount', $row['action']);
            $this->assertSame('approved', $row['outcome']);
            $this->assertSame($cashierId, (int) $row['requested_by']);
            $this->assertSame($managerId, (int) $row['approved_by']);
            $this->assertSame('Damaged box', $row['reason']);
            $this->assertSame(0, bccomp((string) $row['amount'], '20', 2));
        });
    }

    public function testPostComplete_RejectsWrongManagerPassword(): void
    {
        $this->withSettings(self::APPROVALS_ON, function (): void {
            $cashierId = $this->createBillDiscountEmployee();
            [, $managerName] = $this->createApprover();
            $this->buildDiscountedCart($cashierId, '20');

            [$response, $saleId] = $this->postApprovalComplete(['approval_username' => $managerName, 'approval_password' => 'wrong']);

            $this->assertNull($saleId);
            $response->assertSee(lang('Approvals.invalid'));
            $row = Database::connect()->table('approval_log')->where('requested_by', $cashierId)->get()->getRowArray();
            $this->assertSame('failed_auth', $row['outcome']);
            $this->assertNull($row['sale_id']);
        });
    }

    public function testPostComplete_RejectsApproverWithoutGrant(): void
    {
        $this->withSettings(self::APPROVALS_ON, function (): void {
            $cashierId = $this->createBillDiscountEmployee();
            $otherId = $this->createBillDiscountEmployee();
            $otherName = Database::connect()->table('employees')->where('person_id', $otherId)->get()->getRow()->username;
            $this->buildDiscountedCart($cashierId, '20');

            [$response, $saleId] = $this->postApprovalComplete(['approval_username' => $otherName, 'approval_password' => 'password123']);

            $this->assertNull($saleId);
            $response->assertSee(lang('Approvals.not_allowed'));
        });
    }

    public function testPostComplete_RejectsCashierApprovingOwnSale(): void
    {
        $this->withSettings(self::APPROVALS_ON, function (): void {
            $cashierId = $this->createBillDiscountEmployee();
            $cashierName = Database::connect()->table('employees')->where('person_id', $cashierId)->get()->getRow()->username;
            $this->buildDiscountedCart($cashierId, '20');

            [$response, $saleId] = $this->postApprovalComplete(['approval_username' => $cashierName, 'approval_password' => 'password123']);

            $this->assertNull($saleId);
            $response->assertSee(lang('Approvals.own_sale'));
        });
    }

    public function testPostComplete_LogsApproverOwnSale(): void
    {
        $this->withSettings(self::APPROVALS_ON, function (): void {
            [$managerId] = $this->createApprover();
            $this->buildDiscountedCart($managerId, '20');

            [, $saleId] = $this->completeBillSale([lang('Sales.cash') => $this->billAmountDue()], '2041-03-03');

            $row = Database::connect()->table('approval_log')->where('sale_id', $saleId)->get()->getRowArray();
            $this->assertSame('self', $row['outcome']);
            $this->assertSame($managerId, (int) $row['approved_by']);
        });
    }

    public function testPostComplete_RequiresApprovalForBillDiscount(): void
    {
        $this->withSettings(self::APPROVALS_ON, function (): void {
            $cashierId = $this->createBillDiscountEmployee();
            $this->buildBillCart($cashierId, 'sale', [[$this->createPricedItem(), '100.00', '1']]);
            $this->postBillDiscount('15', 'percent');

            [$response, $saleId] = $this->postApprovalComplete([]);

            $this->assertNull($saleId);
            $response->assertSee(lang('Approvals.title'));
        });
    }

    public function testPostComplete_RequiresApprovalForReturnWithoutReceipt(): void
    {
        $this->withSettings(self::APPROVALS_ON, function (): void {
            $cashierId = $this->createBillDiscountEmployee();
            $this->buildBillCart($cashierId, 'return', [[$this->createPricedItem(), '40.00', '-1']]);

            [$response, $saleId] = $this->postApprovalComplete([]);

            $this->assertNull($saleId);
            $response->assertSee(lang('Approvals.title'));
        });
    }

    public function testPostComplete_AcceptsReturnWithReceipt(): void
    {
        $cashierId = $this->createBillDiscountEmployee();
        $this->buildBillCart($cashierId, 'sale', [[$this->createPricedItem(), '40.00', '1']]);
        [, $saleId] = $this->completeBillSale([lang('Sales.cash') => $this->billAmountDue()], '2041-03-04');

        $this->withSettings(self::APPROVALS_ON, function () use ($cashierId, $saleId): void {
            $this->startReceiptReturn($cashierId, $saleId);
            $this->assertSame($saleId, Services::session()->get('sales_cart')[1]['return_receipt']['sale_id']);

            [, $returnId] = $this->completeBillSale([lang('Sales.cash') => $this->billAmountDue()], '2041-03-05');

            $this->assertSame(0, Database::connect()->table('approval_log')->where('sale_id', $returnId)->countAllResults());
        });
    }

    public function testPostComplete_TakesBackDoublePointsOnReceiptReturn(): void
    {
        $customerId = $this->createRewardCustomer(50, 1);
        $points     = static fn (): float => (float) model(Customer::class)->get_info($customerId)->points;
        $cashierId  = $this->createBillDiscountEmployee();
        $rules      = ['customer_reward_enable' => '1', 'loyalty_earn_mode' => 'amount', 'loyalty_spend_per_point' => '100', 'loyalty_tiers' => '0', 'loyalty_expiry_months' => '0'];
        $today      = Time::now(config(OSPOS::class)->settings['timezone'])->format('Y-m-d');

        $this->withSettings($rules + ['loyalty_double_from' => $today, 'loyalty_double_to' => $today], function () use ($cashierId, $customerId, $points, &$saleId): void {
            $this->buildBillCart($cashierId, 'sale', [[$this->createPricedItem(), '400.00', '1']], ['sales_customer' => $customerId]);
            [$receipt, $saleId] = $this->completeBillSale([lang('Sales.cash') => $this->billAmountDue()], '2041-03-04');
            $this->assertSame(58.0, $points());
            $this->assertStringContainsString(lang('Sales.rewards_double_earned'), $receipt);
        });

        $this->withSettings($rules + ['loyalty_double_from' => '', 'loyalty_double_to' => ''], function () use ($cashierId, $saleId, $points): void {
            $this->startReceiptReturn($cashierId, $saleId);
            $this->completeBillSale([lang('Sales.cash') => $this->billAmountDue()], '2041-03-05');
            $this->assertSame(50.0, $points());
        });
    }

    public function testPostComplete_IgnoresApprovalsForQuotes(): void
    {
        $this->withSettings(self::APPROVALS_ON, function (): void {
            $cashierId = $this->createBillDiscountEmployee();
            $this->buildBillCart($cashierId, 'sale_quote', [[$this->createPricedItem(), '100.00', '1']]);
            $this->editBillLine(1, ['discount' => '50']);

            [$response, $saleId] = $this->postApprovalComplete([]);

            $this->assertNotNull($saleId);
            $response->assertDontSee(lang('Approvals.title'));
        });
    }

    public function testGetCustomerDisplay_RejectsWhenTurnedOff(): void
    {
        $this->withSettings(['customer_display_enabled' => '0'], function (): void {
            $this->loginAs($this->createCashierEmployee());

            $this->expectException(PageNotFoundException::class);
            $this->get('/sales/customerDisplay');
        });
    }

    public function testGetCustomerDisplay_AcceptsWelcomeScreenWithoutAppShell(): void
    {
        $this->withSettings(['customer_display_enabled' => '1', 'customer_display_message' => 'Hello <b>friends</b>'], function (): void {
            $this->loginAs($this->createCashierEmployee());

            $response = $this->get('/sales/customerDisplay');

            $response->assertStatus(200);
            $body = $response->getBody();
            $this->assertStringContainsString('id="customer-display" data-phase="idle"', $body);
            $this->assertStringContainsString('Hello &lt;b&gt;friends&lt;/b&gt;', $body);
            $this->assertStringContainsString(base_url('css/customer_display.css?v=3'), $body);
            $this->assertStringContainsString(base_url('js/customer_display.js?v=4'), $body);
            $this->assertStringContainsString(site_url('sales/customerDisplayState'), $body);
            $this->assertStringNotContainsString('app-shell-rail', $body);
            $this->assertStringNotContainsString('customer_display_link.js', $body);
        });
    }

    public function testGetCustomerDisplay_AcceptsFullscreenSetting(): void
    {
        $this->loginAs($this->createCashierEmployee());

        $this->withSettings(['customer_display_enabled' => '1', 'customer_display_fullscreen' => '1'], function (): void {
            $body = $this->get('/sales/customerDisplay')->getBody();

            $this->assertStringContainsString('"fullscreen":true', $body);
            $this->assertStringContainsString(lang('Sales.pos_display_fullscreen_tap'), $body);
        });
        $this->withSettings(['customer_display_enabled' => '1', 'customer_display_fullscreen' => '0'], function (): void {
            $this->assertStringContainsString('"fullscreen":false', $this->get('/sales/customerDisplay')->getBody());
        });
    }

    public function testGetCustomerDisplayState_RejectsWhenTurnedOff(): void
    {
        $this->withSettings(['customer_display_enabled' => '0'], function (): void {
            $this->loginAs($this->createCashierEmployee());

            $response = $this->get('/sales/customerDisplayState');

            $response->assertStatus(404);
            $this->assertSame('off', json_decode($response->getJSON(), true)['phase']);
        });
    }

    public function testGetCustomerDisplayState_AcceptsCartLinesAndTotals(): void
    {
        $this->withSettings(['customer_display_enabled' => '1'], function (): void {
            $cashierId = $this->createBillDiscountEmployee();
            $this->buildBillCart($cashierId, 'sale', [[$this->createPricedItem(), '100.00', '2'], [$this->createPricedItem(), '25.00', '1']]);
            $this->editBillLine(1, ['discount' => '10', 'discount_type' => (string) PERCENT]);
            $due = $this->billAmountDue();

            $state = json_decode($this->get('/sales/customerDisplayState')->getJSON(), true);

            $this->assertSame('sale', $state['phase']);
            $this->assertFalse($state['is_return']);
            $this->assertSame([1, 2], array_column($state['items'], 'line'));
            $this->assertSame(2, $state['latest']);
            $this->assertSame('10%', $state['items'][0]['discount']);
            $this->assertSame(to_currency('180'), $state['items'][0]['total']);
            $this->assertNull($state['items'][1]['discount']);
            $this->assertSame(to_currency('225'), $state['subtotal']);
            $this->assertSame(to_currency('20'), $state['discount']);
            $this->assertSame(to_currency($due), $state['total']);
            $this->assertNull($state['paid']);
            $this->assertNull($state['customer']);
            $this->assertSame(['line', 'name', 'quantity', 'price', 'discount', 'total'], array_keys($state['items'][0]));
        });
    }

    public function testGetCustomerDisplayState_AcceptsMemberEntryOnlyDuringSaleWithoutCustomer(): void
    {
        $on = ['customer_display_enabled' => '1', 'customer_display_member' => '1', 'customer_reward_enable' => '1'];
        $this->buildBillCart($this->createBillDiscountEmployee(), 'sale', [[$this->createPricedItem(), '100.00', '1']]);
        $state = fn (array $settings): array => $this->displayState($settings);

        $this->assertTrue($state($on)['member_entry']);
        $this->assertFalse($state(['customer_display_member' => '0'] + $on)['member_entry']);
        $this->assertFalse($state(['customer_reward_enable' => '0'] + $on)['member_entry']);

        $customerId = $this->createRewardCustomer(15.5, 2);
        $this->withSession(array_merge($_SESSION, ['sales_customer' => $customerId]));

        $this->assertFalse($state($on)['member_entry']);
        $this->assertSame(['name' => 'Loyal C.', 'points' => '15.5'], $state($on)['customer']);
        $this->assertSame('Loyal Customer', $state(['customer_display_member' => '0'] + $on)['customer']['name']);
    }

    private function displayState(array $settings): array
    {
        $state = [];
        $this->withSettings($settings, function () use (&$state): void {
            $state = json_decode($this->get('/sales/customerDisplayState')->getJSON(), true);
        });

        return $state;
    }

    public function testGetCustomerDisplayState_AcceptsCompletedSaleForThanks(): void
    {
        $this->withSettings(['customer_display_enabled' => '1'], function (): void {
            $cashierId = $this->createBillDiscountEmployee();
            $this->buildBillCart($cashierId, 'sale', [[$this->createPricedItem(), '40.00', '1']]);
            $due = $this->billAmountDue();
            $paid = bcadd($due, '10', 2);
            [, $saleId] = $this->completeBillSale([lang('Sales.cash') => $paid], '2041-05-01');

            $state = json_decode($this->get('/sales/customerDisplayState')->getJSON(), true);

            $this->assertSame('done', $state['phase']);
            $this->assertSame($saleId, $state['done']['sale']);
            $this->assertSame(to_currency($due), $state['done']['total']);
            $this->assertSame(to_currency($paid), $state['done']['paid']);
            $this->assertSame(to_currency('10'), $state['done']['change']);
        });
    }

    public function testPostComplete_RejectsDisplayTotalsWhenTurnedOff(): void
    {
        $this->withSettings(['customer_display_enabled' => '0'], function (): void {
            $cashierId = $this->createBillDiscountEmployee();
            $this->buildBillCart($cashierId, 'sale', [[$this->createPricedItem(), '40.00', '1']]);
            $this->completeBillSale([lang('Sales.cash') => $this->billAmountDue()], '2041-05-02');

            $this->assertNull(Services::session()->get('customer_display_done'));
        });
    }

    public function testGetIndex_AcceptsCustomerDisplayLinkOnlyWhenTurnedOn(): void
    {
        $this->loginAs($this->createCashierEmployee());

        $this->withSettings(['customer_display_enabled' => '1'], function (): void {
            $body = $this->get('/sales')->getBody();

            $this->assertStringContainsString(base_url('js/customer_display_link.js?v=4'), $body);
            $this->assertStringContainsString('data-url="' . site_url('sales/customerDisplay') . '"', $body);
            $this->assertStringContainsString('data-auto-open="0"', $body);
        });
        $this->withSettings(['customer_display_enabled' => '1', 'customer_display_auto_open' => '1', 'customer_display_fullscreen' => '1'], function (): void {
            $body = $this->get('/sales')->getBody();

            $this->assertStringContainsString('data-auto-open="1"', $body);
            $this->assertStringContainsString('data-fullscreen="1"', $body);
        });
        $this->withSettings(['customer_display_enabled' => '0'], function (): void {
            $this->assertStringNotContainsString('customer_display_link.js', $this->get('/sales')->getBody());
        });
    }

    private function buildDiscountedCart(int $employeeId, string $discountPercent): void
    {
        $this->buildBillCart($employeeId, 'sale', [[$this->createPricedItem(), '100.00', '1']]);
        $this->editBillLine(1, ['discount' => $discountPercent, 'discount_type' => (string) PERCENT]);
    }

    /**
     * @return array{0: int, 1: string} The approver's person id and username.
     */
    private function createApprover(): array
    {
        $username = 'approver_' . uniqid();
        $personId = $this->createEmployee(
            first_name: 'Shift',
            last_name:  'Manager',
            email:      'approver.' . uniqid() . '@test.com',
            username:   $username,
            grants: [
                ['permission_id' => 'sales', 'menu_group' => 'home'],
                ['permission_id' => 'sales_stock', 'menu_group' => 'home'],
                ['permission_id' => 'sales_change_price', 'menu_group' => 'home'],
                ['permission_id' => 'sales_approve', 'menu_group' => '--'],
            ],
        );

        return [$personId, $username];
    }

    /**
     * Pays the amount due and posts the completion, with approval fields when given.
     *
     * @return array{0: TestResponse, 1: ?int} The response and the new sale id, or null when nothing was saved.
     */
    private function postApprovalComplete(array $approval): array
    {
        $due = $this->billAmountDue();
        $this->withSession(array_merge($this->session, ['sales_payments' => [
            lang('Sales.cash') => ['payment_type' => lang('Sales.cash'), 'payment_amount' => $due, 'cash_refund' => 0, 'cash_adjustment' => 0, 'reference_code' => null],
        ]]));
        $db = Database::connect();
        $before = (int) $db->table('sales')->selectMax('sale_id')->get()->getRow()->sale_id;
        $this->dropSaleTempTables();

        $response = $this->post('/sales/complete', $approval);

        $response->assertStatus(200);
        $this->withSession();
        $after = (int) $db->table('sales')->selectMax('sale_id')->get()->getRow()->sale_id;

        return [$response, $after > $before ? $after : null];
    }

    private const SALE_TEMP_TABLES = ['sales_items_taxes_temp', 'sales_payments_temp', 'sales_items_temp', 'sales_report_payments_temp', 'sumpay_taxes_temp', 'sumpay_items_temp', 'sumpay_payments_temp'];

    private function dropSaleTempTables(): void
    {
        $db = Database::connect();
        foreach (self::SALE_TEMP_TABLES as $table) {
            $db->query('DROP TEMPORARY TABLE IF EXISTS ' . $db->prefixTable($table));
        }
    }

    private function withSettings(array $settings, callable $test): void
    {
        $config = config(OSPOS::class);
        $previous = [];
        foreach ($settings as $key => $value) {
            $previous[$key] = array_key_exists($key, $config->settings) ? [$config->settings[$key]] : null;
            $config->settings[$key] = $value;
        }
        $scale = bcscale();
        try {
            $test();
        } finally {
            foreach ($previous as $key => $value) {
                if ($value === null) {
                    unset($config->settings[$key]);
                } else {
                    $config->settings[$key] = $value[0];
                }
            }
            bcscale($scale);
        }
    }

    private function createBillDiscountEmployee(): int
    {
        return $this->createEmployee(
            first_name: 'Bill',
            last_name:  'Discount',
            email:      'bill.discount.' . uniqid() . '@test.com',
            username:   'bill_discount_' . uniqid(),
            grants: [
                ['permission_id' => 'sales', 'menu_group' => 'home'],
                ['permission_id' => 'sales_stock', 'menu_group' => 'home'],
                ['permission_id' => 'sales_change_price', 'menu_group' => 'home'],
                ['permission_id' => 'reports_sales', 'menu_group' => 'home'],
            ],
        );
    }

    private function createPricedItem(array $taxes = [], ?int $taxCategoryId = null): int
    {
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $db = Database::connect();
        if ($taxCategoryId !== null) {
            $db->table('items')->where('item_id', $itemId)->update(['tax_category_id' => $taxCategoryId]);
        }
        foreach ($taxes as $name => $percent) {
            $db->table('items_taxes')->insert(['item_id' => $itemId, 'name' => $name, 'percent' => $percent]);
        }

        return $itemId;
    }

    private function createAddressedCustomer(): int
    {
        $db = Database::connect();
        $db->table('people')->insert([
            'first_name' => 'Destination', 'last_name' => 'Customer', 'phone_number' => '555-0400',
            'email' => 'destination-' . uniqid() . '@test.com', 'address_1' => '1 Main Street', 'address_2' => '',
            'city' => 'Springfield', 'state' => 'Lakes', 'zip' => '12345', 'country' => '', 'comments' => '',
        ]);
        $personId = (int) $db->insertID();
        $db->table('customers')->insert(['person_id' => $personId, 'employee_id' => 1, 'taxable' => 1]);

        return $personId;
    }

    /**
     * @return array{0: int, 1: int} Tax code and tax category: 5% state tax, then 10% city tax on the price plus the state tax.
     */
    private function createCascadingTaxCode(): array
    {
        $db = Database::connect();
        $unique = uniqid();
        $db->table('tax_codes')->insert(['tax_code' => 'BD' . substr($unique, -8), 'tax_code_name' => 'Cascade', 'city' => "City $unique", 'state' => "State $unique"]);
        $codeId = (int) $db->insertID();
        $db->table('tax_categories')->insert(['tax_category' => 'Cascade ' . $unique, 'tax_group_sequence' => 0]);
        $categoryId = (int) $db->insertID();
        foreach ([['ST5', '5', 0], ['CT10', '10', 1]] as [$group, $rate, $cascade]) {
            $db->table('tax_jurisdictions')->insert([
                'jurisdiction_name' => "$group $unique", 'tax_group' => $group, 'tax_type' => Tax_lib::TAX_TYPE_EXCLUDED,
                'reporting_authority' => 'Test', 'tax_group_sequence' => $cascade, 'cascade_sequence' => $cascade,
            ]);
            $db->table('tax_rates')->insert([
                'rate_tax_code_id' => $codeId, 'rate_tax_category_id' => $categoryId, 'rate_jurisdiction_id' => (int) $db->insertID(),
                'tax_rate' => $rate, 'tax_rounding_code' => Rounding_mode::HALF_UP,
            ]);
        }

        return [$codeId, $categoryId];
    }

    /**
     * @param list<array{0: int, 1: string, 2: string}> $lines Item id, price and quantity of each line.
     */
    private function buildBillCart(int $employeeId, string $mode, array $lines, array $session = []): void
    {
        $this->dropSaleTempTables();
        $this->withSession(array_merge(['person_id' => $employeeId, 'menu_group' => 'home', 'sale_id' => NEW_ENTRY, 'sales_mode' => $mode], $session));
        foreach ($lines as $index => [$itemId, $price, $quantity]) {
            $this->post('/sales/add', ['item' => (string) $itemId])->assertStatus(200);
            $this->withSession();
            $this->editBillLine($index + 1, ['price' => $price, 'quantity' => $quantity, 'discount' => '0']);
        }
        $this->assertCount(count($lines), Services::session()->get('sales_cart'));
    }

    private function editBillLine(int $line, array $changes): TestResponse
    {
        $item = Services::session()->get('sales_cart')[$line];
        $response = $this->post('/sales/editItem/' . $line, array_merge([
            'price'         => (string) $item['price'],
            'quantity'      => (string) $item['quantity'],
            'discount'      => (string) $item['discount'],
            'discount_type' => (string) $item['discount_type'],
            'location'      => (string) $item['item_location'],
            'description'   => (string) $item['description'],
            'serialnumber'  => '',
        ], $changes));
        $response->assertStatus(200);
        $this->withSession();

        return $response;
    }

    private function postBillDiscount(string $value, string $type): TestResponse
    {
        $response = $this->post('/sales/applyBillDiscount', ['bill_discount_value' => $value, 'bill_discount_type' => $type]);
        $response->assertStatus(200);
        $this->withSession();

        return $response;
    }

    private function startReceiptReturn(int $employeeId, int $saleId): void
    {
        $this->withSession(['person_id' => $employeeId, 'menu_group' => 'home', 'sale_id' => NEW_ENTRY, 'sales_mode' => 'return']);
        $this->post('/sales/add', ['item' => 'POS ' . $saleId])->assertStatus(200);
        $this->withSession();
    }

    private function billAmountDue(): string
    {
        return (new Sale_lib())->get_amount_due();
    }

    /**
     * @return array{0: string, 1: int} The printed document and the saved sale id, moved to the given day.
     */
    private function completeBillSale(array $payments, string $date): array
    {
        $rows = [];
        foreach ($payments as $type => $amount) {
            $rows[$type] = ['payment_type' => $type, 'payment_amount' => $amount, 'cash_refund' => 0, 'cash_adjustment' => 0, 'reference_code' => null];
        }
        $this->withSession(array_merge($this->session, ['sales_payments' => $rows]));
        $db = Database::connect();
        $before = (int) $db->table('sales')->selectMax('sale_id')->get()->getRow()->sale_id;
        $this->dropSaleTempTables();

        $response = $this->post('/sales/complete');

        $response->assertStatus(200);
        $saleId = (int) $db->table('sales')->selectMax('sale_id')->get()->getRow()->sale_id;
        $this->assertGreaterThan($before, $saleId, strip_tags($response->getBody()));
        $db->table('sales')->where('sale_id', $saleId)->update(['sale_time' => $date . ' 12:00:00']);
        $this->withSession();

        return [$response->getBody(), $saleId];
    }

    private function documentTotal(string $html): string
    {
        $document = new DOMDocument();
        @$document->loadHTML($html);
        $xpath = new DOMXPath($document);
        $node = $xpath->query('//*[@id="total"]')->item(0)
            ?? $xpath->query('//tr[td[normalize-space(.)="' . lang('Sales.total') . '"]]/td[last()]')->item(0);
        $this->assertNotNull($node, 'The document shows no total.');

        return trim($node->textContent);
    }

    private function renderStoredDocument(int $employeeId, int $saleId, string $view): string
    {
        $this->dropSaleTempTables();
        $_SESSION['person_id'] = $employeeId;
        $controller = new Sales();
        $controller->initController(Services::request(), Services::response(), Services::logger());
        $data = (new ReflectionMethod(Sales::class, '_load_sale_data'))->invoke($controller, $saleId);

        return view('sales/' . $view, $data + ['img_tag' => '', 'mimetype' => '', 'barcode' => '']);
    }

    private function modernRegisterConfig(string $html): array
    {
        $document = new DOMDocument();
        @$document->loadHTML($html);
        $node = (new DOMXPath($document))->query('//script[contains(@class, "pm-config")]')->item(0);
        $this->assertNotNull($node);

        return json_decode($node->textContent, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Runs the sales, detailed sales, item, payment, tax and discount reports for one day and checks them against
     * the total printed on the document and the allocations saved for that day.
     *
     * @return array{tax: string, bill_discount: string}
     */
    private function assertReportsMatchDocument(string $documentTotal, string $date, string $saleType, bool $completed = true, bool $oneTaxPerLine = true, ?string $paymentTotal = null): array
    {
        $inputs = ['start_date' => $date, 'end_date' => $date, 'location_id' => 'all', 'sale_type' => $saleType, 'definition_ids' => [], 'discount_type' => FIXED];
        $sum = static function (array $rows, string $column): string {
            $total = '0';
            foreach ($rows as $row) {
                $total = bcadd($total, (string) ($row[$column] ?? '0'), 8);
            }
            return $total;
        };
        $db = Database::connect();
        $statuses = $completed ? [COMPLETED] : [SUSPENDED];
        $types = match ($saleType) {
            'returns' => [SALE_TYPE_RETURN],
            'sales' => [SALE_TYPE_POS, SALE_TYPE_INVOICE],
            'quotes' => [SALE_TYPE_QUOTE],
            'work_orders' => [SALE_TYPE_WORK_ORDER],
            default => [SALE_TYPE_POS, SALE_TYPE_INVOICE, SALE_TYPE_RETURN],
        };
        $allocated = (string) ($db->table('sales_items AS sales_items')->selectSum('sales_items.bill_discount', 'total')
            ->join('sales AS sales', 'sales.sale_id = sales_items.sale_id')
            ->where('DATE(sales.sale_time)', $date)->whereIn('sales.sale_status', $statuses)->whereIn('sales.sale_type', $types)
            ->get()->getRow()->total ?? '0');

        $this->dropSaleTempTables();
        $summary = (new Summary_sales())->getSummaryData($inputs);
        $this->assertSame($documentTotal, to_currency((string) $summary['total']), 'Summary sales report');
        $this->dropSaleTempTables();
        $detailed = new Detailed_sales();
        $detailed->create($inputs);
        $this->assertSame($documentTotal, to_currency($sum($detailed->getData($inputs)['summary'], 'total')), 'Detailed sales report');
        $billDiscount = '0';
        foreach ([FIXED, PERCENT] as $discountType) {
            $this->dropSaleTempTables();
            $rows = (new Summary_discounts())->getData(['discount_type' => $discountType] + $inputs);
            $billDiscount = bcadd($billDiscount, $sum(array_filter($rows, static fn (array $row): bool => str_contains($row['discount'], lang('Sales.bill_discount'))), 'total'), 8);
        }
        $this->assertSame(0, bccomp($allocated, $billDiscount, 4), 'Discount report');

        if ($completed) {
            $this->dropSaleTempTables();
            $items = new Detailed_item_sales();
            $itemInputs = ['discount_type' => 'all'] + $inputs;
            $items->create($itemInputs);
            $itemRows = $items->getData($itemInputs);
            $this->assertSame($documentTotal, to_currency($sum($itemRows, 'total')), 'Detailed item report');
            $this->assertSame(0, bccomp($allocated, $sum($itemRows, 'bill_discount'), 4), 'Item report bill discount');
            $this->dropSaleTempTables();
            $payments = array_filter((new Summary_payments())->getData($inputs), static fn (array $row): bool => $row['trans_group'] === lang('Reports.trans_payments'));
            $this->assertSame($paymentTotal ?? $documentTotal, to_currency($sum($payments, 'trans_amount')), 'Payment report');
            $this->dropSaleTempTables();
            $taxes = (new Summary_taxes())->getData($inputs);
            $this->assertSame(to_currency((string) $summary['tax']), to_currency($sum($taxes, 'tax')), 'Tax report tax');
            if ($oneTaxPerLine) {
                $this->assertSame($documentTotal, to_currency($sum($taxes, 'total')), 'Tax report total');
            }
        }

        return ['tax' => (string) $summary['tax'], 'bill_discount' => $billDiscount];
    }

    /**
     * @return array{0: array<string, mixed>, 1: int} the JSON answer and the customer on the sale
     */
    private function selectMember(array $post, bool $rewards = true, int $defaultPackage = 2): array
    {
        $config   = config(OSPOS::class);
        $previous = $config->settings;
        $config->settings['customer_reward_enable']  = $rewards ? '1' : '0';
        $config->settings['loyalty_default_package'] = (string) $defaultPackage;
        $config->settings['pos_ui']                  = 'modern';

        try {
            $response = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
                ->post('/sales/selectMember', $post + ['register_fragment' => '1']);
            $response->assertStatus(200);

            return [json_decode($response->response()->getBody(), true), (int) (session('sales_customer') ?? NEW_ENTRY)];
        } finally {
            $config->settings = $previous;
        }
    }

    private function uniqueMobile(): string
    {
        return '07' . random_int(10000000, 89999999);
    }

    public function testPostSelectMember_AcceptsKnownNumberInAnyFormat(): void
    {
        $this->loginAs($this->createCashierEmployee());
        $mobile     = $this->uniqueMobile();
        $customerId = $this->createRewardCustomer();
        Database::connect()->table('customers')->where('person_id', $customerId)->update(['mobile' => '+94' . substr($mobile, 1)]);

        [, $selected] = $this->selectMember(['mobile' => '+94 ' . substr($mobile, 1, 2) . ' ' . substr($mobile, 3)]);

        $this->assertSame($customerId, $selected);
        $this->assertSame('2', (string) model(Customer::class)->get_info($customerId)->package_id);
    }

    public function testPostSelectMember_RequiresConfirmationForUnknownNumber(): void
    {
        $this->loginAs($this->createCashierEmployee());
        $mobile = $this->uniqueMobile();

        [$answer, $selected] = $this->selectMember(['mobile' => $mobile]);

        $this->assertSame($mobile, $answer['unknown_mobile']);
        $this->assertSame(NEW_ENTRY, $selected);
        $this->assertNull(model(Customer::class)->findByMobile('+94' . substr($mobile, 1)));
    }

    public function testPostSelectMember_AcceptsNewMemberWithoutName(): void
    {
        $this->loginAs($this->createCashierEmployee());
        $mobile = $this->uniqueMobile();

        [, $selected] = $this->selectMember(['mobile' => $mobile, 'enroll' => '1', 'name' => ' ']);

        $member = model(Customer::class)->get_info($selected);
        $this->assertSame($selected, model(Customer::class)->findByMobile('+94' . substr($mobile, 1)));
        $this->assertSame(lang('Customers.member'), $member->first_name);
        $this->assertSame(substr($mobile, -4), $member->last_name);
        $this->assertSame($mobile, $member->phone_number);
        $this->assertSame('2', (string) $member->package_id);
        $this->assertSame(0.0, (float) $member->points);
    }

    public function testPostSelectMember_WarnsWhenNoPackageIsChosen(): void
    {
        $this->loginAs($this->createCashierEmployee());

        [$answer, $selected] = $this->selectMember(['mobile' => $this->uniqueMobile(), 'enroll' => '1', 'name' => 'Nimal Perera'], true, 0);

        $this->assertSame('Perera', model(Customer::class)->get_info($selected)->last_name);
        $this->assertStringContainsString(esc(lang('Sales.pos_member_no_package')), $answer['register']);
    }

    public function testPostSelectMember_RejectsInvalidNumberAndEnrollingWhenRewardsAreOff(): void
    {
        $this->loginAs($this->createCashierEmployee());

        [, $selected] = $this->selectMember(['mobile' => '0112345678', 'enroll' => '1']);
        $this->assertSame(NEW_ENTRY, $selected);

        $mobile       = $this->uniqueMobile();
        [, $selected] = $this->selectMember(['mobile' => $mobile, 'enroll' => '1'], false);
        $this->assertSame(NEW_ENTRY, $selected);
        $this->assertNull(model(Customer::class)->findByMobile('+94' . substr($mobile, 1)));
    }

    public function testPostSelectCustomer_RemovesPointsPaymentOfPreviousCustomer(): void
    {
        $first  = $this->createRewardCustomer(50, 2);
        $second = $this->createRewardCustomer(50, 2);
        $this->loginAs($this->createCashierEmployee());
        $payment = ['payment_type' => lang('Sales.rewards'), 'payment_amount' => '50', 'cash_refund' => 0, 'cash_adjustment' => 0, 'reference_code' => null];
        $this->withSession(array_merge($this->session, ['sales_customer' => $first, 'sales_payments' => [lang('Sales.rewards') => $payment]]));

        $this->post('/sales/selectCustomer', ['customer' => $second]);

        $this->assertSame($second, (int) session('sales_customer'));
        $this->assertArrayNotHasKey(lang('Sales.rewards'), session('sales_payments') ?? []);
    }

    private const REWARD_RULES = [
        'customer_reward_enable'     => '1',
        'approvals_enabled'          => '0',
        'loyalty_earn_mode'          => 'amount',
        'loyalty_spend_per_point'    => '100',
        'loyalty_point_value'        => '1',
        'loyalty_redeem_min_points'  => '100',
        'loyalty_redeem_max_percent' => '50',
        'loyalty_redeem_approval'    => '0',
    ];

    /**
     * @return array{0: int, 1: int} The cashier and the customer.
     */
    private function buildRewardCart(float $points, string $price = '1000.00'): array
    {
        $cashierId  = $this->createBillDiscountEmployee();
        $customerId = $this->createRewardCustomer($points, 2);
        $this->buildBillCart($cashierId, 'sale', [[$this->createPricedItem(), $price, '1']]);
        $this->withSession(array_merge($this->session, ['sales_customer' => $customerId]));

        return [$cashierId, $customerId];
    }

    private function payWithPoints(string $amount): TestResponse
    {
        $response = $this->post('/sales/addPayment', ['payment_type' => lang('Sales.rewards'), 'amount_tendered' => $amount]);
        $response->assertStatus(200);
        $this->withSession();

        return $response;
    }

    private function pointsPayment(): ?float
    {
        $payment = session('sales_payments')[lang('Sales.rewards')] ?? null;

        return $payment === null ? null : (float) $payment['payment_amount'];
    }

    /**
     * @return array{0: TestResponse, 1: ?int} The response and the new sale id, or null when nothing was saved.
     */
    private function completeWithPoints(float $points, float $cash, array $post = []): array
    {
        $rows = [];
        foreach ([lang('Sales.rewards') => $points, lang('Sales.cash') => $cash] as $type => $amount) {
            $rows[$type] = ['payment_type' => $type, 'payment_amount' => (string) $amount, 'cash_refund' => 0, 'cash_adjustment' => 0, 'reference_code' => null];
        }
        $this->withSession(array_merge($this->session, ['sales_payments' => $rows]));
        $db     = Database::connect();
        $before = (int) $db->table('sales')->selectMax('sale_id')->get()->getRow()->sale_id;
        $this->dropSaleTempTables();

        $response = $this->post('/sales/complete', $post);

        $response->assertStatus(200);
        $this->withSession();
        $after = (int) $db->table('sales')->selectMax('sale_id')->get()->getRow()->sale_id;

        return [$response, $after > $before ? $after : null];
    }

    public function testPostAddPayment_LimitsPointsToShareOfBill(): void
    {
        $this->withSettings(self::REWARD_RULES, function (): void {
            $this->buildRewardCart(800);

            $this->payWithPoints('1000');
            $this->assertSame(500.0, $this->pointsPayment());

            $this->payWithPoints('500')->assertSee('at most');
            $this->assertSame(500.0, $this->pointsPayment());
        });
    }

    public function testPostAddPayment_AcceptsSmallerPointsAmount(): void
    {
        $this->withSettings(self::REWARD_RULES, function (): void {
            $this->buildRewardCart(800);

            $this->payWithPoints('150');

            $this->assertSame(150.0, $this->pointsPayment());
        });
    }

    public function testPostAddPayment_RejectsPointsBelowMinimum(): void
    {
        $this->withSettings(self::REWARD_RULES, function (): void {
            $this->buildRewardCart(800);
            $this->payWithPoints('99')->assertSee('At least 100 points');
            $this->assertNull($this->pointsPayment());

            $this->buildRewardCart(60);
            $this->payWithPoints('1000')->assertSee('up to 60');
            $this->assertNull($this->pointsPayment());
        });
    }

    public function testPostAddPayment_UsesPointValue(): void
    {
        $this->withSettings(['loyalty_point_value' => '0.5'] + self::REWARD_RULES, function (): void {
            $this->buildRewardCart(300);

            $this->payWithPoints('1000');

            $this->assertSame(150.0, $this->pointsPayment());
        });
    }

    public function testPostAddPayment_AcceptsRefundInPointsWithoutLimits(): void
    {
        $this->withSettings(self::REWARD_RULES, function (): void {
            $customerId = $this->createRewardCustomer(0, 2);
            $this->buildBillCart($this->createBillDiscountEmployee(), 'return', [[$this->createPricedItem(), '40.00', '-1']]);
            $this->withSession(array_merge($this->session, ['sales_customer' => $customerId]));

            $this->payWithPoints('-40');

            $this->assertSame(-40.0, $this->pointsPayment());
        });
    }

    public function testPostComplete_AcceptsPointsWithinRules(): void
    {
        $this->withSettings(self::REWARD_RULES, function (): void {
            [, $customerId] = $this->buildRewardCart(800);

            [, $saleId] = $this->completeWithPoints(500, 500);

            $this->assertNotNull($saleId);
            $this->assertSame(305.0, $this->rewardBalance($customerId));
        });
    }

    public function testPostComplete_RejectsPointsOutsideRules(): void
    {
        $this->withSettings(self::REWARD_RULES, function (): void {
            [, $customerId] = $this->buildRewardCart(800);

            [$response, $saleId] = $this->completeWithPoints(600, 400);
            $this->assertNull($saleId);
            $response->assertSee('at most');

            [$response, $saleId] = $this->completeWithPoints(50, 950);
            $this->assertNull($saleId);
            $response->assertSee('At least 100 points');
            $this->assertSame(800.0, $this->rewardBalance($customerId));
        });
    }

    public function testPostComplete_RequiresApprovalForPoints(): void
    {
        $this->withSettings(['loyalty_redeem_approval' => '1'] + self::REWARD_RULES, function (): void {
            [$cashierId, $customerId] = $this->buildRewardCart(800);
            [$managerId, $managerName] = $this->createApprover();

            [$response, $saleId] = $this->completeWithPoints(500, 500);
            $this->assertNull($saleId);
            $response->assertSee('approval_username');
            $response->assertSee('with 500 points');
            $this->assertSame(800.0, $this->rewardBalance($customerId));

            [, $saleId] = $this->completeWithPoints(500, 500, ['approval_username' => $managerName, 'approval_password' => 'password123']);
            $this->assertNotNull($saleId);
            $this->assertSame(305.0, $this->rewardBalance($customerId));
            $row = Database::connect()->table('approval_log')->where('sale_id', $saleId)->get()->getRowArray();
            $this->assertSame('redeem', $row['action']);
            $this->assertSame($cashierId, (int) $row['requested_by']);
            $this->assertSame($managerId, (int) $row['approved_by']);
            $this->assertSame(500.0, (float) $row['amount']);
        });
    }

    /**
     * @return array<string, string> settings for codes by SMS
     */
    private function codeRules(): array
    {
        return ['loyalty_redeem_code' => '1', 'msg_gateway' => 'textlk', 'msg_src' => 'MyShop', 'msg_pwd' => Services::encrypter()->encrypt('key'), 'protocol' => 'mail', 'company' => 'Nimal Stores'] + self::REWARD_RULES;
    }

    private function setMobile(int $customerId): string
    {
        $mobile = $this->uniqueMobile();
        Database::connect()->table('customers')->where('person_id', $customerId)->update(['mobile' => '+94' . substr($mobile, 1)]);

        return $mobile;
    }

    public function testPostComplete_AsksForCodeSentToCustomer(): void
    {
        $this->withSettings($this->codeRules(), function (): void {
            $client = FakeSmsClient::inject();
            [$cashierId, $customerId] = $this->buildRewardCart(800);
            $mobile = $this->setMobile($customerId);

            [$response, $saleId] = $this->completeWithPoints(500, 500);
            $this->assertNull($saleId);
            $response->assertSee('••• ' . substr($mobile, -3));
            $response->assertDontSee('approval_username');
            $code = $client->lastCode();
            $response->assertDontSee($code);
            $message = $client->sent[0]['options']['json'];
            $this->assertSame('94' . substr($mobile, 1), $message['recipient']);
            $this->assertStringContainsString('500 points at Nimal Stores', $message['message']);

            // Pressing Complete again shows the same code instead of paying for another message.
            $this->completeWithPoints(500, 500);
            [$response] = $this->completeWithPoints(500, 500, ['loyalty_code_resend' => '1']);
            $response->assertSee('Wait a minute');
            $this->assertCount(1, $client->sent);

            [$response, $saleId] = $this->completeWithPoints(500, 500, ['loyalty_code' => $code === '000000' ? '000001' : '000000']);
            $this->assertNull($saleId);
            $response->assertSee('not right');
            $this->assertSame(800.0, $this->rewardBalance($customerId));

            [, $saleId] = $this->completeWithPoints(500, 500, ['loyalty_code' => substr($code, 0, 3) . ' ' . substr($code, 3)]);
            $this->assertNotNull($saleId);
            $this->assertSame(305.0, $this->rewardBalance($customerId));
            $row = Database::connect()->table('approval_log')->where('sale_id', $saleId)->get()->getRowArray();
            $this->assertSame(['redeem', 'code', $cashierId, null], [$row['action'], $row['outcome'], (int) $row['requested_by'], $row['approved_by']]);
            $this->assertNull(session('loyalty_redeem_code'));
        });
    }

    public function testPostComplete_RejectsCodeForMorePointsOrAnotherSale(): void
    {
        $this->withSettings($this->codeRules(), function (): void {
            $client = FakeSmsClient::inject();
            [, $customerId] = $this->buildRewardCart(800);
            $this->setMobile($customerId);
            $this->completeWithPoints(200, 800);
            $code = $client->lastCode();

            [$response, $saleId] = $this->completeWithPoints(500, 500, ['loyalty_code' => $code]);
            $this->assertNull($saleId);
            $response->assertSee('expired');

            // Fewer points than the customer agreed to need no new code.
            [, $saleId] = $this->completeWithPoints(150, 850, ['loyalty_code' => $code]);
            $this->assertNotNull($saleId);

            $this->buildBillCart($this->createBillDiscountEmployee(), 'sale', [[$this->createPricedItem(), '1000.00', '1']]);
            $this->withSession(array_merge($this->session, ['sales_customer' => $customerId]));
            [, $saleId] = $this->completeWithPoints(150, 850, ['loyalty_code' => $code]);
            $this->assertNull($saleId);
        });
    }

    public function testPostComplete_AsksManagerWhenNoCodeCanBeSent(): void
    {
        $this->withSettings($this->codeRules(), function (): void {
            $client = FakeSmsClient::inject(null);
            [, $customerId] = $this->buildRewardCart(800);
            [, $managerName] = $this->createApprover();

            [$response, $saleId] = $this->completeWithPoints(500, 500);
            $this->assertNull($saleId);
            $response->assertSee('approval_username');
            $response->assertSee('No code can be sent');
            $this->assertSame([], $client->sent);

            $this->setMobile($customerId);
            [$response] = $this->completeWithPoints(500, 500);
            $response->assertSee('approval_username');
            $response->assertSee('could not be sent');

            [, $saleId] = $this->completeWithPoints(500, 500, ['approval_username' => $managerName, 'approval_password' => 'password123']);
            $this->assertNotNull($saleId);
            $this->assertSame('approved', Database::connect()->table('approval_log')->where('sale_id', $saleId)->get()->getRow()->outcome);
        });
    }

    public function testPostComplete_AcceptsManagerInsteadOfCode(): void
    {
        $this->withSettings($this->codeRules(), function (): void {
            FakeSmsClient::inject();
            [, $customerId] = $this->buildRewardCart(800);
            $this->setMobile($customerId);
            $this->completeWithPoints(500, 500);

            [$response, $saleId] = $this->completeWithPoints(500, 500, ['loyalty_code_manager' => '1']);

            $this->assertNull($saleId);
            $response->assertSee('approval_username');
        });
    }

    public function testPostComplete_AcceptsCashWithoutPointsApproval(): void
    {
        $this->withSettings(['loyalty_redeem_approval' => '1'] + self::REWARD_RULES, function (): void {
            [, $customerId] = $this->buildRewardCart(800);

            $this->completeBillSale([lang('Sales.cash') => $this->billAmountDue()], '2041-03-20');

            $this->assertSame(810.0, $this->rewardBalance($customerId));
        });
    }

    public function testPostSave_RejectsChangingPointsPayment(): void
    {
        $supervisorId = $this->createReportsSalesEmployee();
        $saleId       = $this->createSale($supervisorId);
        $this->loginAs($supervisorId);
        $db = Database::connect();
        $db->table('sales_payments')->where('sale_id', $saleId)->delete();
        $payment = ['sale_id' => $saleId, 'cash_refund' => 0, 'cash_adjustment' => 0, 'employee_id' => $supervisorId, 'reference_code' => ''];
        $db->table('sales_payments')->insert(['payment_type' => lang('Sales.rewards'), 'payment_amount' => 30] + $payment);
        $pointsId = $db->insertID();
        $db->table('sales_payments')->insert(['payment_type' => lang('Sales.cash'), 'payment_amount' => 70] + $payment);
        $cashId = $db->insertID();

        $save = function (string $first, string $second, string $customer = '') use ($saleId, $supervisorId, $pointsId, $cashId): bool {
            $response = $this->post('/sales/save/' . $saleId, [
                'date' => date('m/d/Y H:i:s'), 'customer_id' => $customer, 'employee_id' => $supervisorId, 'comment' => '', 'invoice_number' => '',
                'number_of_payments' => 2, 'payment_type_new' => PAYMENT_TYPE_UNASSIGNED, 'payment_amount_new' => '',
                'payment_id_0' => $pointsId, 'payment_type_0' => $first, 'payment_amount_0' => '30.00', 'refund_type_0' => lang('Sales.cash'), 'refund_amount_0' => '0.00', 'reference_code_0' => '',
                'payment_id_1' => $cashId, 'payment_type_1' => $second, 'payment_amount_1' => '70.00', 'refund_type_1' => lang('Sales.cash'), 'refund_amount_1' => '0.00', 'reference_code_1' => '',
            ]);

            return json_decode($response->getJSON(), true)['success'];
        };

        $this->assertFalse($save(lang('Sales.cash'), lang('Sales.cash')));
        $this->assertFalse($save(lang('Sales.rewards'), lang('Sales.rewards')));
        $this->assertTrue($save(lang('Sales.rewards'), lang('Sales.debit')));
        $this->assertFalse($save(lang('Sales.rewards'), lang('Sales.debit'), (string) $this->createRewardCustomer(100, 2)));
    }

    /**
     * @return array<string, string> points by label
     */
    private function printedPoints(string $html): array
    {
        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8"?>' . $html);
        $rows = [];
        foreach ((new DOMXPath($document))->query('//table[@id="loyalty_points"]//tr') as $row) {
            [$label, $points] = array_map(trim(...), explode("\n", trim($row->textContent)));
            $rows[$label] = $points;
        }

        return $rows;
    }

    public function testPostComplete_PrintsPointsOnReceiptAndReprint(): void
    {
        $this->withSettings(['receipt_template' => 'receipt_default'] + self::REWARD_RULES, function (): void {
            [, $customerId] = $this->buildRewardCart(800);
            [$response, $saleId] = $this->completeWithPoints(500, 500);
            $printed = [lang('Sales.rewards_earned') => '5', lang('Sales.rewards_used') => '500', lang('Sales.rewards_balance') => '305'];
            $this->assertSame($printed, $this->printedPoints($response->getBody()));

            model(LoyaltyTransaction::class)->record($customerId, LoyaltyTransaction::EARN, 40, null, null);

            foreach (['receipt_default', 'receipt_short'] as $template) {
                config(OSPOS::class)->settings['receipt_template'] = $template;
                $this->assertSame($printed, $this->printedPoints($this->get('/sales/receipt/' . $saleId)->getBody()), $template);
            }
            foreach (['invoice', 'tax_invoice'] as $type) {
                $this->withSettings(['invoice_type' => $type], function () use ($printed, $saleId, $type): void {
                    $this->assertSame($printed, $this->printedPoints($this->get('/sales/invoice/' . $saleId)->getBody()), $type);
                });
            }
            $data = service('renderer')->getData();
            $this->assertSame($saleId, (int) $data['sale_id_num']);
            foreach (['receipt_email', 'invoice_email'] as $template) {
                $this->assertSame($printed, $this->printedPoints(view('sales/' . $template, $data)), $template);
            }
        });
    }

    public function testPostComplete_PrintsNoPointsWithoutMember(): void
    {
        $this->withSettings(self::REWARD_RULES, function (): void {
            $this->buildBillCart($this->createBillDiscountEmployee(), 'sale', [[$this->createPricedItem(), '100.00', '1']]);

            [$html] = $this->completeBillSale([lang('Sales.cash') => $this->billAmountDue()], '2041-03-21');

            $this->assertSame([], $this->printedPoints($html));
        });
    }

    public function testLoyaltyPoints_ShowsRefundAsPositiveNumbers(): void
    {
        $html = view('partial/loyalty_points', ['loyaltyPoints' => ['earned' => -1.55, 'used' => -40.0, 'balance' => 38.45]]);

        $this->assertSame([
            lang('Sales.rewards_taken_back') => '1.55',
            lang('Sales.rewards_refunded')   => '40',
            lang('Sales.rewards_balance')    => '38.45',
        ], $this->printedPoints($html));
    }

    public function testGetIndex_EscapesStockLocationAndDinnerTableNames(): void
    {
        $location = ['location_name' => 'Loc' . uniqid() . '<svg/onload=alert(1)>', 'deleted' => 0];
        $this->assertTrue(model(Stock_location::class)->save_value($location, NEW_ENTRY));

        $db = Database::connect();
        $db->table('dinner_tables')->insert(['name' => '<svg onload=alert(2)>', 'status' => 0, 'deleted' => 0]);
        $tableId = (int) $db->insertID();

        $cashierId = $this->createEmployee(grants: [
            ['permission_id' => 'sales', 'menu_group' => 'home'],
            ['permission_id' => 'sales_stock', 'menu_group' => 'home'],
            ['permission_id' => 'sales_' . $location['location_name'], 'menu_group' => 'home'],
        ]);

        try {
            foreach ([POS_UI_TRADITIONAL, POS_UI_MODERN, POS_UI_SCANNER] as $posUi) {
                $this->withSettings(['dinner_table_enable' => '1', 'pos_ui' => $posUi], function () use ($cashierId, $posUi): void {
                    $this->loginAs($cashierId);

                    $response = $this->get('/sales');

                    $response->assertStatus(200);
                    $body = $response->getBody();
                    $this->assertStringNotContainsString('<svg/onload', $body, $posUi);
                    $this->assertStringNotContainsString('<svg onload', $body, $posUi);
                    $this->assertStringContainsString('&lt;svg/onload=alert(1)&gt;', $body, $posUi);
                    $this->assertStringContainsString('&lt;svg onload=alert(2)&gt;', $body, $posUi);
                    $this->assertStringNotContainsString('&amp;lt;svg', $body, $posUi);
                });
            }
        } finally {
            $db->table('dinner_tables')->where('dinner_table_id', $tableId)->update(['deleted' => 1]);
        }
    }
}
