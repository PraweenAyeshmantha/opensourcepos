<?php
/**
 * @var bool   $logo_exists
 * @var string $logo_src
 * @var string $controller_name
 * @var array  $config
 */
$requiredHint = lang('Common.required');
$optionalHint = lang('Config.settings_optional');
?>

<?= form_open('config/saveInfo/', ['id' => 'info_config_form', 'enctype' => 'multipart/form-data', 'class' => 'cfg-cards']) ?>
    <div id="required_fields_message"><?= lang('Common.fields_required_message') ?></div>
    <ul id="info_error_message_box" class="error_message_box"></ul>

    <fieldset class="cfg-card" id="config_info">
        <legend><?= lang('Config.settings_card_identity') ?></legend>

        <div class="cfg-field">
            <div class="cfg-field-head">
                <?= form_label(lang('Config.company'), 'company', ['class' => 'required']) ?>
                <span><?= $requiredHint ?></span>
            </div>
            <?= form_input([
                'name'  => 'company',
                'id'    => 'company',
                'class' => 'form-control required',
                'value' => $config['company']
            ]) ?>
        </div>

        <div class="cfg-field">
            <div class="cfg-field-head">
                <?= form_label(lang('Config.company_logo'), 'company_logo') ?>
                <span><?= $optionalHint ?></span>
            </div>
            <div class="fileinput cfg-logo <?= $logo_exists ? 'fileinput-exists' : 'fileinput-new' ?>" data-provides="fileinput">
                <div class="fileinput-new thumbnail cfg-logo-frame"><?= lang('Config.company_logo') ?></div>
                <div class="fileinput-preview fileinput-exists thumbnail cfg-logo-frame">
                    <img alt="<?= esc(lang('Config.company_logo'), 'attr') ?>" src="<?= esc($logo_src, 'attr') ?>">
                </div>
                <div class="cfg-logo-actions">
                    <span class="btn btn-default btn-file">
                        <span class="fileinput-new"><?= lang('Config.company_select_image') ?></span>
                        <span class="fileinput-exists"><?= lang('Config.company_change_image') ?></span>
                        <input type="file" name="company_logo" id="company_logo">
                    </span>
                    <a href="#" class="btn btn-default cfg-btn-danger fileinput-exists" data-dismiss="fileinput"><?= lang('Config.company_remove_image') ?></a>
                </div>
            </div>
        </div>
    </fieldset>

    <fieldset class="cfg-card">
        <legend><?= lang('Config.settings_card_contact') ?></legend>

        <div class="cfg-field">
            <div class="cfg-field-head">
                <?= form_label(lang('Config.address'), 'address', ['class' => 'required']) ?>
                <span><?= $requiredHint ?></span>
            </div>
            <?= form_textarea([
                'name'  => 'address',
                'id'    => 'address',
                'rows'  => 3,
                'class' => 'form-control required',
                'value' => $config['address']
            ]) ?>
        </div>

        <div class="cfg-field-pair">
            <div class="cfg-field">
                <div class="cfg-field-head">
                    <?= form_label(lang('Config.phone'), 'phone', ['class' => 'required']) ?>
                    <span><?= $requiredHint ?></span>
                </div>
                <?= form_input([
                    'type'  => 'tel',
                    'name'  => 'phone',
                    'id'    => 'phone',
                    'class' => 'form-control required',
                    'value' => $config['phone']
                ]) ?>
            </div>
            <div class="cfg-field">
                <div class="cfg-field-head">
                    <?= form_label(lang('Config.fax'), 'fax') ?>
                    <span><?= $optionalHint ?></span>
                </div>
                <?= form_input([
                    'type'  => 'tel',
                    'name'  => 'fax',
                    'id'    => 'fax',
                    'class' => 'form-control',
                    'value' => $config['fax']
                ]) ?>
            </div>
        </div>

        <div class="cfg-field-pair">
            <div class="cfg-field">
                <div class="cfg-field-head">
                    <?= form_label(lang('Common.email'), 'email') ?>
                    <span><?= $optionalHint ?></span>
                </div>
                <?= form_input([
                    'name'  => 'email',
                    'id'    => 'email',
                    'type'  => 'email',
                    'class' => 'form-control',
                    'value' => $config['email']
                ]) ?>
            </div>
            <div class="cfg-field">
                <div class="cfg-field-head">
                    <?= form_label(lang('Config.website'), 'website') ?>
                    <span><?= $optionalHint ?></span>
                </div>
                <?= form_input([
                    'name'  => 'website',
                    'id'    => 'website',
                    'class' => 'form-control',
                    'value' => $config['website']
                ]) ?>
            </div>
        </div>
    </fieldset>

    <fieldset class="cfg-card cfg-card-wide">
        <legend><?= lang('Common.return_policy') ?> <small><?= lang('Config.settings_return_policy_hint') ?></small></legend>

        <div class="cfg-field">
            <div class="cfg-field-head">
                <?= form_label(lang('Common.return_policy'), 'return_policy', ['class' => 'required']) ?>
                <span><?= $requiredHint ?></span>
            </div>
            <?= form_textarea([
                'name'  => 'return_policy',
                'id'    => 'return_policy',
                'rows'  => 3,
                'class' => 'form-control required',
                'value' => $config['return_policy']
            ]) ?>
        </div>
    </fieldset>

    <?= form_submit([
        'name'  => 'submit_info',
        'id'    => 'submit_info',
        'value' => lang('Common.submit'),
        'class' => 'btn btn-primary btn-sm pull-right'
    ]) ?>
<?= form_close() ?>

<script type="text/javascript">
    // Validation and submit handling
    $(document).ready(function() {
        $("a.fileinput-exists").click(function() {
            $.ajax({
                type: 'POST',
                url: '<?= "$controller_name/removeLogo"; ?>',
                dataType: 'json'
            })
        });

        $('#info_config_form').validate($.extend(form_support.handler, {

            errorLabelContainer: "#info_error_message_box",

            rules: {
                company: "required",
                address: "required",
                phone: "required",
                email: "email",
                return_policy: "required"
            },

            messages: {
                company: "<?= lang('Config.company_required') ?>",
                address: "<?= lang('Config.address_required') ?>",
                phone: "<?= lang('Config.phone_required') ?>",
                email: "<?= lang('Common.email_invalid_format') ?>",
                return_policy: "<?= lang('Config.return_policy_required') ?>"
            }
        }));
    });
</script>
