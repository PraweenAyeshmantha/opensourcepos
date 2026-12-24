<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class AddLoyaltyRules extends Migration
{
    private const DEFAULTS = [
        'loyalty_earn_mode'          => 'amount',
        'loyalty_spend_per_point'    => '100',
        'loyalty_point_value'        => '1',
        'loyalty_redeem_min_points'  => '100',
        'loyalty_redeem_max_percent' => '50',
        'loyalty_redeem_approval'    => '1',
    ];

    // What rewards did before there were rules, for shops whose customers already collect points.
    private const UNCHANGED = [
        'loyalty_earn_mode'          => 'package',
        'loyalty_redeem_min_points'  => '0',
        'loyalty_redeem_max_percent' => '100',
        'loyalty_redeem_approval'    => '0',
    ];

    public function up(): void
    {
        $inUse = ! empty($this->setting('customer_reward_enable'));
        $rules = $inUse ? array_merge(self::DEFAULTS, self::UNCHANGED) : self::DEFAULTS;

        foreach ($rules as $key => $value) {
            $this->db->table('app_config')->ignore(true)->insert(['key' => $key, 'value' => $value]);
        }

        if ($inUse || ! empty($this->setting('loyalty_default_package'))) {
            return;
        }

        // Without a package a new member earns nothing, so turning rewards on would seem not to work.
        $package = $this->db->table('customers_packages')->where('deleted', 0)->orderBy('package_id')->get()->getRow();
        if ($package !== null) {
            $this->db->table('app_config')->where('key', 'loyalty_default_package')->update(['value' => $package->package_id]);
        }
    }

    public function down(): void
    {
        $this->db->table('app_config')->whereIn('key', array_keys(self::DEFAULTS))->delete();
    }

    private function setting(string $key): ?string
    {
        return $this->db->table('app_config')->where('key', $key)->get()->getRow()?->value;
    }
}
