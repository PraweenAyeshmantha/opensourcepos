<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class CreateSupplierAccounts extends Migration
{
    /**
     * Not "suppliers_...": Employee::has_module_grant matches by prefix, and an employee holding only the Suppliers
     * grant would lose that module as soon as it had such a permission.
     */
    private const PERMISSION = 'supplier_payables';

    public function up(): void
    {
        $this->forge->addField([
            'cheque_id'     => ['type' => 'INT', 'auto_increment' => true],
            'supplier_id'   => ['type' => 'INT'],
            'cheque_number' => ['type' => 'VARCHAR', 'constraint' => 50],
            'bank'          => ['type' => 'VARCHAR', 'constraint' => 100, 'default' => ''],
            'amount'        => ['type' => 'DECIMAL', 'constraint' => '15,2'],
            'due_date'      => ['type' => 'DATE'],
            'status'        => ['type' => 'VARCHAR', 'constraint' => 20, 'default' => 'pending'],
            'status_at'     => ['type' => 'DATETIME', 'null' => true],
            'comment'       => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'employee_id'   => ['type' => 'INT'],
            'created_at'    => ['type' => 'DATETIME'],
        ]);
        $this->forge->addKey('cheque_id', true);
        $this->forge->addKey(['status', 'due_date']);
        $this->forge->addForeignKey('supplier_id', 'suppliers', 'person_id');
        $this->forge->addForeignKey('employee_id', 'employees', 'person_id');
        $this->forge->createTable('supplier_cheques');

        // receiving_id has no foreign key: deleting a receiving removes its row, but the account keeps its history.
        $this->forge->addField([
            'entry_id'     => ['type' => 'INT', 'auto_increment' => true],
            'supplier_id'  => ['type' => 'INT'],
            'entry_time'   => ['type' => 'DATETIME'],
            'entry_type'   => ['type' => 'VARCHAR', 'constraint' => 20],
            'amount'       => ['type' => 'DECIMAL', 'constraint' => '15,2'],
            'receiving_id' => ['type' => 'INT', 'null' => true],
            'cheque_id'    => ['type' => 'INT', 'null' => true],
            'payment_type' => ['type' => 'VARCHAR', 'constraint' => 40, 'null' => true],
            'reference'    => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'comment'      => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'employee_id'  => ['type' => 'INT'],
            'reverses_id'  => ['type' => 'INT', 'null' => true],
        ]);
        $this->forge->addKey('entry_id', true);
        $this->forge->addKey(['supplier_id', 'entry_time']);
        $this->forge->addKey('receiving_id');
        $this->forge->addUniqueKey('reverses_id');
        $this->forge->addForeignKey('supplier_id', 'suppliers', 'person_id');
        $this->forge->addForeignKey('cheque_id', 'supplier_cheques', 'cheque_id');
        $this->forge->addForeignKey('employee_id', 'employees', 'person_id');
        $this->forge->addForeignKey('reverses_id', 'supplier_account_entries', 'entry_id');
        $this->forge->createTable('supplier_account_entries');

        // Nobody recorded whether older "Due" receivings were paid, so they never count, even when edited later.
        $lastReceiving = $this->db->table('receivings')->selectMax('receiving_id')->get()->getRow()->receiving_id;

        foreach (['supplier_accounts_after_receiving' => (string) (int) $lastReceiving, 'cheque_reminder_days' => '3', 'cheque_reminder_email' => '1'] as $key => $value) {
            $this->db->table('app_config')->ignore(true)->insert(['key' => $key, 'value' => $value]);
        }

        $this->db->table('permissions')->ignore(true)->insert(['permission_id' => self::PERMISSION, 'module_id' => 'suppliers']);

        foreach ($this->administrators() as $personId) {
            $this->db->table('grants')->ignore(true)->insert(['permission_id' => self::PERMISSION, 'person_id' => $personId, 'menu_group' => '--']);
        }
    }

    public function down(): void
    {
        $this->forge->dropTable('supplier_account_entries', true);
        $this->forge->dropTable('supplier_cheques', true);
        $this->db->table('app_config')->whereIn('key', ['supplier_accounts_after_receiving', 'cheque_reminder_days', 'cheque_reminder_email'])->delete();
        $this->db->table('grants')->where('permission_id', self::PERMISSION)->delete();
        $this->db->table('permissions')->where('permission_id', self::PERMISSION)->delete();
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
