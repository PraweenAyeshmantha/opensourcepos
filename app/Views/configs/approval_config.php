<?php
/**
 * Manager approval settings. Styles live in system_config.php, inside the settings shell.
 *
 * @var array $config
 */

use App\Libraries\ManagerApproval;

$text         = static fn (string $key): string => esc(lang('Approvals.' . $key));
$returnRule   = in_array($config['approval_returns'] ?? '', ManagerApproval::RETURN_OPTIONS, true) ? $config['approval_returns'] : ManagerApproval::RETURNS_OFF;
$number       = static fn (string $key): string => esc(is_numeric($config[$key] ?? '') ? (string) (float) $config[$key] : '0', 'attr');
?>
<?= form_open('config/saveApprovals', ['id' => 'approval_config_form', 'class' => 'cfg-cards']) ?>
    <ul id="approval_error_message_box" class="error_message_box"></ul>

    <fieldset class="cfg-card cfg-card-wide">
        <legend><?= $text('settings_title') ?></legend>
        <div class="cfg-ai-options">
            <label for="approvals_enabled">
                <input type="checkbox" id="approvals_enabled" name="approvals_enabled" value="1" <?= empty($config['approvals_enabled']) ? '' : 'checked' ?>>
                <span><b><?= $text('enable') ?></b><small><?= $text('enable_help') ?></small></span>
            </label>
        </div>
    </fieldset>

    <fieldset class="cfg-card" data-approval-rule>
        <legend><?= $text('discounts') ?></legend>
        <div class="cfg-ai-options">
            <label for="approval_discount">
                <input type="checkbox" id="approval_discount" name="approval_discount" value="1" <?= empty($config['approval_discount']) ? '' : 'checked' ?>>
                <span><b><?= $text('discount_rule') ?></b><small><?= $text('discount_rule_help') ?></small></span>
            </label>
        </div>
        <div class="cfg-field-pair">
            <div class="cfg-field">
                <div class="cfg-field-head"><label for="approval_discount_percent"><?= $text('discount_percent') ?></label></div>
                <input type="text" inputmode="decimal" class="form-control" id="approval_discount_percent" name="approval_discount_percent" value="<?= $number('approval_discount_percent') ?>">
            </div>
            <div class="cfg-field">
                <div class="cfg-field-head"><label for="approval_discount_amount"><?= $text('discount_amount') ?></label></div>
                <input type="text" inputmode="decimal" class="form-control" id="approval_discount_amount" name="approval_discount_amount" value="<?= $number('approval_discount_amount') ?>">
            </div>
        </div>
        <p class="cfg-ai-muted"><?= $text('discount_limits_help') ?></p>
    </fieldset>

    <fieldset class="cfg-card" data-approval-rule>
        <legend><?= $text('returns') ?></legend>
        <div class="cfg-ai-choices">
            <?php foreach (ManagerApproval::RETURN_OPTIONS as $option): ?>
                <label class="cfg-ai-choice" for="approval_returns_<?= $option ?>">
                    <input type="radio" id="approval_returns_<?= $option ?>" name="approval_returns" value="<?= $option ?>" <?= $returnRule === $option ? 'checked' : '' ?>>
                    <span><b><?= $text('returns_' . $option) ?></b></span>
                </label>
            <?php endforeach; ?>
        </div>
        <div class="cfg-field">
            <div class="cfg-field-head"><label for="approval_return_amount"><?= $text('return_amount') ?></label></div>
            <input type="text" inputmode="decimal" class="form-control" id="approval_return_amount" name="approval_return_amount" value="<?= $number('approval_return_amount') ?>">
        </div>
        <p class="cfg-ai-muted"><?= $text('return_amount_help') ?></p>
    </fieldset>

    <fieldset class="cfg-card cfg-card-wide">
        <legend><?= $text('who_title') ?></legend>
        <p class="cfg-ai-muted"><?= $text('who_help') ?></p>
    </fieldset>

    <button type="submit" id="submit_approvals" hidden><?= esc(lang('Common.submit')) ?></button>
<?= form_close() ?>

<script type="text/javascript">
    $(document).ready(function() {
        const form = $('#approval_config_form');
        // Dimmed rather than disabled, so the rules shown are the rules saved even while approvals are off.
        const toggleRules = () => form.find('[data-approval-rule]').css('opacity', $('#approvals_enabled').is(':checked') ? '' : '.55');
        $('#approvals_enabled').on('change', toggleRules);
        toggleRules();

        form.validate($.extend(form_support.handler, {
            submitHandler: function(form) {
                $(form).ajaxSubmit({
                    success: function(response) {
                        $.notify({ message: response.message }, { type: response.success ? 'success' : 'danger' });
                    },
                    dataType: 'json'
                });
            },

            errorLabelContainer: '#approval_error_message_box'
        }));
    });
</script>
