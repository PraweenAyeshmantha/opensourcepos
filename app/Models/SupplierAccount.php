<?php

namespace App\Models;

use CodeIgniter\Model;
use Config\OSPOS;

/**
 * What the store owes a supplier: an append-only list of entries whose sum is the debt. A positive amount adds to it
 * (a receiving paid with "Due"), a negative one reduces it (a payment, a cheque handed over or a return).
 */
class SupplierAccount extends Model
{
    public const TYPE_RECEIVING        = 'receiving';
    public const TYPE_RECEIVING_CHANGE = 'receiving_change';
    public const TYPE_RECEIVING_VOID   = 'receiving_void';
    public const TYPE_PAYMENT          = 'payment';
    public const TYPE_PAYMENT_VOID     = 'payment_void';
    public const TYPE_CHEQUE           = 'cheque';
    public const TYPE_CHEQUE_VOID      = 'cheque_void';
    public const TYPE_ADJUSTMENT       = 'adjustment';

    protected $table      = 'supplier_account_entries';
    protected $primaryKey = 'entry_id';
    private static ?array $dueLabels = null;

    /**
     * Receivings store the payment label as text, so the "Due" label of every language counts.
     */
    public static function isDue(?string $paymentType): bool
    {
        if ($paymentType === null || $paymentType === '') {
            return false;
        }

        if (self::$dueLabels === null) {
            self::$dueLabels = [];

            foreach (glob(APPPATH . 'Language/*/Sales.php') ?: [] as $file) {
                $strings = include $file;
                if (is_array($strings) && is_string($strings['due'] ?? null) && $strings['due'] !== '') {
                    self::$dueLabels[] = $strings['due'];
                }
            }
        }

        return in_array(html_entity_decode($paymentType, ENT_QUOTES), self::$dueLabels, true);
    }

    public function getBalance(int $supplierId): string
    {
        return $this->money($this->db->table($this->table)->selectSum('amount')->where('supplier_id', $supplierId)->get()->getRow()->amount);
    }

    /**
     * Brings the account in line with what the receiving owes now, by adding the difference. Called whenever a
     * receiving is saved, edited or deleted.
     */
    public function syncReceiving(int $receivingId, int $employeeId): void
    {
        $this->db->transStart();

        $receivings = $this->db->prefixTable('receivings');
        $receiving  = $this->db->query("SELECT supplier_id, payment_type, receiving_time FROM `{$receivings}` WHERE receiving_id = ? FOR UPDATE", [$receivingId])->getRow();
        $existing   = [];

        foreach ($this->db->table($this->table)->select('supplier_id')->selectSum('amount')->where('receiving_id', $receivingId)->groupBy('supplier_id')->get()->getResult() as $row) {
            $existing[(int) $row->supplier_id] = $this->money($row->amount);
        }

        $wanted    = [];
        $isTracked = $receivingId > (int) (config(OSPOS::class)->settings['supplier_accounts_after_receiving'] ?? 0);

        if ($isTracked && $receiving !== null && $receiving->supplier_id !== null && self::isDue($receiving->payment_type)) {
            $wanted[(int) $receiving->supplier_id] = $this->receivingTotal($receivingId);
        }

        foreach (array_keys($wanted + $existing) as $supplierId) {
            $want  = $wanted[$supplierId] ?? '0.00';
            $have  = $existing[$supplierId] ?? '0.00';
            $delta = bcsub($want, $have, 2);

            if (bccomp($delta, '0', 2) === 0) {
                continue;
            }

            $type = match (true) {
                bccomp($have, '0', 2) === 0 => self::TYPE_RECEIVING,
                bccomp($want, '0', 2) === 0 => self::TYPE_RECEIVING_VOID,
                default                     => self::TYPE_RECEIVING_CHANGE,
            };
            $this->addEntry($supplierId, $type, $delta, $employeeId, [
                'receiving_id' => $receivingId,
                'entry_time'   => $type === self::TYPE_RECEIVING ? $receiving->receiving_time : date('Y-m-d H:i:s'),
            ]);
        }

        $this->db->transComplete();
    }

    public function addPayment(int $supplierId, string $amount, string $paymentType, string $reference, string $comment, int $employeeId): int
    {
        return $this->addEntry($supplierId, self::TYPE_PAYMENT, bcmul($this->money($amount), '-1', 2), $employeeId, [
            'payment_type' => $paymentType,
            'reference'    => $reference === '' ? null : $reference,
            'comment'      => $comment === '' ? null : $comment,
        ]);
    }

    public function addAdjustment(int $supplierId, string $amount, string $comment, int $employeeId): int
    {
        return $this->addEntry($supplierId, self::TYPE_ADJUSTMENT, $this->money($amount), $employeeId, ['comment' => $comment]);
    }

    /**
     * Cancels a payment by adding the opposite entry. False when it is not a payment to this supplier or was
     * cancelled before.
     */
    public function voidPayment(int $supplierId, int $entryId, int $employeeId): bool
    {
        $this->db->transStart();

        $entries = $this->db->prefixTable($this->table);
        $payment = $this->db->query(
            "SELECT * FROM `{$entries}` WHERE entry_id = ? AND supplier_id = ? AND entry_type = ? FOR UPDATE",
            [$entryId, $supplierId, self::TYPE_PAYMENT],
        )->getRow();
        $isOpen = $payment !== null && $this->db->table($this->table)->where('reverses_id', $entryId)->countAllResults() === 0;

        if ($isOpen) {
            $this->addEntry($supplierId, self::TYPE_PAYMENT_VOID, bcmul($this->money($payment->amount), '-1', 2), $employeeId, [
                'payment_type' => $payment->payment_type,
                'reference'    => $payment->reference,
                'reverses_id'  => $entryId,
            ]);
        }

        $this->db->transComplete();

        return $isOpen && $this->db->transStatus();
    }

    public function addEntry(int $supplierId, string $type, string $amount, int $employeeId, array $details = []): int
    {
        $this->db->table($this->table)->insert($details + [
            'supplier_id' => $supplierId,
            'entry_time'  => date('Y-m-d H:i:s'),
            'entry_type'  => $type,
            'amount'      => $amount,
            'employee_id' => $employeeId,
        ]);

        return (int) $this->db->insertID();
    }

    /**
     * @return list<array<string, mixed>> Entries oldest first, each with the running balance after it
     */
    public function getStatement(int $supplierId): array
    {
        $rows = $this->db->table($this->table . ' AS entries')
            ->select('entries.*, people.first_name, people.last_name, reversals.entry_id AS reversed_by, cheques.cheque_number, cheques.bank, cheques.status AS cheque_status')
            ->join('people', 'people.person_id = entries.employee_id', 'left')
            ->join($this->table . ' AS reversals', 'reversals.reverses_id = entries.entry_id', 'left')
            ->join('supplier_cheques AS cheques', 'cheques.cheque_id = entries.cheque_id', 'left')
            ->where('entries.supplier_id', $supplierId)
            ->orderBy('entries.entry_time', 'asc')
            ->orderBy('entries.entry_id', 'asc')
            ->get()
            ->getResultArray();
        $balance = '0.00';

        foreach ($rows as &$row) {
            $balance        = bcadd($balance, $this->money($row['amount']), 2);
            $row['balance'] = $balance;
        }

        return $rows;
    }

    /**
     * What is still owed for each receiving. Payments, cheques and returns settle the oldest first.
     *
     * @param list<array<string, mixed>> $statement From getStatement()
     *
     * @return list<array{receiving_id: ?int, entry_time: string, amount: string, paid: string, open: string}>
     */
    public function getOpenBills(array $statement): array
    {
        $bills   = [];
        $credits = '0.00';

        foreach ($statement as $entry) {
            $amount = $this->money($entry['amount']);

            if ($entry['receiving_id'] !== null || $entry['entry_type'] === self::TYPE_ADJUSTMENT) {
                $key = $entry['receiving_id'] === null ? "adjustment-{$entry['entry_id']}" : "receiving-{$entry['receiving_id']}";
                $bills[$key] ??= ['receiving_id' => $entry['receiving_id'] === null ? null : (int) $entry['receiving_id'], 'entry_time' => $entry['entry_time'], 'amount' => '0.00'];
                $bills[$key]['amount'] = bcadd($bills[$key]['amount'], $amount, 2);
            } else {
                $credits = bcsub($credits, $amount, 2);
            }
        }

        foreach ($bills as $bill) {
            if (bccomp($bill['amount'], '0', 2) < 0) {
                $credits = bcsub($credits, $bill['amount'], 2);
            }
        }

        $open = [];

        foreach ($bills as $bill) {
            if (bccomp($bill['amount'], '0', 2) <= 0) {
                continue;
            }
            $paid    = bccomp($credits, $bill['amount'], 2) >= 0 ? $bill['amount'] : $credits;
            $credits = bcsub($credits, $paid, 2);
            $left    = bcsub($bill['amount'], $paid, 2);

            if (bccomp($left, '0', 2) > 0) {
                $open[] = $bill + ['paid' => $paid, 'open' => $left];
            }
        }

        return $open;
    }

    /**
     * @return list<array<string, mixed>> Suppliers with a balance or an uncleared cheque, largest debt first. Deleted
     *                                    suppliers stay on the list while something is open.
     */
    public function getOpenAccounts(string $search = ''): array
    {
        $balances = $this->db->table($this->table)->select('supplier_id')->selectSum('amount', 'balance')->groupBy('supplier_id')->getCompiledSelect();
        $cheques  = $this->db->table('supplier_cheques')->select('supplier_id')->selectSum('amount', 'pending')->selectMin('due_date', 'next_due')->where('status', SupplierCheque::PENDING)->groupBy('supplier_id')->getCompiledSelect();

        $builder = $this->db->table('suppliers')
            ->select('suppliers.person_id, suppliers.company_name, people.first_name, people.last_name, people.phone_number, cheques.next_due')
            ->select('COALESCE(balances.balance, 0) AS balance, COALESCE(cheques.pending, 0) AS pending', false)
            ->join('people', 'people.person_id = suppliers.person_id')
            ->join("({$balances}) AS balances", 'balances.supplier_id = suppliers.person_id', 'left')
            ->join("({$cheques}) AS cheques", 'cheques.supplier_id = suppliers.person_id', 'left')
            ->where('(COALESCE(balances.balance, 0) <> 0 OR cheques.pending IS NOT NULL)', null, false)
            ->orderBy('balance', 'desc')
            ->orderBy('suppliers.company_name', 'asc');

        if ($search !== '') {
            $builder->groupStart()
                ->like('suppliers.company_name', $search)
                ->orLike('people.first_name', $search)
                ->orLike('people.last_name', $search)
                ->orLike('people.phone_number', $search)
                ->groupEnd();
        }

        return $builder->get()->getResultArray();
    }

    private function receivingTotal(int $receivingId): string
    {
        // The same sum as Receiving::create_temp_table, so the account agrees with the receiving reports.
        $row = $this->db->table('receivings_items')
            ->select('SUM(item_unit_price * quantity_purchased * receiving_quantity - CASE WHEN discount_type = ' . PERCENT . ' THEN item_unit_price * quantity_purchased * receiving_quantity * discount / 100 ELSE discount END) AS total', false)
            ->where('receiving_id', $receivingId)
            ->get()
            ->getRow();

        return $this->money($row->total);
    }

    private function money(mixed $value): string
    {
        return number_format(round((float) $value, 2), 2, '.', '');
    }
}
