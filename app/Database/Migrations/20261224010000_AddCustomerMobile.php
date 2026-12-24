<?php

namespace App\Database\Migrations;

use App\Libraries\MobileNumber;
use CodeIgniter\Database\Migration;

class AddCustomerMobile extends Migration
{
    public function up(): void
    {
        $customers = $this->db->prefixTable('customers');
        $this->db->query("ALTER TABLE `{$customers}` ADD COLUMN `mobile` VARCHAR(16) NULL DEFAULT NULL, ADD UNIQUE KEY `mobile` (`mobile`)");

        $rows = $this->db->table('customers')
            ->select('customers.person_id, people.phone_number')
            ->join('people', 'people.person_id = customers.person_id')
            ->where('customers.deleted', 0)
            ->where('people.phone_number !=', '')
            ->orderBy('customers.person_id')
            ->get()
            ->getResult();

        // Customers who share a number: the oldest record keeps it.
        $mobiles = [];

        foreach ($rows as $row) {
            $mobile = MobileNumber::normalize((string) $row->phone_number);
            if ($mobile !== null && ! isset($mobiles[$mobile])) {
                $mobiles[$mobile] = ['person_id' => (int) $row->person_id, 'mobile' => $mobile];
            }
        }

        if ($mobiles !== []) {
            $this->db->table('customers')->updateBatch(array_values($mobiles), 'person_id');
        }

        $this->db->table('app_config')->ignore(true)->insert(['key' => 'loyalty_default_package', 'value' => '']);
    }

    public function down(): void
    {
        $this->db->table('app_config')->where('key', 'loyalty_default_package')->delete();
        $this->forge->dropColumn('customers', 'mobile');
    }
}
