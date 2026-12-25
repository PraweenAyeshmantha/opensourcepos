<?php
/**
 * Asks for the code sent to a customer who pays with points. Shown by approval_dialog in both registers.
 *
 * @var array  $code        points, amount, to and error from Sales::requireRedeemCode()
 * @var string $dialogClass Extra class for the modal, such as pm-modal on the modern register
 * @var string $sale_uuid   The ID of the open sale
 */
?>
<div id="redeem-code-dialog" class="modal fade <?= esc($dialogClass ?? '', 'attr') ?>" tabindex="-1" role="dialog" aria-modal="true" aria-labelledby="redeem-code-title">
    <div class="modal-dialog" role="document"><div class="modal-content">
        <?= form_open('sales/complete', ['id' => 'redeem-code-form', 'autocomplete' => 'off']) ?>
            <input type="hidden" name="sale_uuid" value="<?= esc($sale_uuid, 'attr') ?>">
            <div class="modal-header"><h4 class="modal-title" id="redeem-code-title"><?= esc(lang('Sales.redeem_code_title')) ?></h4></div>
            <div class="modal-body">
                <p><?= esc(lang('Sales.redeem_code_intro', [$code['points'], $code['amount']])) ?></p>
                <?php if ($code['to'] !== []): ?>
                    <p><strong><?= esc(lang('Sales.redeem_code_sent', [implode(', ', $code['to'])])) ?></strong></p>
                <?php endif; ?>
                <?php if ($code['error'] !== null): ?>
                    <div class="alert alert-danger" role="alert"><?= esc($code['error']) ?></div>
                <?php endif; ?>
                <div class="form-group">
                    <label for="redeem-code"><?= esc(lang('Sales.redeem_code')) ?></label>
                    <input id="redeem-code" name="loyalty_code" class="form-control" inputmode="numeric" maxlength="7" autocomplete="off" required>
                </div>
                <button type="button" class="btn btn-default btn-sm" data-redeem="loyalty_code_resend"><?= esc(lang('Sales.redeem_code_resend')) ?></button>
                <button type="button" class="btn btn-default btn-sm" data-redeem="loyalty_code_manager"><?= esc(lang('Sales.redeem_code_manager')) ?></button>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-default" data-dismiss="modal"><?= esc(lang('Approvals.back')) ?></button>
                <button type="submit" class="btn btn-primary"><?= esc(lang('Sales.redeem_code_confirm')) ?></button>
            </div>
        <?= form_close() ?>
    </div></div>
</div>
<script type="text/javascript">
    $(function () {
        const dialog = $('#redeem-code-dialog');
        const form = dialog.find('form');
        dialog.one('shown.bs.modal', () => $('#redeem-code').trigger('focus'));
        form.one('submit', () => dialog.find('button').prop('disabled', true));
        dialog.find('[data-redeem]').on('click', function () {
            $('#redeem-code').val('').prop('required', false);
            $('<input type="hidden" value="1">').attr('name', this.dataset.redeem).appendTo(form);
            form.trigger('submit');
        });
        // After every ready handler, so the modern register has mounted and moved its dialogs to the body.
        setTimeout(() => dialog.modal({backdrop: 'static', keyboard: true}), 0);
    });
</script>
