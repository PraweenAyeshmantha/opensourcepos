<?php
/**
 * @var array $allowed_modules
 * @var int|null $lowStockCount
 * @var int|null $chequeCount
 */
?>

<?= view('partial/header') ?>

<script type="text/javascript">
    dialog_support.init("a.modal-dlg");
</script>

<h3 class="text-center"><?= lang('Common.welcome_message') ?></h3>

<div id="home_module_list">
    <?php foreach($allowed_modules as $module) { ?>
        <?php if ($module->module_id === 'purchase_orders') { ?>
            <?= view('purchase_orders/module_tile', ['lowStockCount' => $lowStockCount]) ?>
            <?php continue; ?>
        <?php } ?>
        <?php if ($module->module_id === 'suppliers') { ?>
            <?= view('supplier_accounts/module_tile', ['chequeCount' => $chequeCount]) ?>
            <?php continue; ?>
        <?php } ?>
        <div class="module_item" title="<?= lang("Module.$module->module_id" . '_desc') ?>">
            <a href="<?= base_url($module->module_id) ?>"><img src="<?= base_url("images/menubar/$module->module_id.svg") ?>" style="border-width: 0; height: 64px; max-width: 64px;" alt="Menubar Image"></a>
            <a href="<?= base_url($module->module_id) ?>"><?= lang("Module.$module->module_id") ?></a>
        </div>
    <?php } ?>
    <div class="module_item" title="<?= esc(lang('Ai.title'), 'attr') ?>">
        <a href="<?= site_url('ai_chat') ?>"><img src="<?= base_url('images/ai-chat.svg') ?>" style="border-width: 0; height: 64px; max-width: 64px;" alt=""></a>
        <a href="<?= site_url('ai_chat') ?>"><?= esc(lang('Ai.title')) ?></a>
    </div>
</div>

<?= view('home/seasonal_greeting', ['theme' => activeSeasonalTheme($config)]) ?>
<?= view('partial/footer') ?>
