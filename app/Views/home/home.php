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

<?php if (activeSeasonalTheme($config) === 'christmas'): ?>
<link rel="stylesheet" href="<?= base_url('css/christmas-greeting.css?v=2') ?>">
<div class="modal fade christmas-greeting" id="christmas-greeting" tabindex="-1" role="dialog" aria-modal="true" aria-labelledby="christmas-title" data-preference="<?= esc('christmas-2026-' . $user_info->person_id, 'attr') ?>">
    <div class="modal-dialog" role="document"><div class="modal-content">
        <h4 class="sr-only" id="christmas-title"><?= esc(lang('Common.christmas_title')) ?></h4><button type="button" class="christmas-close" data-dismiss="modal" aria-label="<?= esc(lang('Common.close'), 'attr') ?>">&times;</button>
        <picture><source media="(prefers-reduced-motion: reduce)" srcset="<?= base_url('images/christmas-greeting.png') ?>"><img src="<?= base_url('images/christmas-greeting.gif') ?>" alt="<?= esc(lang('Common.christmas_message'), 'attr') ?>"></picture>
        <div class="christmas-actions"><label><input type="checkbox" id="christmas-dismiss"> <?= esc(lang('Common.christmas_hide')) ?></label><button type="button" class="btn christmas-continue" data-dismiss="modal"><?= esc(lang('Common.christmas_continue')) ?></button></div>
    </div></div>
</div>
<script src="<?= base_url('js/christmas-greeting.js') ?>"></script>
<?php endif; ?>
<?= view('partial/footer') ?>
