<?php

namespace Tests\Support;

use App\Models\Stock_location;
use Config\Database;

/**
 * Two stock locations and a handful of dated sales with known totals, for customers with full contact details.
 *
 * March 2024: 210.00 in "stock" (200.00 + 10.00 tax, cost 120.00) and 250.00 in "Kandy" (cost 150.00).
 * April 2024: 105.00 in "stock" (100.00 + 5.00 tax, cost 60.00), without a customer.
 */
trait BusinessFiguresFixtureTrait
{
    private const PERSONAL_DATA = ['Jane', 'Qwertyson', 'jane.q@example.test', '0771234567', '12 Secret Lane', 'ACC-998877', 'Kamal', 'Asdfgh', 'Nimal', 'Zyxwv', 'REF-556677', '4111222233334444'];

    private int $kandyId;
    private int $sellerId;
    private int $janeId;

    private function seedBusinessFigures(): void
    {
        $location = ['location_name' => 'Kandy'];
        model(Stock_location::class)->save_value($location, NEW_ENTRY);
        $this->kandyId  = (int) $location['location_id'];
        $this->sellerId = $this->createEmployee(first_name: 'Nimal', last_name: 'Zyxwv');
        $this->janeId   = $this->seedCustomer('Jane', 'Qwertyson', 'jane.q@example.test', 'ACC-998877');
        $kamalId        = $this->seedCustomer('Kamal', 'Asdfgh', 'kamal.a@example.test', 'ACC-112233');
        $riceId         = $this->seedItem('Rice 5kg', 'Groceries', 100, 60, 5, [1 => 2, $this->kandyId => 50]);
        $teaId          = $this->seedItem('Tea 400g', 'Beverages', 50, 30, 10, [1 => 40, $this->kandyId => 0]);

        $this->seedSale('2024-03-05 10:00:00', $this->janeId, $riceId, 2, 100, 60, 1, 10, 'Cash', 210);
        $this->seedSale('2024-03-06 16:30:00', $kamalId, $teaId, 5, 50, 30, $this->kandyId, 0, 'Gift Card:4111222233334444', 250);
        $this->seedSale('2024-04-02 09:15:00', null, $riceId, 1, 100, 60, 1, 5, 'Credit Card', 105);
    }

    private function seedCustomer(string $firstName, string $lastName, string $email, string $account): int
    {
        $db = Database::connect();
        $db->table('people')->insert([
            'first_name' => $firstName, 'last_name' => $lastName, 'email' => $email, 'phone_number' => '0771234567', 'address_1' => '12 Secret Lane',
            'address_2'  => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '',
        ]);
        $personId = (int) $db->insertID();
        $db->table('customers')->insert(['person_id' => $personId, 'account_number' => $account]);

        return $personId;
    }

    /**
     * @param array<int, int> $quantities Quantity in stock keyed by location ID
     */
    private function seedItem(string $name, string $category, float $price, float $cost, int $reorderLevel, array $quantities): int
    {
        $db = Database::connect();
        $db->table('items')->insert(['name' => $name, 'category' => $category, 'description' => '', 'cost_price' => $cost, 'unit_price' => $price, 'reorder_level' => $reorderLevel]);
        $itemId = (int) $db->insertID();

        foreach ($quantities as $locationId => $quantity) {
            $db->table('item_quantities')->insert(['item_id' => $itemId, 'location_id' => $locationId, 'quantity' => $quantity]);
        }

        return $itemId;
    }

    private function seedSale(string $time, ?int $customerId, int $itemId, int $quantity, float $price, float $cost, int $locationId, float $tax, string $paymentType, float $paid): void
    {
        $db = Database::connect();
        $db->table('sales')->insert(['sale_time' => $time, 'customer_id' => $customerId, 'employee_id' => $this->sellerId, 'comment' => 'Call Jane on 0771234567', 'sale_status' => COMPLETED, 'sale_type' => SALE_TYPE_POS]);
        $saleId = (int) $db->insertID();
        $db->table('sales_items')->insert(['sale_id' => $saleId, 'item_id' => $itemId, 'line' => 1, 'quantity_purchased' => $quantity, 'item_unit_price' => $price, 'item_cost_price' => $cost, 'item_location' => $locationId]);
        if ($tax > 0) {
            $db->table('sales_items_taxes')->insert(['sale_id' => $saleId, 'item_id' => $itemId, 'line' => 1, 'name' => 'VAT', 'percent' => 5, 'tax_type' => 1, 'item_tax_amount' => $tax]);
        }
        $db->table('sales_payments')->insert(['sale_id' => $saleId, 'payment_type' => $paymentType, 'payment_amount' => $paid, 'reference_code' => 'REF-556677']);
    }

    /**
     * @param list<string> $permissions
     *
     * @return list<array{permission_id: string, menu_group: string}>
     */
    private function grants(array $permissions): array
    {
        return array_map(static fn (string $permission): array => ['permission_id' => $permission, 'menu_group' => str_contains($permission, '_') ? '--' : 'home'], $permissions);
    }
}
