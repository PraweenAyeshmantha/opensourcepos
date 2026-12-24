<?php

namespace App\Models;

use CodeIgniter\Model;
use Config\OSPOS;

/**
 * Moves members between reward packages by what they spent lately.
 *
 * A package with a tier_spend is a tier. Members whose package has none, such as one for staff, are left alone.
 */
class LoyaltyTier extends Model
{
    public const MONTHS = 12;

    protected $table      = 'customers_packages';
    protected $primaryKey = 'package_id';

    /**
     * Puts a member in the highest tier their spending reaches, or in the lowest one when it reaches none.
     */
    public function review(?int $customerId, ?int $employeeId): void
    {
        $settings = config(OSPOS::class)->settings;

        if (empty($customerId) || empty($settings['customer_reward_enable']) || empty($settings['loyalty_tiers'])) {
            return;
        }

        $tiers   = array_column($this->tiers(), null, 'package_id');
        $current = $tiers[$this->packageOf($customerId)] ?? null;

        if ($current === null) {
            return;
        }

        $spent  = $this->spending($customerId);
        $earned = reset($tiers);

        foreach ($tiers as $tier) {
            if ($spent >= (float) $tier['tier_spend']) {
                $earned = $tier;
            }
        }

        if ($earned['package_id'] === $current['package_id']) {
            return;
        }

        $this->db->table('customers')->where('person_id', $customerId)->update(['package_id' => $earned['package_id']]);
        model(LoyaltyTransaction::class)->recordTier($customerId, "{$current['package_name']} → {$earned['package_name']}", $employeeId);
    }

    /**
     * What a customer paid in the last months, counted as for earning points: without the part paid with points, and
     * less every refund.
     */
    public function spending(int $customerId): float
    {
        $payments = $this->db->prefixTable('sales_payments');
        $sales    = $this->db->prefixTable('sales');

        $row = $this->db->query(
            "SELECT SUM(CASE WHEN paid > 0 THEN GREATEST(0, paid - GREATEST(0, with_points)) ELSE paid END) AS spent
                FROM (
                    SELECT SUM(payments.payment_amount - payments.cash_refund) AS paid,
                           SUM(CASE WHEN SUBSTRING_INDEX(payments.payment_type, ':', 1) = ? THEN payments.payment_amount ELSE 0 END) AS with_points
                    FROM `{$sales}` AS sales
                    JOIN `{$payments}` AS payments ON payments.sale_id = sales.sale_id
                    WHERE sales.customer_id = ? AND sales.sale_status = ? AND sales.sale_time >= ?
                    GROUP BY sales.sale_id
                ) AS totals",
            [lang('Sales.rewards'), $customerId, COMPLETED, date('Y-m-d H:i:s', strtotime('-' . self::MONTHS . ' months'))],
        )->getRow();

        return round((float) $row->spent, 2);
    }

    /**
     * @return list<array<string, string>> the lowest tier first
     */
    private function tiers(): array
    {
        return $this->db->table($this->table)
            ->where('deleted', 0)
            ->where('tier_spend IS NOT NULL')
            ->orderBy('tier_spend')
            ->orderBy('package_id')
            ->get()
            ->getResultArray();
    }

    private function packageOf(int $customerId): int
    {
        return (int) $this->db->table('customers')->select('package_id')->where('person_id', $customerId)->get()->getRow()?->package_id;
    }
}
