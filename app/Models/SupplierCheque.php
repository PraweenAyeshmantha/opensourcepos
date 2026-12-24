<?php

namespace App\Models;

use CodeIgniter\Model;
use Config\OSPOS;

/**
 * Cheques handed to suppliers, usually post-dated. Handing one over reduces the debt straight away; when it bounces or
 * is cancelled the debt comes back. Clearing it only closes the cheque.
 */
class SupplierCheque extends Model
{
    public const PENDING   = 'pending';
    public const CLEARED   = 'cleared';
    public const BOUNCED   = 'bounced';
    public const CANCELLED = 'cancelled';
    public const STATUSES  = [self::PENDING, self::CLEARED, self::BOUNCED, self::CANCELLED];

    /**
     * What a cheque may change to. "Cleared" can be undone; a bounced or cancelled cheque is replaced by a new one.
     */
    private const CHANGES = [
        self::PENDING   => [self::CLEARED, self::BOUNCED, self::CANCELLED],
        self::CLEARED   => [self::PENDING, self::BOUNCED],
        self::BOUNCED   => [],
        self::CANCELLED => [],
    ];

    protected $table      = 'supplier_cheques';
    protected $primaryKey = 'cheque_id';

    /**
     * @param array{cheque_number: string, bank: string, amount: string, due_date: string, comment: string} $cheque
     */
    public function issue(int $supplierId, array $cheque, int $employeeId): bool
    {
        $amount = number_format(round((float) $cheque['amount'], 2), 2, '.', '');

        $this->db->transStart();
        $this->db->table($this->table)->insert([
            'supplier_id'   => $supplierId,
            'cheque_number' => $cheque['cheque_number'],
            'bank'          => $cheque['bank'],
            'amount'        => $amount,
            'due_date'      => $cheque['due_date'],
            'status'        => self::PENDING,
            'comment'       => $cheque['comment'] === '' ? null : $cheque['comment'],
            'employee_id'   => $employeeId,
            'created_at'    => date('Y-m-d H:i:s'),
        ]);
        model(SupplierAccount::class)->addEntry($supplierId, SupplierAccount::TYPE_CHEQUE, bcmul($amount, '-1', 2), $employeeId, [
            'cheque_id' => (int) $this->db->insertID(),
            'comment'   => $cheque['comment'] === '' ? null : $cheque['comment'],
        ]);
        $this->db->transComplete();

        return $this->db->transStatus();
    }

    /**
     * True while a cheque with this number from this bank is with a supplier or cleared.
     */
    public function isInUse(string $number, string $bank): bool
    {
        return $this->db->table($this->table)
            ->where(['cheque_number' => $number, 'bank' => $bank])
            ->whereIn('status', [self::PENDING, self::CLEARED])
            ->countAllResults() > 0;
    }

    public function canChange(string $from, string $to): bool
    {
        return in_array($to, self::CHANGES[$from] ?? [], true);
    }

    public function changeStatus(int $chequeId, string $status, int $employeeId): bool
    {
        $this->db->transStart();

        // Locked, so that a double click or a second employee cannot give the debt back twice.
        $cheques = $this->db->prefixTable($this->table);
        $cheque  = $this->db->query("SELECT * FROM `{$cheques}` WHERE cheque_id = ? FOR UPDATE", [$chequeId])->getRow();
        $changes = $cheque !== null && $this->canChange($cheque->status, $status);

        if ($changes) {
            $this->db->table($this->table)->where('cheque_id', $chequeId)->update(['status' => $status, 'status_at' => date('Y-m-d H:i:s')]);

            if (in_array($status, [self::BOUNCED, self::CANCELLED], true)) {
                model(SupplierAccount::class)->addEntry((int) $cheque->supplier_id, SupplierAccount::TYPE_CHEQUE_VOID, $cheque->amount, $employeeId, ['cheque_id' => $chequeId]);
            }
        }

        $this->db->transComplete();

        return $changes && $this->db->transStatus();
    }

    /**
     * @param list<string> $statuses
     *
     * @return list<array<string, mixed>> Earliest due date first
     */
    public function getCheques(array $statuses, ?int $supplierId = null): array
    {
        $builder = $this->db->table($this->table . ' AS cheques')
            ->select('cheques.*, suppliers.company_name')
            ->join('suppliers', 'suppliers.person_id = cheques.supplier_id')
            ->whereIn('cheques.status', $statuses)
            ->orderBy('cheques.due_date', 'asc')
            ->orderBy('cheques.cheque_id', 'asc');

        if ($supplierId !== null) {
            $builder->where('cheques.supplier_id', $supplierId);
        }

        return $builder->get()->getResultArray();
    }

    public static function reminderDays(): int
    {
        return max(0, (int) (config(OSPOS::class)->settings['cheque_reminder_days'] ?? 3));
    }

    /**
     * Whether CloudPOS also emails the reminders, or null where nothing sends them (self-hosted stores). The CloudPOS
     * worker reads the setting from the shop's database.
     */
    public static function emailReminders(): ?bool
    {
        if (! defined('CLOUDPOS_TENANT_DIR') && ! env('CLOUDPOS_VERIFICATION_MAIL', false)) {
            return null;
        }

        return (config(OSPOS::class)->settings['cheque_reminder_email'] ?? '1') === '1';
    }

    public static function needsAttention(array $cheque): bool
    {
        return $cheque['status'] === self::PENDING && $cheque['due_date'] <= self::reminderLimit();
    }

    /**
     * Pending cheques due within the reminder days, or already past their date and not marked as cleared.
     */
    public function countNeedingAttention(): int
    {
        return $this->db->table($this->table)->where('status', self::PENDING)->where('due_date <=', self::reminderLimit())->countAllResults();
    }

    private static function reminderLimit(): string
    {
        return date('Y-m-d', strtotime('+' . self::reminderDays() . ' days'));
    }
}
