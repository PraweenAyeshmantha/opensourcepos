<?php
/** Scanner-first register (layout B). Included by sales/register_modern.php, which prepares the variables used here. */
$functionKeys = [
    ['key' => 'F1', 'action' => 'find', 'label' => lang('Sales.pos_find_item')],
    ['key' => 'F2', 'action' => 'customer', 'label' => lang('Sales.customer')],
    ['key' => 'F3', 'action' => 'new-customer', 'label' => lang('Sales.new_customer')],
    ['key' => 'F4', 'action' => 'bill-discount', 'label' => lang('Sales.bill_discount'), 'disabled' => ! $billDiscountAllowed],
    ['key' => 'F6', 'action' => 'suspend', 'label' => lang('Sales.suspend_sale'), 'disabled' => $cartCount === 0],
    ['key' => 'F7', 'action' => 'suspended', 'label' => lang('Sales.suspended_sales') . ' (' . (int) $suspended_count . ')'],
    ['key' => 'F8', 'action' => 'cancel', 'label' => lang('Sales.cancel_sale'), 'disabled' => $cartCount === 0],
    ['key' => 'F9', 'action' => 'comment', 'label' => lang('Common.comments')],
    ['key' => 'F12', 'action' => 'checkout', 'label' => lang('Sales.pos_pay'), 'disabled' => $cartCount === 0],
];
?>
<div class="pm-scanner-layout">
    <div class="pm-scan-wrap">
        <div class="pm-scan-row">
            <?= form_open('sales/add', ['id' => 'pm-add-form', 'class' => 'pm-scan', 'autocomplete' => 'off']) ?>
                <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="#2c3e50" stroke-width="2" aria-hidden="true"><path d="M3 7V4h3M21 7V4h-3M3 17v3h3M21 17v3h-3M7 8v8M10 8v8M13 8v8M17 8v8"></path></svg>
                <label class="pm-sr-only" for="item"><?= lang('Sales.find_or_scan_item_or_receipt') ?></label>
                <input id="item" name="item" type="text" placeholder="<?= esc(lang('Sales.pos_scan_placeholder'), 'attr') ?>" autocomplete="off">
                <span class="pm-ready"><span class="pm-ready-dot"></span><?= esc(lang('Sales.pos_scanner_ready')) ?></span>
            <?= form_close() ?>

            <div class="dropdown">
                <button type="button" class="pm-btn" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false" title="<?= esc(lang('Sales.mode'), 'attr') ?>"><?= esc($modes[$mode] ?? $mode_label) ?> <span aria-hidden="true">▾</span></button>
                <ul class="dropdown-menu dropdown-menu-right pm-menu">
                    <?php foreach ($modes as $modeKey => $modeName): ?>
                        <li class="<?= $modeKey === $mode ? 'active' : '' ?>"><a href="#" data-pm-mode="<?= esc($modeKey, 'attr') ?>"><?= esc($modeName) ?></a></li>
                    <?php endforeach; ?>
                </ul>
            </div>

            <?php if (count($stock_locations) > 1): ?>
                <div class="dropdown">
                    <button type="button" class="pm-btn" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false" title="<?= esc(lang('Sales.stock_location'), 'attr') ?>"><?= esc($locationName) ?> <span aria-hidden="true">▾</span></button>
                    <ul class="dropdown-menu dropdown-menu-right pm-menu">
                        <?php foreach ($stock_locations as $locationId => $locationLabel): ?>
                            <li class="<?= (string) $locationId === (string) $stock_location ? 'active' : '' ?>"><a href="#" data-pm-location="<?= esc((string) $locationId, 'attr') ?>"><?= esc($locationLabel) ?></a></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <?php if ($config['dinner_table_enable']): ?>
                <div class="dropdown">
                    <button type="button" class="pm-btn" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false" title="<?= esc(lang('Sales.table'), 'attr') ?>"><?= esc(lang('Sales.table') . ': ' . $tableName) ?> <span aria-hidden="true">▾</span></button>
                    <ul class="dropdown-menu dropdown-menu-right pm-menu">
                        <?php foreach ($empty_tables as $tableId => $tableLabel): ?>
                            <li class="<?= (string) $tableId === (string) $selected_table ? 'active' : '' ?>"><a href="#" data-pm-table="<?= esc((string) $tableId, 'attr') ?>"><?= esc($tableLabel) ?></a></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <?php if ($can_view_takings): ?>
                <a class="pm-btn" href="<?= site_url('sales/manage') ?>" id="sales_takings_button"><?= esc(lang('Sales.takings')) ?></a>
            <?php endif; ?>
        </div>
        <div class="pm-tip"><?= lang('Sales.pos_scanner_tip', ['<b>3*</b>']) ?></div>
    </div>

    <div class="pm-scanner-body">
        <section class="pm-lines-card" aria-label="<?= esc(lang('Sales.register'), 'attr') ?>">
            <div class="pm-lines-scroll" tabindex="-1">
                <table class="pm-lines">
                    <thead>
                        <tr>
                            <th scope="col" class="pm-c-no">#</th>
                            <th scope="col" class="pm-c-number"><?= esc(lang('Sales.item_number')) ?></th>
                            <th scope="col" class="pm-c-name"><?= esc(lang('Sales.pos_item')) ?></th>
                            <th scope="col" class="pm-c-num"><?= esc(lang('Sales.price')) ?></th>
                            <th scope="col" class="pm-c-num"><?= esc(lang('Sales.pos_qty')) ?></th>
                            <th scope="col" class="pm-c-num"><?= esc(lang('Sales.discount')) ?></th>
                            <th scope="col" class="pm-c-total"><?= esc(lang('Sales.total')) ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($cartCount === 0): ?>
                            <tr><td colspan="7" class="pm-empty"><?= esc(lang('Sales.no_items_in_cart')) ?></td></tr>
                        <?php endif; ?>
                        <?php $position = 0; ?>
                        <?php foreach ($lines as $entry): ?>
                            <?php $item = $entry['item']; ?>
                            <tr class="pm-line" data-line="<?= esc((string) $entry['line'], 'attr') ?>" data-item="<?= esc(json_encode($entry['data'], JSON_THROW_ON_ERROR), 'attr') ?>">
                                <td class="pm-c-no"><?= ++$position ?></td>
                                <td class="pm-c-number"><?= esc((string) $item['item_number']) ?></td>
                                <td class="pm-c-name">
                                    <div><?= esc($item['name']) ?></div>
                                    <?php
                                    $details = array_filter([
                                        $item['is_serialized'] && $item['serialnumber'] !== '' ? lang('Sales.serial') . ' ' . $item['serialnumber'] : '',
                                        $item['description'] !== '' && $config['receipt_show_description'] ? $item['description'] : '',
                                        isset($item_points[$item['item_id']]) ? lang('Promotions.points_offer', [(string) $item_points[$item['item_id']]]) : '',
                                    ]);
                            ?>
                                    <div class="pm-line-sub"><?= esc(implode(' · ', $details)) ?></div>
                                </td>
                                <td class="pm-c-num"><?= to_currency($item['price']) ?></td>
                                <td class="pm-c-num"><?= esc(to_quantity_decimals($item['quantity'])) ?></td>
                                <td class="pm-c-num<?= $entry['discount'] !== '' ? ' pm-positive' : ' pm-muted' ?>"><?= $entry['discount'] !== '' ? esc($entry['discount']) : '—' ?></td>
                                <td class="pm-c-total"><?= to_currency($item['discounted_total']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="pm-lines-hint"><?= lang('Sales.pos_keys_hint', ['<b>Q</b>', '<b>D</b>', '<b>Del</b>']) ?></div>
        </section>

        <aside class="pm-summary" aria-label="<?= esc(lang('Sales.pos_current_sale'), 'attr') ?>">
            <div class="pm-card pm-customer-card">
                <div class="pm-card-head">
                    <div class="pm-eyebrow"><?= esc(lang('Sales.customer')) ?></div>
                    <?php if ($hasCustomer): ?>
                        <button type="button" class="pm-btn-xs" id="remove_customer_button" data-pm-action="remove-customer"><?= esc(lang('Common.remove')) ?></button>
                    <?php else: ?>
                        <button type="button" class="pm-btn-xs modal-dlg" data-btn-submit="<?= lang('Common.submit') ?>" data-href="customers/view" title="<?= esc(lang('Sales.new_customer'), 'attr') ?>">+ <?= esc(lang('Sales.new_customer')) ?></button>
                    <?php endif; ?>
                </div>
                <?php if ($hasCustomer): ?>
                    <a class="pm-customer-big modal-dlg" href="<?= site_url("customers/view/{$customer_id}") ?>" data-btn-submit="<?= lang('Common.submit') ?>" title="<?= esc(lang('Customers.update'), 'attr') ?>"><?= esc($customer) ?></a>
                    <div class="pm-tags">
                        <?php if (! empty($customer_rewards)): ?>
                            <span class="pm-tag pm-tag-gold"><?= esc($customer_rewards['package_name']) ?></span>
                            <span class="pm-tag pm-tag-green"><?= esc(lang('Customers.available_points') . ' ' . $customer_rewards['points']) ?></span>
                            <?php if (! empty($customer_rewards['double'])): ?>
                                <span class="pm-tag pm-tag-gold"><?= esc(lang('Sales.rewards_double')) ?></span>
                            <?php endif; ?>
                        <?php endif; ?>
                        <?php if ((float) $customer_discount > 0): ?>
                            <span class="pm-tag pm-tag-blue"><?= esc(lang('Sales.customer_discount') . ' ' . (((int) $customer_discount_type === FIXED) ? to_currency((string) $customer_discount) : to_decimals((string) $customer_discount) . '%')) ?></span>
                        <?php endif; ?>
                    </div>
                    <div class="pm-card-note"><?= esc(implode(' · ', array_filter([lang('Sales.customer_total') . ' ' . to_currency((string) $customer_total), $customer_email ?? '']))) ?></div>
                <?php else: ?>
                    <?= form_open('sales/selectCustomer', ['id' => 'pm-customer-form', 'class' => 'pm-customer-search is-open', 'autocomplete' => 'off']) ?>
                        <label class="pm-sr-only" for="customer"><?= esc(lang('Sales.select_customer')) ?></label>
                        <input id="customer" name="customer_search" type="text" placeholder="<?= esc(lang(empty($config['customer_reward_enable']) ? 'Sales.start_typing_customer_name' : 'Sales.pos_member_search'), 'attr') ?>">
                        <input type="hidden" name="customer" value="">
                    <?= form_close() ?>
                    <div class="pm-card-note"><?= esc(lang('Sales.select_customer') . ' ' . $customer_required) ?></div>
                <?php endif; ?>
            </div>

            <div class="pm-card pm-sum-card">
                <div class="pm-total-row"><span><?= esc(lang('Sales.sub_total') . ' · ' . lang('Sales.pos_item_count', [$total_units])) ?></span><span><?= to_currency($subtotalBeforeBillDiscount) ?></span></div>
                <?php if ($hasBillDiscount): ?>
                    <div class="pm-total-row"><span><?= esc(lang('Sales.bill_discount')) ?></span><span class="pm-positive"><?= $billDiscountSign . $billDiscountAmount ?></span></div>
                <?php endif; ?>
                <?php foreach ($taxes as $tax): ?>
                    <div class="pm-total-row"><span><?= esc((float) $tax['tax_rate'] . '% ' . $tax['tax_group']) ?></span><span><?= to_currency_tax($tax['sale_tax_amount']) ?></span></div>
                <?php endforeach; ?>
                <div class="pm-rule"></div>
                <div class="pm-total-row pm-due"><span><?= esc(lang('Sales.amount_due')) ?></span><span><?= to_currency((string) $amount_due) ?></span></div>
                <?php if ($billDiscountBlock !== null): ?>
                    <div class="pm-card-note pm-bill-discount-note"><?= esc($billDiscountBlock) ?></div>
                <?php elseif ($billDiscountReapply !== []): ?>
                    <button type="button" class="pm-btn-md pm-reapply" data-pm-action="bill-discount-reapply" data-value="<?= esc($billDiscountReapplyValue, 'attr') ?>" data-type="<?= esc($billDiscountReapply['type'], 'attr') ?>"><?= esc($billDiscountReapplyLabel) ?></button>
                <?php endif; ?>
            </div>

            <button type="button" class="pm-pay" data-pm-action="checkout"<?= $cartCount > 0 ? '' : ' disabled' ?>><span><?= esc(lang('Sales.pos_pay')) ?></span><span class="pm-pay-key">F12</span></button>
        </aside>
    </div>

    <footer class="pm-keys">
        <?php foreach ($functionKeys as $functionKey): ?>
            <button type="button" class="pm-key<?= $functionKey['action'] === 'new-customer' || $functionKey['action'] === 'suspended' ? ' modal-dlg' : '' ?>" data-pm-key="<?= esc($functionKey['key'], 'attr') ?>"
                <?php if ($functionKey['action'] === 'new-customer'): ?>data-btn-submit="<?= lang('Common.submit') ?>" data-href="customers/view" title="<?= esc(lang('Sales.new_customer'), 'attr') ?>"
                <?php elseif ($functionKey['action'] === 'suspended'): ?>id="show_suspended_sales_button" data-href="sales/suspended" title="<?= esc(lang('Sales.suspended_sales'), 'attr') ?>"
                <?php else: ?>data-pm-action="<?= esc($functionKey['action'], 'attr') ?>"
                <?php endif; ?><?= ! empty($functionKey['disabled']) ? ' disabled' : '' ?>><span class="pm-key-cap"><?= esc($functionKey['key']) ?></span><?= esc($functionKey['label']) ?></button>
        <?php endforeach; ?>
        <a class="pm-key modal-dlg" id="show_keyboard_help" href="sales/salesKeyboardHelp" data-href="sales/salesKeyboardHelp" title="<?= esc(lang('Sales.key_title'), 'attr') ?>"><?= esc(lang('Sales.key_help')) ?></a>
    </footer>
</div>
