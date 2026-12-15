<?php
/**
 * @var array $allowed_modules
 */
?>

<?= view('partial/header') ?>

<script type="text/javascript">
    dialog_support.init("a.modal-dlg");
</script>

<h3 class="text-center"><?= lang('Common.welcome_message') ?></h3>

<div id="home_module_list">
    <?php foreach($allowed_modules as $module) { ?>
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

<link rel="stylesheet" href="<?= base_url('css/christmas-greeting.css') ?>">
<div class="modal fade christmas-greeting" id="christmas-greeting" tabindex="-1" role="dialog" aria-modal="true" aria-labelledby="christmas-title" data-preference="<?= esc('christmas-2026-' . $user_info->person_id, 'attr') ?>">
    <div class="modal-dialog" role="document"><div class="modal-content">
        <div class="modal-header"><button type="button" class="close" data-dismiss="modal" aria-label="<?= esc(lang('Common.close'), 'attr') ?>">&times;</button><h4 class="modal-title" id="christmas-title"><?= esc(lang('Common.christmas_title')) ?></h4></div>
        <picture><source media="(prefers-reduced-motion: reduce)" srcset="<?= base_url('images/christmas-greeting.png') ?>"><img src="<?= base_url('images/christmas-greeting.gif') ?>" alt="<?= esc(lang('Common.christmas_message'), 'attr') ?>"></picture>
        <div class="modal-footer"><label><input type="checkbox" id="christmas-dismiss"> <?= esc(lang('Common.christmas_hide')) ?></label><button type="button" class="btn christmas-continue" data-dismiss="modal"><?= esc(lang('Common.close')) ?></button></div>
    </div></div>
</div>
<script src="<?= base_url('js/christmas-greeting.js') ?>"></script>
<?= view('partial/footer') ?>
