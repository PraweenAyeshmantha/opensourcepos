<?php

namespace App\Models;

use CodeIgniter\Model;

/**
 * The history behind customers.points. Every balance change goes through here, so the two always agree.
 */
class LoyaltyTransaction extends Model
{
    public const OPENING = 'opening';
    public const EARN    = 'earn';
    public const REDEEM  = 'redeem';
    public const REVERSE = 'reverse';

    protected $table         = 'loyalty_transactions';
    protected $primaryKey    = 'id';
    protected $allowedFields = [
        'created_at',
        'customer_id',
        'type',
        'points',
        'balance_after',
        'sale_id',
        'employee_id',
    ];

    /**
     * Adds (or, when negative, takes) points and records the change.
     *
     * @param bool $limitToBalance take what is left instead of refusing when the balance is too low
     *
     * @return float|null the points actually moved, or null when refused
     */
    public function record(int $customerId, string $type, float $points, ?int $saleId, ?int $employeeId, bool $limitToBalance = false): ?float
    {
        $points = round($points, 2);

        if ($points === 0.0) {
            return 0.0;
        }

        $this->db->transStart();
        $moved = $this->move($customerId, $type, $points, $saleId, $employeeId, $limitToBalance);
        $this->db->transComplete();

        return $moved;
    }

    /**
     * Undoes whatever a sale still contributes to its customer's balance. Safe to repeat.
     */
    public function reverseSale(int $saleId, ?int $employeeId): void
    {
        $rows = $this->db->table($this->table)
            ->select('customer_id')
            ->selectSum('points')
            ->where('sale_id', $saleId)
            ->groupBy('customer_id')
            ->get()
            ->getResult();

        foreach ($rows as $row) {
            $this->record((int) $row->customer_id, self::REVERSE, -(float) $row->points, $saleId, $employeeId, true);
        }
    }

    /**
     * The points a sale still contributes to balances, or null when it never moved any.
     */
    public function getSalePoints(int $saleId): ?float
    {
        $points = $this->db->table($this->table)->selectSum('points')->where('sale_id', $saleId)->get()->getRow()->points;

        return $points === null ? null : round((float) $points, 2);
    }

    public function clearBalance(int $customerId): void
    {
        $points = (float) model(Customer::class)->get_info($customerId)->points;

        $this->record($customerId, self::REVERSE, -$points, null, null, true);
    }

    /**
     * What a sale moved when it was completed or last edited, so a reprinted receipt matches the first one.
     *
     * @return array{earned: float, used: float, balance: float}|null null when the sale moved none of this customer's points
     */
    public function getSaleSummary(int $saleId, int $customerId): ?array
    {
        $rows = $this->db->table($this->table)
            ->where('sale_id', $saleId)
            ->where('customer_id', $customerId)
            ->orderBy('id')
            ->get()
            ->getResultArray();

        $none     = [self::EARN => 0.0, self::REDEEM => 0.0];
        $moved    = $none;
        $balance  = null;
        $reversed = false;

        foreach ($rows as $row) {
            if ($row['type'] === self::REVERSE) {
                $reversed = true;

                continue;
            }

            // Points given again after being taken back replace the earlier ones.
            if ($reversed) {
                $moved    = $none;
                $reversed = false;
            }
            $moved[$row['type']] += (float) $row['points'];
            $balance = (float) $row['balance_after'];
        }

        if ($balance === null) {
            return null;
        }

        return [
            'earned'  => round($moved[self::EARN], 2),
            'used'    => 0.0 - round($moved[self::REDEEM], 2),
            'balance' => $balance,
        ];
    }

    /**
     * @return list<array<string, string|null>> newest first
     */
    public function getHistory(int $customerId, int $limit = 50): array
    {
        return $this->db->table($this->table)
            ->where('customer_id', $customerId)
            ->orderBy('id', 'DESC')
            ->limit($limit)
            ->get()
            ->getResultArray();
    }

    private function move(int $customerId, string $type, float $points, ?int $saleId, ?int $employeeId, bool $limitToBalance): ?float
    {
        $query = $this->db->query(
            'SELECT points FROM ' . $this->db->prefixTable('customers') . ' WHERE person_id = ? FOR UPDATE',
            [$customerId],
        );
        $customer = $query === false ? null : $query->getRow();

        if ($customer === null) {
            return null;
        }

        $balance = (float) $customer->points;

        if (round($balance + $points, 2) < 0) {
            if (! $limitToBalance) {
                return null;
            }

            $points = -$balance;
        }

        if ($points === 0.0 || $points === -0.0) {
            return 0.0;
        }

        if (! model(Customer::class)->adjustRewardPoints($customerId, $points)) {
            return null;
        }

        $this->db->table($this->table)->insert([
            'created_at'    => date('Y-m-d H:i:s'),
            'customer_id'   => $customerId,
            'type'          => $type,
            'points'        => $points,
            'balance_after' => round($balance + $points, 2),
            'sale_id'       => $saleId,
            'employee_id'   => $employeeId,
        ]);

        return $points;
    }
}
