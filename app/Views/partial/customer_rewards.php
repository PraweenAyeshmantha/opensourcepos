<?php
/**
 * @var array $customer_rewards
 */
?>

<div class="form-group customer_reward_head">
    <span class="control-label col-xs-3 col-sm-2"></span>
    <div class="col-xs-4 col-md-3"><small><?= lang('Config.loyalty_package_name') ?></small></div>
    <div class="col-xs-3 col-md-2"><small><?= lang('Config.loyalty_package_percent') ?></small></div>
    <div class="col-xs-3 col-md-2 tier_spend"><small><?= lang('Config.loyalty_tier_spend') ?></small></div>
</div>

<?php
$i = 0;

foreach ($customer_rewards as $reward_key => $reward_category) {
    $customer_reward_id = $reward_category['package_id'];
    $customer_reward_name = $reward_category['package_name'];
    $customer_points_percent = $reward_category['points_percent'];
    ++$i;
?>

    <div class="form-group form-group-sm"<?= $reward_category['deleted'] ? ' style="display: none;"' : '' ?>>
        <?= form_label(lang('Config.customer_reward') . " $i", "customer_reward_$i", ['class' => 'control-label col-xs-3 col-sm-2 text-danger required']) ?>
        <div class="col-xs-4 col-md-3">
            <?php $form_data = [
                'name'  => 'customer_reward_' . $customer_reward_id,
                'id'    => 'customer_reward_' . $customer_reward_id,
                'class' => 'customer_reward valid_chars form-control input-sm required',
                'value' => $customer_reward_name
            ];
            $reward_category['deleted'] && $form_data['disabled'] = 'disabled';
            echo form_input($form_data);
            ?>
        </div>
        <div class="col-xs-3 col-md-2">
            <?php $form_data = [
                'name'  => 'reward_points_' . $customer_reward_id,
                'id'    => 'reward_points_' . $customer_reward_id,
                'class' => 'customer_reward valid_chars form-control input-sm required',
                'value' => $customer_points_percent
            ];
            $reward_category['deleted'] && $form_data['disabled'] = 'disabled';
            echo form_input($form_data);
            ?>
        </div>
        <div class="col-xs-3 col-md-2 tier_spend">
            <?= form_input([
                'name'         => 'tier_spend_' . $customer_reward_id,
                'id'           => 'tier_spend_' . $customer_reward_id,
                'class'        => 'form-control input-sm',
                'inputmode'    => 'decimal',
                'autocomplete' => 'off',
                'aria-label'   => lang('Config.loyalty_tier_spend') . " $i",
                'value'        => to_decimals($reward_category['tier_spend'] ?? null)
            ] + ($reward_category['deleted'] ? ['disabled' => 'disabled'] : [])) ?>
        </div>
        <span class="add_customer_reward glyphicon glyphicon-plus" style="padding-top: 0.5em;"></span>
        <span>&nbsp;&nbsp;</span>
        <span class="remove_customer_reward glyphicon glyphicon-minus" style="padding-top: 0.5em;"></span>
    </div>

<?php } ?>
