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

<?php if (model('Employee')->canViewActiveUsers((int) session()->get('person_id'))) { ?>
    <p><a class="btn btn-info btn-sm" href="<?= site_url('home/activeUsers') ?>"><?= esc(lang('Employees.active_users')) ?></a></p>
<?php } ?>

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

<?= view('partial/footer') ?>
