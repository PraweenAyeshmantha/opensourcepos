<?php
/**
 * @var array $customer_rewards
 * @var array $config
 */

use App\Libraries\LoyaltyRules;
?>

<?= form_open('config/saveRewards/', ['id' => 'reward_config_form', 'class' => 'form-horizontal']) ?>
    <div id="config_wrapper">
        <fieldset id="config_info">

            <div id="required_fields_message"><?= lang('Common.fields_required_message') ?></div>
            <ul id="reward_error_message_box" class="error_message_box"></ul>

            <div class="form-group form-group-sm">
                <?= form_label(lang('Config.customer_reward_enable'), 'customer_reward_enable', ['class' => 'control-label col-xs-3 col-sm-2']) ?>
                <div class="col-xs-9">
                    <?= form_checkbox([
                        'name'    => 'customer_reward_enable',
                        'value'   => 'customer_reward_enable',
                        'id'      => 'customer_reward_enable',
                        'checked' => $config['customer_reward_enable'] == 1
                    ]) ?>
                </div>
            </div>

            <div class="form-group form-group-sm">
                <?= form_label(lang('Config.loyalty_default_package'), 'loyalty_default_package', ['class' => 'control-label col-xs-3 col-sm-2']) ?>
                <div class="col-xs-9 col-md-5">
                    <?php $packages = array_filter($customer_rewards, static fn (array $package): bool => ! $package['deleted']); ?>
                    <?= form_dropdown(
                        'loyalty_default_package',
                        ['' => lang('Items.none')] + esc(array_column($packages, 'package_name', 'package_id')),
                        $config['loyalty_default_package'] ?? '',
                        'id="loyalty_default_package" class="form-control input-sm"'
                    ) ?>
                    <span class="help-block"><?= lang('Config.loyalty_default_package_help') ?></span>
                </div>
            </div>

            <div class="form-group form-group-sm">
                <?= form_label(lang('Config.loyalty_earn_mode'), 'loyalty_earn_mode', ['class' => 'control-label col-xs-3 col-sm-2']) ?>
                <div class="col-xs-9 col-md-5">
                    <?= form_dropdown(
                        'loyalty_earn_mode',
                        array_combine(LoyaltyRules::EARN_MODES, array_map(static fn (string $mode): string => lang('Config.loyalty_earn_' . $mode), LoyaltyRules::EARN_MODES)),
                        $config['loyalty_earn_mode'],
                        'id="loyalty_earn_mode" class="form-control input-sm"'
                    ) ?>
                    <span class="help-block"><?= lang('Config.loyalty_earn_mode_help') ?></span>
                </div>
            </div>

            <div class="form-group form-group-sm" id="loyalty_spend_per_point_group">
                <?= form_label(lang('Config.loyalty_spend_per_point'), 'loyalty_spend_per_point', ['class' => 'control-label col-xs-3 col-sm-2']) ?>
                <div class="col-xs-9 col-md-5">
                    <?= form_input(['name' => 'loyalty_spend_per_point', 'id' => 'loyalty_spend_per_point', 'value' => to_decimals((string) $config['loyalty_spend_per_point']), 'inputmode' => 'decimal', 'class' => 'form-control input-sm']) ?>
                    <span class="help-block"><?= lang('Config.loyalty_spend_per_point_help') ?></span>
                </div>
            </div>

            <div class="form-group form-group-sm">
                <?= form_label(lang('Config.loyalty_point_value'), 'loyalty_point_value', ['class' => 'control-label col-xs-3 col-sm-2']) ?>
                <div class="col-xs-9 col-md-5">
                    <?= form_input(['name' => 'loyalty_point_value', 'id' => 'loyalty_point_value', 'value' => to_decimals((string) $config['loyalty_point_value']), 'inputmode' => 'decimal', 'class' => 'form-control input-sm']) ?>
                    <span class="help-block"><?= lang('Config.loyalty_point_value_help') ?></span>
                </div>
            </div>

            <div class="form-group form-group-sm">
                <?= form_label(lang('Config.loyalty_redeem_min_points'), 'loyalty_redeem_min_points', ['class' => 'control-label col-xs-3 col-sm-2']) ?>
                <div class="col-xs-9 col-md-5">
                    <?= form_input(['name' => 'loyalty_redeem_min_points', 'id' => 'loyalty_redeem_min_points', 'value' => to_decimals((string) $config['loyalty_redeem_min_points']), 'inputmode' => 'decimal', 'class' => 'form-control input-sm']) ?>
                    <span class="help-block"><?= lang('Config.loyalty_redeem_min_points_help') ?></span>
                </div>
            </div>

            <div class="form-group form-group-sm">
                <?= form_label(lang('Config.loyalty_redeem_max_percent'), 'loyalty_redeem_max_percent', ['class' => 'control-label col-xs-3 col-sm-2']) ?>
                <div class="col-xs-9 col-md-5">
                    <?= form_input(['name' => 'loyalty_redeem_max_percent', 'id' => 'loyalty_redeem_max_percent', 'value' => to_decimals((string) $config['loyalty_redeem_max_percent']), 'inputmode' => 'decimal', 'class' => 'form-control input-sm']) ?>
                    <span class="help-block"><?= lang('Config.loyalty_redeem_max_percent_help') ?></span>
                </div>
            </div>

            <div class="form-group form-group-sm">
                <?= form_label(lang('Config.loyalty_redeem_approval'), 'loyalty_redeem_approval', ['class' => 'control-label col-xs-3 col-sm-2']) ?>
                <div class="col-xs-9 col-md-5">
                    <?= form_checkbox([
                        'name'    => 'loyalty_redeem_approval',
                        'value'   => '1',
                        'id'      => 'loyalty_redeem_approval',
                        'checked' => ! empty($config['loyalty_redeem_approval'])
                    ]) ?>
                    <span class="help-block"><?= lang('Config.loyalty_redeem_approval_help') ?></span>
                </div>
            </div>

            <div class="form-group form-group-sm">
                <?= form_label(lang('Config.loyalty_redeem_code'), 'loyalty_redeem_code', ['class' => 'control-label col-xs-3 col-sm-2']) ?>
                <div class="col-xs-9 col-md-5">
                    <?= form_checkbox([
                        'name'    => 'loyalty_redeem_code',
                        'value'   => '1',
                        'id'      => 'loyalty_redeem_code',
                        'checked' => ! empty($config['loyalty_redeem_code'])
                    ]) ?>
                    <span class="help-block"><?= lang('Config.loyalty_redeem_code_help') ?></span>
                </div>
            </div>

            <div class="form-group form-group-sm">
                <?= form_label(lang('Config.loyalty_double_from'), 'loyalty_double_from', ['class' => 'control-label col-xs-3 col-sm-2']) ?>
                <div class="col-xs-9 col-md-5">
                    <?= form_input(['type' => 'date', 'name' => 'loyalty_double_from', 'id' => 'loyalty_double_from', 'value' => $config['loyalty_double_from'] ?? '', 'class' => 'form-control input-sm']) ?>
                </div>
            </div>

            <div class="form-group form-group-sm">
                <?= form_label(lang('Config.loyalty_double_to'), 'loyalty_double_to', ['class' => 'control-label col-xs-3 col-sm-2']) ?>
                <div class="col-xs-9 col-md-5">
                    <?= form_input(['type' => 'date', 'name' => 'loyalty_double_to', 'id' => 'loyalty_double_to', 'value' => $config['loyalty_double_to'] ?? '', 'class' => 'form-control input-sm']) ?>
                    <span class="help-block"><?= lang('Config.loyalty_double_help') ?></span>
                </div>
            </div>

            <div class="form-group form-group-sm">
                <?= form_label(lang('Config.loyalty_expiry_months'), 'loyalty_expiry_months', ['class' => 'control-label col-xs-3 col-sm-2']) ?>
                <div class="col-xs-9 col-md-5">
                    <?= form_input(['name' => 'loyalty_expiry_months', 'id' => 'loyalty_expiry_months', 'value' => (int) ($config['loyalty_expiry_months'] ?? 0), 'inputmode' => 'numeric', 'class' => 'form-control input-sm']) ?>
                    <span class="help-block"><?= lang('Config.loyalty_expiry_months_help') ?></span>
                </div>
            </div>

            <div class="form-group form-group-sm">
                <?= form_label(lang('Config.loyalty_tiers'), 'loyalty_tiers', ['class' => 'control-label col-xs-3 col-sm-2']) ?>
                <div class="col-xs-9 col-md-5">
                    <?= form_checkbox([
                        'name'    => 'loyalty_tiers',
                        'value'   => '1',
                        'id'      => 'loyalty_tiers',
                        'checked' => ! empty($config['loyalty_tiers'])
                    ]) ?>
                    <span class="help-block"><?= lang('Config.loyalty_tiers_help') ?></span>
                </div>
            </div>

            <div id="customer_rewards">
                <?= view('partial/customer_rewards', ['customer_rewards' => $customer_rewards]) ?>
            </div>

            <?= form_submit([
                'name'  => 'submit_reward',
                'id'    => 'submit_reward',
                'value' => lang('Common.submit'),
                'class' => 'btn btn-primary btn-sm pull-right'
            ]) ?>

        </fieldset>
    </div>
<?= form_close() ?>

<script type="text/javascript">
    // Validation and submit handling
    $(document).ready(function() {

        const enable_disable_customer_reward_enable = (function() {
            const customer_reward_enable = $("#customer_reward_enable").is(":checked");
            $("input[name*='customer_reward']:not(input[name=customer_reward_enable])").prop("disabled", !customer_reward_enable);
            $("input[name*='reward_points_']:not(input[name=customer_reward_enable])").prop("disabled", !customer_reward_enable);
            $("input[name^='tier_spend_']").prop("disabled", !customer_reward_enable);
            if (customer_reward_enable) {
                $(".add_customer_reward, .remove_customer_reward").show();
            } else {
                $(".add_customer_reward, .remove_customer_reward").hide();
            }
            return arguments.callee;
        })();

        $("#customer_reward_enable").change(enable_disable_customer_reward_enable);

        const toggleSpendPerPoint = () => $('#loyalty_spend_per_point_group').toggle($('#loyalty_earn_mode').val() === '<?= LoyaltyRules::EARN_AMOUNT ?>');
        $('#loyalty_earn_mode').on('change', toggleSpendPerPoint);
        toggleSpendPerPoint();

        const toggleTiers = () => $('#customer_rewards .tier_spend').toggle($('#loyalty_tiers').is(':checked'));
        $('#loyalty_tiers').on('change', toggleTiers);

        let table_count = <?= sizeof($customer_rewards) ?>;

        const hide_show_remove = function() {
            if ($("input[name*='customer_rewards']:enabled").length > 1) {
                $(".remove_customer_rewards").show();
            } else {
                $(".remove_customer_rewards").hide();
            }
        };

        const add_customer_reward = function() {
            let id = $(this).parent().find('input').attr('id');
            id = id.replace(/.*?_(\d+)$/g, "$1");
            const previous_id = 'customer_reward_' + id;
            const previous_id_next = 'reward_points_' + id;
            const block = $(this).parent().clone(true);
            const new_block = block.insertAfter($(this).parent());
            const previous_id_tier = 'tier_spend_' + id;
            // One more than the highest, because the next number may belong to the row below.
            id = 1 + Math.max(...$("input[name^='customer_reward_']:not([name=customer_reward_enable])").get().map((input) => parseInt(input.name.replace('customer_reward_', ''), 10)));
            const new_block_id = 'customer_reward_' + id;
            const new_block_id_next = 'reward_points_' + id;
            const new_block_id_tier = 'tier_spend_' + id;
            $(new_block).find('label').html("<?= lang('Config.customer_reward') ?> " + ++table_count).attr('for', new_block_id).attr('class', 'control-label col-xs-3 col-sm-2 text-danger required');
            $(new_block).find("input[id='" + previous_id + "']").attr('id', new_block_id).removeAttr('disabled').attr('name', new_block_id).attr('class', 'form-control input-sm required').val('');
            $(new_block).find("input[id='" + previous_id_next + "']").attr('id', new_block_id_next).removeAttr('disabled').attr('name', new_block_id_next).attr('class', 'form-control input-sm required').val('');
            $(new_block).find("input[id='" + previous_id_tier + "']").attr('id', new_block_id_tier).attr('name', new_block_id_tier).val('');
            hide_show_remove();
        };

        const remove_customer_reward = function() {
            $(this).parent().remove();
            hide_show_remove();
        };

        const init_add_remove_tables = function() {
            $('.add_customer_reward').click(add_customer_reward);
            $('.remove_customer_reward').click(remove_customer_reward);
            hide_show_remove();
            // Set back disabled state
            enable_disable_customer_reward_enable();
            toggleTiers();
        };
        init_add_remove_tables();

        const duplicate_found = false;
        // Run validator once for all fields
        $.validator.addMethod('customer_reward', function(value, element) {
            let value_count = 0;
            $("input[name*='customer_reward']:not(input[name=customer_reward_enable])").each(function() {
                value_count = $(this).val() == value ? value_count + 1 : value_count;
            });
            return value_count < 2;
        }, "<?= lang('Config.customer_reward_duplicate') ?>");

        $.validator.addMethod('valid_chars', function(value, element) {
            return value.indexOf('_') === -1;
        }, "<?= lang('Config.customer_reward_invalid_chars') ?>");

        $('#reward_config_form').validate($.extend(form_support.handler, {
            submitHandler: function(form) {
                $(form).ajaxSubmit({
                    beforeSerialize: function(arr, $form, options) {
                        $("input[name*='customer_reward']:not(input[name=customer_reward_enable])").prop("disabled", false);
                        return true;
                    },
                    success: function(response) {
                        $.notify({
                            message: response.message
                        }, {
                            type: response.success ? 'success' : 'danger'
                        });
                        $("#customer_rewards").load('<?= "config/customerRewards" ?>', init_add_remove_tables);
                    },
                    dataType: 'json'
                });
            },

            errorLabelContainer: "#reward_error_message_box",

            rules: {
                <?php
                $i = 0;

                foreach ($customer_rewards as $customer_reward => $table) {
                ?>
                    <?= 'customer_reward_' . ++$i ?>: {
                        required: true,
                        customer_reward: true,
                        valid_chars: true
                    },
                <?php } ?>
            },

            messages: {
                <?php
                $i = 0;

                foreach ($customer_rewards as $customer_reward => $table) {
                ?>
                    <?= 'customer_reward_' . ++$i ?>: "<?= lang('Config.customer_reward_required') ?>",
                <?php } ?>
            }
        }));
    });
</script>
