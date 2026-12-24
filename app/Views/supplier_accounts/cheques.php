<?php
/**
 * Cheques given to suppliers, earliest due date first, and when to be reminded of them.
 *
 * @var list<array<string, mixed>> $cheques
 * @var string                     $status
 * @var string                     $total
 * @var int                        $reminderDays
 * @var bool|null                  $emailReminders Null where no reminder emails are sent
 */

use App\Models\SupplierCheque;

?>

<?= view('partial/header') ?>

<div class="pl-page" id="supplier_cheques">
    <?= view('purchase_orders/messages', ['error' => null, 'success' => null]) ?>

    <div id="title_bar" class="pl-head print_hide">
        <div>
            <h1 class="pl-title"><?= lang('Supplier_accounts.cheques') ?> <span class="pl-count"><?= count($cheques) ?></span></h1>
            <p class="pl-sub"><strong id="cheque_total"><?= to_currency($total) ?></strong></p>
        </div>
        <div class="pl-head-actions">
            <a class="btn pl-btn" href="<?= site_url('supplier_accounts') ?>"><?= lang('Supplier_accounts.all_accounts') ?></a>
            <button type="button" class="btn pl-btn" onclick="window.print()"><?= lang('Common.print') ?></button>
        </div>
    </div>

    <div class="pl-card">
        <div class="pl-card-row print_hide">
            <form method="get" action="<?= site_url('supplier_accounts/cheques') ?>" class="pl-add-line">
                <label class="sr-only" for="cheque_status"><?= lang('Supplier_accounts.status') ?></label>
                <select id="cheque_status" name="status" class="form-control">
                    <?php foreach (SupplierCheque::STATUSES as $option) { ?>
                        <option value="<?= $option ?>"<?= $option === $status ? ' selected' : '' ?>><?= lang("Supplier_accounts.status_{$option}") ?></option>
                    <?php } ?>
                    <option value="all"<?= $status === 'all' ? ' selected' : '' ?>><?= lang('Supplier_accounts.all_cheques') ?></option>
                </select>
                <button type="submit" class="btn pl-btn"><?= lang('Supplier_accounts.show') ?></button>
            </form>
            <?= form_open('supplier_accounts/reminder', ['class' => 'pl-add-line pl-reminder', 'id' => 'cheque_reminder_form']) ?>
                <label for="cheque_reminder_days"><?= lang('Supplier_accounts.remind_me') ?></label>
                <input type="number" min="0" max="60" id="cheque_reminder_days" name="cheque_reminder_days" class="form-control" value="<?= $reminderDays ?>" required>
                <span><?= lang('Supplier_accounts.days') ?></span>
                <?php if ($emailReminders !== null) { ?>
                    <label class="pl-reminder-email">
                        <input type="checkbox" name="cheque_reminder_email" value="1"<?= $emailReminders ? ' checked' : '' ?>>
                        <?= lang('Supplier_accounts.reminder_email') ?>
                    </label>
                <?php } ?>
                <button type="submit" class="btn pl-btn"><?= lang('Common.submit') ?></button>
            <?= form_close() ?>
        </div>
        <?= view('supplier_accounts/cheque_table', ['cheques' => $cheques, 'from' => 'cheques', 'showSupplier' => true]) ?>
    </div>
</div>

<?= view('partial/footer') ?>
