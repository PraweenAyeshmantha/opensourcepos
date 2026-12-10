<?php
/** Touch register (layout A). Included by sales/register_modern.php, which prepares the variables used here. */
$railIcons = include __DIR__ . '/rail_icons.php';
?>
<div class="pm-touch-layout">
    <nav class="pm-rail" aria-label="<?= esc(lang('Sales.register'), 'attr') ?>">
        <a class="pm-rail-logo" href="<?= site_url() ?>" title="OSPOS">OS</a>
        <div class="pm-rail-modules">
            <?php foreach ($allowed_modules ?? [] as $module): ?>
                <a href="<?= base_url($module->module_id) ?>" class="pm-rail-link<?= $module->module_id === 'sales' ? ' is-active' : '' ?>"
                    title="<?= esc(lang('Module.' . $module->module_id), 'attr') ?>" aria-label="<?= esc(lang('Module.' . $module->module_id), 'attr') ?>"<?= $module->module_id === 'sales' ? ' aria-current="page"' : '' ?>>
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><?= $railIcons[$module->module_id] ?? $railIcons['expenses_categories'] ?></svg>
                </a>
            <?php endforeach; ?>
        </div>
        <div class="pm-rail-foot">
            <a class="pm-rail-user modal-dlg" href="<?= site_url("home/changePassword/{$user_info->person_id}") ?>" data-btn-submit="<?= lang('Common.submit') ?>"
                title="<?= esc($employeeName, 'attr') ?>"><?= esc(mb_strtoupper(mb_substr((string) $user_info->first_name, 0, 1) . mb_substr((string) $user_info->last_name, 0, 1))) ?></a>
            <a class="pm-rail-link" href="<?= site_url('home/logout') ?>" title="<?= esc(lang('Login.logout') ?: 'Logout', 'attr') ?>" aria-label="<?= esc(lang('Login.logout') ?: 'Logout', 'attr') ?>">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 4h4v16h-4"></path><path d="M10 8l-4 4 4 4"></path><path d="M6 12h10"></path></svg>
            </a>
        </div>
    </nav>

    <main class="pm-main">
        <div class="pm-toolbar">
            <?= form_open('sales/add', ['id' => 'pm-add-form', 'class' => 'pm-search', 'autocomplete' => 'off']) ?>
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#5B6B7B" stroke-width="2" aria-hidden="true"><circle cx="11" cy="11" r="7"></circle><path d="M20 20l-4-4"></path></svg>
                <label class="pm-sr-only" for="item"><?= lang('Sales.find_or_scan_item_or_receipt') ?></label>
                <input id="item" name="item" type="text" placeholder="<?= esc(lang('Sales.pos_search_placeholder'), 'attr') ?>" autocomplete="off">
                <kbd class="pm-kbd">F1</kbd>
            <?= form_close() ?>

            <div class="dropdown">
                <button type="button" class="pm-btn" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false"><?= esc($modes[$mode] ?? $mode_label) ?> <span aria-hidden="true">▾</span></button>
                <ul class="dropdown-menu pm-menu">
                    <?php foreach ($modes as $modeKey => $modeName): ?>
                        <li class="<?= $modeKey === $mode ? 'active' : '' ?>"><a href="#" data-pm-mode="<?= esc($modeKey, 'attr') ?>"><?= esc($modeName) ?></a></li>
                    <?php endforeach; ?>
                </ul>
            </div>

            <?php if (count($stock_locations) > 1): ?>
                <div class="dropdown">
                    <button type="button" class="pm-btn" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false" title="<?= esc(lang('Sales.stock_location'), 'attr') ?>"><?= esc($locationName) ?> <span aria-hidden="true">▾</span></button>
                    <ul class="dropdown-menu pm-menu">
                        <?php foreach ($stock_locations as $locationId => $locationLabel): ?>
                            <li class="<?= (string) $locationId === (string) $stock_location ? 'active' : '' ?>"><a href="#" data-pm-location="<?= esc((string) $locationId, 'attr') ?>"><?= esc($locationLabel) ?></a></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <?php if ($config['dinner_table_enable']): ?>
                <div class="dropdown">
                    <button type="button" class="pm-btn" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false" title="<?= esc(lang('Sales.table'), 'attr') ?>"><?= esc(lang('Sales.table') . ': ' . $tableName) ?> <span aria-hidden="true">▾</span></button>
                    <ul class="dropdown-menu pm-menu">
                        <?php foreach ($empty_tables as $tableId => $tableLabel): ?>
                            <li class="<?= (string) $tableId === (string) $selected_table ? 'active' : '' ?>"><a href="#" data-pm-table="<?= esc((string) $tableId, 'attr') ?>"><?= esc($tableLabel) ?></a></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <button type="button" class="pm-btn modal-dlg" id="show_suspended_sales_button" data-href="<?= esc('sales/suspended', 'attr') ?>" title="<?= esc(lang('Sales.suspended_sales'), 'attr') ?>"><?= esc(lang('Sales.suspended_sales')) ?> · <?= (int) $suspended_count ?></button>
            <button type="button" class="pm-btn pm-btn-dark modal-dlg" id="new_item_button" data-btn-new="<?= lang('Common.new') ?>" data-btn-submit="<?= lang('Common.submit') ?>" data-href="items/view" title="<?= esc(lang('Sales.new_item'), 'attr') ?>">+ <?= esc(lang('Sales.new_item')) ?></button>
        </div>

        <div class="pm-chips" role="tablist" aria-label="<?= esc(lang('Sales.catalog'), 'attr') ?>"></div>
        <div class="pm-grid" aria-label="<?= esc(lang('Sales.catalog'), 'attr') ?>" aria-live="polite"></div>
    </main>

    <aside class="pm-sale" aria-label="<?= esc(lang('Sales.pos_current_sale'), 'attr') ?>">
        <div class="pm-sale-head">
            <div>
                <div class="pm-sale-title"><?= esc(lang('Sales.pos_current_sale')) ?></div>
                <div class="pm-sale-sub"><?= esc(implode(' · ', array_filter([$mode_label, $tableName, $locationName, $employeeName]))) ?></div>
            </div>
            <div class="dropdown">
                <button type="button" class="pm-icon-btn" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false" aria-label="<?= esc(lang('Sales.pos_sale_options'), 'attr') ?>">⋯</button>
                <ul class="dropdown-menu dropdown-menu-right pm-menu">
                    <?php if ($can_view_takings): ?>
                        <li><a href="<?= site_url('sales/manage') ?>" id="sales_takings_button"><?= esc(lang('Sales.takings')) ?></a></li>
                    <?php endif; ?>
                    <li><a href="customers/view" class="modal-dlg" data-btn-submit="<?= lang('Common.submit') ?>" data-href="customers/view" title="<?= esc(lang('Sales.new_customer'), 'attr') ?>"><?= esc(lang('Sales.new_customer')) ?></a></li>
                    <?php if ($hasCustomer): ?>
                        <li><a href="#" data-pm-action="remove-customer"><?= esc(lang('Common.remove') . ' ' . lang('Customers.customer')) ?></a></li>
                    <?php endif; ?>
                    <li><a href="#" data-pm-action="comment"><?= esc(lang('Common.comments')) ?></a></li>
                    <li><a href="sales/salesKeyboardHelp" class="modal-dlg" id="show_keyboard_help" data-href="<?= esc('sales/salesKeyboardHelp', 'attr') ?>" title="<?= esc(lang('Sales.key_title'), 'attr') ?>"><?= esc(lang('Sales.key_help')) ?></a></li>
                </ul>
            </div>
        </div>

        <div class="pm-customer">
            <?php if ($hasCustomer): ?>
                <div class="pm-avatar"><?= esc($customerInitials) ?></div>
                <div class="pm-customer-text">
                    <a class="pm-customer-name modal-dlg" href="<?= site_url("customers/view/{$customer_id}") ?>" data-btn-submit="<?= lang('Common.submit') ?>" title="<?= esc(lang('Customers.update'), 'attr') ?>"><?= esc($customer) ?></a>
                    <div class="pm-customer-meta"><?= esc(implode(' · ', array_filter([
                        ! empty($customer_rewards) ? $customer_rewards['package_name'] : '',
                        ! empty($customer_rewards) ? lang('Customers.available_points') . ' ' . $customer_rewards['points'] : '',
                        (float) $customer_discount > 0 ? lang('Sales.customer_discount') . ' ' . (((int) $customer_discount_type === FIXED) ? to_currency((string) $customer_discount) : to_decimals((string) $customer_discount) . '%') : '',
                    ]))) ?></div>
                </div>
                <button type="button" class="pm-btn-sm" data-pm-action="change-customer"><?= esc(lang('Sales.pos_change')) ?></button>
            <?php else: ?>
                <div class="pm-avatar pm-avatar-empty" aria-hidden="true">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="8" r="4"></circle><path d="M4 21c1-4 4-6 8-6s7 2 8 6"></path></svg>
                </div>
                <div class="pm-customer-text">
                    <div class="pm-customer-name"><?= esc(lang('Sales.pos_walk_in')) ?></div>
                    <div class="pm-customer-meta"><?= esc(lang('Sales.select_customer') . ' ' . $customer_required) ?></div>
                </div>
            <?php endif; ?>
            <?= form_open('sales/selectCustomer', ['id' => 'pm-customer-form', 'class' => 'pm-customer-search' . ($hasCustomer ? '' : ' is-open'), 'autocomplete' => 'off']) ?>
                <label class="pm-sr-only" for="customer"><?= esc(lang('Sales.select_customer')) ?></label>
                <input id="customer" name="customer_search" type="text" placeholder="<?= esc(lang('Sales.start_typing_customer_name'), 'attr') ?>">
                <input type="hidden" name="customer" value="">
            <?= form_close() ?>
        </div>

        <div class="pm-cart">
            <?php if ($cartCount === 0): ?>
                <div class="pm-empty"><?= esc(lang('Sales.no_items_in_cart')) ?></div>
            <?php else: ?>
                <table class="pm-cart-table">
                    <thead>
                        <tr>
                            <th scope="col" class="pm-col-item"><?= esc(lang('Sales.pos_item')) ?></th>
                            <th scope="col" class="pm-col-qty"><?= esc(lang('Sales.pos_qty')) ?></th>
                            <th scope="col" class="pm-col-total"><?= esc(lang('Sales.total')) ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($lines as $entry): ?>
                            <?php $item = $entry['item']; ?>
                            <tr class="pm-line" data-line="<?= esc((string) $entry['line'], 'attr') ?>" data-item="<?= esc(json_encode($entry['data'], JSON_THROW_ON_ERROR), 'attr') ?>">
                                <td>
                                    <button type="button" class="pm-line-name" data-pm-action="edit-line"><?= esc($item['name']) ?></button>
                                    <div class="pm-line-sub<?= $entry['discount'] !== '' ? ' is-discount' : '' ?>"><?php
                                        if ($entry['discount'] !== '') {
                                            echo esc(lang('Sales.pos_discount_off', [$entry['discount']]) . ' · ' . lang('Sales.pos_each', [to_currency($item['price'])]));
                                        } elseif ($item['is_serialized'] && $item['serialnumber'] !== '') {
                                            echo esc(lang('Sales.serial') . ' · ' . $item['serialnumber']);
                                        } else {
                                            echo esc(lang('Sales.pos_each', [to_currency($item['price'])]));
                                        }
                            ?></div>
                                </td>
                                <td class="pm-col-qty">
                                    <div class="pm-stepper">
                                        <button type="button" data-pm-action="qty-down" aria-label="−"<?= $item['is_serialized'] ? ' disabled' : '' ?>>−</button>
                                        <b><?= esc(to_quantity_decimals($item['quantity'])) ?></b>
                                        <button type="button" data-pm-action="qty-up" aria-label="+"<?= $item['is_serialized'] ? ' disabled' : '' ?>>+</button>
                                    </div>
                                </td>
                                <td class="pm-col-total"><?= to_currency($item['discounted_total']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>

        <div class="pm-totals">
            <div class="pm-total-row"><span><?= esc(lang('Sales.sub_total') . ' · ' . lang('Sales.pos_item_count', [$total_units])) ?></span><span><?= to_currency($subtotalBeforeBillDiscount) ?></span></div>
            <?php if ($hasBillDiscount): ?>
                <div class="pm-total-row"><span><?= esc(lang('Sales.bill_discount')) ?></span><span class="pm-positive">−<?= to_currency((string) $bill_discount_total) ?></span></div>
            <?php endif; ?>
            <?php foreach ($taxes as $tax): ?>
                <div class="pm-total-row"><span><?= esc((float) $tax['tax_rate'] . '% ' . $tax['tax_group']) ?></span><span><?= to_currency_tax($tax['sale_tax_amount']) ?></span></div>
            <?php endforeach; ?>
            <div class="pm-total-row pm-grand"><span><?= esc(lang('Sales.total')) ?></span><span><?= to_currency((string) $total) ?></span></div>
            <div class="pm-actions">
                <button type="button" class="pm-btn-md" data-pm-action="bill-discount"<?= $billDiscountAllowed ? '' : ' disabled' ?>><?= esc(lang('Sales.bill_discount')) ?></button>
                <button type="button" class="pm-btn-md" id="suspend_sale_button" data-pm-action="suspend"<?= $cartCount > 0 ? '' : ' disabled' ?>><?= esc(lang('Sales.suspend_sale')) ?></button>
                <button type="button" class="pm-btn-md pm-btn-danger" id="cancel_sale_button" data-pm-action="cancel"<?= $cartCount > 0 ? '' : ' disabled' ?>><?= esc(lang('Sales.cancel_sale')) ?></button>
            </div>
            <button type="button" class="pm-charge" data-pm-action="checkout"<?= $cartCount > 0 ? '' : ' disabled' ?>><?= esc(lang('Sales.pos_charge', [to_currency((string) $total)])) ?></button>
        </div>
    </aside>
</div>
