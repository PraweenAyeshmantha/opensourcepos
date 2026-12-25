<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class AddOfflineRegister extends Migration
{
    private const PERMISSION = 'sales_offline';
    private const SETTINGS   = ['offline_enabled' => '0', 'offline_used' => '0'];

    public function up(): void
    {
        foreach (self::SETTINGS as $key => $value) {
            $this->db->table('app_config')->ignore(true)->insert(['key' => $key, 'value' => $value]);
        }

        $this->db->table('permissions')->ignore(true)->insert(['permission_id' => self::PERMISSION, 'module_id' => 'sales']);

        foreach ($this->administrators() as $personId) {
            $this->db->table('grants')->ignore(true)->insert(['permission_id' => self::PERMISSION, 'person_id' => $personId, 'menu_group' => '--']);
        }
    }

    public function down(): void
    {
        $this->db->table('grants')->where('permission_id', self::PERMISSION)->delete();
        $this->db->table('permissions')->where('permission_id', self::PERMISSION)->delete();
        $this->db->table('app_config')->whereIn('key', array_keys(self::SETTINGS))->delete();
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
