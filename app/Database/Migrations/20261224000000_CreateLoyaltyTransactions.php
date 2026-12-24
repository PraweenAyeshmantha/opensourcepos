<?php

namespace App\Database\Migrations;

use App\Models\LoyaltyTransaction;
use CodeIgniter\Database\Migration;

class CreateLoyaltyTransactions extends Migration
{
    public function up(): void
    {
        $customers = $this->db->prefixTable('customers');

        // A NULL balance stays NULL whatever is added to it, so new customers never collected points.
        $this->db->query("UPDATE `{$customers}` SET `points` = 0 WHERE `points` IS NULL");
        $this->db->query("ALTER TABLE `{$customers}` MODIFY `points` DECIMAL(15,2) NOT NULL DEFAULT 0");

        $this->forge->addField([
            'id'            => ['type' => 'BIGINT', 'auto_increment' => true],
            'created_at'    => ['type' => 'DATETIME'],
            'customer_id'   => ['type' => 'INT'],
            'type'          => ['type' => 'VARCHAR', 'constraint' => 16],
            'points'        => ['type' => 'DECIMAL', 'constraint' => '15,2'],
            'balance_after' => ['type' => 'DECIMAL', 'constraint' => '15,2'],
            'sale_id'       => ['type' => 'INT', 'null' => true],
            'employee_id'   => ['type' => 'INT', 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey('customer_id');
        $this->forge->addKey('sale_id');
        $this->forge->createTable('loyalty_transactions');

        $transactions = $this->db->prefixTable('loyalty_transactions');
        $this->db->query(
            "INSERT INTO `{$transactions}` (`created_at`, `customer_id`, `type`, `points`, `balance_after`)
                SELECT ?, `person_id`, ?, `points`, `points` FROM `{$customers}` WHERE `points` <> 0",
            [date('Y-m-d H:i:s'), LoyaltyTransaction::OPENING],
        );
    }

    public function down(): void
    {
        $customers = $this->db->prefixTable('customers');

        $this->forge->dropTable('loyalty_transactions', true);
        $this->db->query("ALTER TABLE `{$customers}` MODIFY `points` INT NULL DEFAULT NULL");
    }
}
