<?php
/**
 * AI assistant settings: the system default AI or the store's own API key. Styles live in system_config.php,
 * inside the settings shell.
 *
 * @var array $aiChat From Config::aiChatData()
 */

use App\Libraries\AiChatSettings;

$ownKey       = $aiChat['mode'] === AiChatSettings::MODE_OWN_KEY;
$savedModel   = $aiChat['model'];
$selectedName = $aiChat['providers'][$aiChat['provider']]['name'];
?>
<?= form_open('config/saveAiChat/', ['id' => 'ai_config_form', 'class' => 'cfg-cards']) ?>
    <ul id="ai_error_message_box" class="error_message_box"></ul>

    <fieldset class="cfg-card cfg-card-wide">
        <legend><?= lang('Config.ai_chat_mode_title') ?></legend>
        <div class="cfg-ai-choices">
            <label class="cfg-ai-choice">
                <input type="radio" name="ai_chat_mode" value="<?= AiChatSettings::MODE_SYSTEM ?>"<?= $ownKey ? '' : ' checked' ?>>
                <span><b><?= lang('Config.ai_chat_mode_system') ?></b><small><?= lang('Config.ai_chat_mode_system_help') ?></small></span>
            </label>
            <label class="cfg-ai-choice">
                <input type="radio" name="ai_chat_mode" value="<?= AiChatSettings::MODE_OWN_KEY ?>"<?= $ownKey ? ' checked' : '' ?>>
                <span><b><?= lang('Config.ai_chat_mode_own_key') ?></b><small><?= lang('Config.ai_chat_mode_own_key_help') ?></small></span>
            </label>
        </div>
    </fieldset>

    <fieldset class="cfg-card cfg-card-wide" data-ai-system<?= $ownKey ? ' hidden' : '' ?>>
        <legend><?= lang('Config.ai_chat_system_title') ?></legend>
        <dl class="cfg-ai-facts">
            <dt><?= lang('Config.ai_chat_status') ?></dt>
            <dd><span class="cfg-ai-dot<?= $aiChat['systemReady'] ? ' is-ready' : '' ?>" aria-hidden="true"></span><?= lang($aiChat['systemReady'] ? 'Config.ai_chat_status_ready' : 'Config.ai_chat_status_not_configured') ?></dd>
            <dt><?= lang('Config.ai_chat_provider') ?></dt>
            <dd><?= esc($aiChat['systemProvider']) ?></dd>
            <dt><?= lang('Config.ai_chat_model') ?></dt>
            <dd><?= esc($aiChat['systemModel']) ?></dd>
            <dt><?= lang('Config.ai_chat_daily_limits') ?></dt>
            <dd><?= lang('Config.ai_chat_daily_limits_value', [$aiChat['dailyUserLimit'], $aiChat['dailyStoreLimit']]) ?></dd>
            <dt><?= lang('Config.ai_chat_managed_by') ?></dt>
            <dd class="cfg-ai-muted"><?= lang('Config.ai_chat_managed_by_value') ?></dd>
        </dl>
    </fieldset>

    <fieldset class="cfg-card cfg-card-wide" data-ai-own<?= $ownKey ? '' : ' hidden' ?>>
        <legend><?= lang('Config.ai_chat_provider') ?></legend>
        <?php if (! $aiChat['encryption']): ?>
            <p class="cfg-ai-error" role="alert"><?= lang('Config.ai_chat_encryption_required') ?></p>
        <?php endif; ?>
        <div class="cfg-ai-providers">
            <?php foreach ($aiChat['providers'] as $id => $provider): ?>
                <label class="cfg-ai-choice">
                    <input type="radio" name="ai_chat_provider" value="<?= esc($id, 'attr') ?>"<?= $id === $aiChat['provider'] ? ' checked' : '' ?>>
                    <span><b><?= esc($provider['name']) ?></b></span>
                </label>
            <?php endforeach; ?>
        </div>
    </fieldset>

    <fieldset class="cfg-card cfg-card-wide" data-ai-own<?= $ownKey ? '' : ' hidden' ?>>
        <legend><?= lang('Config.ai_chat_connection') ?></legend>
        <div class="cfg-field">
            <div class="cfg-field-head"><label for="ai_chat_api_key"><?= lang('Config.ai_chat_api_key') ?></label><span><?= lang('Common.required') ?></span></div>
            <?php if ($aiChat['keySet']): ?>
                <div class="cfg-ai-saved" data-ai-saved data-provider="<?= esc($aiChat['provider'], 'attr') ?>">
                    <span class="form-control cfg-ai-saved-key"><?= lang('Config.ai_chat_api_key_saved', [esc($aiChat['keyHint'])]) ?></span>
                    <button type="button" class="btn btn-default" data-ai-replace><?= lang('Config.ai_chat_replace_key') ?></button>
                    <button type="button" class="btn btn-default cfg-btn-danger" data-ai-remove><?= lang('Config.ai_chat_remove_key') ?></button>
                </div>
            <?php endif; ?>
            <input type="password" name="ai_chat_api_key" id="ai_chat_api_key" class="form-control" autocomplete="new-password" spellcheck="false" maxlength="512"
                   placeholder="<?= esc(lang('Config.ai_chat_api_key_placeholder', [$aiChat['providers'][$aiChat['provider']]['keyPrefix']]), 'attr') ?>"<?= $aiChat['keySet'] ? ' hidden' : '' ?>>
            <p class="cfg-ai-help"><?= lang('Config.ai_chat_api_key_help') ?></p>
        </div>
        <div class="cfg-ai-test">
            <button type="button" class="btn btn-primary" data-ai-test><?= lang('Config.ai_chat_test') ?></button>
            <span class="cfg-ai-result" data-ai-result role="status" hidden></span>
        </div>
        <div class="cfg-field">
            <div class="cfg-field-head"><label for="ai_chat_model"><?= lang('Config.ai_chat_model') ?></label><span data-ai-model-hint><?= lang($savedModel === '' ? 'Config.ai_chat_model_hint_test' : 'Config.ai_chat_model_hint_saved') ?></span></div>
            <select name="ai_chat_model" id="ai_chat_model" class="form-control">
                <?php if ($savedModel !== ''): ?>
                    <option value="<?= esc($savedModel, 'attr') ?>" selected><?= esc($savedModel) ?></option>
                <?php else: ?>
                    <option value="" disabled selected><?= lang('Config.ai_chat_model_hint_test') ?></option>
                <?php endif; ?>
                <option value="<?= AiChatSettings::CUSTOM_MODEL ?>"><?= lang('Config.ai_chat_custom_model') ?></option>
            </select>
            <label for="ai_chat_model_custom" class="sr-only"><?= lang('Config.ai_chat_model_id') ?></label>
            <input type="text" name="ai_chat_model_custom" id="ai_chat_model_custom" class="form-control cfg-ai-custom" maxlength="100" spellcheck="false" placeholder="<?= esc(lang('Config.ai_chat_model_id'), 'attr') ?>" hidden>
        </div>
    </fieldset>

    <fieldset class="cfg-card cfg-card-wide"<?= $aiChat['insightsAdmin'] ? '' : ' disabled' ?>>
        <legend><?= lang('Config.ai_chat_insights_title') ?></legend>
        <div class="cfg-ai-options">
            <label><input type="radio" name="ai_chat_insights" value="0"<?= $aiChat['insights'] ? '' : ' checked' ?>><span><b><?= lang('Config.ai_chat_insights_off') ?></b><small><?= lang('Config.ai_chat_insights_off_help') ?></small></span></label>
            <label><input type="radio" name="ai_chat_insights" value="1"<?= $aiChat['insights'] ? ' checked' : '' ?>><span><b><?= lang('Config.ai_chat_insights_on') ?></b><small><?= lang('Config.ai_chat_insights_on_help') ?></small></span></label>
        </div>
        <p class="cfg-ai-help" role="note"><b data-ai-insights-notice><?= lang('Config.ai_chat_insights_notice', [esc($ownKey ? $selectedName : $aiChat['systemProvider'])]) ?></b></p>
        <?php if (! $aiChat['insightsAdmin']): ?>
            <p class="cfg-ai-help"><?= lang('Config.ai_chat_insights_admin') ?></p>
        <?php endif; ?>
    </fieldset>

    <fieldset class="cfg-card cfg-card-wide" data-ai-own<?= $ownKey ? '' : ' hidden' ?>>
        <legend><?= lang('Config.ai_chat_fallback_title') ?></legend>
        <div class="cfg-ai-options">
            <label><input type="radio" name="ai_chat_fallback" value="0"<?= $aiChat['fallback'] ? '' : ' checked' ?>><span><b><?= lang('Config.ai_chat_fallback_error') ?></b><small><?= lang('Config.ai_chat_fallback_error_help') ?></small></span></label>
            <label><input type="radio" name="ai_chat_fallback" value="1"<?= $aiChat['fallback'] ? ' checked' : '' ?>><span><b><?= lang('Config.ai_chat_fallback_system') ?></b><small><?= lang('Config.ai_chat_fallback_system_help', [esc($aiChat['systemProvider'])]) ?></small></span></label>
        </div>
        <p class="cfg-ai-help" data-ai-privacy><?= lang('Config.ai_chat_privacy', [esc($selectedName)]) ?></p>
    </fieldset>

    <?= form_submit([
        'name'  => 'submit_ai_chat',
        'id'    => 'submit_ai_chat',
        'value' => lang('Common.submit'),
        'class' => 'btn btn-primary btn-sm pull-right'
    ]) ?>
<?= form_close() ?>

<script type="text/javascript">
    $(document).ready(function() {
        const form = $('#ai_config_form');
        const providers = <?= json_encode($aiChat['providers'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const savedProvider = <?= json_encode($aiChat['keySet'] ? $aiChat['provider'] : '') ?>;
        const savedModel = <?= json_encode($aiChat['keySet'] ? $savedModel : '') ?>;
        const systemProvider = <?= json_encode($aiChat['systemProvider'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const text = <?= json_encode([
            'loaded'      => lang('Config.ai_chat_model_hint_loaded'),
            'test'        => lang('Config.ai_chat_model_hint_test'),
            'custom'      => lang('Config.ai_chat_custom_model'),
            'placeholder' => lang('Config.ai_chat_api_key_placeholder', ['{prefix}']),
            'privacy'     => lang('Config.ai_chat_privacy', ['{provider}']),
            'insights'    => lang('Config.ai_chat_insights_notice', ['{provider}']),
            'confirm'     => lang('Config.ai_chat_remove_key_confirm'),
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const customModel = <?= json_encode(AiChatSettings::CUSTOM_MODEL) ?>;
        const keyInput = $('#ai_chat_api_key');
        const saved = form.find('[data-ai-saved]');
        const modelSelect = $('#ai_chat_model');
        const modelCustom = $('#ai_chat_model_custom');
        const result = form.find('[data-ai-result]');

        const provider = () => form.find('input[name="ai_chat_provider"]:checked').val();
        const ownMode = () => form.find('input[name="ai_chat_mode"]:checked').val() === <?= json_encode(AiChatSettings::MODE_OWN_KEY) ?>;
        const showRecipient = () => {
            form.find('[data-ai-insights-notice]').text(text.insights.replace('{provider}', ownMode() ? providers[provider()].name : systemProvider));
        };
        const showResult = (success, message) => {
            result.text(message).toggleClass('is-ok', success).toggleClass('is-error', !success).prop('hidden', false);
        };
        const fillModels = (models, selected) => {
            const current = modelSelect.val();
            modelSelect.empty();
            if (models.length === 0) {
                modelSelect.append($('<option>', { value: '', disabled: true, text: text.test }));
            }
            models.forEach((model) => modelSelect.append(new Option(model, model)));
            modelSelect.append(new Option(text.custom, customModel));
            modelSelect.val(models.includes(current) ? current : (selected || (models.length === 0 ? '' : customModel))).trigger('change');
        };

        form.find('input[name="ai_chat_mode"]').on('change', function() {
            const own = ownMode();
            form.find('[data-ai-own]').prop('hidden', !own);
            form.find('[data-ai-system]').prop('hidden', own);
            showRecipient();
        });

        form.find('input[name="ai_chat_provider"]').on('change', function() {
            const id = provider();
            const usesSaved = id === savedProvider;
            saved.prop('hidden', !usesSaved);
            keyInput.prop('hidden', usesSaved).val('').attr('placeholder', text.placeholder.replace('{prefix}', providers[id].keyPrefix));
            form.find('[data-ai-privacy]').text(text.privacy.replace('{provider}', providers[id].name));
            showRecipient();
            result.prop('hidden', true);
            form.find('[data-ai-model-hint]').text(text.test);
            fillModels(usesSaved && savedModel !== '' ? [savedModel] : [], usesSaved ? savedModel : '');
        });

        modelSelect.on('change', function() {
            modelCustom.prop('hidden', modelSelect.val() !== customModel);
        }).trigger('change');

        form.find('[data-ai-replace]').on('click', function() {
            saved.prop('hidden', true);
            keyInput.prop('hidden', false).trigger('focus');
        });

        form.find('[data-ai-remove]').on('click', function() {
            if (!window.confirm(text.confirm)) {
                return;
            }
            $.post(<?= json_encode(site_url('config/removeAiChatKey')) ?>, {}, function(response) {
                $.notify({ message: response.message }, { type: response.success ? 'success' : 'danger' });
                if (response.success) {
                    setTimeout(() => window.location.reload(), 300);
                }
            }, 'json');
        });

        form.find('[data-ai-test]').on('click', function() {
            const button = $(this).prop('disabled', true);
            $.post(<?= json_encode(site_url('config/testAiChat')) ?>, {
                ai_chat_provider: provider(),
                ai_chat_api_key: keyInput.val()
            }, function(response) {
                showResult(response.success, response.message);
                if (response.success) {
                    fillModels(response.models, response.selected);
                    form.find('[data-ai-model-hint]').text(text.loaded);
                }
            }, 'json').always(() => button.prop('disabled', false));
        });

        form.validate($.extend(form_support.handler, {
            submitHandler: function(form) {
                $(form).ajaxSubmit({
                    success: function(response) {
                        $.notify({ message: response.message }, { type: response.success ? 'success' : 'danger' });
                        // Reload after the settings shell has marked the pane saved, to show the new key's last characters.
                        if (response.success && keyInput.val() !== '') {
                            setTimeout(() => window.location.reload(), 300);
                        }
                    },
                    dataType: 'json'
                });
            },

            errorLabelContainer: '#ai_error_message_box'
        }));
    });
</script>
