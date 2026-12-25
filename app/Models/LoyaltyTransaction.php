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
    public const ADJUST  = 'adjust';
    public const TIER    = 'tier';
    public const EXPIRE  = 'expire';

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
        'note',
    ];

    /**
     * Adds (or, when negative, takes) points and records the change.
     *
     * @param bool        $limitToBalance take what is left instead of refusing when the balance is too low
     * @param string|null $note           why, for a change made by hand
     *
     * @return float|null the points actually moved, or null when refused
     */
    public function record(int $customerId, string $type, float $points, ?int $saleId, ?int $employeeId, bool $limitToBalance = false, ?string $note = null): ?float
    {
        $points = round($points, 2);

        if ($points === 0.0) {
            return 0.0;
        }

        $this->db->transStart();
        $moved = $this->move($customerId, $type, $points, $saleId, $employeeId, $limitToBalance, $note);
        $this->db->transComplete();

        return $moved;
    }

    /**
     * Notes a change of package. It moves no points and belongs to no sale, so receipts and reversals ignore it.
     */
    public function recordTier(int $customerId, string $note, ?int $employeeId): void
    {
        $this->db->table($this->table)->insert([
            'created_at'    => date('Y-m-d H:i:s'),
            'customer_id'   => $customerId,
            'type'          => self::TIER,
            'points'        => 0,
            'balance_after' => (float) model(Customer::class)->get_info($customerId)->points,
            'employee_id'   => $employeeId,
            'note'          => $note,
        ]);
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
     * @return array{earned: float, used: float, balance: float, expires?: string}|null null when the sale moved none of this customer's points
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
        $movedAt  = null;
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
            $movedAt = $row['created_at'];
        }

        if ($balance === null) {
            return null;
        }

        $expiry = model(LoyaltyExpiry::class);
        $extra  = $moved[self::EARN] > 0 ? model(Sale::class)->extraPoints($saleId) : 0.0;
        $double = $moved[self::EARN] > 0 && $this->db->table('sales_reward_points')->where(['sale_id' => $saleId, 'multiplier >' => 1])->countAllResults() > 0;

        return [
            'earned'  => round($moved[self::EARN], 2),
            'used'    => 0.0 - round($moved[self::REDEEM], 2),
            'balance' => $balance,
        ] + ($double ? ['double' => true] : []) + ($extra > 0 ? ['extra' => $extra] : []) + ($balance > 0 && $expiry->months() > 0 ? ['expires' => $expiry->validUntil($movedAt)] : []);
    }

    /**
     * @return list<array<string, string|null>> newest first
     */
    public function getHistory(int $customerId, int $limit = 50): array
    {
        return $this->db->table("{$this->table} AS history")
            ->select('history.*')
            ->select('TRIM(CONCAT(person.first_name, " ", person.last_name)) AS employee', false)
            ->join('people AS person', 'person.person_id = history.employee_id', 'left')
            ->where('customer_id', $customerId)
            ->orderBy('id', 'DESC')
            ->limit($limit)
            ->get()
            ->getResultArray();
    }

    /**
     * Every customer who can still spend points, the largest balance first.
     *
     * @return list<array<string, string|null>>
     */
    public function getOutstanding(): array
    {
        $lastChange = $this->db->table($this->table)
            ->select('customer_id, MAX(created_at) AS last_change')
            ->where('points <>', 0)
            ->groupBy('customer_id')
            ->getCompiledSelect();

        return $this->db->table('customers')
            ->select('customers.person_id, customers.mobile, customers.points, packages.package_name, changes.last_change')
            ->select('TRIM(CONCAT(person.first_name, " ", person.last_name)) AS name', false)
            ->join('people AS person', 'person.person_id = customers.person_id')
            ->join('customers_packages AS packages', 'packages.package_id = customers.package_id', 'left')
            ->join("({$lastChange}) AS changes", 'changes.customer_id = customers.person_id', 'left')
            ->where('customers.deleted', 0)
            ->where('customers.points >', 0)
            ->orderBy('customers.points', 'DESC')
            ->orderBy('customers.person_id')
            ->get()
            ->getResultArray();
    }

    private function move(int $customerId, string $type, float $points, ?int $saleId, ?int $employeeId, bool $limitToBalance, ?string $note): ?float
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
            'note'          => $note,
        ]);

        return $points;
    }
}
