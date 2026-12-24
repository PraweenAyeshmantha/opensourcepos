<?php

namespace App\Models;

use CodeIgniter\Model;
use Config\OSPOS;

/**
 * Takes the points of members who have not bought anything for the months the shop chose.
 *
 * Shops have no scheduled jobs, so the pages that show or use points call runDaily() first.
 */
class LoyaltyExpiry extends Model
{
    protected $table      = 'customers';
    protected $primaryKey = 'person_id';

    public function runDaily(): void
    {
        if ($this->months() === 0 || ! $this->claimToday()) {
            return;
        }

        $loyalty = model(LoyaltyTransaction::class);

        foreach ($this->due() as $member) {
            $loyalty->record((int) $member['person_id'], LoyaltyTransaction::EXPIRE, -(float) $member['points'], null, null, true);
        }
    }

    /**
     * When a member's points expire if they buy nothing more, or null when they do not.
     */
    public function expiresOn(int $customerId): ?string
    {
        $member = $this->months() === 0 ? null : $this->activity()->where('customers.person_id', $customerId)->get()->getRow();

        if ($member === null) {
            return null;
        }

        return $this->validUntil((string) $member->last_activity);
    }

    public function months(): int
    {
        $settings = config(OSPOS::class)->settings;

        return empty($settings['customer_reward_enable']) ? 0 : max(0, (int) ($settings['loyalty_expiry_months'] ?? 0));
    }

    /**
     * The last day on which points still count, for a member last active on the given date.
     */
    public function validUntil(string $lastActivity): string
    {
        return $this->addMonths(max($lastActivity, $this->startedOn()));
    }

    private function addMonths(string $date): string
    {
        $day    = new \DateTimeImmutable(substr($date, 0, 10));
        $target = $day->modify('first day of this month')->modify('+' . $this->months() . ' months');

        // 31 August plus 6 months is 28 February, not 3 March.
        return $target->setDate((int) $target->format('Y'), (int) $target->format('n'), min((int) $day->format('j'), (int) $target->format('t')))->format('Y-m-d');
    }

    /**
     * @return list<array<string, string|null>>
     */
    private function due(): array
    {
        $today = date('Y-m-d');

        if ($this->addMonths($this->startedOn()) >= $today) {
            return []; // Nobody had the full time yet.
        }

        return array_values(array_filter(
            $this->activity()->get()->getResultArray(),
            fn (array $member): bool => $this->validUntil((string) $member['last_activity']) < $today,
        ));
    }

    /**
     * Members with points and the last time they bought something or their points changed.
     */
    private function activity(): \CodeIgniter\Database\BaseBuilder
    {
        $sales  = $this->db->table('sales')->select('customer_id, MAX(sale_time) AS sold_at')->where('sale_status', COMPLETED)->groupBy('customer_id')->getCompiledSelect();
        $points = $this->db->table('loyalty_transactions')->select('customer_id, MAX(created_at) AS moved_at')->where('points <>', 0)->groupBy('customer_id')->getCompiledSelect();

        return $this->db->table('customers')
            ->select('customers.person_id, customers.points')
            ->select("GREATEST(COALESCE(sold.sold_at, '1970-01-01'), COALESCE(moved.moved_at, '1970-01-01')) AS last_activity", false)
            ->join("({$sales}) AS sold", 'sold.customer_id = customers.person_id', 'left')
            ->join("({$points}) AS moved", 'moved.customer_id = customers.person_id', 'left')
            ->where('customers.deleted', 0)
            ->where('customers.points >', 0);
    }

    /**
     * The day the shop turned expiry on. Earlier inactivity does not count, or members would lose points without notice.
     */
    private function startedOn(): string
    {
        $from = (string) (config(OSPOS::class)->settings['loyalty_expiry_from'] ?? '');

        return preg_match('/^\d{4}-\d{2}-\d{2}$/D', $from) === 1 ? $from : date('Y-m-d');
    }

    /**
     * True for the first caller of the day only, however many tills ask at once.
     */
    private function claimToday(): bool
    {
        $today  = date('Y-m-d');
        $config = $this->db->table('app_config');

        if ($config->where('key', 'loyalty_expiry_checked')->get()->getRow()?->value === $today) {
            return false;
        }

        $config->where('key', 'loyalty_expiry_checked')->where('value <>', $today)->update(['value' => $today]);

        return $this->db->affectedRows() === 1;
    }
}
