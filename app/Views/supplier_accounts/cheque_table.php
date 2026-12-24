<?php
/**
 * @var list<array<string, mixed>> $cheques
 * @var string                     $from         Page to return to after a change: 'cheques' or 'account'
 * @var bool                       $showSupplier
 */

use App\Models\SupplierCheque;

$tagClasses = [SupplierCheque::PENDING => 'pl-tint-4', SupplierCheque::CLEARED => 'pl-tint-2', SupplierCheque::BOUNCED => 'pl-tag-danger', SupplierCheque::CANCELLED => 'pl-tag-off'];
$model      = model(SupplierCheque::class);
?>
<div class="table-responsive">
    <table class="pl-lines" id="cheque_table">
        <thead>
            <tr>
                <th><?= lang('Supplier_accounts.due_date') ?></th>
                <th><?= lang('Supplier_accounts.cheque_number') ?></th>
                <?php if ($showSupplier) { ?><th><?= lang('Supplier_accounts.supplier') ?></th><?php } ?>
                <th class="pl-number"><?= lang('Supplier_accounts.amount') ?></th>
                <th><?= lang('Supplier_accounts.status') ?></th>
                <th class="print_hide"></th>
            </tr>
        </thead>
        <tbody>
            <?php if ($cheques === []) { ?>
                <tr><td colspan="<?= $showSupplier ? 6 : 5 ?>"><span class="pl-none"><?= lang('Supplier_accounts.no_cheques') ?></span></td></tr>
            <?php } ?>
            <?php foreach ($cheques as $cheque) { ?>
                <?php $notes = array_filter([$cheque['bank'], $cheque['comment'] ?? '']); ?>
                <tr data-cheque="<?= (int) $cheque['cheque_id'] ?>">
                    <td><?= esc(to_date(strtotime($cheque['due_date']))) ?></td>
                    <td>
                        <span class="pl-strong"><?= esc($cheque['cheque_number']) ?></span>
                        <?php if ($notes !== []) { ?><div class="pl-sub"><?= esc(implode(' · ', $notes)) ?></div><?php } ?>
                    </td>
                    <?php if ($showSupplier) { ?>
                        <td><a href="<?= site_url('supplier_accounts/view/' . (int) $cheque['supplier_id']) ?>"><?= esc(html_entity_decode((string) $cheque['company_name'], ENT_QUOTES)) ?></a></td>
                    <?php } ?>
                    <td class="pl-number"><?= to_currency($cheque['amount']) ?></td>
                    <td>
                        <span class="pl-tag <?= $tagClasses[$cheque['status']] ?>"><?= lang("Supplier_accounts.status_{$cheque['status']}") ?></span>
                        <?php if (SupplierCheque::needsAttention($cheque)) { ?>
                            <span class="pl-tag pl-tag-danger"><?= lang($cheque['due_date'] < date('Y-m-d') ? 'Supplier_accounts.overdue' : 'Supplier_accounts.due_soon') ?></span>
                        <?php } ?>
                    </td>
                    <td class="pl-number print_hide">
                        <?php foreach (SupplierCheque::STATUSES as $status) { ?>
                            <?php if ($model->canChange($cheque['status'], $status)) { ?>
                                <?php $givesBack = in_array($status, [SupplierCheque::BOUNCED, SupplierCheque::CANCELLED], true); ?>
                                <?= form_open('supplier_accounts/chequeStatus/' . (int) $cheque['cheque_id'], ['class' => 'pl-inline-form'] + ($givesBack ? ['data-confirm' => lang("Supplier_accounts.confirm_{$status}")] : []), ['status' => $status, 'from' => $from]) ?>
                                    <button type="submit" class="btn pl-btn btn-xs<?= $givesBack ? ' pl-btn-danger' : '' ?>"><?= lang("Supplier_accounts.mark_{$status}") ?></button>
                                <?= form_close() ?>
                            <?php } ?>
                        <?php } ?>
                    </td>
                </tr>
            <?php } ?>
        </tbody>
    </table>
</div>
<script type="text/javascript">
    $(document).ready(function() {
        $('.pl-page').on('submit', 'form[data-confirm]', function() {
            return confirm($(this).attr('data-confirm'));
        });
    });
</script>
