<?php
/**
 * Home and Office tile of Suppliers, with the supplier cheques to deal with.
 *
 * @var int|null $chequeCount
 */
?>

<div class="module_item" title="<?= lang('Module.suppliers_desc') ?>">
    <div class="module-icon">
        <a href="<?= base_url('suppliers') ?>"><img src="<?= base_url('images/menubar/suppliers.svg') ?>" style="border-width: 0; height: 64px; max-width: 64px;" alt="Menubar Image"></a>
        <?php if (! empty($chequeCount)) { ?>
            <a class="module-badge" id="cheque-badge" href="<?= base_url('supplier_accounts/cheques') ?>" title="<?= esc(lang('Supplier_accounts.cheque_attention', [$chequeCount]), 'attr') ?>" aria-label="<?= esc(lang('Supplier_accounts.cheque_attention', [$chequeCount]), 'attr') ?>"><?= $chequeCount > 999 ? '999+' : $chequeCount ?></a>
        <?php } ?>
    </div>
    <a href="<?= base_url('suppliers') ?>"><?= lang('Module.suppliers') ?></a>
</div>
