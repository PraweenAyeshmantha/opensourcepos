<?php

namespace Tests\Models;

use App\Models\Enums\PurchaseOrderStatus;
use App\Models\PurchaseOrder;
use App\Models\Receiving;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\OSPOS;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\EmployeeFixtureTrait;
use Tests\Support\ItemFixtureTrait;
use Tests\Support\PurchaseOrderFixtureTrait;

/**
 * @internal
 */
final class PurchaseOrderTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;
    use EmployeeFixtureTrait;
    use ItemFixtureTrait;
    use PurchaseOrderFixtureTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace;
    private PurchaseOrder $purchaseOrder;
    private int $locationId;
    private int $supplierId;

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();
        parent::setUp();

        config(OSPOS::class)->update_settings();
        config(OSPOS::class)->settings['purchase_order_buffer'] = '0';
        config(OSPOS::class)->settings['quantity_decimals']     = '0';

        // A new location gets a zero-stock row for every item, so items of earlier tests would be low in it.
        $this->db->table('items')->where('deleted', 0)->update(['deleted' => 1]);
        $this->purchaseOrder = model(PurchaseOrder::class);
        $this->locationId    = $this->createLocation('Store');
        $this->supplierId    = $this->createSupplier('Acme Traders');
    }

    #[DataProvider('provideSuggestQuantity_AcceptsLevelStockAndBuffer')]
    public function testSuggestQuantity_AcceptsLevelStockAndBuffer(string $level, string $stock, string $buffer, int $decimals, string $expected): void
    {
        $this->assertSame($expected, PurchaseOrder::suggestQuantity($level, $stock, $buffer, $decimals));
    }

    public static function provideSuggestQuantity_AcceptsLevelStockAndBuffer(): iterable
    {
        yield 'below the level' => ['10', '4', '0', 0, '6'];

        yield 'with a buffer' => ['10', '4', '5', 0, '11'];

        yield 'at the level' => ['10', '10', '0', 0, '0'];

        yield 'at the level with a buffer' => ['10', '10', '5', 0, '5'];

        yield 'negative stock is made up' => ['10.000', '-3.000', '0', 0, '13'];

        yield 'above the level' => ['10', '15', '0', 0, '0'];

        yield 'fraction rounds up to whole units' => ['10', '4.250', '0', 0, '6'];

        yield 'fraction rounds up to two decimals' => ['10', '4.255', '0', 2, '5.75'];

        yield 'fraction kept at three decimals' => ['1.500', '0.255', '0.005', 3, '1.250'];
    }

    public function testGetLowStock_AcceptsItemsAtOrBelowTheLevelOnly(): void
    {
        $below = $this->createStockedItem($this->locationId, 2, 5, $this->supplierId);
        $at    = $this->createStockedItem($this->locationId, 5, 5, $this->supplierId);
        $this->createStockedItem($this->locationId, 6, 5, $this->supplierId);
        $this->createStockedItem($this->locationId, 0, 5, $this->supplierId, ['stock_type' => HAS_NO_STOCK]);
        $this->createStockedItem($this->locationId, 0, 5, $this->supplierId, ['deleted' => 1]);

        $rows = $this->purchaseOrder->getLowStock([$this->locationId]);

        $this->assertEqualsCanonicalizing([$below, $at], array_map(intval(...), array_column($rows, 'item_id')));
        $this->assertSame(2, $this->purchaseOrder->countLowStock([$this->locationId]));
        $this->assertSame('3', array_column($rows, 'suggested', 'item_id')[$below]);
    }

    public function testGetLowStock_AcceptsLocationsSeparately(): void
    {
        $other = $this->createLocation('Warehouse');
        $item  = $this->createStockedItem($this->locationId, 20, 5, $this->supplierId);
        $this->db->table('item_quantities')->replace(['item_id' => $item, 'location_id' => $other, 'quantity' => 1]);

        $this->assertSame(0, $this->purchaseOrder->countLowStock([$this->locationId]));
        $this->assertSame(["{$item}-{$other}"], array_column($this->purchaseOrder->getLowStock([$this->locationId, $other]), 'id'));
        $this->assertSame([], $this->purchaseOrder->getLowStock([]));
        $this->assertSame(0, $this->purchaseOrder->countLowStock([]));
    }

    public function testGetLowStock_AcceptsSupplierCategoryAndSearchFilters(): void
    {
        $otherSupplier = $this->createSupplier('Beta & Sons');
        $tea           = $this->createStockedItem($this->locationId, 0, 5, $this->supplierId, ['name' => 'Green tea', 'category' => 'Drinks']);
        $soap          = $this->createStockedItem($this->locationId, 0, 5, $otherSupplier, ['name' => 'Soap', 'category' => 'Home']);
        $loose         = $this->createStockedItem($this->locationId, 0, 5, null, ['name' => 'Loose', 'category' => 'Home']);
        $find          = fn (array $filters): array => array_map(intval(...), array_column($this->purchaseOrder->getLowStock([$this->locationId], $filters), 'item_id'));

        $this->assertSame([$tea], $find(['supplier_id' => (string) $this->supplierId]));
        $this->assertSame([$loose], $find(['supplier_id' => 'none']));
        $this->assertSame([$loose, $soap], $find(['category' => 'Home']));
        $this->assertSame([$tea], $find(['search' => 'green']));
        $this->assertSame([], $find(['location_id' => (string) ($this->locationId + 1000)]));

        $options = $this->purchaseOrder->getLowStockFilterOptions([$this->locationId]);
        $this->assertSame([$this->supplierId => 'Acme Traders', $otherSupplier => 'Beta & Sons'], $options['suppliers']);
        $this->assertSame(['Drinks', 'Home'], $options['categories']);
    }

    public function testCreateDrafts_AcceptsOneDraftPerSupplier(): void
    {
        config(OSPOS::class)->settings['purchase_order_buffer'] = '2.000';
        $otherSupplier                                          = $this->createSupplier('Beta Supplies');
        $first                                                  = $this->createStockedItem($this->locationId, 1, 5, $this->supplierId, ['cost_price' => 7.25]);
        $second                                                 = $this->createStockedItem($this->locationId, 0, 3, $this->supplierId);
        $third                                                  = $this->createStockedItem($this->locationId, 4, 4, $otherSupplier);
        $this->createStockedItem($this->locationId, 0, 3, null);

        $result = $this->purchaseOrder->createDrafts(1, [$this->locationId], null);

        $this->assertCount(2, $result['order_ids']);
        $this->assertSame(1, $result['without_supplier']);
        $orders = array_map(fn (int $id): array => $this->purchaseOrder->getOrder($id, [$this->locationId]), $result['order_ids']);
        $orders = array_column($orders, null, 'supplier_id');
        $this->assertSame('draft', $orders[$this->supplierId]['status']);
        $this->assertEqualsCanonicalizing([$first, $second], array_map(intval(...), array_column($orders[$this->supplierId]['lines'], 'item_id')));
        $lines = array_column($orders[$this->supplierId]['lines'], null, 'item_id');
        $this->assertSame('6.000', $lines[$first]['quantity']);
        $this->assertSame('7.25', $lines[$first]['cost_price']);
        $this->assertSame('5.000', $lines[$second]['quantity']);
        $this->assertSame([(string) $third], array_map(strval(...), array_column($orders[$otherSupplier]['lines'], 'item_id')));
        $this->assertSame('56.00000', $orders[$this->supplierId]['total']);
    }

    public function testCreateDrafts_AcceptsSelectedRowsOnlyAndSkipsZeroSuggestions(): void
    {
        $chosen = $this->createStockedItem($this->locationId, 1, 5, $this->supplierId);
        $atRest = $this->createStockedItem($this->locationId, 5, 5, $this->supplierId);
        $this->createStockedItem($this->locationId, 0, 5, $this->supplierId);

        $result = $this->purchaseOrder->createDrafts(1, [$this->locationId], ["{$chosen}-{$this->locationId}", "{$atRest}-{$this->locationId}"]);

        $this->assertCount(1, $result['order_ids']);
        $this->assertSame(1, $result['nothing_to_order']);
        $this->assertSame([$chosen], array_map(intval(...), array_column($this->purchaseOrder->getLines($result['order_ids'][0]), 'item_id')));
    }

    public function testCreateDrafts_RejectsRowsAtOtherLocations(): void
    {
        $item = $this->createStockedItem($this->locationId, 0, 5, $this->supplierId);

        $result = $this->purchaseOrder->createDrafts(1, [$this->createLocation('Elsewhere')], ["{$item}-{$this->locationId}"]);

        $this->assertSame([], $result['order_ids']);
    }

    public function testCanBecome_RejectsStepsOutsideTheLifecycle(): void
    {
        $allowed = [
            'draft'              => ['sent', 'cancelled'],
            'sent'               => ['partially_received', 'received', 'cancelled'],
            'partially_received' => ['sent', 'received', 'cancelled'],
            'received'           => ['sent', 'partially_received'],
            'cancelled'          => [],
        ];

        foreach (PurchaseOrderStatus::cases() as $from) {
            $reachable = array_filter(PurchaseOrderStatus::cases(), $from->canBecome(...));
            $this->assertEqualsCanonicalizing($allowed[$from->value], array_column($reachable, 'value'), $from->value);
        }
    }

    public function testMarkSent_AcceptsDraftOnceAndRequiresLines(): void
    {
        $item  = $this->createStockedItem($this->locationId, 0, 5, $this->supplierId);
        $order = $this->createOrder($this->supplierId, $this->locationId, [$item => 5], PurchaseOrderStatus::Draft);
        $empty = $this->createOrder($this->supplierId, $this->locationId, [], PurchaseOrderStatus::Draft);

        $this->assertTrue($this->purchaseOrder->markSent($order));
        $this->assertNotNull($this->purchaseOrder->find($order)['sent_at']);
        $this->assertFalse($this->purchaseOrder->markSent($order));
        $this->assertFalse($this->purchaseOrder->markSent($empty));
        $this->assertSame('draft', $this->orderStatus($empty));
    }

    public function testSaveLines_RejectsSentOrder(): void
    {
        $item  = $this->createStockedItem($this->locationId, 0, 5, $this->supplierId);
        $draft = $this->createOrder($this->supplierId, $this->locationId, [$item => 5], PurchaseOrderStatus::Draft);
        $sent  = $this->createOrder($this->supplierId, $this->locationId, [$item => 5]);
        $lines = [['item_id' => $item, 'location_id' => $this->locationId, 'quantity' => '9', 'cost_price' => '1.10']];

        $this->assertTrue($this->purchaseOrder->saveLines($draft, $lines));
        $this->assertFalse($this->purchaseOrder->saveLines($sent, $lines));
        $this->assertSame('9.000', $this->orderLine($draft, $item)['quantity']);
        $this->assertSame('5.000', $this->orderLine($sent, $item)['quantity']);
    }

    public function testRefreshStatus_AcceptsPartialThenFullReceipt(): void
    {
        $first  = $this->createStockedItem($this->locationId, 0, 5, $this->supplierId);
        $second = $this->createStockedItem($this->locationId, 0, 5, $this->supplierId);
        $order  = $this->createOrder($this->supplierId, $this->locationId, [$first => 10, $second => 4]);

        $this->receive($order, $first, $this->locationId, 6);
        $this->assertSame('partially_received', $this->orderStatus($order));
        $this->assertSame('6.000', $this->orderLine($order, $first)['received']);
        $this->assertSame('4.000', $this->orderLine($order, $first)['outstanding']);

        $this->receive($order, $first, $this->locationId, 4);
        $this->assertSame('partially_received', $this->orderStatus($order));

        // Two packs of two units.
        $this->receive($order, $second, $this->locationId, 2, 2);
        $this->assertSame('received', $this->orderStatus($order));
        $this->assertSame(10.0, $this->getItemQuantity($first, $this->locationId));
        $this->assertSame(4.0, $this->getItemQuantity($second, $this->locationId));
        $this->assertCount(3, $this->purchaseOrder->getReceivings($order));
        $this->assertSame([], $this->purchaseOrder->getOpenOrders([$this->locationId]));
    }

    public function testRefreshStatus_AcceptsOverReceiptAsReceived(): void
    {
        $item  = $this->createStockedItem($this->locationId, 0, 5, $this->supplierId);
        $order = $this->createOrder($this->supplierId, $this->locationId, [$item => 5]);

        $this->receive($order, $item, $this->locationId, 8);

        $this->assertSame('received', $this->orderStatus($order));
        $this->assertSame('8.000', $this->orderLine($order, $item)['received']);
        $this->assertSame('0', $this->orderLine($order, $item)['outstanding']);
        $this->assertSame(8.0, $this->getItemQuantity($item, $this->locationId));
    }

    public function testRefreshStatus_AcceptsDeletedReceivingAsReopeningTheOrder(): void
    {
        $item  = $this->createStockedItem($this->locationId, 0, 5, $this->supplierId);
        $order = $this->createOrder($this->supplierId, $this->locationId, [$item => 5]);
        $this->receive($order, $item, $this->locationId, 2);
        $last = $this->receive($order, $item, $this->locationId, 3);
        $this->assertSame('received', $this->orderStatus($order));

        $this->assertTrue(model(Receiving::class)->delete_value($last, 1));

        $this->assertSame('partially_received', $this->orderStatus($order));
        $this->assertSame(2.0, $this->getItemQuantity($item, $this->locationId));
    }

    public function testCancel_AcceptsPartiallyReceivedOrderAndKeepsStock(): void
    {
        $item  = $this->createStockedItem($this->locationId, 0, 5, $this->supplierId);
        $order = $this->createOrder($this->supplierId, $this->locationId, [$item => 5]);
        $this->receive($order, $item, $this->locationId, 2);

        $this->assertTrue($this->purchaseOrder->cancel($order));
        $this->purchaseOrder->refreshStatus($order);

        $this->assertSame('cancelled', $this->orderStatus($order));
        $this->assertSame(2.0, $this->getItemQuantity($item, $this->locationId));
        $this->assertFalse($this->purchaseOrder->cancel($order));
    }

    public function testCancel_RejectsReceivedOrder(): void
    {
        $item  = $this->createStockedItem($this->locationId, 0, 5, $this->supplierId);
        $order = $this->createOrder($this->supplierId, $this->locationId, [$item => 5]);
        $this->receive($order, $item, $this->locationId, 5);

        $this->assertFalse($this->purchaseOrder->cancel($order));
        $this->assertSame('received', $this->orderStatus($order));
    }

    public function testGetOverReceipts_RequiresConfirmationForExtraQuantityAndUnknownItems(): void
    {
        $item  = $this->createStockedItem($this->locationId, 0, 5, $this->supplierId);
        $extra = $this->createStockedItem($this->locationId, 0, 5, $this->supplierId);
        $order = $this->createOrder($this->supplierId, $this->locationId, [$item => 6]);
        $this->receive($order, $item, $this->locationId, 2);

        $this->assertSame([], $this->purchaseOrder->getOverReceipts($order, [$this->cartLine($item, $this->locationId, 2, 2)]));

        // Two cart lines of one item add up.
        $over = $this->purchaseOrder->getOverReceipts($order, [$this->cartLine($item, $this->locationId, 3), $this->cartLine($item, $this->locationId, 2), $this->cartLine($extra, $this->locationId, 1)]);
        $this->assertSame(['5.000', '1.000'], array_column($over, 'receiving'));
        $this->assertSame(['4.000', '0'], array_column($over, 'outstanding'));
    }

    public function testGetOnOrder_AcceptsDraftsAndOpenOrdersMinusReceived(): void
    {
        $item = $this->createStockedItem($this->locationId, 0, 5, $this->supplierId);
        $this->createOrder($this->supplierId, $this->locationId, [$item => 3], PurchaseOrderStatus::Draft);
        $this->createOrder($this->supplierId, $this->locationId, [$item => 50], PurchaseOrderStatus::Cancelled);
        $open = $this->createOrder($this->supplierId, $this->locationId, [$item => 10]);
        $this->receive($open, $item, $this->locationId, 4);

        $this->assertSame(["{$item}-{$this->locationId}" => '9.000'], $this->purchaseOrder->getOnOrder([$item]));
    }

    public function testGetOrder_RejectsOrderWithALineAtAnotherLocation(): void
    {
        $other = $this->createLocation('Warehouse');
        $item  = $this->createStockedItem($this->locationId, 0, 5, $this->supplierId);
        $order = $this->createOrder($this->supplierId, $this->locationId, [$item => 5]);
        $this->db->table('purchase_orders_items')->insert(['purchase_order_id' => $order, 'item_id' => $item, 'location_id' => $other, 'quantity' => 1, 'cost_price' => 1]);

        $this->assertNull($this->purchaseOrder->getOrder($order, [$this->locationId]));
        $this->assertNull($this->purchaseOrder->getOrder($order, []));
        $this->assertCount(2, $this->purchaseOrder->getOrder($order, [$this->locationId, $other])['lines']);
        $this->assertNotContains((string) $order, array_map(strval(...), array_column($this->purchaseOrder->getOpenOrders([$this->locationId]), 'purchase_order_id')));
    }

    public function testGetOrders_AcceptsStatusAndSearchFilters(): void
    {
        $supplier = $this->createSupplier('Zed ' . uniqid());
        $item     = $this->createStockedItem($this->locationId, 0, 5, $supplier);
        $sent     = $this->createOrder($supplier, $this->locationId, [$item => 4]);
        $draft    = $this->createOrder($supplier, $this->locationId, [$item => 2], PurchaseOrderStatus::Draft);
        $ids      = fn (array $filters): array => array_map(intval(...), array_column($this->purchaseOrder->getOrders([$this->locationId], $filters), 'purchase_order_id'));

        $this->assertSame([$draft, $sent], $ids(['search' => 'Zed']));
        $this->assertSame([$draft], $ids(['search' => 'Zed', 'status' => ['draft']]));
        $this->assertSame([$sent], $ids(['search' => "PO {$sent}"]));
        $this->assertSame(1, $this->purchaseOrder->countOrders([$this->locationId], ['search' => 'Zed', 'status' => ['sent']]));
        $this->assertSame('10.00000', $this->purchaseOrder->getOrders([$this->locationId], ['search' => "PO {$sent}"])[0]['total']);
    }
}
