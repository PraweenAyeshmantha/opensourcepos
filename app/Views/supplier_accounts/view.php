<?php
/**
 * One supplier's account: what is owed, the forms that change it, unpaid receivings, cheques and the statement.
 *
 * @var object                     $supplierInfo
 * @var string                     $balance
 * @var string                     $pendingTotal
 * @var list<array<string, mixed>> $openBills
 * @var list<array<string, mixed>> $statement
 * @var list<array<string, mixed>> $cheques
 * @var list<string>               $paymentTypes
 * @var array<string, string>      $input        What was typed in a cheque that could not be saved
 */

use App\Models\SupplierAccount;

$supplierId = (int) $supplierInfo->person_id;
$owed       = bccomp($balance, '0', 2) > 0 ? to_currency_no_money($balance) : '';
$describe   = static fn (array $entry): string => match ($entry['entry_type']) {
    SupplierAccount::TYPE_RECEIVING        => lang(bccomp((string) $entry['amount'], '0', 2) < 0 ? 'Supplier_accounts.entry_return' : 'Supplier_accounts.entry_receiving', [$entry['receiving_id']]),
    SupplierAccount::TYPE_RECEIVING_CHANGE => lang('Supplier_accounts.entry_receiving_change', [$entry['receiving_id']]),
    SupplierAccount::TYPE_RECEIVING_VOID   => lang('Supplier_accounts.entry_receiving_void', [$entry['receiving_id']]),
    SupplierAccount::TYPE_PAYMENT          => lang('Supplier_accounts.entry_payment', [$entry['payment_type']]),
    SupplierAccount::TYPE_PAYMENT_VOID     => lang('Supplier_accounts.entry_payment_void', [$entry['payment_type']]),
    SupplierAccount::TYPE_CHEQUE           => lang('Supplier_accounts.entry_cheque', [$entry['cheque_number']]),
    SupplierAccount::TYPE_CHEQUE_VOID      => lang('Supplier_accounts.entry_cheque_void', [$entry['cheque_number']]),
    default                                => lang('Supplier_accounts.entry_adjustment'),
};
?>

<?= view('partial/header') ?>

<div class="pl-page" id="supplier_account">
    <?= view('purchase_orders/messages', ['error' => null, 'success' => null]) ?>

    <div id="title_bar" class="pl-head">
        <div>
            <h1 class="pl-title"><?= esc(html_entity_decode((string) $supplierInfo->company_name, ENT_QUOTES)) ?></h1>
            <p class="pl-sub"><?= lang('Supplier_accounts.account') ?></p>
        </div>
        <div class="pl-head-actions print_hide">
            <a class="btn pl-btn" href="<?= site_url('supplier_accounts') ?>"><?= lang('Supplier_accounts.all_accounts') ?></a>
            <button type="button" class="btn pl-btn" onclick="window.print()"><?= lang('Common.print') ?></button>
        </div>
    </div>

    <div class="pl-card">
        <div class="pl-card-row">
            <dl class="pl-facts">
                <div><dt><?= lang('Supplier_accounts.you_owe') ?></dt><dd id="account_balance" class="pl-total"><?= to_currency($balance) ?></dd></div>
                <div><dt><?= lang('Supplier_accounts.pending_cheques') ?></dt><dd id="pending_cheques"><?= to_currency($pendingTotal) ?></dd></div>
                <?php if (! empty($supplierInfo->phone_number)) { ?>
                    <div><dt><?= lang('Supplier_accounts.phone') ?></dt><dd><?= esc($supplierInfo->phone_number) ?></dd></div>
                <?php } ?>
            </dl>
        </div>
    </div>

    <div class="pl-account-forms print_hide">
        <?= form_open("supplier_accounts/cheque/{$supplierId}", ['class' => 'pl-card', 'id' => 'cheque_form', 'autocomplete' => 'off']) ?>
            <div class="pl-card-row"><h2 class="pl-card-title"><?= lang('Supplier_accounts.record_cheque') ?></h2></div>
            <div class="pl-card-row pl-form-grid">
                <label for="cheque_number"><?= lang('Supplier_accounts.cheque_number') ?>
                    <input type="text" id="cheque_number" name="cheque_number" class="form-control" maxlength="50" required value="<?= esc($input['cheque_number'] ?? '', 'attr') ?>">
                </label>
                <label for="cheque_bank"><?= lang('Supplier_accounts.bank') ?>
                    <input type="text" id="cheque_bank" name="bank" class="form-control" maxlength="100" value="<?= esc($input['bank'] ?? '', 'attr') ?>">
                </label>
                <label for="cheque_amount"><?= lang('Supplier_accounts.amount') ?>
                    <input type="text" inputmode="decimal" id="cheque_amount" name="amount" class="form-control" maxlength="30" required value="<?= esc($input['amount'] ?? $owed, 'attr') ?>">
                </label>
                <label for="cheque_due_date"><?= lang('Supplier_accounts.due_date') ?>
                    <input type="date" id="cheque_due_date" name="due_date" class="form-control" required value="<?= esc($input['due_date'] ?? '', 'attr') ?>">
                </label>
                <label for="cheque_comment"><?= lang('Supplier_accounts.note') ?>
                    <input type="text" id="cheque_comment" name="comment" class="form-control" maxlength="255" value="<?= esc($input['comment'] ?? '', 'attr') ?>">
                </label>
            </div>
            <div class="pl-card-row">
                <span class="pl-sub"><?= lang('Supplier_accounts.cheque_hint') ?></span>
                <button type="submit" class="btn pl-btn pl-btn-primary"><?= lang('Supplier_accounts.record_cheque') ?></button>
            </div>
        <?= form_close() ?>

        <?= form_open("supplier_accounts/payment/{$supplierId}", ['class' => 'pl-card', 'id' => 'payment_form', 'autocomplete' => 'off']) ?>
            <div class="pl-card-row"><h2 class="pl-card-title"><?= lang('Supplier_accounts.pay') ?></h2></div>
            <div class="pl-card-row pl-form-grid">
                <label for="payment_amount"><?= lang('Supplier_accounts.amount') ?>
                    <input type="text" inputmode="decimal" id="payment_amount" name="amount" class="form-control" maxlength="30" required value="<?= esc($owed, 'attr') ?>">
                </label>
                <label for="payment_type"><?= lang('Supplier_accounts.payment_method') ?>
                    <select id="payment_type" name="payment_type" class="form-control">
                        <?php foreach ($paymentTypes as $type) { ?>
                            <option value="<?= esc($type, 'attr') ?>"><?= esc($type) ?></option>
                        <?php } ?>
                    </select>
                </label>
                <label for="payment_reference"><?= lang('Supplier_accounts.reference') ?>
                    <input type="text" id="payment_reference" name="reference" class="form-control" maxlength="255">
                </label>
                <label for="payment_comment"><?= lang('Supplier_accounts.note') ?>
                    <input type="text" id="payment_comment" name="comment" class="form-control" maxlength="255">
                </label>
            </div>
            <div class="pl-card-row">
                <span></span>
                <button type="submit" class="btn pl-btn pl-btn-primary"><?= lang('Supplier_accounts.pay') ?></button>
            </div>
        <?= form_close() ?>

        <?= form_open("supplier_accounts/adjustment/{$supplierId}", ['class' => 'pl-card', 'id' => 'adjustment_form', 'autocomplete' => 'off']) ?>
            <div class="pl-card-row"><h2 class="pl-card-title"><?= lang('Supplier_accounts.adjust') ?></h2></div>
            <div class="pl-card-row pl-form-grid">
                <label for="adjustment_amount"><?= lang('Supplier_accounts.amount') ?>
                    <input type="text" id="adjustment_amount" name="amount" class="form-control" maxlength="30" required>
                </label>
                <label for="adjustment_comment"><?= lang('Supplier_accounts.note') ?>
                    <input type="text" id="adjustment_comment" name="comment" class="form-control" maxlength="255" required>
                </label>
            </div>
            <div class="pl-card-row">
                <span class="pl-sub"><?= lang('Supplier_accounts.adjustment_hint') ?></span>
                <button type="submit" class="btn pl-btn"><?= lang('Common.submit') ?></button>
            </div>
        <?= form_close() ?>
    </div>

    <div class="pl-card">
        <div class="pl-card-row"><h2 class="pl-card-title"><?= lang('Supplier_accounts.open_bills') ?></h2></div>
        <div class="table-responsive">
            <table class="pl-lines" id="open_bills">
                <thead>
                    <tr>
                        <th><?= lang('Supplier_accounts.date') ?></th>
                        <th><?= lang('Supplier_accounts.bill') ?></th>
                        <th class="pl-number"><?= lang('Supplier_accounts.amount') ?></th>
                        <th class="pl-number"><?= lang('Supplier_accounts.paid') ?></th>
                        <th class="pl-number"><?= lang('Supplier_accounts.open') ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($openBills === []) { ?>
                        <tr><td colspan="5"><span class="pl-none"><?= lang('Supplier_accounts.no_open_bills') ?></span></td></tr>
                    <?php } ?>
                    <?php foreach ($openBills as $bill) { ?>
                        <tr>
                            <td><?= esc(to_date(strtotime($bill['entry_time']))) ?></td>
                            <td>
                                <?php if ($bill['receiving_id'] !== null) { ?>
                                    <a href="<?= site_url("receivings/receipt/{$bill['receiving_id']}") ?>" target="_blank" rel="noopener">RECV <?= $bill['receiving_id'] ?></a>
                                <?php } else { ?>
                                    <?= lang('Supplier_accounts.entry_adjustment') ?>
                                <?php } ?>
                            </td>
                            <td class="pl-number"><?= to_currency($bill['amount']) ?></td>
                            <td class="pl-number"><?= to_currency($bill['paid']) ?></td>
                            <td class="pl-number pl-strong"><?= to_currency($bill['open']) ?></td>
                        </tr>
                    <?php } ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="pl-card">
        <div class="pl-card-row"><h2 class="pl-card-title"><?= lang('Supplier_accounts.cheques') ?></h2></div>
        <?= view('supplier_accounts/cheque_table', ['cheques' => $cheques, 'from' => 'account', 'showSupplier' => false]) ?>
    </div>

    <div class="pl-card">
        <div class="pl-card-row"><h2 class="pl-card-title"><?= lang('Supplier_accounts.statement') ?></h2></div>
        <div class="table-responsive">
            <table class="pl-lines" id="account_statement">
                <thead>
                    <tr>
                        <th><?= lang('Supplier_accounts.date') ?></th>
                        <th><?= lang('Supplier_accounts.details') ?></th>
                        <th class="pl-number"><?= lang('Supplier_accounts.purchased') ?></th>
                        <th class="pl-number"><?= lang('Supplier_accounts.paid_or_credited') ?></th>
                        <th class="pl-number"><?= lang('Supplier_accounts.balance') ?></th>
                        <th class="print_hide"></th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($statement === []) { ?>
                        <tr><td colspan="6"><span class="pl-none"><?= lang('Supplier_accounts.no_entries') ?></span></td></tr>
                    <?php } ?>
                    <?php foreach ($statement as $entry) { ?>
                        <?php
                        $isDebit = bccomp((string) $entry['amount'], '0', 2) > 0;
                        $notes   = array_filter([$entry['reference'] ?? '', $entry['comment'] ?? '', trim("{$entry['first_name']} {$entry['last_name']}")]);
                        ?>
                        <tr data-entry="<?= (int) $entry['entry_id'] ?>">
                            <td><?= esc(to_datetime(strtotime($entry['entry_time']))) ?></td>
                            <td>
                                <?= esc($describe($entry)) ?>
                                <?php if ($entry['reversed_by'] !== null) { ?><span class="pl-tag pl-tag-off"><?= lang('Supplier_accounts.voided') ?></span><?php } ?>
                                <?php if ($notes !== []) { ?><div class="pl-sub"><?= esc(implode(' · ', $notes)) ?></div><?php } ?>
                            </td>
                            <td class="pl-number"><?= $isDebit ? to_currency($entry['amount']) : '' ?></td>
                            <td class="pl-number"><?= $isDebit ? '' : to_currency(bcmul((string) $entry['amount'], '-1', 2)) ?></td>
                            <td class="pl-number pl-strong"><?= to_currency($entry['balance']) ?></td>
                            <td class="pl-number print_hide">
                                <?php if ($entry['entry_type'] === SupplierAccount::TYPE_PAYMENT && $entry['reversed_by'] === null) { ?>
                                    <?= form_open("supplier_accounts/voidPayment/{$supplierId}/" . (int) $entry['entry_id'], ['class' => 'pl-inline-form', 'data-confirm' => lang('Supplier_accounts.confirm_void')]) ?>
                                        <button type="submit" class="btn pl-btn pl-btn-danger btn-xs"><?= lang('Supplier_accounts.void') ?></button>
                                    <?= form_close() ?>
                                <?php } ?>
                            </td>
                        </tr>
                    <?php } ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?= view('partial/footer') ?>
