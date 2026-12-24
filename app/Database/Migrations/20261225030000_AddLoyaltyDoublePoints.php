<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class AddLoyaltyDoublePoints extends Migration
{
    private const SETTINGS = ['loyalty_double_from', 'loyalty_double_to'];

    public function up(): void
    {
        // Kept with the sale, so a refund or an edit after the last day still uses the rate the sale earned at.
        $this->forge->addColumn('sales_reward_points', [
            'multiplier' => ['type' => 'TINYINT', 'constraint' => 3, 'unsigned' => true, 'null' => false, 'default' => 1],
        ]);

        foreach (self::SETTINGS as $key) {
            $this->db->table('app_config')->ignore(true)->insert(['key' => $key, 'value' => '']);
        }
    }

    public function down(): void
    {
        $this->db->table('app_config')->whereIn('key', self::SETTINGS)->delete();
        $this->forge->dropColumn('sales_reward_points', 'multiplier');
    }
}
