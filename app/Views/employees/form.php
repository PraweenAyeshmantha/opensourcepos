<?php
/**
 * @var string $controller_name
 * @var object $person_info
 * @var array $all_modules
 * @var array $all_subpermissions
 * @var int $employee_id
 */
?>

<div id="required_fields_message"><?= lang('Common.fields_required_message') ?></div>
<ul id="error_message_box" class="error_message_box"></ul>

<?= form_open("$controller_name/save/$person_info->person_id", ['id' => 'employee_form', 'class' => 'form-horizontal']) ?>

    <ul class="nav nav-tabs nav-justified" data-tabs="tabs">
        <li class="active" role="presentation">
            <a data-toggle="tab" href="#employee_basic_info"><?= lang('Employees.basic_information') ?></a>
        </li>
        <li role="presentation">
            <a data-toggle="tab" href="#employee_login_info"><?= lang('Employees.login_info') ?></a>
        </li>
        <li role="presentation">
            <a data-toggle="tab" href="#employee_permission_info"><?= lang('Employees.permission_info') ?></a>
        </li>
    </ul>

    <div class="tab-content">
        <div class="tab-pane active" id="employee_basic_info">
            <fieldset>
                <?= view('people/form_basic_info') ?>
            </fieldset>
        </div>

        <div class="tab-pane" id="employee_login_info">
            <fieldset>
                <div class="form-group form-group-sm">
                    <?= form_label(lang('Employees.username'), 'username', ['class' => 'control-label col-xs-3 text-danger required']) ?>
                    <div class="col-xs-8">
                        <div class="input-group">
                            <span class="input-group-addon input-sm"><span class="glyphicon glyphicon-user"></span></span>
                            <?= form_input([
                                'name'  => 'username',
                                'id'    => 'username',
                                'class' => 'form-control input-sm',
                                'value' => $person_info->username
                            ]) ?>
                        </div>
                    </div>
                </div>

                <?php $password_label_attributes = $person_info->person_id == "" ? ['class' => 'required'] : []; ?>

                <div class="form-group form-group-sm">
                    <?= form_label(lang('Employees.password'), 'password', array_merge($password_label_attributes, ['class' => 'control-label col-xs-3'])) ?>
                    <div class="col-xs-8">
                        <div class="input-group">
                            <span class="input-group-addon input-sm"><span class="glyphicon glyphicon-lock"></span></span>
                            <?= form_password([
                                'name'  => 'password',
                                'id'    => 'password',
                                'class' => 'form-control input-sm'
                            ]) ?>
                        </div>
                    </div>
                </div>

                <div class="form-group form-group-sm">
                    <?= form_label(lang('Employees.repeat_password'), 'repeat_password', array_merge($password_label_attributes, ['class' => 'control-label col-xs-3'])) ?>
                    <div class="col-xs-8">
                        <div class="input-group">
                            <span class="input-group-addon input-sm"><span class="glyphicon glyphicon-lock"></span></span>
                            <?= form_password([
                                'name'  => 'repeat_password',
                                'id'    => 'repeat_password',
                                'class' => 'form-control input-sm'
                            ]) ?>
                        </div>
                    </div>
                </div>

                <div class="form-group form-group-sm">
                    <?= form_label(lang('Employees.language'), 'language', ['class' => 'control-label col-xs-3']) ?>
                    <div class="col-xs-8">
                        <div class="input-group">
                            <?php
                            $languages = get_languages();
                            $languages[':'] = lang('Employees.system_language');
                            $language_code = current_language_code();
                            $language = current_language();

                            // If No language is set then it will display "System Language"
                            if ($language_code === current_language_code(true)) {
                                $language_code = '';
                                $language = '';
                            }

                            echo form_dropdown(
                                'language',
                                $languages,
                                "$language_code:$language",
                                ['class' => 'form-control input-sm']
                            );
                            ?>
                        </div>
                    </div>
                </div>
            </fieldset>
        </div>

        <div class="tab-pane" id="employee_permission_info">
            <fieldset>
                <div class="pl-perm-head">
                    <p><?= lang('Employees.permission_hint') ?></p>
                    <span id="pl-perm-count" class="pl-eyebrow" aria-live="polite"></span>
                </div>

                <?php if ($canManageActiveUsersGrant) { ?>
                    <?= form_hidden('active_users_permission_present', '1') ?>
                    <div class="pl-perm pl-perm-extra">
                        <?= form_checkbox('grant_active_users', '1', $activeUsersGranted, ['class' => 'pl-switch', 'id' => 'grant_active_users']) ?>
                        <div class="pl-perm-text">
                            <label for="grant_active_users"><?= esc(lang('Employees.active_users')) ?></label>
                        </div>
                    </div>
                <?php } ?>

                <ul id="permission_list">
                    <?= form_hidden('module_validation', '1', 'class="module"') ?>
                    <?php foreach ($all_modules as $module) { ?>
                        <?php
                        $subpermissions = [];
                        foreach ($all_subpermissions as $permission) {
                            if ($permission->module_id != $module->module_id) {
                                continue;
                            }
                            $permissionName = str_starts_with($permission->permission_id, "{$module->module_id}_")
                                ? substr($permission->permission_id, strlen($module->module_id) + 1)
                                : explode('_', $permission->permission_id, 2)[1];
                            $subpermissions[] = ['permission' => $permission, 'label' => ucwords(str_replace('_', ' ', $permissionName))];
                        }
                        ?>
                        <li class="pl-perm">
                            <?= form_checkbox("grant_$module->module_id", $module->module_id, $module->grant == 1, ['class' => 'module-toggle', 'id' => "grant_$module->module_id"]) ?>
                            <div class="pl-perm-text">
                                <label for="grant_<?= esc($module->module_id) ?>"><?= lang("Module.$module->module_id") ?></label>
                                <span><?= lang("Module.$module->module_id" . '_desc') ?></span>
                            </div>
                            <?= form_dropdown(
                                "menu_group_$module->module_id",
                                [
                                    'home'   => lang('Module.home'),
                                    'office' => lang('Module.office'),
                                    'both'   => lang('Module.both')
                                ],
                                $module->menu_group,
                                ['class' => 'pl-menu-group', 'aria-label' => lang('Employees.permission_show_in')]
                            ) ?>
                            <?php if ($subpermissions !== []) { ?>
                                <ul class="pl-subperms">
                                    <?php foreach ($subpermissions as $subpermission) { ?>
                                        <?php $permission = $subpermission['permission']; ?>
                                        <li>
                                            <?= form_hidden("menu_group_$permission->permission_id", '--') ?>
                                            <?= form_checkbox("grant_$permission->permission_id", $permission->permission_id, $permission->grant == 1, ['class' => 'pl-chip-input', 'id' => "grant_$permission->permission_id"]) ?>
                                            <label class="pl-chip" for="grant_<?= esc($permission->permission_id) ?>"><?= esc($subpermission['label']) ?></label>
                                        </li>
                                    <?php } ?>
                                </ul>
                            <?php } ?>
                        </li>
                    <?php } ?>
                </ul>
            </fieldset>
        </div>
    </div>

<?= form_close() ?>

<script type="text/javascript">
    // Validation and submit handling
    $(document).ready(function() {
        $.validator.setDefaults({
            ignore: []
        });

        $.validator.addMethod('module', function() {
            let result = $('#permission_list input').is(':checked');
            $('.module-toggle').each(function(index, element) {
                const parent = $(element);
                const checked = $(element).is(':checked');
                if ($('ul', parent).length > 0 && result) {
                    result &= !checked || (checked && $('ul > li > input:checked', parent).length > 0);
                }
            });
            return result;
        }, "<?= lang('Employees.subpermission_required') ?>");

        $('ul#permission_list > li > input.module-toggle').each(function() {
            const $this = $(this);
            $('ul > li > input,select', $this.parent()).each(function() {
                const $that = $(this);
                const updateInputs = function(checked) {
                    $that.prop('disabled', !checked);
                    !checked && $that.prop('checked', false);
                }
                $this.change(function() {
                    updateInputs($this.is(':checked'));
                });
                updateInputs($this.is(':checked'));
            });
        });

        // Home / Office / Both as a segmented control; the hidden select still carries the posted value.
        const enabledLabel = <?= json_encode(lang('Employees.permissions_enabled', ['__ON__', '__ALL__'])) ?>;
        const $toggles = $('ul#permission_list > li > input.module-toggle');
        const updatePermissionCount = function() {
            $('#pl-perm-count').text(enabledLabel.replace('__ON__', $toggles.filter(':checked').length).replace('__ALL__', $toggles.length));
        };

        $('select.pl-menu-group').each(function() {
            const $select = $(this);
            const $segment = $('<div class="pl-seg" role="group"></div>').attr('aria-label', $select.attr('aria-label'));
            const refresh = function() {
                $('button', $segment).each(function() {
                    $(this).attr('aria-pressed', String($(this).val() === $select.val())).prop('disabled', $select.prop('disabled'));
                });
            };

            $('option', $select).each(function() {
                $('<button type="button"></button>').val($(this).val()).text($(this).text()).appendTo($segment);
            });
            $segment.on('click', 'button', function() {
                $select.val($(this).val()).trigger('change');
                refresh();
            });
            $select.siblings('input.module-toggle').on('change', refresh);
            $select.after($segment);
            refresh();
        });

        $toggles.on('change', updatePermissionCount);
        updatePermissionCount();

        <?= view('partial/modern_dialog', ['formId' => 'employee_form']) ?>

        $('#employee_form').validate($.extend({
            submitHandler: function(form) {
                $(form).ajaxSubmit({
                    success: function(response) {
                        dialog_support.hide();
                        table_support.handle_submit("<?= esc($controller_name) ?>", response);
                    },
                    dataType: 'json'
                });
            },

            errorLabelContainer: '#error_message_box',

            rules: {
                first_name: 'required',
                last_name: 'required',
                username: {

                    required: true,
                    minlength: 5,
                    remote: '<?= esc("$controller_name/checkUsername/$employee_id") ?>'
                },
                password: {
                    <?php if ($person_info->person_id == '') { ?>
                        required: true,
                    <?php } ?>
                    minlength: 8
                },
                repeat_password: {
                    equalTo: '#password'
                },
                email: 'email'
            },

            messages: {
                first_name: "<?= lang('Common.first_name_required') ?>",
                last_name: "<?= lang('Common.last_name_required') ?>",
                username: {
                    required: "<?= lang('Employees.username_required') ?>",
                    minlength: "<?= lang('Employees.username_minlength') ?>",
                    remote: "<?= lang('Employees.username_duplicate') ?>"
                },
                password: {
                    <?php if ($person_info->person_id == "") { ?>
                        required: "<?= lang('Employees.password_required') ?>",
                    <?php } ?>
                    minlength: "<?= lang('Employees.password_minlength') ?>"
                },
                repeat_password: {
                    equalTo: "<?= lang('Employees.password_must_match') ?>"
                },
                email: "<?= lang('Common.email_invalid_format') ?>"
            }
        }, form_support.error));
    });
</script>
