<?php

namespace App\Controllers;

use App\Models\Appconfig;
use App\Models\Receiving;
use App\Models\Supplier;
use App\Models\SupplierAccount;
use App\Models\SupplierCheque;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\Exceptions\RedirectException;
use CodeIgniter\HTTP\RedirectResponse;

/**
 * What the store owes its suppliers, the payments made to them and the cheques they hold.
 */
class Supplier_accounts extends Secure_Controller
{
    private const MAX_AMOUNT        = 999999999999.99;
    private const MAX_REMINDER_DAYS = 60;

    private Supplier $supplier;
    private SupplierAccount $account;
    private SupplierCheque $cheque;
    private int $personId;

    public function __construct()
    {
        parent::__construct('suppliers');

        $this->personId = (int) $this->session->get('person_id');
        if (! $this->employee->has_grant('supplier_payables', $this->personId)) {
            throw new RedirectException('no_access/suppliers/supplier_payables');
        }

        $this->supplier = model(Supplier::class);
        $this->account  = model(SupplierAccount::class);
        $this->cheque   = model(SupplierCheque::class);
    }

    public function getIndex(): string
    {
        $search   = trim((string) $this->request->getGet('search'));
        $accounts = $this->account->getOpenAccounts($search);

        return view('supplier_accounts/manage', [
            'accounts'        => $accounts,
            'search'          => $search,
            'total'           => $this->sum(array_column($accounts, 'balance')),
            'pendingTotal'    => $this->sum(array_column($accounts, 'pending')),
            'attention_count' => $this->cheque->countNeedingAttention(),
        ]);
    }

    public function getView(int $supplierId = NEW_ENTRY): string
    {
        $supplier  = $this->findSupplier($supplierId);
        $statement = $this->account->getStatement($supplierId);
        $cheques   = $this->cheque->getCheques(SupplierCheque::STATUSES, $supplierId);

        return view('supplier_accounts/view', [
            'supplierInfo' => $supplier,
            'balance'      => $this->account->getBalance($supplierId),
            'pendingTotal' => $this->sum(array_column(array_filter($cheques, static fn (array $cheque): bool => $cheque['status'] === SupplierCheque::PENDING), 'amount')),
            'openBills'    => $this->account->getOpenBills($statement),
            'statement'    => $statement,
            'cheques'      => $cheques,
            'paymentTypes' => $this->paymentTypes(),
            'input'        => $this->session->getFlashdata('cheque_input') ?? [],
        ]);
    }

    public function getCheques(): string
    {
        $status  = (string) $this->request->getGet('status');
        $status  = in_array($status, [...SupplierCheque::STATUSES, 'all'], true) ? $status : SupplierCheque::PENDING;
        $cheques = $this->cheque->getCheques($status === 'all' ? SupplierCheque::STATUSES : [$status]);

        return view('supplier_accounts/cheques', [
            'cheques'        => $cheques,
            'status'         => $status,
            'total'          => $this->sum(array_column($cheques, 'amount')),
            'reminderDays'   => SupplierCheque::reminderDays(),
            'emailReminders' => SupplierCheque::emailReminders(),
        ]);
    }

    public function postPayment(int $supplierId): RedirectResponse
    {
        $this->findSupplier($supplierId);
        $amount      = $this->postedAmount();
        $paymentType = (string) $this->request->getPost('payment_type');

        if ($amount === null || $amount <= 0) {
            return $this->backToAccount($supplierId, 'error', lang('Supplier_accounts.amount_invalid'));
        }
        if (! in_array($paymentType, $this->paymentTypes(), true)) {
            return $this->backToAccount($supplierId, 'error', lang('Supplier_accounts.payment_type_invalid'));
        }

        $this->account->addPayment($supplierId, (string) $amount, $paymentType, $this->postedText('reference', 255), $this->postedText('comment', 255), $this->personId);

        return $this->backToAccount($supplierId, 'success', lang('Supplier_accounts.payment_saved', [to_currency((string) $amount)]));
    }

    public function postVoidPayment(int $supplierId, int $entryId): RedirectResponse
    {
        $this->findSupplier($supplierId);

        return $this->account->voidPayment($supplierId, $entryId, $this->personId)
            ? $this->backToAccount($supplierId, 'success', lang('Supplier_accounts.payment_voided'))
            : $this->backToAccount($supplierId, 'error', lang('Supplier_accounts.void_failed'));
    }

    /**
     * Also how the balance from before supplier accounts were introduced is entered.
     */
    public function postAdjustment(int $supplierId): RedirectResponse
    {
        $this->findSupplier($supplierId);
        $amount  = $this->postedAmount();
        $comment = $this->postedText('comment', 255);

        if ($amount === null || $amount === 0.0) {
            return $this->backToAccount($supplierId, 'error', lang('Supplier_accounts.amount_invalid'));
        }
        if ($comment === '') {
            return $this->backToAccount($supplierId, 'error', lang('Supplier_accounts.adjustment_note_required'));
        }

        $this->account->addAdjustment($supplierId, (string) $amount, $comment, $this->personId);

        return $this->backToAccount($supplierId, 'success', lang('Supplier_accounts.adjustment_saved'));
    }

    public function postCheque(int $supplierId): RedirectResponse
    {
        $this->findSupplier($supplierId);
        $amount = $this->postedAmount();
        $cheque = [
            'cheque_number' => $this->postedText('cheque_number', 50),
            'bank'          => $this->postedText('bank', 100),
            'amount'        => (string) $amount,
            'due_date'      => $this->postedText('due_date', 10),
            'comment'       => $this->postedText('comment', 255),
        ];
        $dueDate = date_create_from_format('!Y-m-d', $cheque['due_date']);

        $error = match (true) {
            $cheque['cheque_number'] === ''                                         => lang('Supplier_accounts.cheque_number_required'),
            $amount === null || $amount <= 0                                        => lang('Supplier_accounts.amount_invalid'),
            $dueDate === false || $dueDate->format('Y-m-d') !== $cheque['due_date'] => lang('Supplier_accounts.due_date_invalid'),
            $this->cheque->isInUse($cheque['cheque_number'], $cheque['bank'])       => lang('Supplier_accounts.cheque_in_use', [$cheque['cheque_number']]),
            default                                                                 => null,
        };

        if ($error === null && ! $this->cheque->issue($supplierId, $cheque, $this->personId)) {
            $error = lang('Supplier_accounts.save_failed');
        }

        if ($error !== null) {
            $this->session->setFlashdata('cheque_input', ['amount' => $this->postedText('amount', 30)] + $cheque);

            return $this->backToAccount($supplierId, 'error', $error);
        }

        return $this->backToAccount($supplierId, 'success', lang('Supplier_accounts.cheque_saved', [$cheque['cheque_number'], to_date($dueDate->getTimestamp())]));
    }

    public function postChequeStatus(int $chequeId): RedirectResponse
    {
        $cheque = $this->cheque->find($chequeId) ?? throw PageNotFoundException::forPageNotFound();
        $status = (string) $this->request->getPost('status');
        $saved  = $this->cheque->changeStatus($chequeId, $status, $this->personId);
        $target = $this->request->getPost('from') === 'cheques' ? 'supplier_accounts/cheques' : "supplier_accounts/view/{$cheque['supplier_id']}";

        return redirect()->to($target)->with(
            $saved ? 'success' : 'error',
            $saved ? lang("Supplier_accounts.cheque_now_{$status}", [$cheque['cheque_number']]) : lang('Supplier_accounts.cheque_change_failed'),
        );
    }

    public function postReminder(): RedirectResponse
    {
        $days = filter_var($this->request->getPost('cheque_reminder_days'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => self::MAX_REMINDER_DAYS]]);

        $settings = ['cheque_reminder_days' => (string) $days];
        if (SupplierCheque::emailReminders() !== null) {
            $settings['cheque_reminder_email'] = $this->request->getPost('cheque_reminder_email') === '1' ? '1' : '0';
        }

        if ($days === false || ! model(Appconfig::class)->batch_save($settings)) {
            return redirect()->to('supplier_accounts/cheques')->with('error', lang('Supplier_accounts.reminder_invalid', [self::MAX_REMINDER_DAYS]));
        }

        return redirect()->to('supplier_accounts/cheques')->with('success', lang('Supplier_accounts.reminder_saved'));
    }

    /**
     * @return list<string> How a supplier can be paid here. Cheques have their own form.
     */
    private function paymentTypes(): array
    {
        return array_values(array_diff(array_keys(model(Receiving::class)->get_payment_options()), [lang('Sales.due'), lang('Sales.check')]));
    }

    private function postedAmount(): ?float
    {
        $amount = parse_decimals($this->postedText('amount', 30));

        return is_numeric($amount) && abs((float) $amount) <= self::MAX_AMOUNT ? round((float) $amount, 2) : null;
    }

    private function postedText(string $field, int $length): string
    {
        $value = $this->request->getPost($field);

        return is_string($value) ? mb_substr(trim($value), 0, $length) : '';
    }

    private function sum(array $amounts): string
    {
        return array_reduce($amounts, static fn (string $sum, string $amount): string => bcadd($sum, $amount, 2), '0.00');
    }

    private function findSupplier(int $supplierId): object
    {
        if (! $this->supplier->exists($supplierId)) {
            throw PageNotFoundException::forPageNotFound();
        }

        return $this->supplier->get_info($supplierId);
    }

    private function backToAccount(int $supplierId, string $type, string $message): RedirectResponse
    {
        return redirect()->to("supplier_accounts/view/{$supplierId}")->with($type, $message);
    }
}
