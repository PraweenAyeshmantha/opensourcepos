<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class AddLoyaltyAdjustments extends Migration
{
    // Not customers_...: a module's first sub-permission closes it to employees who only have the module itself.
    private const PERMISSIONS = [
        'sales_adjust_points' => 'sales',
        'reports_loyalty'     => 'reports',
    ];

    public function up(): void
    {
        $this->forge->addColumn('loyalty_transactions', [
            'note' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
        ]);

        foreach (self::PERMISSIONS as $permissionId => $moduleId) {
            $this->db->table('permissions')->ignore(true)->insert(['permission_id' => $permissionId, 'module_id' => $moduleId]);
        }

        foreach ($this->administrators() as $personId) {
            foreach (array_keys(self::PERMISSIONS) as $permissionId) {
                $this->db->table('grants')->ignore(true)->insert(['permission_id' => $permissionId, 'person_id' => $personId, 'menu_group' => '--']);
            }
        }
    }

    public function down(): void
    {
        $permissionIds = array_keys(self::PERMISSIONS);
        $this->db->table('grants')->whereIn('permission_id', $permissionIds)->delete();
        $this->db->table('permissions')->whereIn('permission_id', $permissionIds)->delete();
        $this->forge->dropColumn('loyalty_transactions', 'note');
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
