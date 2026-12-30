<?php

namespace Tests\Controllers;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Config\Services;
use Config\OSPOS;
use App\Models\Enums\PurchaseOrderStatus;
use App\Models\PurchaseOrder;
use App\Models\Stock_location;
use CodeIgniter\Database\Config;
use Tests\Support\EmployeeFixtureTrait;
use Tests\Support\ItemFixtureTrait;
use Tests\Support\PageRenderTrait;
use Tests\Support\PurchaseOrderFixtureTrait;

class ReceivingsControllerTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use EmployeeFixtureTrait;
    use ItemFixtureTrait;
    use PageRenderTrait;
    use PurchaseOrderFixtureTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $seedOnce    = true;
    protected $refresh     = false;
    protected $namespace   = null;

    private static bool $doneBootstrap = false;

    private Stock_location $stock_location;

    protected function setUp(): void
    {
        if (self::$doneBootstrap === false) {
            Config::seeder($this->DBGroup)->call('App\Database\Seeds\TestDatabaseBootstrapSeeder');
            Config::connect($this->DBGroup)->close();
            self::$doneBootstrap = true;
        }

        parent::setUp();
        config(OSPOS::class)->update_settings();
        $this->stock_location = model(Stock_location::class);
    }

    protected function loginAsReceivingsEmployee(int $personId): void
    {
        $this->withSession([
            'person_id'  => $personId,
            'menu_group' => 'home',
        ]);
    }

    public function testPostChangeMode_RejectsUnauthorizedDestination(): void
    {
        $suffixA = bin2hex(random_bytes(8));
        $suffixB = bin2hex(random_bytes(8));

        $locationA = ['location_name' => "RecvAuth_{$suffixA}", 'deleted' => 0];
        $this->assertTrue($this->stock_location->save_value($locationA, NEW_ENTRY));

        $locationB = ['location_name' => "RecvUnauth_{$suffixB}", 'deleted' => 0];
        $this->assertTrue($this->stock_location->save_value($locationB, NEW_ENTRY));

        $locAId = (int) $locationA['location_id'];
        $locBId = (int) $locationB['location_id'];

        $personId = $this->createEmployee(
            grants: [
                ['permission_id' => 'receivings', 'menu_group' => 'home'],
                ['permission_id' => 'receivings_' . $locationA['location_name'], 'menu_group' => 'home'],
            ]
        );
        $this->loginAsReceivingsEmployee($personId);

        $response = $this->post('/receivings/changeMode', [
            'stock_source'      => $locAId,
            'stock_destination' => $locBId,
            'mode'              => 'requisition',
        ]);

        $response->assertStatus(200);
        $this->assertNotEquals((string) $locBId, Services::session()->get('recv_stock_destination'));
    }

    public function testPostChangeMode_AcceptsAuthorizedDestination(): void
    {
        $suffix = bin2hex(random_bytes(8));

        $locationA = ['location_name' => "RecvAllowed_{$suffix}", 'deleted' => 0];
        $this->assertTrue($this->stock_location->save_value($locationA, NEW_ENTRY));

        $locAId = (int) $locationA['location_id'];

        $personId = $this->createEmployee(
            grants: [
                ['permission_id' => 'receivings', 'menu_group' => 'home'],
                ['permission_id' => 'receivings_' . $locationA['location_name'], 'menu_group' => 'home'],
            ]
        );
        $this->loginAsReceivingsEmployee($personId);

        $response = $this->post('/receivings/changeMode', [
            'stock_source'      => $locAId,
            'stock_destination' => $locAId,
            'mode'              => 'normal',
        ]);

        $response->assertStatus(200);
        $this->assertEquals((string) $locAId, Services::session()->get('recv_stock_destination'));
    }

    public function testGetReceipt_RejectsEmployeeWithoutReportsReceivingsGrant(): void
    {
        $personId = $this->createEmployee(grants: [['permission_id' => 'receivings', 'menu_group' => 'home'], ['permission_id' => 'receivings_stock', 'menu_group' => 'home']]);
        $this->loginAsReceivingsEmployee($personId);

        $response = $this->get('/receivings/receipt/1');

        $response->assertRedirect();
        $this->assertStringContainsString('no_access/receivings/reports_receivings', $response->getRedirectUrl());
    }

    public function testGetEdit_RejectsEmployeeWithoutReportsReceivingsGrant(): void
    {
        $personId = $this->createEmployee(grants: [['permission_id' => 'receivings', 'menu_group' => 'home'], ['permission_id' => 'receivings_stock', 'menu_group' => 'home']]);
        $this->loginAsReceivingsEmployee($personId);

        $response = $this->get('/receivings/edit/1');

        $response->assertRedirect();
        $this->assertStringContainsString('no_access/receivings/reports_receivings', $response->getRedirectUrl());
    }

    public function testPostDelete_RejectsEmployeeWithoutReportsReceivingsGrant(): void
    {
        $personId = $this->createEmployee(grants: [['permission_id' => 'receivings', 'menu_group' => 'home'], ['permission_id' => 'receivings_stock', 'menu_group' => 'home']]);
        $this->loginAsReceivingsEmployee($personId);

        $response = $this->post('/receivings/delete/1');

        $response->assertStatus(403);
        $this->assertFalse(json_decode($response->getJSON(), true)['success']);
    }

    public function testPostSave_RejectsEmployeeWithoutReportsReceivingsGrant(): void
    {
        $personId = $this->createEmployee(grants: [['permission_id' => 'receivings', 'menu_group' => 'home'], ['permission_id' => 'receivings_stock', 'menu_group' => 'home']]);
        $this->loginAsReceivingsEmployee($personId);

        $response = $this->post('/receivings/save/1', ['date' => '2026-01-01 00:00:00']);

        $response->assertStatus(403);
        $this->assertFalse(json_decode($response->getJSON(), true)['success']);
    }

    /**
     * Signs in an employee who may order and receive at a new location.
     *
     * @return array{0: int, 1: int} Location and supplier id
     */
    private function signInForPurchaseOrders(): array
    {
        $locationId = $this->createLocation('Store');
        $this->loginAsReceivingsEmployee($this->createEmployee(
            grants: [...$this->moduleGrants('receivings', $locationId), ...$this->moduleGrants('purchase_orders', $locationId)]
        ));

        return [$locationId, $this->createSupplier('Acme & Co')];
    }

    /**
     * The next request keeps the cart of the last one.
     */
    private function keepSession(): self
    {
        return $this->withSession($_SESSION);
    }

    public function testPostSelectPurchaseOrder_AcceptsOpenOrderAndPrefillsOutstandingLines(): void
    {
        [$locationId, $supplierId] = $this->signInForPurchaseOrders();
        $partly                    = $this->createStockedItem($locationId, 0, 5, $supplierId, ['cost_price' => 9.00, 'receiving_quantity' => 12]);
        $done                      = $this->createStockedItem($locationId, 0, 5, $supplierId);
        $order                     = $this->createOrder($supplierId, $locationId, [$partly => '6.500', $done => 2]);
        $this->receive($order, $done, $locationId, 2);
        $this->receive($order, $partly, $locationId, 2);

        $page = $this->renderPage('/receivings/selectPurchaseOrder', ['purchase_order_id' => (string) $order], 'post');

        $cart = array_values(Services::session()->get('recv_cart'));
        $this->assertCount(1, $cart);
        $this->assertSame($partly, (int) $cart[0]['item_id']);
        $this->assertSame(4.5, (float) $cart[0]['quantity']);
        $this->assertSame(1.0, (float) $cart[0]['receiving_quantity']);
        $this->assertSame(2.5, (float) $cart[0]['price']);
        $this->assertSame($locationId, (int) $cart[0]['item_location']);
        $this->assertSame($supplierId, (int) Services::session()->get('recv_supplier'));
        $this->assertStringContainsString("Receiving against PO {$order}", $page);
        $this->assertStringNotContainsString('id="over_receipt_warning"', $page);
        $this->assertSame(2.0, $this->getItemQuantity($partly, $locationId));
    }

    public function testGetIndex_RequiresPurchaseOrdersGrantForTheOrderPicker(): void
    {
        [$locationId, $supplierId] = $this->signInForPurchaseOrders();
        $item                      = $this->createStockedItem($locationId, 0, 5, $supplierId);
        $order                     = $this->createOrder($supplierId, $locationId, [$item => 5]);

        $page = $this->renderPage('/receivings');
        $this->assertStringContainsString("PO {$order} – Acme &amp; Co", $page);

        $this->loginAsReceivingsEmployee($this->createEmployee(grants: $this->moduleGrants('receivings', $locationId)));
        $this->assertStringNotContainsString('id="purchase_order_panel"', $this->renderPage('/receivings'));
    }

    public function testPostSelectPurchaseOrder_RejectsOrderTheEmployeeCannotReceive(): void
    {
        // Created first: employees who have the module get access to locations added later.
        $otherLocationId           = $this->createLocation('Warehouse');
        [$locationId, $supplierId] = $this->signInForPurchaseOrders();
        $item                      = $this->createStockedItem($locationId, 0, 5, $supplierId);
        $elsewhere                 = $this->createOrder($supplierId, $otherLocationId, [$item => 5]);
        $draft                     = $this->createOrder($supplierId, $locationId, [$item => 5], PurchaseOrderStatus::Draft);

        foreach ([$elsewhere, $draft, 999999] as $order) {
            $page = $this->renderPage('/receivings/selectPurchaseOrder', ['purchase_order_id' => (string) $order], 'post');
            $this->assertStringContainsString('This purchase order is not open for receiving.', $page);
            $this->assertNull(Services::session()->get('recv_purchase_order_id'));
        }
    }

    public function testPostComplete_AcceptsPartialReceiptAgainstTheOrder(): void
    {
        [$locationId, $supplierId] = $this->signInForPurchaseOrders();
        $item                      = $this->createStockedItem($locationId, 1, 5, $supplierId);
        $order                     = $this->createOrder($supplierId, $locationId, [$item => 5]);
        $this->renderPage('/receivings/selectPurchaseOrder', ['purchase_order_id' => (string) $order], 'post');
        $this->keepSession()->renderPage('/receivings/editItem/1', ['price' => '2.50', 'quantity' => '3', 'discount' => '0', 'discount_type' => '0', 'description' => '', 'receiving_quantity' => '1'], 'post');

        $receipt = $this->keepSession()->renderPage('/receivings/complete', ['payment_type' => 'Cash'], 'post');

        $this->assertStringContainsString("PO {$order}", $receipt);
        $this->assertSame('partially_received', $this->orderStatus($order));
        $this->assertSame('2.000', $this->orderLine($order, $item)['outstanding']);
        $this->assertSame(4.0, $this->getItemQuantity($item, $locationId));
        $this->assertNull(Services::session()->get('recv_purchase_order_id'));
    }

    public function testPostComplete_RequiresConfirmationToReceiveMoreThanOrdered(): void
    {
        [$locationId, $supplierId] = $this->signInForPurchaseOrders();
        $item                      = $this->createStockedItem($locationId, 0, 5, $supplierId);
        $order                     = $this->createOrder($supplierId, $locationId, [$item => 5]);
        $this->renderPage('/receivings/selectPurchaseOrder', ['purchase_order_id' => (string) $order], 'post');
        $page = $this->keepSession()->renderPage('/receivings/editItem/1', ['price' => '2.50', 'quantity' => '8', 'discount' => '0', 'discount_type' => '0', 'description' => '', 'receiving_quantity' => '1'], 'post');
        $this->assertStringContainsString('id="over_receipt_warning"', $page);

        $page = $this->keepSession()->renderPage('/receivings/complete', ['payment_type' => 'Cash'], 'post');
        $this->assertStringContainsString('This receiving has more than the purchase order still expects.', $page);
        $this->assertSame('sent', $this->orderStatus($order));
        $this->assertSame(0.0, $this->getItemQuantity($item, $locationId));

        $this->keepSession()->renderPage('/receivings/complete', ['payment_type' => 'Cash', 'confirm_over_receipt' => '1'], 'post');
        $this->assertSame('received', $this->orderStatus($order));
        $this->assertSame('8.000', $this->orderLine($order, $item)['received']);
        $this->assertSame(8.0, $this->getItemQuantity($item, $locationId));
    }

    public function testPostComplete_RejectsOrderCancelledInTheMeantime(): void
    {
        [$locationId, $supplierId] = $this->signInForPurchaseOrders();
        $item                      = $this->createStockedItem($locationId, 0, 5, $supplierId);
        $order                     = $this->createOrder($supplierId, $locationId, [$item => 5]);
        $this->renderPage('/receivings/selectPurchaseOrder', ['purchase_order_id' => (string) $order], 'post');
        $this->assertTrue(model(PurchaseOrder::class)->cancel($order));

        $page = $this->keepSession()->renderPage('/receivings/complete', ['payment_type' => 'Cash'], 'post');

        $this->assertStringContainsString('This purchase order is not open for receiving.', $page);
        $this->assertSame(0.0, $this->getItemQuantity($item, $locationId));
        $this->assertSame(0, $this->db->table('receivings')->where('purchase_order_id', $order)->countAllResults());
    }

    public function testPostComplete_AcceptsOrdinaryReceivingAfterTheOrderIsRemoved(): void
    {
        [$locationId, $supplierId] = $this->signInForPurchaseOrders();
        $item                      = $this->createStockedItem($locationId, 0, 5, $supplierId);
        $order                     = $this->createOrder($supplierId, $locationId, [$item => 5]);
        $this->renderPage('/receivings/selectPurchaseOrder', ['purchase_order_id' => (string) $order], 'post');
        $this->keepSession()->renderPage('/receivings/removePurchaseOrder', [], 'post');

        $this->keepSession()->renderPage('/receivings/complete', ['payment_type' => 'Cash'], 'post');

        $this->assertSame('sent', $this->orderStatus($order));
        $this->assertSame(5.0, $this->getItemQuantity($item, $locationId));
    }

    public function testPostChangeMode_AcceptsReturnWithoutThePurchaseOrder(): void
    {
        [$locationId, $supplierId] = $this->signInForPurchaseOrders();
        $item                      = $this->createStockedItem($locationId, 0, 5, $supplierId);
        $order                     = $this->createOrder($supplierId, $locationId, [$item => 5]);
        $this->renderPage('/receivings/selectPurchaseOrder', ['purchase_order_id' => (string) $order], 'post');

        $this->keepSession()->renderPage('/receivings/changeMode', ['mode' => 'return'], 'post');

        $this->assertNull(Services::session()->get('recv_purchase_order_id'));
    }

    public function testGetIndex_EscapesStockLocationName(): void
    {
        $location = ['location_name' => 'Recv' . bin2hex(random_bytes(4)) . '<svg/onload=alert(3)>', 'deleted' => 0];
        $this->assertTrue($this->stock_location->save_value($location, NEW_ENTRY));

        $personId = $this->createEmployee(grants: [
            ['permission_id' => 'receivings', 'menu_group' => 'home'],
            ['permission_id' => 'receivings_stock', 'menu_group' => 'home'],
            ['permission_id' => 'receivings_' . $location['location_name'], 'menu_group' => 'home'],
        ]);
        $this->loginAsReceivingsEmployee($personId);

        $response = $this->get('/receivings');

        $response->assertStatus(200);
        $body = $response->getBody();
        $this->assertStringNotContainsString('<svg/onload', $body);
        $this->assertStringContainsString('&lt;svg/onload=alert(3)&gt;', $body);
    }
}
