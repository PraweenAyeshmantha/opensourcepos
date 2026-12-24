<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class AddLoyaltyTiers extends Migration
{
    public function up(): void
    {
        // Empty means the package is only given by hand.
        $this->forge->addColumn('customers_packages', [
            'tier_spend' => ['type' => 'DECIMAL', 'constraint' => '15,2', 'null' => true],
        ]);
        $this->db->table('app_config')->ignore(true)->insert(['key' => 'loyalty_tiers', 'value' => '0']);
    }

    public function down(): void
    {
        $this->db->table('app_config')->where('key', 'loyalty_tiers')->delete();
        $this->forge->dropColumn('customers_packages', 'tier_spend');
    }
}
