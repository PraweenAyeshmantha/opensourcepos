<?php
/**
 * Customer display settings. Styles live in system_config.php, inside the settings shell.
 *
 * @var array $config
 */

use App\Libraries\CustomerDisplay;

$text   = static fn (string $key, array $args = []): string => esc(lang('Config.customer_display_' . $key, $args));
$images = CustomerDisplay::images($config);
?>
<?= form_open('config/saveCustomerDisplay', ['id' => 'customer_display_config_form', 'class' => 'cfg-cards', 'enctype' => 'multipart/form-data']) ?>
    <ul id="customer_display_error_message_box" class="error_message_box"></ul>

    <fieldset class="cfg-card cfg-card-wide">
        <legend><?= $text('title') ?></legend>
        <div class="cfg-ai-options">
            <label for="customer_display_enabled">
                <input type="checkbox" id="customer_display_enabled" name="customer_display_enabled" value="1" <?= CustomerDisplay::enabled($config) ? 'checked' : '' ?>>
                <span><b><?= $text('enable') ?></b><small><?= $text('enable_help') ?></small></span>
            </label>
            <label for="customer_display_auto_open">
                <input type="checkbox" id="customer_display_auto_open" name="customer_display_auto_open" value="1" <?= CustomerDisplay::autoOpen($config) ? 'checked' : '' ?>>
                <span><b><?= $text('auto_open') ?></b><small><?= $text('auto_open_help') ?></small></span>
            </label>
            <label for="customer_display_fullscreen">
                <input type="checkbox" id="customer_display_fullscreen" name="customer_display_fullscreen" value="1" <?= CustomerDisplay::fullscreen($config) ? 'checked' : '' ?>>
                <span><b><?= $text('fullscreen') ?></b><small><?= $text('fullscreen_help') ?></small></span>
            </label>
            <label for="customer_display_member">
                <input type="checkbox" id="customer_display_member" name="customer_display_member" value="1" <?= empty($config['customer_display_member']) ? '' : 'checked' ?>>
                <span><b><?= $text('member') ?></b><small><?= $text('member_help') ?></small></span>
            </label>
        </div>
    </fieldset>

    <fieldset class="cfg-card">
        <legend><?= $text('welcome') ?></legend>
        <div class="cfg-field">
            <div class="cfg-field-head">
                <label for="customer_display_message"><?= $text('message') ?></label>
                <span><?= esc(lang('Config.settings_optional')) ?></span>
            </div>
            <input type="text" class="form-control" id="customer_display_message" name="customer_display_message" maxlength="<?= CustomerDisplay::MESSAGE_LENGTH ?>"
                value="<?= esc((string) ($config['customer_display_message'] ?? ''), 'attr') ?>"
                placeholder="<?= esc(lang('Sales.pos_display_welcome', [(string) ($config['company'] ?? '')]), 'attr') ?>">
        </div>
        <p class="cfg-ai-muted"><?= $text('message_help') ?></p>
    </fieldset>

    <fieldset class="cfg-card">
        <legend><?= $text('images') ?> <small><?= $text('images_count', [count($images), CustomerDisplay::MAX_IMAGES]) ?></small></legend>
        <div class="cfg-display-images" id="customer_display_images_list">
            <?php foreach ($images as $name) : ?>
                <label class="cfg-display-image">
                    <span class="cfg-logo-frame"><img src="<?= esc(base_url('uploads/' . CustomerDisplay::IMAGE_DIR . '/' . $name), 'attr') ?>" alt=""></span>
                    <span><input type="checkbox" name="customer_display_remove[]" value="<?= esc($name, 'attr') ?>"> <?= $text('remove') ?></span>
                </label>
            <?php endforeach; ?>
        </div>
        <div class="cfg-field">
            <div class="cfg-field-head">
                <label for="customer_display_images"><?= $text('add_images') ?></label>
                <span><?= esc(lang('Config.settings_optional')) ?></span>
            </div>
            <input type="file" class="form-control" id="customer_display_images" name="customer_display_images[]" multiple accept="image/png,image/jpeg,image/gif,image/webp">
        </div>
        <p class="cfg-ai-muted"><?= $text('images_help', [CustomerDisplay::MAX_IMAGES]) ?></p>
    </fieldset>

    <fieldset class="cfg-card cfg-card-wide">
        <legend><?= $text('how_title') ?></legend>
        <p class="cfg-ai-muted"><?= $text('how_help') ?></p>
    </fieldset>

    <button type="submit" id="submit_customer_display" hidden><?= esc(lang('Common.submit')) ?></button>
<?= form_close() ?>

<script type="text/javascript">
    $(document).ready(function() {
        const form = $('#customer_display_config_form');

        form.validate($.extend(form_support.handler, {
            submitHandler: function(form) {
                $(form).ajaxSubmit({
                    success: function(response) {
                        $.notify({ message: response.message }, { type: response.success ? 'success' : 'danger' });
                        if (!response.success || !Array.isArray(response.images)) {
                            return;
                        }
                        const list = $('#customer_display_images_list').empty();
                        response.images.forEach(function(image) {
                            const frame = $('<span class="cfg-logo-frame">').append($('<img alt="">').attr('src', image.url));
                            const remove = $('<span>').append($('<input type="checkbox" name="customer_display_remove[]">').val(image.name), ' ', document.createTextNode(response.removeLabel));
                            list.append($('<label class="cfg-display-image">').append(frame, remove));
                        });
                        $('#customer_display_images').val('');
                        form.find('legend small').first().text(response.countLabel);
                    },
                    dataType: 'json'
                });
            },

            errorLabelContainer: '#customer_display_error_message_box'
        }));
    });
</script>
