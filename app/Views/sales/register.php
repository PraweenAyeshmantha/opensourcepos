<?php
/**
 * @var string $controller_name
 * @var array $modes
 * @var array $mode
 * @var array $empty_tables
 * @var array $selected_table
 * @var array $stock_locations
 * @var array $stock_location
 * @var array $cart
 * @var bool $items_module_allowed
 * @var bool $change_price
 * @var int $customer_id
 * @var int $customer_discount_type
 * @var float $customer_discount
 * @var float $customer_total
 * @var string $customer_required
 * @var float|int $item_count
 * @var float|int $total_units
 * @var float $subtotal
 * @var array $taxes
 * @var float $total
 * @var float $payments_total
 * @var float $amount_due
 * @var bool $payments_cover_total
 * @var array $payment_options
 * @var array $selected_payment_type
 * @var bool $pos_mode
 * @var array $payments
 * @var string $mode_label
 * @var string $comment
 * @var bool $print_after_sale
 * @var bool $email_receipt
 * @var bool $price_work_orders
 * @var string $invoice_number
 * @var int $cash_mode
 * @var float $non_cash_total
 * @var float $cash_amount_due
 * @var array $config
 */

use App\Models\Employee;

?>

<?php if (empty($registerFragment)): ?>
<?= view('partial/header') ?>
<?php endif; ?>

<div id="sales-register">

<style>
/* Traditional register in the modern POS design system: docs/design-system/tokens.json values, scoped to this page. */
#sales-register {
    --pm-navy: #2c3e50;
    --pm-navy-hover: #1a2633;
    --pm-navy-raised: #3E5770;
    --pm-on-navy: #ffffff;
    --pm-accent: #0E7C66;
    --pm-accent-ink: #0E5C4C;
    --pm-danger: #B42318;
    --pm-danger-line: #F1C2C2;
    --pm-ink: #1E2B38;
    --pm-muted: #5B6B7B;
    --pm-line: #D5DCE3;
    --pm-line-card: #DCE2E8;
    --pm-line-soft: #E1E6EB;
    --pm-line-faint: #EEF1F4;
    --pm-surface: #ffffff;
    --pm-surface-sunken: #F3F6F9;
    --pm-surface-head: #F7F9FB;
    --pm-blue-tint: #E7EEF5;
    --pm-focus-ring: 0 0 0 3px rgba(44, 62, 80, .12);
    color: var(--pm-ink);
    font-family: Inter, system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
}

#sales-register #register_wrapper,
#sales-register #overall_sale {
    font-size: 14px;
    line-height: 1.4;
}

#sales-register #register_wrapper {
    padding-right: 12px;
}

#sales-register > .alert {
    border-radius: 10px;
}

/* Cards */
#sales-register .panel {
    background: var(--pm-surface);
    border: 1px solid var(--pm-line-card);
    border-radius: 14px;
    box-shadow: none;
}

#sales-register #mode_form,
#sales-register #add_item_form {
    margin-bottom: 12px;
}

#sales-register #mode_form .panel-body,
#sales-register #add_item_form .panel-body {
    padding: 12px 16px;
}

#sales-register #mode_form li,
#sales-register #add_item_form li {
    margin-top: 4px;
    margin-bottom: 4px;
}

#sales-register .control-label {
    color: var(--pm-muted);
    font-size: 13px;
    font-weight: 600;
}

#sales-register #overall_sale {
    margin-left: 0;
    padding: 16px 0;
    text-align: left;
}

#sales-register #overall_sale > .panel-body {
    padding: 0 16px;
}

#sales-register #select_customer {
    display: flex;
    flex-wrap: wrap;
    justify-content: center;
    column-gap: 8px;
    margin: 0 0 12px;
}

#sales-register #select_customer > .control-label,
#sales-register #select_customer > .form-control {
    flex: 0 0 100%;
}

#sales-register #select_customer > .control-label {
    text-align: left;
}

#sales-register #select_customer > .btn {
    margin: 8px 0 0;
}

/* Fields */
#sales-register .form-control {
    border: 1px solid var(--pm-line);
    border-radius: 10px;
    box-shadow: none;
    color: var(--pm-ink);
}

#sales-register .form-control::placeholder {
    color: var(--pm-muted);
}

#sales-register .form-control:focus {
    border-color: var(--pm-navy);
    box-shadow: var(--pm-focus-ring);
    outline: none;
}

#sales-register .form-control[disabled],
#sales-register .form-control[readonly] {
    background: var(--pm-surface-sunken);
}

#sales-register #item {
    height: 38px;
    font-size: 15px;
    border-radius: 12px;
}

#sales-register #add_item_form .control-label {
    padding-top: 10px;
}

/* An input and its toggle read as one joined control. */
#sales-register .input-group .form-control:first-child {
    border-top-right-radius: 0;
    border-bottom-right-radius: 0;
}

#sales-register .input-group-btn:last-child > .btn {
    border-radius: 0 10px 10px 0;
}

/* Buttons: white by default, navy for other actions, one green money action, Cancel outlined in red. */
#sales-register .btn {
    border-radius: 8px;
    font-weight: 600;
    box-shadow: none;
}

#sales-register .btn:focus-visible {
    outline: 2px solid var(--pm-navy);
    outline-offset: 2px;
}

#sales-register .btn-default {
    color: var(--pm-ink);
    background: var(--pm-surface);
    border-color: var(--pm-line);
}

#sales-register .btn-default:hover,
#sales-register .btn-default:focus,
#sales-register .btn-default:active,
#sales-register .open > .btn-default.dropdown-toggle {
    color: var(--pm-ink);
    background: var(--pm-surface-head);
    border-color: var(--pm-line);
}

#sales-register .btn-primary,
#sales-register .btn-info,
#sales-register #add_payment_button {
    color: var(--pm-on-navy);
    background: var(--pm-navy);
    border-color: var(--pm-navy);
}

#sales-register .btn-primary:hover,
#sales-register .btn-primary:focus,
#sales-register .btn-info:hover,
#sales-register .btn-info:focus,
#sales-register #add_payment_button:hover,
#sales-register #add_payment_button:focus {
    color: var(--pm-on-navy);
    background: var(--pm-navy-raised);
    border-color: var(--pm-navy-raised);
}

#sales-register #finish_sale_button,
#sales-register #finish_invoice_quote_button {
    color: var(--pm-on-navy);
    background: var(--pm-accent);
    border-color: var(--pm-accent);
}

#sales-register #finish_sale_button:hover,
#sales-register #finish_sale_button:focus,
#sales-register #finish_invoice_quote_button:hover,
#sales-register #finish_invoice_quote_button:focus {
    color: var(--pm-on-navy);
    background: var(--pm-accent-ink);
    border-color: var(--pm-accent-ink);
}

#sales-register .btn-danger {
    color: var(--pm-danger);
    background: var(--pm-surface);
    border-color: var(--pm-danger-line);
}

#sales-register .btn-danger:hover,
#sales-register .btn-danger:focus,
#sales-register .btn-danger:active {
    color: var(--pm-danger);
    background: var(--pm-surface);
    border-color: var(--pm-danger);
}

#sales-register #add_payment_button,
#sales-register #finish_sale_button {
    width: 100%;
    margin-top: 12px;
}

#sales-register #add_payment_button {
    min-height: 44px;
    padding: 11px 16px;
    font-size: 15px;
    border-radius: 12px;
}

#sales-register #finish_sale_button {
    min-height: 52px;
    padding: 14px 16px;
    font-size: 18px;
    font-weight: 700;
    line-height: 1.3;
    border-radius: 14px;
}

#sales-register #buttons_sale .btn {
    min-height: 44px;
    padding: 11px 16px;
    border-radius: 10px;
}

/* Discount toggles: a unit chip joined to its field, the same height, navy when on.
   bootstrap-toggle writes its size inline when it starts, so the size needs !important. */
#sales-register input.form-control.input-sm {
    height: 36px;
}

#sales-register .toggle.btn {
    width: 44px !important;
    height: 36px !important;
    padding: 0;
    border: 1px solid var(--pm-navy);
    background: var(--pm-navy);
}

#sales-register .toggle.btn.off {
    border-color: var(--pm-line);
    background: var(--pm-surface-sunken);
}

#sales-register .toggle .toggle-group > .btn {
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 0;
    border: 0;
    border-radius: 0;
    font-size: 13px;
    line-height: 1;
}

#sales-register .toggle .toggle-on {
    color: var(--pm-on-navy);
    background: var(--pm-navy);
}

#sales-register .toggle .toggle-off {
    color: var(--pm-ink);
    background: var(--pm-surface-sunken);
}

#sales-register .toggle .toggle-handle {
    display: none;
}

#sales-register .dropdown-menu {
    border: 1px solid var(--pm-line);
    border-radius: 10px;
}

#sales-register a:not(.btn) {
    color: var(--pm-navy);
}

#sales-register a:not(.btn):hover,
#sales-register a:not(.btn):focus {
    color: var(--pm-navy-hover);
}

/* Menu items must out-rank the link colour above, or the selected item turns navy on navy. */
#sales-register .dropdown-menu > li > a {
    color: var(--pm-ink);
    background: transparent;
}

#sales-register .dropdown-menu > li > a:hover,
#sales-register .dropdown-menu > li > a:focus {
    color: var(--pm-ink);
    background: var(--pm-blue-tint);
}

#sales-register .dropdown-menu > .active > a,
#sales-register .dropdown-menu > .active > a:hover,
#sales-register .dropdown-menu > .active > a:focus,
#sales-register .dropdown-menu > .selected > a,
#sales-register .dropdown-menu > .selected > a:hover,
#sales-register .dropdown-menu > .selected > a:focus {
    color: var(--pm-on-navy);
    background: var(--pm-navy);
}

#sales-register .dropdown-menu > .disabled > a,
#sales-register .dropdown-menu > .disabled > a:hover,
#sales-register .dropdown-menu > .disabled > a:focus {
    color: var(--pm-muted);
    background: transparent;
}

/* Line tables: the cart is a card; the payments list inside the sale panel shares the head and row styles. */
#sales-register #register {
    background: var(--pm-surface);
    border-collapse: separate;
    border-spacing: 0;
}

#sales-register #register th {
    background: var(--pm-surface-head);
    border-bottom: 1px solid var(--pm-line-soft);
    color: var(--pm-muted);
    font-size: 12px;
    font-weight: 500;
    padding: 10px 5px;
}

#sales-register #register td {
    border-bottom: 0;
}

#sales-register #register_wrapper > #register .form-control {
    font-size: 13px;
}

#sales-register #register_wrapper > #register {
    border: 1px solid var(--pm-line-card);
    border-radius: 14px;
}

#sales-register #register_wrapper > #register th:first-child {
    border-top-left-radius: 13px;
}

#sales-register #register_wrapper > #register th:last-child {
    border-top-right-radius: 13px;
}

#sales-register #register_wrapper > #register tbody > tr:first-child > td {
    padding-top: 11px;
}

#sales-register #register_wrapper > #register tbody > tr.register-item-row:first-child > td.register-row-text {
    padding-top: 17px;
}

#sales-register #register tr.register-item-details > td {
    color: var(--pm-muted);
    font-size: 13px;
}

#sales-register #register tr.register-item-spacer > td {
    border-bottom: 1px solid var(--pm-line-faint);
}

#sales-register #register tr.register-item-spacer:last-child > td {
    border-bottom: 0;
}

#sales-register #register tr.register-item-spacer + tr.register-item-row > td {
    padding-top: 11px;
}

#sales-register #register tr.register-item-spacer + tr.register-item-row > td.register-row-text {
    padding-top: 17px;
}

#sales-register #payment_details #register td {
    border-bottom: 1px solid var(--pm-line-faint);
    padding: 8px 5px;
}

#sales-register #register a:not(.btn) {
    color: var(--pm-muted);
}

#sales-register #register a[href*="/delete"]:hover,
#sales-register #register a[href*="/delete"]:focus {
    color: var(--pm-danger);
}

#sales-register #register a.update-cart-item:hover,
#sales-register #register a.update-cart-item:focus {
    color: var(--pm-navy);
}

#sales-register #cart_contents .alert-info {
    margin: 8px;
    color: var(--pm-muted);
    background: var(--pm-surface-sunken);
    border: 0;
    border-radius: 10px;
}

/* Totals: labels stay small, amounts are the loudest thing in the panel. */
#sales-register #sale_totals,
#sales-register #payment_totals,
#sales-register #payment_details {
    border-color: var(--pm-line-soft);
}

#sales-register #sale_totals th,
#sales-register #payment_totals th {
    padding: 6px 0;
    font-weight: 600;
    font-variant-numeric: tabular-nums;
}

#sales-register #sale_total,
#sales-register #sale_amount_due {
    color: var(--pm-ink);
    font-weight: 700;
    line-height: 1.1;
}

#sales-register #sale_total {
    font-size: 30px;
}

#sales-register #sale_amount_due {
    font-size: 24px;
}

#sales-register #payment_details {
    padding: 12px 0;
}

#sales-register .modal-content {
    border: 1px solid var(--pm-line-card);
    border-radius: 14px;
    box-shadow: none;
}

    .sales-item-suggestions { max-height: min(50vh, 320px); overflow-y: auto; overflow-x: hidden; }
    #register tr.register-item-row > td { vertical-align: top; }
    #register tr.register-item-row > td.register-row-text { padding-top: 9px; }
    #register tr.register-item-spacer > td { padding: 0; height: 12px; }
    #register .register-item-description { max-width: 0; overflow-wrap: anywhere; }
    #register .register-item-details > td { vertical-align: top; }
    #add_payment_form > table.sales_table_100 td:first-child, #bill_discount_form table td:first-child { width: 60%; }
    #add_payment_form > table.sales_table_100 td:nth-child(2), #bill_discount_form table td:nth-child(2) { width: 40%; }
    #bill_discount_form { margin-top: 6px; }
    #bill_discount_form .input-group { display: table; width: 100%; }
    #bill_discount_form .toggle.btn, #bill_discount_form .toggle-group > .btn { margin: 0; }
    #item-selection .item-selection-filters { display: flex; gap: 8px; margin-bottom: 12px; }
    #item-selection #item-selection-search { flex: 1 1 auto; }
    #item-selection #item-selection-category { flex: 0 0 220px; width: 220px; }
    #item-selection-rows tr { cursor: pointer; }
</style>

<?php
if (isset($error)) {
    echo '<div class="alert alert-dismissible alert-danger">' . esc($error) . '</div>';
}

if (!empty($warning)) {
    echo '<div class="alert alert-dismissible alert-warning">' . esc($warning) . '</div>';
}

if (isset($success)) {
    echo '<div class="alert alert-dismissible alert-success">' . esc($success) . '</div>';
}

if (isset($approval)) {
    echo view('sales/approval_dialog', ['approval' => $approval, 'sale_uuid' => $sale_uuid]);
}

helper('url');
?>

<?php if ($controller_name === 'sales'): ?>
<div id="item-selection" class="modal fade" tabindex="-1" role="dialog" aria-modal="true" aria-labelledby="item-selection-title">
    <div class="modal-dialog modal-lg" role="document"><div class="modal-content">
        <div class="modal-header"><h4 id="item-selection-title" class="modal-title"><?= lang('Sales.item_name') ?></h4></div>
        <div class="modal-body">
            <div class="item-selection-filters">
                <input type="search" id="item-selection-search" class="form-control" placeholder="<?= esc(lang('Common.search'), 'attr') ?>" aria-label="<?= esc(lang('Common.search'), 'attr') ?>" aria-controls="item-selection-rows" autocomplete="off">
                <select id="item-selection-category" class="form-control" aria-label="<?= esc(lang('Items.category'), 'attr') ?>" aria-controls="item-selection-rows"><option value=""><?= esc(lang('Sales.catalog_all')) ?></option></select>
            </div>
            <div style="max-height: 50vh; overflow: auto"><table class="table table-hover"><thead><tr><th><?= lang('Sales.item_name') ?></th><th><?= lang('Items.item_number') ?></th><th><?= lang('Items.category') ?></th><th><?= lang('Sales.price') ?></th><th><?= lang('Sales.stock') ?></th></tr></thead><tbody id="item-selection-rows" role="listbox" aria-labelledby="item-selection-title"></tbody></table></div>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-default" data-dismiss="modal"><?= lang('Sales.cancel_sale') ?></button><button type="button" class="btn btn-primary" id="item-selection-confirm"><?= lang('Common.submit') ?></button></div>
    </div></div>
</div>
<?php endif; ?>
<?php if ($controller_name === 'sales' && !empty($config['sale_item_editor'])): ?>
<div id="sale-item-editor" class="modal fade" tabindex="-1" role="dialog" aria-modal="true" aria-labelledby="sale-item-editor-title">
    <div class="modal-dialog" role="document"><div class="modal-content">
        <div class="modal-header"><h4 class="modal-title" id="sale-item-editor-title"><?= lang('Config.sale_item_editor') ?></h4></div>
        <div class="modal-body">
            <div class="form-group"><label for="editor-name"><?= lang('Sales.item_name') ?></label><input id="editor-name" class="form-control" maxlength="255" required></div>
            <div class="form-group"><label for="editor-price"><?= lang('Sales.price') ?></label><input id="editor-price" class="form-control" required <?= ($items_module_allowed && $change_price) ? '' : 'readonly' ?>></div>
            <div class="form-group"><label for="editor-quantity"><?= lang('Sales.quantity') ?></label><input id="editor-quantity" class="form-control" required></div>
            <div class="form-group"><label for="editor-discount"><?= lang('Sales.discount') ?></label><input id="editor-discount" class="form-control" required></div>
            <div class="form-group"><label for="editor-discount-type"><?= lang('Sales.discount') ?></label><select id="editor-discount-type" class="form-control"><option value="0">%</option><option value="1"><?= esc($config['currency_symbol']) ?></option></select></div>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-default" data-dismiss="modal"><?= lang('Sales.cancel_sale') ?></button><button type="button" class="btn btn-primary" id="editor-confirm"><?= lang('Common.submit') ?></button></div>
    </div></div>
</div>
<?php endif; ?>
<div id="register_wrapper">

    <!-- Top register controls -->
    <?= form_open("$controller_name/changeMode", ['id' => 'mode_form', 'class' => 'form-horizontal panel panel-default']) ?>
        <div class="panel-body form-group">
            <ul>
                <li class="pull-left first_li">
                    <label class="control-label"><?= lang(ucfirst($controller_name) . '.mode') ?></label>
                </li>
                <li class="pull-left">
                    <?= form_dropdown('mode', $modes, $mode, ['onchange' => "$('#mode_form').submit();", 'class' => 'selectpicker show-menu-arrow', 'data-style' => 'btn-default btn-sm', 'data-width' => 'fit']) ?>
                </li>
                <?php if ($config['dinner_table_enable']) { ?>
                    <li class="pull-left first_li">
                        <label class="control-label"><?= lang(ucfirst($controller_name) . '.table') ?></label>
                    </li>
                    <li class="pull-left">
                        <?= form_dropdown('dinner_table', esc($empty_tables), $selected_table, ['onchange' => "$('#mode_form').submit();", 'class' => 'selectpicker show-menu-arrow', 'data-style' => 'btn-default btn-sm', 'data-width' => 'fit']) ?>
                    </li>
                <?php } ?>
                <?php if (count($stock_locations) > 1) { ?>
                    <li class="pull-left">
                        <label class="control-label"><?= lang(ucfirst($controller_name) . '.stock_location') ?></label>
                    </li>
                    <li class="pull-left">
                        <?= form_dropdown('stock_location', esc($stock_locations), $stock_location, ['onchange' => "$('#mode_form').submit();", 'class' => 'selectpicker show-menu-arrow', 'data-style' => 'btn-default btn-sm', 'data-width' => 'fit']) ?>
                    </li>
                <?php } ?>

                <li class="pull-right">
                    <button class="btn btn-default btn-sm modal-dlg" id="show_suspended_sales_button" data-href="<?= esc("$controller_name/suspended") ?>"
                        title="<?= lang(ucfirst($controller_name) . '.suspended_sales') ?>">
                        <span class="glyphicon glyphicon-align-justify">&nbsp;</span><?= lang(ucfirst($controller_name) . '.suspended_sales') ?>
                    </button>
                </li>

                <?php
                $employee = model(Employee::class);
                if ($employee->has_grant('reports_sales', session('person_id'))) {
                ?>
                    <li class="pull-right">
                        <?= anchor(
                            "$controller_name/manage",
                            '<span class="glyphicon glyphicon-list-alt">&nbsp;</span>' . lang(ucfirst($controller_name) . '.takings'),
                            array('class' => 'btn btn-primary btn-sm', 'id' => 'sales_takings_button', 'title' => lang(ucfirst($controller_name) . '.takings'))
                        ) ?>
                    </li>
                <?php } ?>
            </ul>
        </div>
    <?= form_close() ?>

    <?php $tabindex = 0; ?>

    <?= form_open("$controller_name/add", ['id' => 'add_item_form', 'class' => 'form-horizontal panel panel-default']) ?>
        <div class="panel-body form-group">
            <ul>
                <li class="pull-left first_li">
                    <label for="item" class="control-label"><?= lang(ucfirst($controller_name) . '.find_or_scan_item_or_receipt') ?></label>
                </li>
                <li class="pull-left">
                    <?= form_input(['name' => 'item', 'id' => 'item', 'class' => 'form-control input-sm', 'size' => '50', 'placeholder' => lang(ucfirst($controller_name) . '.start_typing_item_name'), 'tabindex' => ++$tabindex]) ?>
                    <span class="ui-helper-hidden-accessible" role="status"></span>
                </li>
                <li class="pull-right">
                    <button id="new_item_button" class="btn btn-info btn-sm pull-right modal-dlg" data-btn-new="<?= lang('Common.new') ?>" data-btn-submit="<?= lang('Common.submit') ?>" data-href="<?= "items/view" ?>" title="<?= lang(ucfirst($controller_name) . ".new_item") ?>">
                        <span class="glyphicon glyphicon-tag">&nbsp;</span><?= lang(ucfirst($controller_name) . ".new_item") ?>
                    </button>
                </li>
            </ul>
        </div>
    <?= form_close() ?>


    <!-- Sale Items List -->

    <?php foreach ($cart as $line => $item): ?>
        <?= form_open("$controller_name/editItem/$line", ['class' => 'form-horizontal', 'id' => "cart_$line"]) ?>
        <?= form_close() ?>
    <?php endforeach; ?>

    <table class="sales_table_100" id="register">
        <thead>
            <tr>
                <th style="width: 5%;"><?= lang('Common.delete') ?></th>
                <th style="width: 15%;"><?= lang(ucfirst($controller_name) . '.item_number') ?></th>
                <th style="width: 30%;"><?= lang(ucfirst($controller_name) . '.item_name') ?></th>
                <th style="width: 10%;"><?= lang(ucfirst($controller_name) . '.price') ?></th>
                <th style="width: 10%;"><?= lang(ucfirst($controller_name) . '.quantity') ?></th>
                <th style="width: 15%;"><?= lang(ucfirst($controller_name) . '.discount') ?></th>
                <th style="width: 10%;"><?= lang(ucfirst($controller_name) . '.total') ?></th>
                <th style="width: 5%;"><?= lang(ucfirst($controller_name) . '.update') ?></th>
            </tr>
        </thead>

        <tbody id="cart_contents">
            <?php if (count($cart) == 0) { ?>
                <tr>
                    <td colspan="8">
                        <div class="alert alert-dismissible alert-info"><?= lang(ucfirst($controller_name) . '.no_items_in_cart') ?></div>
                    </td>
                </tr>
            <?php
            } else {
                foreach (array_reverse($cart, true) as $line => $item) {
                    $formId = "cart_$line";
            ?>
                        <tr class="register-item-row">
                            <td class="register-row-text">
                                <?php
                                echo anchor("$controller_name/deleteItem/$line", '<span class="glyphicon glyphicon-trash"></span>');
                                echo form_input(['type' => 'hidden', 'name' => 'location', 'value' => (string) $item['item_location'], 'form' => $formId]);
                                echo form_input(['form' => $formId, 'type' => 'hidden', 'name' => 'item_id', 'value' => $item['item_id']]);
                                if ($item['item_type'] == ITEM_TEMP || !$config['receipt_show_description']) {
                                    echo form_input(['type' => 'hidden', 'name' => 'description', 'value' => (string) $item['description'], 'form' => $formId]);
                                }
                                if ($item['item_type'] == ITEM_TEMP || !$item['is_serialized']) {
                                    echo form_input(['type' => 'hidden', 'name' => 'serialnumber', 'value' => '', 'form' => $formId]);
                                }
                                ?>
                            </td>
                            <?php if ($item['item_type'] == ITEM_TEMP) { ?>
                                <td><?= form_input(['form' => $formId, 'name' => 'item_number', 'id' => 'item_number', 'class' => 'form-control input-sm', 'value' => $item['item_number'], 'tabindex' => ++$tabindex]) ?></td>
                                <td style="text-align: center;">
                                    <?= form_input(['form' => $formId, 'name' => 'name', 'id' => 'name', 'class' => 'form-control input-sm', 'value' => $item['name'], 'tabindex' => ++$tabindex]) ?>
                                </td>
                            <?php } else { ?>
                                <td class="register-row-text"><?= esc($item['item_number']) ?></td>
                                <td style="text-align: center;">
                                    <?= form_input(['form' => $formId, 'name' => 'name', 'class' => 'form-control input-sm', 'value' => $item['name'], 'maxlength' => 255, 'tabindex' => ++$tabindex]) ?>
                                    <?= esc(implode(' ', [$item['attribute_values'], $item['attribute_dtvalues']])) ?>
                                </td>
                            <?php } ?>

                            <td<?= ($items_module_allowed && $change_price) ? '' : ' class="register-row-text"' ?>>
                                <?php
                                if ($items_module_allowed && $change_price) {
                                    echo form_input(['form' => $formId, 'name' => 'price', 'class' => 'form-control input-sm', 'value' => to_currency_no_money($item['price']), 'tabindex' => ++$tabindex, 'onClick' => 'this.select();']);
                                } else {
                                    echo to_currency($item['price']);
                                    echo form_input(['type' => 'hidden', 'name' => 'price', 'value' => to_currency_no_money($item['price']), 'form' => $formId]);
                                }
                                ?>
                            </td>

                            <td<?= $item['is_serialized'] ? ' class="register-row-text"' : '' ?>>
                                <?php
                                if ($item['is_serialized']) {
                                    echo to_quantity_decimals($item['quantity']);
                                    echo form_input(['type' => 'hidden', 'name' => 'quantity', 'value' => $item['quantity'], 'form' => $formId]);
                                } else {
                                    echo form_input(['form' => $formId, 'name' => 'quantity', 'class' => 'form-control input-sm', 'value' => to_quantity_decimals($item['quantity']), 'tabindex' => ++$tabindex, 'onClick' => 'this.select();']);
                                }
                                ?>
                            </td>

                            <td>
                                <div class="input-group">
                                    <?= form_input(['form' => $formId, 'name' => 'discount', 'class' => 'form-control input-sm', 'value' => $item['discount_type'] ? to_currency_no_money($item['discount']) : to_decimals($item['discount']), 'tabindex' => ++$tabindex, 'onClick' => 'this.select();']) ?>
                                    <span class="input-group-btn">
                                        <?= form_checkbox(['form' => $formId, 'id' => "discount_toggle_$line", 'name' => 'discount_toggle', 'value' => 1, 'data-toggle' => 'toggle', 'data-size' => 'small', 'data-onstyle' => 'success', 'data-on' => '<b>%</b>', 'data-off' => '<b>' . esc($config['currency_symbol']) . '</b>', 'data-line' => $line, 'checked' => (int) $item['discount_type'] === PERCENT]) ?>
                                    </span>
                                </div>
                            </td>

                            <td<?= $item['item_type'] == ITEM_AMOUNT_ENTRY ? '' : ' class="register-row-text"' ?>>
                                <?php
                                if ($item['item_type'] == ITEM_AMOUNT_ENTRY) {    // TODO: === ?
                                    echo form_input(['form' => $formId, 'name' => 'discounted_total', 'class' => 'form-control input-sm', 'value' => to_currency_no_money($item['discounted_total']), 'tabindex' => ++$tabindex, 'onClick' => 'this.select();']);
                                } else {
                                    echo to_currency($item['discounted_total']);
                                }
                                ?>
                            </td>

                            <td class="register-row-text">
                                <a href="#" class="update-cart-item" data-line="<?= esc($line) ?>" title="<?= lang(ucfirst($controller_name) . '.update') ?>">
                                    <span class="glyphicon glyphicon-refresh"></span>
                                </a>
                            </td>
                        </tr>
                        <?php if ($config['receipt_show_description'] || $item['is_serialized'] || ($item['item_type'] != ITEM_TEMP && $item['stock_type'] == '0')): ?>
                            <tr class="register-item-details">
                                <td></td>
                                <td></td>
                                <td colspan="2" class="register-item-description" style="text-align: left;">
                                    <?php if ($config['receipt_show_description']): ?>
                                        <?php if ($item['item_type'] == ITEM_TEMP): ?>
                                            <?= form_input(['type' => 'hidden', 'name' => 'item_id', 'value' => (string) $item['item_id'], 'form' => $formId]) ?>
                                            <?= form_input(['form' => $formId, 'name' => 'item_description', 'id' => 'item_description', 'class' => 'form-control input-sm', 'value' => $item['description'], 'tabindex' => ++$tabindex]) ?>
                                        <?php elseif ($item['allow_alt_description']): ?>
                                            <?= lang(ucfirst($controller_name) . '.description_abbrv') ?>
                                            <?= form_input(['form' => $formId, 'name' => 'description', 'class' => 'form-control input-sm', 'value' => $item['description'], 'onClick' => 'this.select();'] + ($controller_name === 'sales' ? ['tabindex' => ++$tabindex] : [])) ?>
                                        <?php else: ?>
                                            <?= $item['description'] !== '' ? esc($item['description']) : lang(ucfirst($controller_name) . '.no_description') ?>
                                            <?= form_input(['type' => 'hidden', 'name' => 'description', 'value' => (string) $item['description'], 'form' => $formId]) ?>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </td>
                                <td style="text-align: center;">
                                    <?php if ($item['item_type'] != ITEM_TEMP && $item['stock_type'] == '0'): ?>
                                        [<?= to_quantity_decimals($item['in_stock']) ?> in <?= esc($item['stock_name']) ?>]
                                    <?php endif; ?>
                                </td>
                                <td colspan="3" style="text-align: left;">
                                    <?php if ($item['is_serialized']): ?>
                                        <?= lang(ucfirst($controller_name) . '.serial') ?>
                                        <?= form_input(['form' => $formId, 'name' => 'serialnumber', 'class' => 'form-control input-sm', 'value' => $item['serialnumber'], 'onClick' => 'this.select();'] + ($controller_name === 'sales' ? ['tabindex' => ++$tabindex] : [])) ?>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endif; ?>
                        <tr class="register-item-spacer" aria-hidden="true"><td colspan="8"></td></tr>
            <?php
                }
            }
            ?>
        </tbody>
    </table>
</div>

<!-- Overall Sale -->

<div id="overall_sale" class="panel panel-default">
    <div class="panel-body">
        <?= form_open("$controller_name/selectCustomer", ['id' => 'select_customer_form', 'class' => 'form-horizontal']) ?>
            <?php if (isset($customer)) { ?>
                <table class="sales_table_100">
                    <tr>
                        <th style="width: 55%;"><?= lang(ucfirst($controller_name) . '.customer') ?></th>
                        <th style="width: 45%; text-align: right;"><?= anchor("customers/view/$customer_id", esc($customer), ['class' => 'modal-dlg', 'data-btn-submit' => lang('Common.submit'), 'title' => lang('Customers.update')]) ?></th>
                    </tr>
                    <?php if (!empty($customer_email)) { ?>
                        <tr>
                            <th style="width: 55%;"><?= lang(ucfirst($controller_name) . '.customer_email') ?></th>
                            <th style="width: 45%; text-align: right;"><?= esc($customer_email) ?></th>
                        </tr>
                    <?php } ?>
                    <?php if (!empty($customer_address)) { ?>
                        <tr>
                            <th style="width: 55%;"><?= lang(ucfirst($controller_name) . '.customer_address') ?></th>
                            <th style="width: 45%; text-align: right;"><?= esc($customer_address) ?></th>
                        </tr>
                    <?php } ?>
                    <?php if (!empty($customer_location)) { ?>
                        <tr>
                            <th style="width: 55%;"><?= lang(ucfirst($controller_name) . '.customer_location') ?></th>
                            <th style="width: 45%; text-align: right;"><?= esc($customer_location) ?></th>
                        </tr>
                    <?php } ?>
                    <tr>
                        <th style="width: 55%;"><?= lang(ucfirst($controller_name) . '.customer_discount') ?></th>
                        <th style="width: 45%; text-align: right;"><?= ($customer_discount_type == FIXED) ? to_currency($customer_discount) : $customer_discount . '%' ?></th>
                    </tr>
                    <?php if ($config['customer_reward_enable']): ?>
                        <?php if (!empty($customer_rewards)) { ?>
                            <tr>
                                <th style="width: 55%;"><?= lang(ucfirst($controller_name) . '.rewards_package') ?></th>
                                <th style="width: 45%; text-align: right;"><?= esc($customer_rewards['package_name']) ?></th>
                            </tr>
                            <tr>
                                <th style="width: 55%;"><?= lang('Customers.available_points') ?></th>
                                <th style="width: 45%; text-align: right;"><?= esc($customer_rewards['points']) ?></th>
                            </tr>
                        <?php } ?>
                    <?php endif; ?>
                    <tr>
                        <th style="width: 55%;"><?= lang(ucfirst($controller_name) . '.customer_total') ?></th>
                        <th style="width: 45%; text-align: right;"><?= to_currency($customer_total) ?></th>
                    </tr>
                    <?php if (!empty($mailchimp_info)) { ?>
                        <tr>
                            <th style="width: 55%;"><?= lang(ucfirst($controller_name) . '.customer_mailchimp_status') ?></th>
                            <th style="width: 45%; text-align: right;"><?= esc($mailchimp_info['status']) ?></th>
                        </tr>
                    <?php } ?>
                </table>

                <?= anchor(
                    "$controller_name/removeCustomer",
                    '<span class="glyphicon glyphicon-remove">&nbsp;</span>' . lang('Common.remove') . ' ' . lang('Customers.customer'),
                    ['class' => 'btn btn-danger btn-sm', 'id' => 'remove_customer_button', 'title' => lang('Common.remove') . ' ' . lang('Customers.customer')]
                )
                ?>
            <?php } else { ?>
                <div class="form-group" id="select_customer">
                    <label id="customer_label" for="customer" class="control-label" style="margin-bottom: 1em; margin-top: -1em;">
                        <?= lang(ucfirst($controller_name) . '.select_customer') . esc(" $customer_required") ?>
                    </label>
                    <?= form_input(['name' => 'customer', 'id' => 'customer', 'class' => 'form-control input-sm', 'value' => lang(ucfirst($controller_name) . '.start_typing_customer_name')]) ?>

                    <button class="btn btn-info btn-sm modal-dlg" data-btn-submit="<?= lang('Common.submit') ?>" data-href="<?= "customers/view" ?>" title="<?= lang(ucfirst($controller_name) . ".new_customer") ?>">
                        <span class="glyphicon glyphicon-user">&nbsp;</span><?= lang(ucfirst($controller_name) . ".new_customer") ?>
                    </button>
                    <button class="btn btn-default btn-sm modal-dlg" id="show_keyboard_help" data-href="<?= esc("$controller_name/salesKeyboardHelp") ?>" title="<?= lang(ucfirst($controller_name) . '.key_title') ?>">
                        <span class="glyphicon glyphicon-share-alt">&nbsp;</span><?= lang(ucfirst($controller_name) . '.key_help') ?>
                    </button>
                </div>
            <?php } ?>
        <?= form_close() ?>

        <?php
        $billDiscountFormatter = new NumberFormatter($config['number_locale'], NumberFormatter::DECIMAL);
        $billDiscountFormatter->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, 4);
        $billDiscountFormatter->setAttribute(NumberFormatter::GROUPING_USED, 0);
        $billDiscountInput = $billDiscountFormatter->format((float) ($bill_discount_settings['value'] ?? 0));
        ?>
        <?php ob_start(); ?>
        <?php $billDiscountReapply = $bill_discount_reapply ?? []; ?>
        <?php if (count($cart) > 0 && ($bill_discount_block ?? null) !== null): ?>
            <p class="help-block" id="bill_discount_block"><?= esc($bill_discount_block) ?></p>
        <?php elseif ($billDiscountReapply !== []): ?>
            <?= form_open("$controller_name/applyBillDiscount", ['id' => 'bill_discount_reapply_form']) ?>
                <?= form_input(['type' => 'hidden', 'name' => 'bill_discount_value', 'value' => $billDiscountFormatter->format((float) $billDiscountReapply['value'])]) ?>
                <?= form_input(['type' => 'hidden', 'name' => 'bill_discount_type', 'value' => $billDiscountReapply['type']]) ?>
                <button type="submit" class="btn btn-sm btn-default" id="bill_discount_reapply"><?= esc(lang('Sales.bill_discount_reapply', [$billDiscountReapply['type'] === 'percent' ? $billDiscountFormatter->format((float) $billDiscountReapply['value']) . '%' : to_currency((string) $billDiscountReapply['value'])])) ?></button>
            <?= form_close() ?>
        <?php endif; ?>
        <?php if (count($cart) > 0 && ($bill_discount_block ?? null) === null): ?>
            <?= form_open("$controller_name/applyBillDiscount", ['class' => 'form-inline', 'id' => 'bill_discount_form']) ?>
                <table class="sales_table_100"><tr>
                <td><label for="bill_discount_value"><?= lang('Sales.bill_discount') ?></label></td>
                <td><div class="input-group">
                    <?= form_input(['name' => 'bill_discount_value', 'id' => 'bill_discount_value', 'class' => 'form-control input-sm', 'value' => $billDiscountInput, 'size' => 8, 'onClick' => 'this.select();']) ?>
                    <span class="input-group-btn">
                        <?= form_checkbox(['id' => 'bill_discount_toggle', 'name' => 'bill_discount_toggle', 'value' => 1, 'data-toggle' => 'toggle', 'data-size' => 'small', 'data-onstyle' => 'success', 'data-on' => '<b>' . esc($config['currency_symbol']) . '</b>', 'data-off' => '<b>%</b>', 'checked' => ($bill_discount_settings['type'] ?? 'fixed') === 'fixed', 'aria-label' => lang('Sales.bill_discount')]) ?>
                    </span>
                </div></td>
                </tr></table>
                <?= form_input(['type' => 'hidden', 'name' => 'bill_discount_type', 'id' => 'bill_discount_type', 'value' => $bill_discount_settings['type'] ?? 'fixed']) ?>
            <?= form_close() ?>
        <?php endif; ?>

        <?php $billDiscountControl = ob_get_clean(); ?>

        <table class="sales_table_100" id="sale_totals">
            <tr>
                <th style="width: 55%;"><?= lang(ucfirst($controller_name) . '.quantity_of_items', [$item_count]) ?></th>
                <th style="width: 45%; text-align: right;"><?= $total_units ?></th>
            </tr>
            <tr>
                <th style="width: 55%;"><?= lang(ucfirst($controller_name) . '.sub_total') ?></th>
                <th style="width: 45%; text-align: right;"><?= to_currency(bcadd((string) $subtotal, (string) $bill_discount_total)) ?></th>
            </tr>
            <?php if (bccomp((string) $bill_discount_total, '0', totals_decimals()) !== 0): ?>
                <tr>
                    <th><?= lang('Sales.bill_discount') ?></th>
                    <th style="text-align: right;"><?= to_currency(bcsub('0', (string) $bill_discount_total)) ?></th>
                </tr>
            <?php endif; ?>
            <?php foreach ($taxes as $tax_group_index => $tax) { ?>
                <tr>
                    <th style="width: 55%;"><?= (float)$tax['tax_rate'] . '% ' . esc($tax['tax_group']) ?></th>
                    <th style="width: 45%; text-align: right;"><?= to_currency_tax($tax['sale_tax_amount']) ?></th>
                </tr>
            <?php } ?>
            <tr>
                <th style="width: 55%; font-size: 150%"><?= lang(ucfirst($controller_name) . '.total') ?></th>
                <th style="width: 45%; font-size: 150%; text-align: right;"><span id="sale_total"><?= to_currency($total) ?></span></th>
            </tr>
        </table>

        <?php if (count($cart) > 0) { // Only show this part if there are Items already in the register ?>
            <table class="sales_table_100" id="payment_totals">
                <tr>
                    <th style="width: 55%;"><?= lang(ucfirst($controller_name) . '.payments_total') ?></th>
                    <th style="width: 45%; text-align: right;"><?= to_currency($payments_total) ?></th>
                </tr>
                <tr>
                    <th style="width: 55%; font-size: 120%"><?= lang(ucfirst($controller_name) . '.amount_due') ?></th>
                    <th style="width: 45%; font-size: 120%; text-align: right;"><span id="sale_amount_due"><?= to_currency($amount_due) ?></span></th>
                </tr>
            </table>

            <div id="payment_details">
                <?php if ($payments_cover_total) { // Show Complete sale button instead of Add Payment if there is no amount due left ?>
                    <?= form_open("$controller_name/addPayment", ['id' => 'add_payment_form', 'class' => 'form-horizontal']) ?>
                        <input type="hidden" name="complete_after_payment" value="0">
                        <table class="sales_table_100">
                            <tr>
                                <td><?= lang(ucfirst($controller_name) . '.payment') ?></td>
                                <td>
                                    <?= form_dropdown('payment_type', $payment_options, $selected_payment_type, ['id' => 'payment_types', 'class' => 'selectpicker show-menu-arrow', 'data-style' => 'btn-default btn-sm', 'data-width' => '100%', 'disabled' => 'disabled']) ?>
                                </td>
                            </tr>
                            <tr>
                                <td><span id="amount_tendered_label"><?= lang(ucfirst($controller_name) . '.amount_tendered') ?></span></td>
                                <td>
                                    <?= form_input([
                                        'name' => 'amount_tendered',
                                        'id' => 'amount_tendered',
                                        'class' => 'form-control input-sm disabled',
                                        'disabled' => 'disabled',
                                        'value' => '0',
                                        'size' => '5',
                                        'tabindex' => ++$tabindex,
                                        'onClick' => 'this.select();'
                                    ]) ?>
                                </td>
                            </tr>
                            <tr class="reference-code-input reference-code-input-hidden">
                                <td style="padding-top: 8px;"><span id='reference_code_label'><?= lang('Sales.reference_code') ?></span></td>
                                <td style="padding-top: 8px;">
                                    <?php echo form_input(array(
                                        'name'	=> 'reference_code',
                                        'id'	=> 'reference_code',
                                        'class'	=> 'form-control input-sm non-giftcard-input',
                                        'disabled' => true,
                                        'value'	=> '',
                                        'size' => 5,
                                        'tabindex'	=> ++$tabindex,
                                        'onClick'	=> 'this.select();'));
                                    ?>
                                </td>
                            </tr>
                        </table>
                    <?= form_close() ?>
                    <?= $billDiscountControl ?>

                    <?php
                    // Only show this part if in sale or return mode
                    if ($pos_mode) {
                        $due_payment = false;

                        if (count($payments) > 0) {
                            foreach ($payments as $payment_id => $payment) {
                                if ($payment['payment_type'] == lang(ucfirst($controller_name) . '.due')) {
                                    $due_payment = true;
                                }
                            }
                        }

                        if (!$due_payment || ($due_payment && isset($customer))) {    // TODO: $due_payment is not needed because the first clause insures that it will always be true if it gets to this point.  Can be shortened to if (!$due_payment || isset($customer))
                    ?>
                            <div class="btn btn-sm btn-success pull-right" id="finish_sale_button" tabindex="<?= ++$tabindex ?>">
                                <span class="glyphicon glyphicon-ok">&nbsp;</span><?= lang(ucfirst($controller_name) . '.complete_sale') ?>
                            </div>
                    <?php
                        }
                    }
                    ?>
                <?php } else { ?>
                    <?= form_open("$controller_name/addPayment", ['id' => 'add_payment_form', 'class' => 'form-horizontal']) ?>
                        <input type="hidden" name="complete_after_payment" value="0">
                        <table class="sales_table_100">
                            <tr>
                                <td><?= lang(ucfirst($controller_name) . '.payment') ?></td>
                                <td>
                                    <?= form_dropdown('payment_type', $payment_options,  $selected_payment_type, ['id' => 'payment_types', 'class' => 'selectpicker show-menu-arrow', 'data-style' => 'btn-default btn-sm', 'data-width' => '100%']) ?>
                                </td>
                            </tr>
                            <tr>
                                <td><span id="amount_tendered_label"><?= lang(ucfirst($controller_name) . '.amount_tendered') ?></span></td>
                                <td>
                                    <?= form_input(['name' => 'amount_tendered', 'id' => 'amount_tendered', 'class' => 'form-control input-sm non-giftcard-input', 'value' => to_currency_no_money($amount_due), 'size' => '5', 'tabindex' => ++$tabindex, 'onClick' => 'this.select();']) ?>
                                    <?= form_input(['name' => 'amount_tendered', 'id' => 'amount_tendered', 'class' => 'form-control input-sm giftcard-input', 'disabled' => true, 'value' => to_currency_no_money($amount_due), 'size' => '5', 'tabindex' => ++$tabindex]) ?>
                                </td>
                            </tr>
                            <tr class="reference-code-input reference-code-input-hidden">
                                <td style="padding-top: 8px;"><span id='reference_code_label'><?= lang('Sales.reference_code') ?></span></td>
                                <td style="padding-top: 8px;">
                                    <?php echo form_input(array(
                                        'name'     => 'reference_code',
                                        'id'       => 'reference_code',
                                        'class'    => 'form-control input-sm non-giftcard-input',
                                        'disabled' => true,
                                        'value'    => '',
                                        'size'     => 5,
                                        'tabindex' => ++$tabindex,
                                        'onClick'  => 'this.select();'));
                                    ?>
                                </td>
                            </tr>
                        </table>
                    <?= form_close() ?>
                    <?= $billDiscountControl ?>

                    <div class="btn btn-sm btn-success pull-right" id="add_payment_button" tabindex="<?= ++$tabindex ?>">
                        <span class="glyphicon glyphicon-credit-card">&nbsp;</span><?= lang(ucfirst($controller_name) . '.add_payment') ?>
                    </div>
                <?php } ?>

                <?php if (count($payments) > 0) { // Only show this part if there is at least one payment entered. ?>
                    <table class="sales_table_100" id="register">
                        <thead>
                            <tr>
                                <th style="width: 10%;"><?= lang('Common.delete') ?></th>
                                <th style="width: 60%;"><?= lang(ucfirst($controller_name) . '.payment_type') ?></th>
                                <th style="width: 20%;"><?= lang(ucfirst($controller_name) . '.payment_amount') ?></th>
                            </tr>
                        </thead>

                        <tbody id="payment_contents">
                            <?php foreach ($payments as $payment_id => $payment) { ?>
                                <tr>
                                    <td><?= anchor("$controller_name/deletePayment/". esc(base64url_encode($payment_id), 'url'), '<span class="glyphicon glyphicon-trash"></span>') ?></td>
                                    <td><?= $payment['payment_type'] ?></td>
                                    <td style="text-align: right;"><?= to_currency($payment['payment_amount']) ?></td>
                                </tr>
                            <?php } ?>
                        </tbody>
                    </table>
                <?php } ?>
            </div>

            <?= form_open("$controller_name/cancel", ['id' => 'buttons_form']) ?>
            <input type="hidden" name="sale_uuid" value="<?= esc($sale_uuid, 'attr') ?>">
            <div class="form-group" id="buttons_sale">
                <div class="btn btn-sm btn-default pull-left" id="suspend_sale_button"><span class="glyphicon glyphicon-align-justify">&nbsp;</span><?= lang(ucfirst($controller_name) . '.suspend_sale') ?></div>
                <?php if (!$pos_mode && isset($customer)) { // Only show this part if the payment covers the total ?>
                    <div class="btn btn-sm btn-success" id="finish_invoice_quote_button"><span class="glyphicon glyphicon-ok">&nbsp;</span><?= esc($mode_label) ?></div>
                <?php } ?>

                <div class="btn btn-sm btn-danger pull-right" id="cancel_sale_button"><span class="glyphicon glyphicon-remove">&nbsp;</span><?= lang(ucfirst($controller_name) . '.cancel_sale') ?></div>
            </div>
            <?= form_close() ?>

            <?php if ($payments_cover_total || !$pos_mode) { // Only show this part if the payment cover the total ?>
                <div class="container-fluid">
                    <div class="no-gutter row">
                        <div class="form-group form-group-sm">
                            <div class="col-xs-12">
                                <?= form_label(lang('Common.comments'), 'comments', ['class' => 'control-label', 'id' => 'comment_label', 'for' => 'comment']) ?>
                                <?= form_textarea(['name' => 'comment', 'id' => 'comment', 'class' => 'form-control input-sm', 'value' => $comment, 'rows' => '2']) ?>
                            </div>
                        </div>
                    </div>
                    <div class="row">
                        <div class="form-group form-group-sm">
                            <div class="col-xs-6">
                                <label for="sales_print_after_sale" class="control-label checkbox">
                                    <?= form_checkbox(['name' => 'sales_print_after_sale', 'id' => 'sales_print_after_sale', 'value' => 1, 'checked' => $print_after_sale]) ?>
                                    <?= lang(ucfirst($controller_name) . '.print_after_sale') ?>
                                </label>
                            </div>

                            <?php if (!empty($customer_email)) { ?>
                                <div class="col-xs-6">
                                    <label for="email_receipt" class="control-label checkbox">
                                        <?= form_checkbox(['name' => 'email_receipt', 'id' => 'email_receipt', 'value' => 1, 'checked' => $email_receipt]) ?>
                                        <?= lang(ucfirst($controller_name) . '.email_receipt') ?>
                                    </label>
                                </div>
                            <?php } ?>
                            <?php if ($mode == 'sale_work_order') { ?>
                                <div class="col-xs-6">
                                    <label for="price_work_orders" class="control-label checkbox">
                                        <?= form_checkbox(['name' => 'price_work_orders', 'id' => 'price_work_orders', 'value' => 1, 'checked' => $price_work_orders]) ?>
                                        <?= lang(ucfirst($controller_name) . '.include_prices') ?>
                                    </label>
                                </div>
                            <?php } ?>
                        </div>
                    </div>
                    <?php if (($mode == 'sale_invoice') && $config['invoice_enable']) { ?>
                        <div class="row">
                            <div class="form-group form-group-sm">
                                <div class="col-xs-6">
                                    <label for="sales_invoice_number" class="control-label checkbox">
                                        <?= lang(ucfirst($controller_name) . '.invoice_enable') ?>
                                    </label>
                                </div>

                                <div class="col-xs-6">
                                    <div class="input-group input-group-sm">
                                        <span class="input-group-addon input-sm">#</span>
                                        <?= form_input(['name' => 'sales_invoice_number', 'id' => 'sales_invoice_number', 'class' => 'form-control input-sm', 'value' => $invoice_number]) ?>
                                    </div>
                                </div>
                            </div>
                        </div>
                    <?php } ?>
                </div>
        <?php
            }
        }
        ?>
    </div>
</div>

<script type="text/javascript">
(() => {
    const keyboardShortcuts = <?= json_encode($keyboardShortcuts ?? []) ?>;
    const paymentsCoverTotal = <?= json_encode((bool) $payments_cover_total) ?>;
    const referenceCodePaymentTypes = <?= json_encode($reference_code_payment_types) ?>;
    const shortcutCodes = {
        items: keyboardShortcuts?.items?.code ?? null,
        customers: keyboardShortcuts?.customers?.code ?? null,
        suspend: keyboardShortcuts?.suspend?.code ?? null,
        suspended: keyboardShortcuts?.suspended?.code ?? null,
        amount: keyboardShortcuts?.amount?.code ?? null,
        payment: keyboardShortcuts?.payment?.code ?? null,
        complete: keyboardShortcuts?.complete?.code ?? null,
        finish: keyboardShortcuts?.finish?.code ?? null,
        help: keyboardShortcuts?.help?.code ?? null,
        cancel: keyboardShortcuts?.cancel?.code ?? null
    };

    $(document).ready(function() {
        $('#sales-register .selectpicker').selectpicker();
        $('#sales-register input[type="checkbox"][data-toggle="toggle"]').bootstrapToggle();
        const redirect = function() {
            window.location.href = "<?= site_url('sales'); ?>";
        };

        $("#remove_customer_button").click(function() {
            $.post("<?= site_url('sales/removeCustomer'); ?>", redirect);
        });

        $(".delete_item_button").click(function() {
            const item_id = $(this).data('item-id');
            $.post("<?= site_url('sales/deleteItem/'); ?>" + item_id, redirect);
        });

        $(".delete_payment_button").click(function() {
            const item_id = $(this).data('payment-id');
            $.post("<?= site_url('sales/deletePayment/'); ?>" + item_id, redirect);
        });

        $("input[name='item_number']").change(function() {
            const item_id = $(this).parents('tr').find("input[name='item_id']").val();
            const item_number = $(this).val();
            $.ajax({
                url: "<?= site_url('sales/changeItemNumber') ?>",
                method: 'post',
                data: {
                    'item_id': item_id,
                    'item_number': item_number,
                },
                dataType: 'json'
            });
        });

        $("input[name='item_description']").change(function() {
            const item_id = $(this).parents('tr').find("input[name='item_id']").val();
            const item_description = $(this).val();
            $.ajax({
                url: "<?= site_url('sales/changeItemDescription') ?>",
                method: 'post',
                data: {
                    'item_id': item_id,
                    'item_description': item_description,
                },
                dataType: 'json'
            });
        });

        <?php if ($controller_name === 'sales'): ?>
        const addForm = $('#add_item_form');
        let addPending = false;
        let editPending = 0;
        const failedEdits = new Set();
        let waitingAction = false;
        let pendingRegister = null;
        let editQueue = Promise.resolve();
        let billDiscountConfirm = <?= json_encode((bool) ($bill_discount_confirm ?? false)) ?>;
        const billDiscountConfirmText = <?= json_encode(lang('Sales.bill_discount_confirm_clear')) ?>;

        function changesBillDiscountLine(form, checkbox) {
            const changed = $('#register [form="' + form.id + '"]').filter('[name="price"], [name="quantity"], [name="discount"], [name="discounted_total"]').toArray()
                .some(function(field) { return field.value !== field.defaultValue; });
            return changed || (checkbox.length > 0 && checkbox.prop('checked') !== checkbox[0].defaultChecked);
        }

        // Cancel keeps the discount and payments: redraw the register from the server to undo the typed values.
        function keepBillDiscount() {
            if (editPending) return;
            $.ajax({url: <?= json_encode(site_url('sales')) ?>, data: {register_fragment: '1'}, dataType: 'json', timeout: 20000})
                .then(replaceRegister)
                .catch(function() { window.location.assign(<?= json_encode(site_url('sales')) ?>); });
        }

        function applyPendingRegister() {
            if (!pendingRegister || editPending || addPending || waitingAction || failedEdits.size) return;
            const active = document.activeElement;
            if (active && active.closest('#sales-register') && active.matches('input:not([type="hidden"]), textarea, select')) {
                if (active.id !== 'item' || active.value.trim() !== '') return;
            }
            const data = pendingRegister;
            pendingRegister = null;
            replaceRegister(data);
        }

        function saveCartForm(form) {
            const checkbox = $('#register [name="discount_toggle"][form="' + form.id + '"]');
            if (billDiscountConfirm && changesBillDiscountLine(form, checkbox)) {
                if (!window.confirm(billDiscountConfirmText)) {
                    keepBillDiscount();
                    return;
                }
                billDiscountConfirm = false;
            }
            const payload = $(form).serializeArray().filter(function(field) { return field.name !== 'discount_type'; });
            payload.push({name: 'discount_type', value: checkbox.prop('checked') ? '0' : '1'});
            payload.push({name: 'register_fragment', value: '1'});
            editPending++;
            editQueue = editQueue.then(function() {
                return $.ajax({url: form.action, method: 'POST', data: payload, dataType: 'json', timeout: 20000});
            }).then(function(data) {
                if (!data || typeof data.register !== 'string') throw new Error('Invalid register response');
                pendingRegister = data;
                if (data.error) {
                    failedEdits.add(form.id);
                    $.notify({message: $('<span>').text(data.error).html()}, {type: 'danger'});
                } else {
                    failedEdits.delete(form.id);
                }
            }).catch(function() {
                failedEdits.add(form.id);
                $.notify({message: <?= json_encode(lang('Sales.error_editing_item')) ?>}, {type: 'danger'});
            }).then(function() {
                editPending--;
                applyPendingRegister();
            });
        }

        $('#sales-register').on('submit', 'form[id^="cart_"]', function(event) {
            event.preventDefault();
            saveCartForm(this);
        });
        $('#sales-register').on('focusout', 'input, textarea, select', function() {
            setTimeout(applyPendingRegister, 0);
        });
        $('#sales-register').on('keydown', '#register input[form^="cart_"], #register select[form^="cart_"], #register textarea[form^="cart_"]', function(event) {
            if (event.originalEvent?.isComposing || event.ctrlKey || event.altKey || event.metaKey || !this.form) return;
            if (event.key === 'Enter' && !event.shiftKey && this.matches('input:not([type="hidden"]):not([type="checkbox"]):not([type="button"]):not([type="submit"])')) {
                event.preventDefault();
                $('#item').trigger('focus');
                return;
            }
            if (event.key !== 'Tab' || event.shiftKey) return;
            const fields = Array.from(this.form.elements).filter(function(field) {
                return field.matches('input:not([type="hidden"]):not([type="checkbox"]):not([type="button"]):not([type="submit"]), select, textarea')
                    && !field.disabled && !field.readOnly && field.tabIndex >= 0 && field.getClientRects().length > 0;
            });
            if (fields[fields.length - 1] === this) {
                event.preventDefault();
                $('#item').trigger('focus');
            }
        });

        function replaceRegister(data) {
            if (!data || typeof data.register !== 'string' || !data.register.includes('id="sales-register"')) {
                throw new Error('Invalid register response');
            }
            const replace = function() {
                clearTimeout(billDiscountTimer);
                $('#item').autocomplete('destroy');
                $('#sales-register').replaceWith(data.register);
            };
            const modal = $('#sales-register .modal.in');
            if (modal.length) modal.one('hidden.bs.modal', replace).modal('hide');
            else replace();
        }

        function submitItem(matchAndAdd = false) {
            if (addPending) return;
            addPending = true;
            const payload = addForm.serialize() + '&register_fragment=1' + (matchAndAdd
                ? '&match_and_add=1&suggested_item_id=' + encodeURIComponent(selectedSuggestion ?? '') : '');
            $('#item').prop('readonly', true);
            $('#editor-confirm').prop('disabled', true);
            $('#register').prop('inert', true);
            $.ajax({url: addForm.attr('action'), method: 'POST', data: payload, dataType: 'json', timeout: 20000})
                .then(function(data) {
                    if (Array.isArray(data.matches)) {
                        addPending = false;
                        $('#register').prop('inert', false);
                        $('#item').prop('readonly', false);
                        $('#editor-confirm').prop('disabled', false);
                        showSelection(data.matches);
                    } else {
                        replaceRegister(data);
                    }
                })
                .catch(function() {
                    // Reconcile an uncertain POST with a read; never replay a possibly accepted scan.
                    $.ajax({url: <?= json_encode(site_url('sales')) ?>, data: {register_fragment: '1'}, dataType: 'json', timeout: 20000})
                        .then(replaceRegister)
                        .catch(function() { window.location.assign(<?= json_encode(site_url('sales')) ?>); });
                });
        }

        const selection = $('#item-selection');
        let selectionPending = false;
        let selectionRows = [];
        let selectionIndex = 0;
        let selectionConfirmed = false;
        let selectionTerm = '';
        let selectedSuggestion = null;
        let itemSearchText = '';
        function selectedId(id) {
            addForm.find('[name="selected_item_id"]').remove();
            if (id) $('<input>', {type: 'hidden', name: 'selected_item_id', value: id}).appendTo(addForm);
        }
        function continueAdd() {
            <?php if (!empty($config['sale_item_editor'])): ?>
            addForm.trigger('open-item-editor');
            <?php else: ?>
            submitItem();
            <?php endif; ?>
        }
        let selectionVisible = [];
        const selectionSearch = $('#item-selection-search');
        const selectionCategory = $('#item-selection-category');
        function highlightSelection() {
            const rows = $('#item-selection-rows tr[role="option"]');
            rows.removeClass('active').attr('aria-selected', 'false');
            const row = rows.eq(selectionIndex).addClass('active').attr('aria-selected', 'true');
            if (row[0]) row[0].scrollIntoView({block: 'nearest'});
        }
        function confirmSelection() {
            if (!selectionVisible.length || selectionConfirmed) return;
            selectionConfirmed = true;
            selectedId(selectionVisible[selectionIndex].id);
            selection.modal('hide');
        }
        // Same order as the server: exact name or barcode, name prefix, word prefix, barcode prefix, then anywhere.
        function selectionRank(item, term) {
            if (term === '') return 4;
            const name = String(item.name).toLowerCase();
            const barcode = String(item.barcode).toLowerCase();
            if (name === term || barcode === term) return 0;
            if (name.startsWith(term)) return 1;
            if (name.includes(' ' + term)) return 2;
            if (barcode.startsWith(term)) return 3;
            return name.includes(term) || barcode.includes(term) ? 4 : -1;
        }
        function renderSelection() {
            const term = selectionSearch.val().trim().toLowerCase();
            const category = selectionCategory.val();
            selectionVisible = selectionRows
                .map(function(item, index) { return {item: item, index: index, rank: selectionRank(item, term)}; })
                .filter(function(entry) { return entry.rank >= 0 && (category === '' || entry.item.category === category); })
                .sort(function(a, b) { return a.rank - b.rank || a.index - b.index; })
                .map(function(entry) { return entry.item; });
            selectionIndex = 0;
            const body = $('#item-selection-rows').empty();
            if (!selectionVisible.length) {
                $('<tr>').append($('<td>', {colspan: 5, class: 'text-center text-muted'}).text(<?= json_encode(lang('Sales.catalog_empty')) ?>)).appendTo(body);
            }
            selectionVisible.forEach(function(item, index) {
                const row = $('<tr>', {role: 'option', 'aria-selected': 'false'}).appendTo(body);
                [item.name, item.barcode, item.category, item.price, item.stock].forEach(function(value) { $('<td>').text(value).appendTo(row); });
                row.on('click', function() { selectionIndex = index; highlightSelection(); });
                row.on('dblclick', confirmSelection);
            });
            $('#item-selection-confirm').prop('disabled', !selectionVisible.length);
            highlightSelection();
        }
        function showSelection(matches) {
            selectionRows = matches;
            selectionConfirmed = false;
            selectionSearch.val('');
            const categories = Array.from(new Set(matches.map(function(item) { return item.category || ''; }).filter(Boolean))).sort(function(a, b) { return a.localeCompare(b); });
            selectionCategory.find('option:not(:first)').remove();
            categories.forEach(function(category) { $('<option>').val(category).text(category).appendTo(selectionCategory); });
            selectionCategory.val('').toggle(categories.length > 1);
            renderSelection();
            $('#item').autocomplete('close');
            selection.modal({backdrop: 'static', keyboard: true});
        }
        selectionSearch.on('input', renderSelection);
        selectionCategory.on('change', renderSelection);
        addForm.on('submit', function(event) {
            event.preventDefault();
            if (editPending) {
                if (waitingAction) return;
                waitingAction = true;
                editQueue.then(function() {
                    waitingAction = false;
                    if (!failedEdits.size) addForm.trigger('submit');
                });
                return;
            }
            if (failedEdits.size) return;
            if (addPending || selectionPending || selection.hasClass('in') || $('#sale-item-editor').hasClass('in')) return;
            const term = $('#item').val().trim();
            selectionTerm = term;
            if (!term) return;
            selectedId(null);
            if (selectedSuggestion !== null && String(selectedSuggestion).startsWith('KIT ')) {
                $('#item').val(selectedSuggestion);
                selectedSuggestion = null;
                continueAdd();
                return;
            }
            <?php if (empty($config['sale_item_editor'])): ?>
            if (selectedSuggestion === null || /^\d+$/.test(String(selectedSuggestion))) {
                submitItem(true);
                return;
            }
            <?php endif; ?>
            selectionPending = true;
            $('#item').prop('readonly', true);
            $.getJSON(<?= json_encode(site_url('sales/itemMatches')) ?>, {term: term, item_id: selectedSuggestion === null ? '' : selectedSuggestion})
                .done(function(matches) {
                    if (matches.length === 0 && selectedSuggestion !== null && /^\d+$/.test(String(selectedSuggestion))) {
                        selectedSuggestion = null;
                        $.notify({message: <?= json_encode(lang('Sales.unable_to_add_item')) ?>}, {type: 'danger'});
                        $('#item').val(term).focus();
                        return;
                    }
                    if (matches.length <= 1) {
                        if (matches.length === 1) selectedId(selectedSuggestion === null ? matches[0].id : selectedSuggestion);
                        else if (selectedSuggestion !== null) $('#item').val(selectedSuggestion);
                        selectedSuggestion = null;
                        continueAdd();
                        return;
                    }
                    showSelection(matches);
                })
                .fail(function() { $.notify({message: <?= json_encode(lang('Sales.unable_to_add_item')) ?>}, {type: 'danger'}); $('#item').val(term).focus(); })
                .always(function() { selectionPending = false; $('#item').prop('readonly', addPending); });
        });
        $('#sales-register').on('submit', 'form', function(event) {
            if (this === addForm[0] || this.id.startsWith('cart_') || (!editPending && !failedEdits.size)) return;
            event.preventDefault();
            if (waitingAction) return;
            waitingAction = true;
            const form = this;
            editQueue.then(function() {
                waitingAction = false;
                if (!failedEdits.size && form.isConnected) form.submit();
            });
        });
        $('#sales-register').on('click', '#register a[href*="/deleteItem/"]', function(event) {
            if (billDiscountConfirm && !window.confirm(billDiscountConfirmText)) {
                event.preventDefault();
                event.stopImmediatePropagation();
            }
        });
        $('#sales-register').on('click', '#register a:not(.update-cart-item)', function(event) {
            if (!editPending && !failedEdits.size) return;
            event.preventDefault();
            if (waitingAction) return;
            waitingAction = true;
            const target = this.href;
            editQueue.then(function() {
                waitingAction = false;
                if (!failedEdits.size) window.location.assign(target);
            });
        });
        selection.on('shown.bs.modal', function() { highlightSelection(); selectionSearch.trigger('focus'); });
        selection.on('hidden.bs.modal', function() {
            if (selectionConfirmed) { $('#item').val(selectionTerm); continueAdd(); }
            else { selectedId(null); $('#item').val('').focus(); }
        });
        selection.on('keydown', function(event) {
            if ((event.key === 'ArrowDown' || event.key === 'ArrowUp') && event.target !== selectionCategory[0]) {
                event.preventDefault(); event.stopPropagation();
                if (!selectionVisible.length) return;
                selectionIndex = (selectionIndex + (event.key === 'ArrowDown' ? 1 : -1) + selectionVisible.length) % selectionVisible.length;
                highlightSelection();
            } else if (event.key === 'Enter') {
                event.preventDefault(); event.stopPropagation(); confirmSelection();
            } else if (event.key === 'Escape') {
                event.preventDefault(); event.stopPropagation(); selection.modal('hide');
            }
        });
        $('#item-selection-confirm').on('click', confirmSelection);
        <?php endif; ?>
        <?php if ($controller_name === 'sales' && !empty($config['sale_item_editor'])): ?>
        let editorItem = '';
        let editorPending = false;
        const editor = $('#sale-item-editor');
        addForm.on('open-item-editor', function() {
            if (editorPending) return;
            editorItem = $('#item').val();
            if (!editorItem) return;
            editorPending = true;
            $.ajax({url: <?= json_encode(site_url('sales/itemEditor')) ?>, method: 'POST', data: addForm.serialize(), dataType: 'json'})
                .done(function(data) {
                    if (data.legacy) {
                        $('#item').val(editorItem);
                        submitItem();
                        return;
                    }
                    $('#editor-name').val(data.name);
                    $('#editor-price').val(data.price);
                    $('#editor-quantity').val(data.quantity).prop('readonly', data.serialized);
                    $('#editor-discount').val(data.discount);
                    $('#editor-discount-type').val(String(data.discountType));
                    editor.modal({backdrop: 'static', keyboard: true});
                })
                .fail(function() { $('#item').val(editorItem).focus(); })
                .always(function() { editorPending = false; });
        });
        editor.on('shown.bs.modal', function() { $('#editor-name').focus().select(); });
        editor.on('hidden.bs.modal', function() { $('#item').val('').focus(); });
        editor.on('keydown', function(event) {
            if (event.key === 'Enter') { event.preventDefault(); $('#editor-confirm').click(); }
            if (event.key === 'Tab') {
                const controls = editor.find('input:not([readonly]), select, button:visible');
                const first = controls.first()[0], last = controls.last()[0];
                if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
                else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
            }
        });
        $('#editor-confirm').on('click', function() {
            if (addPending) return;
            if (!$('#editor-name').val().trim() || !$('#editor-price').val().trim() || !$('#editor-quantity').val().trim() || !$('#editor-discount').val().trim()) return;
            $('#item').val(editorItem);
            const values = {editor_confirmed: '1', editor_name: $('#editor-name').val(), editor_price: $('#editor-price').val(), editor_quantity: $('#editor-quantity').val(), editor_discount: $('#editor-discount').val(), editor_discount_type: $('#editor-discount-type').val()};
            Object.entries(values).forEach(function([name, value]) { $('<input>', {type: 'hidden', name: name, value: value}).appendTo(addForm); });
            submitItem();
        });
        <?php endif; ?>
        $('#item').focus();

        $('#item').autocomplete({
            source: "<?= esc("$controller_name/itemSearch") ?>",
            minChars: 0,
            autoFocus: false,
            delay: 100,
            select: function(a, ui) {
                <?php if ($controller_name === 'sales'): ?>
                selectedSuggestion = ui.item.value;
                if (itemSearchText) $(this).val(itemSearchText);
                <?php else: ?>
                $(this).val(ui.item.value);
                <?php endif; ?>
                $('#add_item_form').submit();
                return false;
            }
        });

        <?php if ($controller_name === 'sales'): ?>
        $('#item').on('input', function() { selectedSuggestion = null; itemSearchText = $(this).val(); });
        <?php endif; ?>
        <?php if ($controller_name === 'sales'): ?>
        $('#item').autocomplete('widget').addClass('sales-item-suggestions');
        <?php endif; ?>

        $('#item').keypress(function(e) {
            if (e.which == 13) {
                $('#add_item_form').submit();
                return false;
            }
        });

        const clearFields = function() {
            if ($(this).val() === <?= json_encode(lang(ucfirst($controller_name) . '.start_typing_customer_name')) ?>) {
                $(this).val('');
            }
        };

        $('#customer').click(clearFields);
        $('#item, #customer').dblclick(function(event) {
            $(this).autocomplete('search');
        });

        $('#customer').blur(function() {
            $(this).val("<?= lang(ucfirst($controller_name) . '.start_typing_customer_name') ?>");
        });

        $('#customer').autocomplete({
            source: "<?= site_url('customers/suggest') ?>",
            minChars: 0,
            delay: 10,
            select: function(a, ui) {
                $(this).val(ui.item.value);
                $('#select_customer_form').submit();
                return false;
            }
        });

        $('#customer').keypress(function(e) {
            if (e.which == 13) {
                $('#select_customer_form').submit();
                return false;
            }
        });

        $('.giftcard-input').autocomplete({
            source: "<?= site_url('giftcards/suggest') ?>",
            minChars: 0,
            delay: 10,
            select: function(a, ui) {
                $(this).val(ui.item.value);
                $('#add_payment_form').submit();
                return false;
            }
        });

        $('#comment').keyup(function() {
            $.post("<?= esc(site_url("$controller_name/setComment")) ?>", {
                comment: $('#comment').val()
            });
        });

        <?php if ($config['invoice_enable']) { ?>
            $('#sales_invoice_number').keyup(function() {
                $.post("<?= esc(site_url("$controller_name/setInvoiceNumber")) ?>", {
                    sales_invoice_number: $('#sales_invoice_number').val()
                });
            });

        <?php } ?>

        $('#sales_print_after_sale').change(function() {
            $.post("<?= esc(site_url("$controller_name/setPrintAfterSale")) ?>", {
                sales_print_after_sale: $(this).is(':checked')
            });
        });

        $('#price_work_orders').change(function() {
            $.post("<?= esc(site_url("$controller_name/setPriceWorkOrders")) ?>", {
                price_work_orders: $(this).is(':checked')
            });
        });

        $('#email_receipt').change(function() {
            $.post("<?= esc(site_url("$controller_name/setEmailReceipt")) ?>", {
                email_receipt: $(this).is(':checked')
            });
        });

        $('#finish_sale_button').click(function() {
            $('#buttons_form').attr('action', "<?= "$controller_name/complete" ?>");
            $('#buttons_form').submit();
        });

        $('#finish_invoice_quote_button').click(function() {
            $('#buttons_form').attr('action', "<?= "$controller_name/complete" ?>");
            $('#buttons_form').submit();
        });

        $('#suspend_sale_button').click(function() {
            $('#buttons_form').attr('action', "<?= site_url("$controller_name/suspend") ?>");
            $('#buttons_form').submit();
        });

        $('#cancel_sale_button').click(function() {
            if (confirm("<?= lang(ucfirst($controller_name) . '.confirm_cancel_sale') ?>")) {
                $('#buttons_form').attr('action', "<?= site_url("$controller_name/cancel") ?>");
                $('#buttons_form').submit();
            }
        });

        $('#add_payment_button').click(function() {
            $('#add_payment_form').find('input[name="complete_after_payment"]').val('0');
            $('#add_payment_form').submit();
        });

        $('#payment_types').change(check_payment_type).ready(check_payment_type);

        <?php if ($controller_name !== 'sales'): ?>
        $('#cart_contents input').keypress(function(event) {
            if (event.which == 13) {
                $(this.form).submit();
            }
        });
        <?php endif; ?>

        $('#amount_tendered').keypress(function(event) {
            if (event.which == 13) {
                $('#add_payment_form').submit();
            }
        });

        $('#finish_sale_button').keypress(function(event) {
            if (event.which == 13) {
                $('#finish_sale_form').submit();
            }
        });

        dialog_support.init('a.modal-dlg, button.modal-dlg');

        table_support.handle_submit = function(resource, response, stay_open) {
            $.notify({
                message: response.message
            }, {
                type: response.success ? 'success' : 'danger'
            })

            if (response.success) {
                if (resource.match(/customers$/)) {
                    $('#customer').val(response.id);
                    $('#select_customer_form').submit();
                } else {
                    const $stock_location = $("select[name='stock_location']").val();
                    $('#item_location').val($stock_location);
                    $('#item').val(response.id);
                    if (stay_open) {
                        $('#add_item_form').ajaxSubmit();
                    } else {
                        $('#add_item_form').submit();
                    }
                }
            }
        }

        $('[name="name"],[name="price"],[name="quantity"],[name="discount"],[name="description"],[name="serialnumber"],[name="discounted_total"]').change(function() {
            $(this.form).submit()
        });

        $('.update-cart-item').on('click', function(event) {
            event.preventDefault();
            $('#cart_' + $(this).data('line')).trigger('submit');
        });

        let billDiscountTimer;
        $('#bill_discount_form').on('submit', function() {
            clearTimeout(billDiscountTimer);
        });
        $('#bill_discount_value').on('change', function() {
            clearTimeout(billDiscountTimer);
            billDiscountTimer = setTimeout(() => $('#bill_discount_form').submit(), 150);
        });
        $('#bill_discount_toggle').on('change', function() {
            clearTimeout(billDiscountTimer);
            $('#bill_discount_type').val(this.checked ? 'fixed' : 'percent');
            $('#bill_discount_form').submit();
        });

        $('[name="discount_toggle"]').change(function() {
            const input = $('<input>').attr('type', 'hidden').attr('name', 'discount_type').val(($(this).prop('checked')) ? 0 : 1);
            $('#cart_' + $(this).attr('data-line')).append($(input));
            $('#cart_' + $(this).attr('data-line')).submit();
        });
    });

    function check_payment_type() {
        const cash_mode = <?= json_encode($cash_mode) ?>;
        const paymentType = $("#payment_types").val();
        const isGiftCard = paymentType == "<?= lang(ucfirst($controller_name) . '.giftcard') ?>";
        const isCash = paymentType == "<?= lang(ucfirst($controller_name) . '.cash') ?>";
        const needsReferenceCode = referenceCodePaymentTypes.indexOf(paymentType) !== -1;

        if (isGiftCard) {
            $("#sale_total").html("<?= to_currency($total) ?>");
            $("#sale_amount_due").html("<?= to_currency($amount_due) ?>");
            $("#amount_tendered_label").html("<?= lang(ucfirst($controller_name) . '.giftcard_number') ?>");
            $("#amount_tendered:enabled").val('').focus();
            $(".giftcard-input").attr('disabled', false);
            $(".non-giftcard-input").attr('disabled', true);
            $(".giftcard-input:enabled").val('').focus();
            $(".reference-code-input").hide();
        } else if (isCash && cash_mode == '1') {
            $("#sale_total").html("<?= to_currency($non_cash_total) ?>");
            $("#sale_amount_due").html("<?= to_currency($cash_amount_due) ?>");
            $("#amount_tendered_label").html("<?= lang(ucfirst($controller_name) . '.amount_tendered') ?>");
            $("#amount_tendered:enabled").val("<?= to_currency_no_money($cash_amount_due) ?>");
            $(".giftcard-input").attr('disabled', true);
            $(".non-giftcard-input").attr('disabled', false);
            $(".reference-code-input").hide();
        } else {
            $("#sale_total").html("<?= to_currency($non_cash_total) ?>");
            $("#sale_amount_due").html("<?= to_currency($amount_due) ?>");
            $("#amount_tendered_label").html("<?= lang(ucfirst($controller_name) . '.amount_tendered') ?>");
            $("#amount_tendered:enabled").val("<?= to_currency_no_money($amount_due) ?>");
            $(".giftcard-input").attr('disabled', true);
            $(".non-giftcard-input").attr('disabled', false);
            if (needsReferenceCode) {
                $("#reference_code_label").html("<?= lang(ucfirst($controller_name) . '.reference_code') ?>");
                $(".reference-code-input").show();
                $(".reference-code-input input").attr('disabled', false);
            } else {
                $(".reference-code-input").hide();
                $(".reference-code-input input").attr('disabled', true);
            }
        }
    }

    // Add Keyboard Shortcuts/Hotkeys to Sale Register
    document.body.onkeyup = function(event) {
        if ($(event.target).closest('.modal').length || $('.modal.in').length) {
            return;
        }
        if (event.altKey) {
            switch (event.keyCode) {
                case shortcutCodes.items:
                    $("#item").focus();
                    $("#item").select();
                    break;
                case shortcutCodes.customers:
                    $("#customer").focus();
                    $("#customer").select();
                    break;
                case shortcutCodes.suspend:
                    $("#suspend_sale_button").click();
                    break;
                case shortcutCodes.suspended:
                    $("#show_suspended_sales_button").click();
                    break;
                case shortcutCodes.amount:
                    $("#amount_tendered").focus();
                    $("#amount_tendered").select();
                    break;
                case shortcutCodes.payment:
                    $("#add_payment_button").click();
                    break;
                case shortcutCodes.complete:
                    if (paymentsCoverTotal && $("#finish_sale_button").length) {
                        $("#finish_sale_button").click();
                    } else {
                        $("#add_payment_button").click();
                    }
                    break;
                case shortcutCodes.finish:
                    $("#finish_invoice_quote_button").click();
                    break;
                case shortcutCodes.help:
                    $("#show_keyboard_help").click();
                    break;
            }
        }

        switch (event.keyCode) {
            case shortcutCodes.cancel:
                $("#cancel_sale_button").click();
                break;
        }
    }
})();
</script>

</div>

<?php if (empty($registerFragment)): ?>
<?= view('sales/offline_cart', ['cart' => $cart, 'mode' => $mode, 'sale_uuid' => $sale_uuid]) ?>
<?= view('sales/sale_check') ?>
<?= view('partial/footer') ?>
<?php endif; ?>
