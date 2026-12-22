<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class CreateManagerApprovals extends Migration
{
    private const PERMISSIONS = [
        'sales_approve'     => 'sales',
        'reports_approvals' => 'reports',
    ];
    private const SETTINGS = [
        'approvals_enabled'         => '0',
        'approval_discount'         => '0',
        'approval_discount_percent' => '0',
        'approval_discount_amount'  => '0',
        'approval_returns'          => 'off',
        'approval_return_amount'    => '0',
    ];

    public function up(): void
    {
        $this->forge->addField([
            'id'           => ['type' => 'BIGINT', 'auto_increment' => true],
            'created_at'   => ['type' => 'DATETIME'],
            'action'       => ['type' => 'VARCHAR', 'constraint' => 16],
            'outcome'      => ['type' => 'VARCHAR', 'constraint' => 16],
            'sale_id'      => ['type' => 'INT', 'null' => true],
            'requested_by' => ['type' => 'INT'],
            'approved_by'  => ['type' => 'INT', 'null' => true],
            'amount'       => ['type' => 'DECIMAL', 'constraint' => '15,4', 'default' => 0],
            'detail'       => ['type' => 'TEXT', 'null' => true],
            'reason'       => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'ip_address'   => ['type' => 'VARCHAR', 'constraint' => 45, 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey('created_at');
        $this->forge->addKey('sale_id');
        $this->forge->addKey(['requested_by', 'created_at']);
        $this->forge->createTable('approval_log', true);

        foreach (self::SETTINGS as $key => $value) {
            $this->db->table('app_config')->ignore(true)->insert(['key' => $key, 'value' => $value]);
        }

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
        $this->db->table('app_config')->whereIn('key', array_keys(self::SETTINGS))->delete();
        $this->forge->dropTable('approval_log', true);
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
