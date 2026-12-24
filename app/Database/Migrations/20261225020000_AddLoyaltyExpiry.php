<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class AddLoyaltyExpiry extends Migration
{
    private const SETTINGS = [
        'loyalty_expiry_months'  => '0',
        'loyalty_expiry_from'    => '',
        'loyalty_expiry_checked' => '',
    ];

    public function up(): void
    {
        foreach (self::SETTINGS as $key => $value) {
            $this->db->table('app_config')->ignore(true)->insert(['key' => $key, 'value' => $value]);
        }
    }

    public function down(): void
    {
        $this->db->table('app_config')->whereIn('key', array_keys(self::SETTINGS))->delete();
    }
}
