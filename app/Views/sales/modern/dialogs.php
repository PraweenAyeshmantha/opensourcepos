<?php
/** Dialogs shared by the modern register layouts. Included by sales/register_modern.php. */
$canChangePrice = $items_module_allowed && $change_price;
?>
<?php if (! empty($config['sale_item_editor'])): ?>
<div id="sale-item-editor" class="modal fade pm-modal" tabindex="-1" role="dialog" aria-modal="true" aria-labelledby="sale-item-editor-title">
    <div class="modal-dialog" role="document"><div class="modal-content">
        <div class="modal-header"><h4 class="modal-title" id="sale-item-editor-title"><?= lang('Config.sale_item_editor') ?></h4></div>
        <div class="modal-body">
            <div class="form-group"><label for="editor-name"><?= lang('Sales.item_name') ?></label><input id="editor-name" class="form-control" maxlength="255" required></div>
            <div class="form-group"><label for="editor-price"><?= lang('Sales.price') ?></label><input id="editor-price" class="form-control" required <?= $canChangePrice ? '' : 'readonly' ?>></div>
            <div class="form-group"><label for="editor-quantity"><?= lang('Sales.quantity') ?></label><input id="editor-quantity" class="form-control" required></div>
            <div class="form-group"><label for="editor-discount"><?= lang('Sales.discount') ?></label><input id="editor-discount" class="form-control" required></div>
            <div class="form-group"><label for="editor-discount-type"><?= lang('Sales.discount') ?></label><select id="editor-discount-type" class="form-control"><option value="0">%</option><option value="1"><?= esc($config['currency_symbol']) ?></option></select></div>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-default" data-dismiss="modal"><?= lang('Sales.cancel_sale') ?></button><button type="button" class="btn btn-primary" id="editor-confirm"><?= lang('Common.submit') ?></button></div>
    </div></div>
</div>
<?php endif; ?>

<div id="pm-line-editor" class="modal fade pm-modal" tabindex="-1" role="dialog" aria-modal="true" aria-labelledby="pm-line-editor-title">
    <div class="modal-dialog" role="document"><div class="modal-content">
        <form id="pm-line-form" autocomplete="off">
            <div class="modal-header"><h4 class="modal-title" id="pm-line-editor-title"><?= lang('Sales.edit_item') ?></h4></div>
            <div class="modal-body">
                <div class="form-group" data-pm-field="itemNumber" hidden><label for="pm-line-item-number"><?= lang('Sales.item_number') ?></label><input id="pm-line-item-number" class="form-control"></div>
                <div class="form-group"><label for="pm-line-name"><?= lang('Sales.item_name') ?></label><input id="pm-line-name" name="name" class="form-control" maxlength="255" required></div>
                <div class="pm-form-row">
                    <div class="form-group"><label for="pm-line-price"><?= lang('Sales.price') ?></label><input id="pm-line-price" name="price" class="form-control" inputmode="decimal" required<?= $canChangePrice ? '' : ' readonly' ?>></div>
                    <div class="form-group"><label for="pm-line-quantity"><?= lang('Sales.quantity') ?></label><input id="pm-line-quantity" name="quantity" class="form-control" inputmode="decimal" required></div>
                </div>
                <div class="pm-form-row">
                    <div class="form-group"><label for="pm-line-discount"><?= lang('Sales.discount') ?></label><input id="pm-line-discount" name="discount" class="form-control" inputmode="decimal"></div>
                    <div class="form-group"><label for="pm-line-discount-type"><?= lang('Sales.pos_discount_type') ?></label><select id="pm-line-discount-type" name="discount_type" class="form-control"><option value="<?= PERCENT ?>">%</option><option value="<?= FIXED ?>"><?= esc($config['currency_symbol']) ?></option></select></div>
                </div>
                <div class="form-group" data-pm-field="total" hidden><label for="pm-line-total"><?= lang('Sales.total') ?></label><input id="pm-line-total" name="discounted_total" class="form-control" inputmode="decimal" disabled></div>
                <div class="form-group" data-pm-field="description" hidden><label for="pm-line-description"><?= lang('Sales.description_abbrv') ?></label><input id="pm-line-description" name="description" class="form-control"></div>
                <div class="form-group" data-pm-field="serial" hidden><label for="pm-line-serial"><?= lang('Sales.serial') ?></label><input id="pm-line-serial" name="serialnumber" class="form-control"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-danger pull-left" data-pm-action="delete-line"><?= lang('Sales.pos_remove_item') ?></button>
                <button type="button" class="btn btn-default" data-dismiss="modal"><?= lang('Common.close') ?></button>
                <button type="submit" class="btn btn-primary"><?= lang('Common.submit') ?></button>
            </div>
        </form>
    </div></div>
</div>

<?php if (! empty($config['customer_reward_enable'])): ?>
<div id="pm-member" class="modal fade pm-modal" tabindex="-1" role="dialog" aria-modal="true" aria-labelledby="pm-member-title">
    <div class="modal-dialog modal-sm" role="document"><div class="modal-content">
        <form id="pm-member-form" autocomplete="off">
            <div class="modal-header"><h4 class="modal-title" id="pm-member-title"><?= lang('Sales.pos_member_add') ?></h4></div>
            <div class="modal-body">
                <div class="form-group"><label for="pm-member-mobile"><?= lang('Sales.pos_member_mobile') ?></label><input id="pm-member-mobile" name="mobile" class="form-control" readonly></div>
                <div class="form-group"><label for="pm-member-name"><?= lang('Sales.pos_member_name') ?></label><input id="pm-member-name" name="name" class="form-control" maxlength="255"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-default" data-dismiss="modal"><?= lang('Common.close') ?></button>
                <button type="submit" class="btn btn-primary"><?= lang('Sales.pos_member_add') ?></button>
            </div>
        </form>
    </div></div>
</div>
<?php endif; ?>

<div id="pm-bill-discount" class="modal fade pm-modal" tabindex="-1" role="dialog" aria-modal="true" aria-labelledby="pm-bill-discount-title">
    <div class="modal-dialog modal-sm" role="document"><div class="modal-content">
        <form id="pm-bill-discount-form" autocomplete="off">
            <div class="modal-header"><h4 class="modal-title" id="pm-bill-discount-title"><?= lang('Sales.bill_discount') ?></h4></div>
            <div class="modal-body">
                <div class="pm-form-row">
                    <div class="form-group"><label for="pm-bill-discount-value"><?= lang('Sales.bill_discount') ?></label><input id="pm-bill-discount-value" name="bill_discount_value" class="form-control" inputmode="decimal" value="<?= esc($billDiscountValue, 'attr') ?>" required></div>
                    <div class="form-group"><label for="pm-bill-discount-type"><?= lang('Sales.pos_discount_type') ?></label><select id="pm-bill-discount-type" name="bill_discount_type" class="form-control">
                        <option value="fixed"<?= $billDiscountType === 'fixed' ? ' selected' : '' ?>><?= esc($config['currency_symbol']) ?></option>
                        <option value="percent"<?= $billDiscountType === 'percent' ? ' selected' : '' ?>>%</option>
                    </select></div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-default" data-dismiss="modal"><?= lang('Common.close') ?></button>
                <button type="submit" class="btn btn-primary"><?= lang('Common.submit') ?></button>
            </div>
        </form>
    </div></div>
</div>
