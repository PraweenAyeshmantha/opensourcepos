<?php

namespace Tests\Support;

use App\Models\Enums\PurchaseOrderStatus;
use App\Models\Item;
use App\Models\Item_quantity;
use App\Models\PurchaseOrder;
use App\Models\Receiving;
use App\Models\Stock_location;
use App\Models\Supplier;

/**
 * Locations, suppliers, stocked items and purchase orders, created through the application's own models.
 * Needs EmployeeFixtureTrait.
 */
trait PurchaseOrderFixtureTrait
{
    protected function createLocation(string $name): int
    {
        $location = ['location_name' => $name . '_' . bin2hex(random_bytes(4)), 'deleted' => 0];
        $this->assertTrue(model(Stock_location::class)->save_value($location, NEW_ENTRY));

        return (int) $location['location_id'];
    }

    protected function createSupplier(string $company, string $email = ''): int
    {
        $person = [
            'first_name' => 'Sam', 'last_name' => 'Perera', 'email' => $email, 'phone_number' => '555-0400',
            'address_1'  => '12 Main Street', 'address_2' => '', 'city' => 'Kandy', 'state' => '', 'zip' => '20000', 'country' => '', 'comments' => '',
        ];
        $supplier = ['company_name' => $company, 'agency_name' => '', 'category' => GOODS_SUPPLIER, 'account_number' => null, 'tax_id' => ''];
        $this->assertTrue(model(Supplier::class)->save_supplier($person, $supplier));

        return (int) $person['person_id'];
    }

    /**
     * An item with the given stock at one location.
     */
    protected function createStockedItem(int $locationId, float $stock, float $reorderLevel, ?int $supplierId, array $attributes = []): int
    {
        $item = $attributes + [
            'item_id'               => null,
            'name'                  => 'Item ' . uniqid(),
            'description'           => '',
            'category'              => 'General',
            'supplier_id'           => $supplierId,
            'cost_price'            => 2.50,
            'unit_price'            => 5.00,
            'reorder_level'         => $reorderLevel,
            'item_number'           => 'PO-' . uniqid(),
            'allow_alt_description' => 0,
            'is_serialized'         => 0,
            'stock_type'            => HAS_STOCK,
            'deleted'               => 0,
        ];
        $this->assertTrue(model(Item::class)->save_value($item));
        $itemId = (int) $item['item_id'];
        $this->assertTrue(model(Item_quantity::class)->save_value(['quantity' => $stock, 'item_id' => $itemId, 'location_id' => $locationId], $itemId, $locationId));

        return $itemId;
    }

    /**
     * @param array<int, int|string> $quantities Ordered quantity by item id
     */
    protected function createOrder(int $supplierId, int $locationId, array $quantities, PurchaseOrderStatus $status = PurchaseOrderStatus::Sent): int
    {
        $this->db->table('purchase_orders')->insert([
            'supplier_id' => $supplierId,
            'employee_id' => 1,
            'status'      => $status->value,
            'created_at'  => '2026-12-01 09:00:00',
            'sent_at'     => $status === PurchaseOrderStatus::Draft ? null : '2026-12-01 10:00:00',
        ]);
        $orderId = (int) $this->db->insertID();

        foreach ($quantities as $itemId => $quantity) {
            $this->db->table('purchase_orders_items')->insert([
                'purchase_order_id' => $orderId, 'item_id' => $itemId, 'location_id' => $locationId, 'quantity' => $quantity, 'cost_price' => '2.50',
            ]);
        }

        return $orderId;
    }

    /**
     * Books a receiving the way the register does.
     */
    protected function receive(?int $orderId, int $itemId, int $locationId, float $quantity, float $packSize = 1): int
    {
        return model(Receiving::class)->save_value(
            [$this->cartLine($itemId, $locationId, $quantity, $packSize)],
            NEW_ENTRY,
            1,
            '',
            '',
            'Cash',
            NEW_ENTRY,
            $orderId,
        );
    }

    protected function cartLine(int $itemId, int $locationId, float $quantity, float $packSize = 1): array
    {
        return [
            'item_id'       => $itemId, 'line' => 1, 'name' => 'Cart item', 'stock_name' => 'Store', 'description' => '', 'serialnumber' => '',
            'quantity'      => $quantity, 'receiving_quantity' => $packSize, 'discount' => 0, 'discount_type' => 0, 'price' => 2.50,
            'item_location' => $locationId,
        ];
    }

    protected function orderStatus(int $orderId): string
    {
        return $this->db->table('purchase_orders')->where('purchase_order_id', $orderId)->get()->getRow()->status;
    }

    protected function orderLine(int $orderId, int $itemId): ?array
    {
        return array_column(model(PurchaseOrder::class)->getLines($orderId), null, 'item_id')[$itemId] ?? null;
    }

    /**
     * Grants for a module with access to the given locations only.
     */
    protected function moduleGrants(string $module, int ...$locationIds): array
    {
        $grants = [['permission_id' => $module, 'menu_group' => 'home']];

        foreach ($locationIds as $locationId) {
            $grants[] = ['permission_id' => $this->locationPermission($module, $locationId), 'menu_group' => '--'];
        }

        return $grants;
    }

    protected function locationPermission(string $module, int $locationId): string
    {
        return $this->db->table('permissions')->where(['module_id' => $module, 'location_id' => $locationId])->get()->getRow()->permission_id;
    }
}
