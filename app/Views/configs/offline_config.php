<?php
/**
 * Offline register settings. Styles live in system_config.php, inside the settings shell.
 *
 * @var array $config
 */

use App\Libraries\OfflinePriceList;
use App\Models\OfflineDevice;

$text    = static fn (string $key, array $args = []): string => esc(lang('Offline.' . $key, $args));
$enabled = OfflinePriceList::enabled($config);
$blocked = (new OfflinePriceList($config))->blockedReason();
$devices = model(OfflineDevice::class)->active();
$labels  = [
    'already'      => lang('Offline.set_up_already'),
    'done'         => lang('Offline.set_up_done'),
    'failed'       => lang('Offline.set_up_failed'),
    'nameNeeded'   => lang('Offline.name_needed'),
    'notProtected' => lang('Offline.not_protected'),
    'notSupported' => lang('Offline.not_supported'),
];
?>
<?= form_open('config/saveOffline', ['id' => 'offline_config_form', 'class' => 'cfg-cards']) ?>
    <ul id="offline_error_message_box" class="error_message_box"></ul>

    <fieldset class="cfg-card cfg-card-wide">
        <legend><?= $text('settings_title') ?></legend>
        <?php if ($blocked !== null) : ?>
            <p class="cfg-ai-muted"><strong><?= $text('blocked_' . $blocked) ?></strong></p>
        <?php endif; ?>
        <div class="cfg-ai-options">
            <label for="offline_enabled">
                <input type="checkbox" id="offline_enabled" name="offline_enabled" value="1" <?= $enabled ? 'checked' : '' ?>>
                <span><b><?= $text('enable') ?></b><small><?= $text('enable_help') ?></small></span>
            </label>
        </div>
    </fieldset>

    <fieldset class="cfg-card">
        <legend><?= $text('this_computer') ?></legend>
        <p class="cfg-ai-muted"><?= $text('this_computer_help') ?></p>
        <p id="offline_this_computer" role="status"><?= $enabled ? '' : $text('set_up_first') ?></p>
        <div id="offline_set_up" hidden>
            <div class="cfg-field">
                <div class="cfg-field-head"><label for="offline_device_name"><?= $text('device_name') ?></label></div>
                <input type="text" class="form-control" id="offline_device_name" maxlength="100" autocomplete="off">
            </div>
            <button type="button" class="btn btn-primary" id="offline_set_up_button"><?= $text('set_up') ?></button>
        </div>
    </fieldset>

    <fieldset class="cfg-card">
        <legend><?= $text('computers') ?></legend>
        <?php if ($devices === []) : ?>
            <p class="cfg-ai-muted" id="offline_no_devices"><?= $text('no_computers') ?></p>
        <?php endif; ?>
        <div class="cfg-ai-options" id="offline_devices">
            <?php foreach ($devices as $device) : ?>
                <div class="cfg-field" data-device="<?= (int) $device->device_id ?>">
                    <b><?= esc($device->name) ?></b> <span class="cfg-ai-muted"><?= esc($device->code) ?></span>
                    <div class="cfg-ai-muted"><?= $device->ready_at === null ? $text('never_ready') : $text('last_ready', [to_datetime(strtotime($device->ready_at))]) ?></div>
                    <button type="button" class="btn btn-default btn-sm" data-remove="<?= (int) $device->device_id ?>" data-confirm="<?= $text('remove_confirm', [$device->name]) ?>"><?= $text('remove') ?></button>
                </div>
            <?php endforeach; ?>
        </div>
    </fieldset>

    <button type="submit" id="submit_offline" hidden><?= esc(lang('Common.submit')) ?></button>
<?= form_close() ?>

<script type="text/javascript">
    $(document).ready(function() {
        const labels = <?= json_encode($labels, JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR) ?>;
        const enabled = <?= json_encode($enabled && $blocked === null) ?>;
        const status = $('#offline_this_computer');
        const say = (message, type) => $.notify({ message: message }, { type: type });

        async function showThisComputer() {
            if (!enabled) {
                return;
            }
            if (!window.offlineLink || !window.offlineLink.isSupported()) {
                status.text(labels.notSupported);
                return;
            }
            const device = await window.offlineLink.device();
            const known = device && $('#offline_devices [data-device="' + device.id + '"]').length > 0;
            status.text(known ? labels.already.replace('{0}', () => device.name + ' (' + device.code + ')') : '');
            $('#offline_set_up').prop('hidden', Boolean(known));
        }

        $('#offline_set_up_button').on('click', function() {
            const button = $(this);
            const name = $('#offline_device_name').val().trim();
            if (name === '') {
                say(labels.nameNeeded, 'danger');
                return;
            }
            button.prop('disabled', true);
            $.ajax({ url: '<?= site_url('config/addOfflineDevice') ?>', type: 'POST', data: { name: name }, dataType: 'json' })
                .then((response) => response.success ? window.offlineLink.adopt(response.device) : $.Deferred().reject().promise())
                .then((result) => {
                    if (result.problem !== null) {
                        throw new Error(result.problem);
                    }
                    say(result.protected ? labels.done : labels.done + ' ' + labels.notProtected, result.protected ? 'success' : 'warning');
                    setTimeout(() => window.location.reload(), result.protected ? 1500 : 7000);
                })
                .catch(() => {
                    button.prop('disabled', false);
                    say(labels.failed, 'danger');
                });
        });

        $('#offline_devices').on('click', '[data-remove]', function() {
            const button = $(this);
            if (!window.confirm(button.data('confirm'))) {
                return;
            }
            $.ajax({ url: '<?= site_url('config/removeOfflineDevice') ?>', type: 'POST', data: { device_id: button.data('remove') }, dataType: 'json' })
                .done((response) => {
                    button.closest('[data-device]').remove();
                    say(response.message, 'success');
                    showThisComputer();
                });
        });

        const form = $('#offline_config_form');
        form.validate($.extend(form_support.handler, {
            submitHandler: function(form) {
                $(form).ajaxSubmit({
                    success: function(response) {
                        say(response.message, response.success ? 'success' : 'danger');
                        if (response.success) {
                            setTimeout(() => window.location.reload(), 800);
                        }
                    },
                    dataType: 'json'
                });
            },

            errorLabelContainer: '#offline_error_message_box'
        }));

        showThisComputer();
    });
</script>
