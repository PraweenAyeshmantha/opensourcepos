<?php

use App\Libraries\TwoFactor;

/**
 * @var object $person_info
 * @var bool $standalone
 */
$formId = $standalone ? 'account_password_form' : 'employee_form';
?>

<?php if ($standalone) : ?>
    <?= view('partial/header') ?>
    <main class="pl-page security-page security-narrow">
        <header class="security-heading"><h1 class="pl-title"><?= lang('Employees.change_password') ?></h1></header>
        <section class="pl-card security-panel pl-dialog">
<?php endif; ?>
<?php if (!TwoFactor::switchedOff()) : ?>
<p><?= anchor('security', lang('Security2fa.security'), ['class' => 'btn btn-default pl-btn']) ?></p>
<?php endif; ?>
<div id="required_fields_message"><?= lang('Common.fields_required_message') ?></div>
<ul id="error_message_box" class="error_message_box"></ul>

<?= form_open("home/save/$person_info->person_id", ['id' => $formId, 'class' => 'form-horizontal']) ?>
    <div class="tab-content">
        <div class="tab-pane fade in active" id="employee_login_info">
            <fieldset>

                <div class="form-group form-group-sm">
                    <?= form_label(lang('Employees.username'), 'username', ['class' => 'control-label col-xs-3']) ?>
                    <div class="col-xs-8">
                        <div class="input-group">
                            <span class="input-group-addon input-sm"><span class="glyphicon glyphicon-user"></span></span>
                            <?= form_input([
                                'name'     => 'username',
                                'id'       => 'username',
                                'class'    => 'form-control input-sm',
                                'value'    => $person_info->username,
                                'readonly' => 'true'
                            ]) ?>
                        </div>
                    </div>
                </div>

                <?php $password_label_attributes = $person_info->person_id == "" ? ['class' => 'required'] : []; ?>

                <div class="form-group form-group-sm">
                    <?= form_label(lang('Employees.current_password'), 'current_password', array_merge($password_label_attributes, ['class' => 'control-label col-xs-3 text-danger required'])) ?>
                    <div class="col-xs-8">
                        <div class="input-group">
                            <span class="input-group-addon input-sm"><span class="glyphicon glyphicon-lock"></span></span>
                            <?= form_password([
                                'name'  => 'current_password',
                                'id'    => 'current_password',
                                'class' => 'form-control input-sm'
                            ]) ?>
                        </div>
                    </div>
                </div>

                <div class="form-group form-group-sm">
                    <?= form_label(lang('Employees.password'), 'password', array_merge($password_label_attributes, ['class' => 'control-label col-xs-3 text-danger required'])) ?>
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
                    <?= form_label(lang('Employees.repeat_password'), 'repeat_password', array_merge($password_label_attributes, ['class' => 'control-label col-xs-3 text-danger required'])) ?>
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

            </fieldset>
        </div>
    </div>
    <?php if ($standalone) : ?>
        <button type="submit" class="pl-btn pl-btn-primary"><?= lang('Common.submit') ?></button>
    <?php endif; ?>
<?= form_close() ?>
<?php if ($standalone) : ?>
        </section>
        <?= anchor('home', lang('Security2fa.back'), ['class' => 'pl-btn']) ?>
    </main>
<?php endif; ?>

<script type="text/javascript">
    // Validation and submit handling
    $(document).ready(function() {
        <?php if ($standalone) : ?>
            dialog_support.init('a.modal-dlg');
        <?php else : ?>
            <?= view('partial/modern_dialog', ['formId' => 'employee_form', 'narrow' => true]) ?>
        <?php endif; ?>
        $.validator.setDefaults({
            ignore: []
        });

        $.validator.addMethod("notEqualTo", function(value, element, param) {
            return this.optional(element) || value != $(param).val();
        }, '<?= lang('Employees.password_not_must_match') ?>');

        $('#<?= esc($formId, 'js') ?>').validate($.extend({
            submitHandler: function(form) {
                $(form).ajaxSubmit({
                    success: function(response) {
                        if (response.success) {
                            <?php if ($standalone) : ?>
                                form.reset();
                            <?php else : ?>
                                dialog_support.hide();
                            <?php endif; ?>
                        }
                        $.notify(response.message, {
                            type: response.success ? 'success' : 'danger'
                        });
                    },
                    dataType: 'json'
                });
            },

            rules: {
                current_password: {
                    required: true,
                    minlength: 8
                },
                password: {
                    required: true,
                    minlength: 8,
                    notEqualTo: "#current_password"
                },
                repeat_password: {
                    equalTo: "#password"
                }
            },

            messages: {
                password: {
                    required: "<?= lang('Employees.password_required') ?>",
                    minlength: "<?= lang('Employees.password_minlength') ?>"
                },
                repeat_password: {
                    equalTo: "<?= lang('Employees.password_must_match') ?>"
                }
            }
        }, form_support.error));
    });
</script>
<?php if ($standalone) : ?>
    <?= view('partial/footer') ?>
<?php endif; ?>
