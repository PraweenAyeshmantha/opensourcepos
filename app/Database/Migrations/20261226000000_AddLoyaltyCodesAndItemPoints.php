<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class AddLoyaltyCodesAndItemPoints extends Migration
{
    private const SETTINGS = ['loyalty_redeem_code' => '0', 'msg_gateway' => ''];

    public function up(): void
    {
        // Points for each unit bought. Kept with the sale line, so a refund by receipt takes back what was given.
        $points = ['bonus_points' => ['type' => 'DECIMAL', 'constraint' => '8,2', 'null' => false, 'default' => 0]];
        $this->forge->addColumn('promotions', $points);
        $this->forge->addColumn('sales_items', $points);

        foreach (self::SETTINGS as $key => $value) {
            $this->db->table('app_config')->ignore(true)->insert(['key' => $key, 'value' => $value]);
        }
    }

    public function down(): void
    {
        $this->db->table('app_config')->whereIn('key', array_keys(self::SETTINGS))->delete();
        $this->forge->dropColumn('sales_items', 'bonus_points');
        $this->forge->dropColumn('promotions', 'bonus_points');
    }
}
