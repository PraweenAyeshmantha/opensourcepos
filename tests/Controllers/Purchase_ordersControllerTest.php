<?php

namespace Tests\Controllers;

use App\Models\Enums\PurchaseOrderStatus;
use CodeIgniter\Config\Services;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\OSPOS;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\EmployeeFixtureTrait;
use Tests\Support\PageRenderTrait;
use Tests\Support\PurchaseOrderFixtureTrait;

/**
 * @internal
 */
final class Purchase_ordersControllerTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;
    use FeatureTestTrait;
    use EmployeeFixtureTrait;
    use PageRenderTrait;
    use PurchaseOrderFixtureTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace;
    private int $locationId;
    private int $otherLocationId;
    private int $supplierId;

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();
        parent::setUp();

        config(OSPOS::class)->update_settings();
        config(OSPOS::class)->settings['purchase_order_buffer'] = '0';
        $this->db->table('items')->where('deleted', 0)->update(['deleted' => 1]);
        $this->locationId      = $this->createLocation('Store');
        $this->otherLocationId = $this->createLocation('Warehouse');
        $this->supplierId      = $this->createSupplier('Acme & Co', 'acme@example.com');
        $this->login(...$this->moduleGrants('purchase_orders', $this->locationId));
    }

    private function login(array ...$grants): int
    {
        $personId = $this->createEmployee(grants: $grants);
        $this->withSession(['person_id' => $personId, 'menu_group' => 'home']);

        return $personId;
    }

    private function getRows(string $uri, array $params = []): array
    {
        return json_decode($this->get($uri, $params + ['limit' => 25, 'offset' => 0])->getJSON(), true);
    }

    public function testGetIndex_RequiresPurchaseOrdersGrant(): void
    {
        $this->login(['permission_id' => 'receivings', 'menu_group' => 'home']);

        $response = $this->get('/purchase_orders');

        $response->assertRedirect();
        $this->assertStringContainsString('no_access/purchase_orders', $response->getRedirectUrl());
    }

    public function testGetLowStock_RejectsLocationGrantWithoutTheModuleGrant(): void
    {
        $this->login(['permission_id' => $this->locationPermission('purchase_orders', $this->locationId), 'menu_group' => '--']);

        $response = $this->get('/purchase_orders/lowStock/search');

        $response->assertRedirect();
        $this->assertStringContainsString('no_access/purchase_orders', $response->getRedirectUrl());
    }

    public function testGetLowStock_AcceptsRowsAtAllowedLocationsOnly(): void
    {
        $visible = $this->createStockedItem($this->locationId, 1, 5, $this->supplierId, ['name' => 'Visible']);
        $this->createStockedItem($this->otherLocationId, 1, 5, $this->supplierId, ['name' => 'Hidden']);
        $this->createOrder($this->supplierId, $this->locationId, [$visible => 3]);

        $result = $this->getRows('/purchase_orders/lowStock/search');

        $this->assertSame(["{$visible}-{$this->locationId}"], array_column($result['rows'], 'id'));
        $this->assertSame(1, $result['total']);
        $row = $result['rows'][0];
        $this->assertSame('Acme & Co', $row['company_name']);
        $this->assertSame('4', $row['suggested']);
        $this->assertSame('3', $row['on_order']);
        $this->assertSame([], $this->getRows('/purchase_orders/lowStock/search', ['location_id' => $this->otherLocationId])['rows']);
    }

    public function testGetLowStock_AcceptsFiltersAndSortFromTheRequest(): void
    {
        $this->createStockedItem($this->locationId, 1, 5, $this->supplierId, ['name' => 'Tea', 'category' => 'Drinks']);
        $this->createStockedItem($this->locationId, 0, 5, null, ['name' => 'Soap', 'category' => 'Home']);

        $names = fn (array $params): array => array_column($this->getRows('/purchase_orders/lowStock/search', $params)['rows'], 'name');

        $this->assertSame(['Tea'], $names(['supplier_id' => $this->supplierId]));
        $this->assertSame(['Soap'], $names(['category' => 'Home']));
        $this->assertSame(['Tea', 'Soap'], $names(['sort' => 'quantity', 'order' => 'desc']));
        $this->assertSame(['Soap', 'Tea'], $names(['sort' => 'item_id; DROP TABLE items', 'order' => 'asc']));
    }

    public function testGetLowStock_AcceptsEscapedFilterOptionsOnThePage(): void
    {
        $this->createStockedItem($this->locationId, 1, 5, $this->supplierId, ['category' => '<script>alert(1)</script>']);

        $page = $this->renderPage('/purchase_orders/lowStock');

        $this->assertStringContainsString('Acme &amp; Co', $page);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $page);
        $this->assertStringContainsString('lowStock', $page);
    }

    public function testPostCreateDrafts_AcceptsSelectedRows(): void
    {
        $item = $this->createStockedItem($this->locationId, 1, 5, $this->supplierId);
        $this->createStockedItem($this->locationId, 1, 5, $this->supplierId);

        $response = $this->post('/purchase_orders/createDrafts', ['ids' => ["{$item}-{$this->locationId}"]]);
        $result   = json_decode($response->getJSON(), true);

        $this->assertTrue($result['success']);
        $this->assertSame('1 draft purchase order created.', $result['message']);
        $this->assertSame(1, preg_match('#purchase_orders/view/(\d+)$#', $result['url'], $matches));
        $this->assertSame('4.000', $this->orderLine((int) $matches[1], $item)['quantity']);
        $this->assertCount(1, $this->db->table('purchase_orders_items')->where('purchase_order_id', $matches[1])->get()->getResultArray());
    }

    public function testPostCreateDrafts_RejectsRowsAtForbiddenLocations(): void
    {
        $item = $this->createStockedItem($this->otherLocationId, 1, 5, $this->supplierId);

        $response = $this->post('/purchase_orders/createDrafts', ['ids' => ["{$item}-{$this->otherLocationId}"]]);

        $this->assertFalse(json_decode($response->getJSON(), true)['success']);
        $this->assertSame(0, $this->db->table('purchase_orders_items')->where('item_id', $item)->countAllResults());
    }

    public function testGetSearch_AcceptsOrdersAtAllowedLocationsOnly(): void
    {
        $item    = $this->createStockedItem($this->locationId, 1, 5, $this->supplierId);
        $visible = $this->createOrder($this->supplierId, $this->locationId, [$item => 4]);
        $this->createOrder($this->supplierId, $this->otherLocationId, [$item => 4]);

        $result = $this->getRows('/purchase_orders/search', ['search' => 'Acme', 'status' => ['sent']]);

        $this->assertSame([(string) $visible], array_map(strval(...), array_column($result['rows'], 'purchase_order_id')));
        $this->assertSame(1, $result['total']);
        $this->assertSame('Sent', $result['rows'][0]['status']);
        $this->assertStringContainsString('10.00', $result['rows'][0]['total']);
    }

    #[DataProvider('provideOrderPages_RejectOrderAtForbiddenLocation')]
    public function testOrderPages_RejectOrderAtForbiddenLocation(string $page): void
    {
        $item  = $this->createStockedItem($this->otherLocationId, 1, 5, $this->supplierId);
        $order = $this->createOrder($this->supplierId, $this->otherLocationId, [$item => 4]);

        $this->expectException(PageNotFoundException::class);
        $this->get("/purchase_orders/{$page}/{$order}");
    }

    public static function provideOrderPages_RejectOrderAtForbiddenLocation(): iterable
    {
        yield ['view'];

        yield ['document'];

        yield ['pdf'];
    }

    public function testPostCancel_RejectsOrderAtForbiddenLocation(): void
    {
        $item  = $this->createStockedItem($this->otherLocationId, 1, 5, $this->supplierId);
        $order = $this->createOrder($this->supplierId, $this->otherLocationId, [$item => 4]);

        try {
            $this->post("/purchase_orders/cancel/{$order}");
            $this->fail('The order was found.');
        } catch (PageNotFoundException) {
            $this->assertSame('sent', $this->orderStatus($order));
        }
    }

    public function testGetView_AcceptsDraftFormAndReadOnlySentOrder(): void
    {
        $item  = $this->createStockedItem($this->locationId, 1, 5, $this->supplierId, ['name' => 'Salt <b>1kg</b>']);
        $draft = $this->createOrder($this->supplierId, $this->locationId, [$item => 4], PurchaseOrderStatus::Draft);
        $sent  = $this->createOrder($this->supplierId, $this->locationId, [$item => 4]);

        $draftPage = $this->renderPage("/purchase_orders/view/{$draft}");
        $this->assertStringContainsString('name="lines[0][quantity]" value="4"', $draftPage);
        $this->assertStringContainsString('Salt &lt;b&gt;1kg&lt;/b&gt;', $draftPage);
        $this->assertStringNotContainsString('<b>1kg</b>', $draftPage);
        $this->assertStringNotContainsString('id="receive_order"', $draftPage);

        $sentPage = $this->renderPage("/purchase_orders/view/{$sent}");
        $this->assertStringNotContainsString('name="lines[0][quantity]"', $sentPage);
        $this->assertStringContainsString('id="cancel_order"', $sentPage);
        // No receivings grant, so no way into the register.
        $this->assertStringNotContainsString('id="receive_order"', $sentPage);
    }

    public function testGetView_RequiresReceivingsAccessForReceiveButton(): void
    {
        $item  = $this->createStockedItem($this->locationId, 1, 5, $this->supplierId);
        $order = $this->createOrder($this->supplierId, $this->locationId, [$item => 4]);
        $this->login(...$this->moduleGrants('purchase_orders', $this->locationId), ...$this->moduleGrants('receivings', $this->otherLocationId));
        $this->assertStringNotContainsString('id="receive_order"', $this->renderPage("/purchase_orders/view/{$order}"));

        $this->login(...$this->moduleGrants('purchase_orders', $this->locationId), ...$this->moduleGrants('receivings', $this->locationId));
        $this->assertStringContainsString('id="receive_order"', $this->renderPage("/purchase_orders/view/{$order}"));
    }

    private function saveDraft(int $orderId, array $lines, string $next = 'save'): void
    {
        $this->post("/purchase_orders/save/{$orderId}", ['lines' => $lines, 'next' => $next])->assertRedirectTo("purchase_orders/view/{$orderId}");
    }

    private function postedLine(int $itemId, string $quantity, string $cost, ?int $locationId = null): array
    {
        return ['item_id' => (string) $itemId, 'location_id' => (string) ($locationId ?? $this->locationId), 'quantity' => $quantity, 'cost_price' => $cost];
    }

    public function testPostSave_AcceptsEditedAddedAndRemovedLines(): void
    {
        $kept    = $this->createStockedItem($this->locationId, 1, 5, $this->supplierId);
        $removed = $this->createStockedItem($this->locationId, 1, 5, $this->supplierId);
        $added   = $this->createStockedItem($this->locationId, 90, 5, null);
        $order   = $this->createOrder($this->supplierId, $this->locationId, [$kept => 4, $removed => 4], PurchaseOrderStatus::Draft);

        $this->saveDraft($order, [$this->postedLine($kept, '12', '3.75'), 5 => $this->postedLine($added, '1,000', '0')]);

        $this->assertSame('12.000', $this->orderLine($order, $kept)['quantity']);
        $this->assertSame('3.75', $this->orderLine($order, $kept)['cost_price']);
        $this->assertSame('1000.000', $this->orderLine($order, $added)['quantity']);
        $this->assertNull($this->orderLine($order, $removed));
        $this->assertSame('draft', $this->orderStatus($order));
    }

    #[DataProvider('providePostSave_RejectsInvalidLineAndKeepsTheInput')]
    public function testPostSave_RejectsInvalidLineAndKeepsTheInput(string $quantity, string $cost, string $error): void
    {
        $item  = $this->createStockedItem($this->locationId, 1, 5, $this->supplierId);
        $order = $this->createOrder($this->supplierId, $this->locationId, [$item => 4], PurchaseOrderStatus::Draft);

        $page = $this->renderPost("/purchase_orders/save/{$order}", ['lines' => [$this->postedLine($item, $quantity, $cost)], 'next' => 'sent']);

        $this->assertStringContainsString($error, $page);
        $this->assertStringContainsString('name="lines[0][quantity]" value="' . $quantity . '"', $page);
        $this->assertSame('4.000', $this->orderLine($order, $item)['quantity']);
        $this->assertSame('draft', $this->orderStatus($order));
    }

    public static function providePostSave_RejectsInvalidLineAndKeepsTheInput(): iterable
    {
        yield 'zero quantity' => ['0', '1.00', 'Enter a quantity above zero'];

        yield 'negative quantity' => ['-3', '1.00', 'Enter a quantity above zero'];

        yield 'rounds to zero' => ['0.2', '1.00', 'Enter a quantity above zero'];

        yield 'text quantity' => ['many', '1.00', 'Enter a quantity above zero'];

        yield 'empty cost' => ['3', '', 'Enter a cost price'];

        yield 'negative cost' => ['3', '-1', 'Enter a cost price'];
    }

    public function testPostSave_RejectsNewLineAtForbiddenLocation(): void
    {
        $item  = $this->createStockedItem($this->locationId, 1, 5, $this->supplierId);
        $order = $this->createOrder($this->supplierId, $this->locationId, [$item => 4], PurchaseOrderStatus::Draft);

        $page = $this->renderPost("/purchase_orders/save/{$order}", ['lines' => [$this->postedLine($item, '2', '1', $this->otherLocationId)]]);

        $this->assertStringContainsString('This item cannot be ordered', $page);
        $this->assertSame('4.000', $this->orderLine($order, $item)['quantity']);
    }

    public function testPostSave_RejectsSentOrder(): void
    {
        $item  = $this->createStockedItem($this->locationId, 1, 5, $this->supplierId);
        $order = $this->createOrder($this->supplierId, $this->locationId, [$item => 4]);

        $this->saveDraft($order, [$this->postedLine($item, '12', '3.75')]);

        $this->assertSame('4.000', $this->orderLine($order, $item)['quantity']);
        $this->assertSame('Only a draft can be edited.', Services::session()->getFlashdata('error'));
    }

    public function testPostSave_AcceptsMarkAsSentWithTheEdits(): void
    {
        $item  = $this->createStockedItem($this->locationId, 1, 5, $this->supplierId);
        $order = $this->createOrder($this->supplierId, $this->locationId, [$item => 4], PurchaseOrderStatus::Draft);
        $empty = $this->createOrder($this->supplierId, $this->locationId, [$item => 4], PurchaseOrderStatus::Draft);

        $this->saveDraft($order, [$this->postedLine($item, '7', '2.50')], 'sent');
        $this->saveDraft($empty, [], 'sent');

        $this->assertSame('sent', $this->orderStatus($order));
        $this->assertSame('7.000', $this->orderLine($order, $item)['quantity']);
        $this->assertSame('draft', $this->orderStatus($empty));
    }

    public function testPostSave_AcceptsEmailWithPdfToTheSupplier(): void
    {
        $item  = $this->createStockedItem($this->locationId, 1, 5, $this->supplierId);
        $order = $this->createOrder($this->supplierId, $this->locationId, [$item => 4], PurchaseOrderStatus::Draft);

        $mail = $this->withMailer(0, fn () => $this->saveDraft($order, [$this->postedLine($item, '7', '2.50')], 'email'));

        $this->assertSame('sent', $this->orderStatus($order));
        $this->assertStringContainsString('To: acme@example.com', $mail);
        $this->assertStringContainsString("PO-{$order}.pdf", $mail);
        $this->assertStringContainsString(substr(base64_encode('%PDF-1.'), 0, 9), $mail);
        $this->assertSame([], glob(sys_get_temp_dir() . '/ospos-po-*'));
    }

    public function testPostSave_RejectsSendingWhenTheEmailFails(): void
    {
        $item  = $this->createStockedItem($this->locationId, 1, 5, $this->supplierId);
        $order = $this->createOrder($this->supplierId, $this->locationId, [$item => 4], PurchaseOrderStatus::Draft);

        $this->withMailer(1, fn () => $this->saveDraft($order, [$this->postedLine($item, '7', '2.50')], 'email'));

        $this->assertSame('draft', $this->orderStatus($order));
        $this->assertSame('7.000', $this->orderLine($order, $item)['quantity']);
        $this->assertStringContainsString('could not be sent', Services::session()->getFlashdata('error'));
    }

    public function testPostEmail_RequiresSupplierEmailAndOpenOrder(): void
    {
        $item     = $this->createStockedItem($this->locationId, 1, 5, $this->supplierId);
        $silent   = $this->createSupplier('No Mail');
        $noEmail  = $this->createOrder($silent, $this->locationId, [$item => 4]);
        $received = $this->createOrder($this->supplierId, $this->locationId, [$item => 4], PurchaseOrderStatus::Received);

        $this->post("/purchase_orders/email/{$noEmail}");
        $this->assertStringContainsString('no email address', Services::session()->getFlashdata('error'));

        $mail = $this->withMailer(0, fn () => $this->post("/purchase_orders/email/{$received}"));
        $this->assertSame('', $mail);
        $this->assertSame('Only an open purchase order can be emailed again.', Services::session()->getFlashdata('error'));
    }

    public function testPostCancel_AcceptsOpenOrder(): void
    {
        $item  = $this->createStockedItem($this->locationId, 1, 5, $this->supplierId);
        $order = $this->createOrder($this->supplierId, $this->locationId, [$item => 4]);

        $this->post("/purchase_orders/cancel/{$order}")->assertRedirectTo("purchase_orders/view/{$order}");

        $this->assertSame('cancelled', $this->orderStatus($order));
    }

    public function testGetPdf_AcceptsPdfDownload(): void
    {
        $item  = $this->createStockedItem($this->locationId, 1, 5, $this->supplierId);
        $order = $this->createOrder($this->supplierId, $this->locationId, [$item => 4]);

        $response = $this->get("/purchase_orders/pdf/{$order}")->response();

        $this->assertStringStartsWith('%PDF-', $response->getBody());
        $this->assertStringContainsString('application/pdf', $response->getHeaderLine('Content-Type'));
        $this->assertStringContainsString("PO-{$order}.pdf", $response->getHeaderLine('Content-Disposition'));
    }

    public function testGetDocument_AcceptsSupplierAddressAndTotal(): void
    {
        $item  = $this->createStockedItem($this->locationId, 1, 5, $this->supplierId, ['name' => 'Rice <5kg>']);
        $order = $this->createOrder($this->supplierId, $this->locationId, [$item => 4]);

        $document = $this->get("/purchase_orders/document/{$order}")->response()->getBody();

        $this->assertStringContainsString('Acme &amp; Co', $document);
        $this->assertStringContainsString('20000 Kandy', $document);
        $this->assertStringContainsString('Rice &lt;5kg&gt;', $document);
        $this->assertStringContainsString('10.00', $document);
    }

    public function testGetLineInfo_AcceptsAllowedLocationOnly(): void
    {
        $low    = $this->createStockedItem($this->locationId, 1, 5, $this->supplierId, ['cost_price' => 3.40]);
        $plenty = $this->createStockedItem($this->locationId, 50, 5, $this->supplierId);
        $info   = fn (int $item, int $location): array => json_decode($this->get("/purchase_orders/lineInfo/{$item}/{$location}")->getJSON(), true);

        $this->assertSame('4', $info($low, $this->locationId)['quantity']);
        $this->assertSame('3.40', $info($low, $this->locationId)['cost_price']);
        $this->assertSame('1', $info($plenty, $this->locationId)['quantity']);
        $this->assertFalse($info($low, $this->otherLocationId)['success']);
        $this->assertFalse($info(999999, $this->locationId)['success']);
    }

    private function renderPost(string $uri, array $params): string
    {
        return $this->renderPage($uri, $params, 'post');
    }

    /**
     * Runs the callback with a stand-in for sendmail and returns what it was given.
     */
    private function withMailer(int $exitCode, callable $callback): string
    {
        $script = tempnam(sys_get_temp_dir(), 'po-mailer');
        $output = "{$script}.out";
        file_put_contents($script, "#!/bin/sh\ncat > '{$output}'\nexit {$exitCode}\n");
        chmod($script, 0700);
        $config           = config(OSPOS::class);
        $settings         = $config->settings;
        $config->settings = ['protocol' => 'sendmail', 'mailpath' => $script, 'email' => 'shop@example.com', 'company' => 'Test Shop'] + $settings;

        try {
            $callback();

            return is_file($output) ? file_get_contents($output) : '';
        } finally {
            $config->settings = $settings;
            array_map(unlink(...), array_filter([$script, $output], is_file(...)));
        }
    }
}
