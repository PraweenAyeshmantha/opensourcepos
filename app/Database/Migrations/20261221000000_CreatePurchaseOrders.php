<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class CreatePurchaseOrders extends Migration
{
    private const MODULE = 'purchase_orders';

    public function up(): void
    {
        $this->createTables();
        $this->linkReceivings();
        $this->addModule();

        $this->db->table('app_config')->ignore(true)->insert(['key' => 'purchase_order_buffer', 'value' => '0']);
    }

    public function down(): void
    {
        $receivings = $this->db->prefixTable('receivings');

        $this->db->query("ALTER TABLE `{$receivings}` DROP FOREIGN KEY `{$receivings}_ibfk_purchase_order`");
        $this->db->query("ALTER TABLE `{$receivings}` DROP COLUMN `purchase_order_id`");
        $this->forge->dropTable('purchase_orders_items', true);
        $this->forge->dropTable('purchase_orders', true);

        $permissionIds = array_column(
            $this->db->table('permissions')->select('permission_id')->where('module_id', self::MODULE)->get()->getResultArray(),
            'permission_id',
        );
        if ($permissionIds !== []) {
            $this->db->table('grants')->whereIn('permission_id', $permissionIds)->delete();
            $this->db->table('permissions')->whereIn('permission_id', $permissionIds)->delete();
        }
        $this->db->table('modules')->where('module_id', self::MODULE)->delete();
        $this->db->table('app_config')->where('key', 'purchase_order_buffer')->delete();
    }

    private function createTables(): void
    {
        $this->forge->addField([
            'purchase_order_id' => ['type' => 'INT', 'auto_increment' => true],
            'supplier_id'       => ['type' => 'INT'],
            'employee_id'       => ['type' => 'INT'],
            'status'            => ['type' => 'VARCHAR', 'constraint' => 20, 'default' => 'draft'],
            'created_at'        => ['type' => 'DATETIME'],
            'sent_at'           => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addKey('purchase_order_id', true);
        $this->forge->addKey('status');
        $this->forge->addForeignKey('supplier_id', 'suppliers', 'person_id');
        $this->forge->addForeignKey('employee_id', 'employees', 'person_id');
        $this->forge->createTable('purchase_orders');

        $this->forge->addField([
            'purchase_order_id' => ['type' => 'INT'],
            'item_id'           => ['type' => 'INT'],
            'location_id'       => ['type' => 'INT'],
            'quantity'          => ['type' => 'DECIMAL', 'constraint' => '15,3'],
            'cost_price'        => ['type' => 'DECIMAL', 'constraint' => '15,2'],
        ]);
        $this->forge->addKey(['purchase_order_id', 'item_id', 'location_id'], true);
        $this->forge->addForeignKey('purchase_order_id', 'purchase_orders', 'purchase_order_id');
        $this->forge->addForeignKey('item_id', 'items', 'item_id');
        $this->forge->addForeignKey('location_id', 'stock_locations', 'location_id');
        $this->forge->createTable('purchase_orders_items');
    }

    private function linkReceivings(): void
    {
        $receivings     = $this->db->prefixTable('receivings');
        $purchaseOrders = $this->db->prefixTable('purchase_orders');

        $this->db->query("ALTER TABLE `{$receivings}`
            ADD COLUMN `purchase_order_id` INT NULL DEFAULT NULL,
            ADD CONSTRAINT `{$receivings}_ibfk_purchase_order` FOREIGN KEY (`purchase_order_id`) REFERENCES `{$purchaseOrders}` (`purchase_order_id`)");
    }

    /**
     * Only administrators get the module; they can grant it to others on the employee's Permissions tab.
     */
    private function addModule(): void
    {
        $this->db->table('modules')->insert([
            'module_id'     => self::MODULE,
            'name_lang_key' => 'module_purchase_orders',
            'desc_lang_key' => 'module_purchase_orders_desc',
            'sort'          => 65,
        ]);

        $permissions = [['permission_id' => self::MODULE, 'module_id' => self::MODULE, 'location_id' => null]];

        foreach ($this->db->table('stock_locations')->where('deleted', 0)->get()->getResult() as $location) {
            $permissions[] = [
                'permission_id' => self::MODULE . '_' . str_replace(' ', '_', $location->location_name),
                'module_id'     => self::MODULE,
                'location_id'   => (int) $location->location_id,
            ];
        }

        foreach ($permissions as $permission) {
            $this->db->table('permissions')->insert($permission);
        }

        foreach ($this->administrators() as $personId) {
            foreach ($permissions as $permission) {
                $this->db->table('grants')->insert([
                    'permission_id' => $permission['permission_id'],
                    'person_id'     => $personId,
                    'menu_group'    => $permission['location_id'] === null ? 'home' : '--',
                ]);
            }
        }
    }

    /**
     * @return list<int>
     */
    private function administrators(): array
    {
        $administrators = [];

        foreach ($this->db->table('employees')->where('deleted', 0)->get()->getResult() as $employee) {
            $adminGrants = $this->db->table('grants')
                ->where('person_id', $employee->person_id)
                ->whereIn('permission_id', ADMIN_MODULES)
                ->countAllResults();

            if ((int) $employee->person_id === 1 || $adminGrants === count(ADMIN_MODULES)) {
                $administrators[] = (int) $employee->person_id;
            }
        }

        return $administrators;
    }
}
