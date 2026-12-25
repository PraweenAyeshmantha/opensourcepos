<?php
/**
 * Manager approval dialog, shown by both registers when Sales::postComplete() stops a sale for approval.
 * The form posts back to sales/complete, which checks the manager's credentials and completes the sale.
 *
 * @var array  $approval     lines, reason and error from Sales::approvalDialog()
 * @var string $dialogClass  Extra class for the modal, such as pm-modal on the modern register
 * @var string $sale_uuid    The ID of the open sale
 */
if (isset($approval['code'])) {
    echo view('sales/redeem_code_dialog', ['code' => $approval['code'], 'dialogClass' => $dialogClass ?? '', 'sale_uuid' => $sale_uuid]);

    return;
}
?>
<div id="approval-dialog" class="modal fade <?= esc($dialogClass ?? '', 'attr') ?>" tabindex="-1" role="dialog" aria-modal="true" aria-labelledby="approval-dialog-title">
    <div class="modal-dialog" role="document"><div class="modal-content">
        <?= form_open('sales/complete', ['id' => 'approval-form', 'autocomplete' => 'off']) ?>
            <input type="hidden" name="sale_uuid" value="<?= esc($sale_uuid, 'attr') ?>">
            <div class="modal-header"><h4 class="modal-title" id="approval-dialog-title"><?= lang('Approvals.title') ?></h4></div>
            <div class="modal-body">
                <p><?= lang('Approvals.intro') ?></p>
                <ul class="approval-lines" style="margin: 0 0 16px; padding-left: 20px;">
                    <?php foreach ($approval['lines'] as $line): ?>
                        <li><?= esc($line) ?></li>
                    <?php endforeach; ?>
                </ul>
                <?php if (! empty($approval['error'])): ?>
                    <div class="alert alert-danger" role="alert"><?= esc($approval['error']) ?></div>
                <?php endif; ?>
                <div class="form-group"><label for="approval-username"><?= lang('Approvals.manager_username') ?></label><input id="approval-username" name="approval_username" class="form-control" autocomplete="off" autocapitalize="none" spellcheck="false" required></div>
                <div class="form-group"><label for="approval-password"><?= lang('Approvals.manager_password') ?></label><input id="approval-password" name="approval_password" type="password" class="form-control" autocomplete="new-password" required></div>
                <div class="form-group"><label for="approval-reason"><?= lang('Approvals.reason_optional') ?></label><input id="approval-reason" name="approval_reason" class="form-control" maxlength="255" value="<?= esc($approval['reason'], 'attr') ?>"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-default" data-dismiss="modal"><?= lang('Approvals.back') ?></button>
                <button type="submit" class="btn btn-primary"><?= lang('Approvals.approve') ?></button>
            </div>
        <?= form_close() ?>
    </div></div>
</div>
<script type="text/javascript">
    $(function () {
        const dialog = $('#approval-dialog');
        dialog.one('shown.bs.modal', () => $('#approval-username').trigger('focus'));
        dialog.find('form').one('submit', function () {
            $(this).find('button[type=submit]').prop('disabled', true);
        });
        // After every ready handler, so the modern register has mounted and moved its dialogs to the body.
        setTimeout(() => dialog.modal({backdrop: 'static', keyboard: true}), 0);
    });
</script>
