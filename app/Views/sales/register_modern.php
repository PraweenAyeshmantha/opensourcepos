<?php
/**
 * @var string    $posLayout
 * @var array     $modes
 * @var string    $mode
 * @var array     $empty_tables
 * @var mixed     $selected_table
 * @var array     $stock_locations
 * @var mixed     $stock_location
 * @var array     $cart
 * @var bool      $items_module_allowed
 * @var bool      $change_price
 * @var int       $customer_id
 * @var float     $customer_discount
 * @var int       $customer_discount_type
 * @var float     $customer_total
 * @var float|int $item_count
 * @var float|int $total_units
 * @var float     $subtotal
 * @var string    $bill_discount_total
 * @var array     $bill_discount_settings
 * @var array     $taxes
 * @var float     $total
 * @var float     $payments_total
 * @var float     $amount_due
 * @var bool      $payments_cover_total
 * @var array     $payment_options
 * @var string    $selected_payment_type
 * @var bool      $pos_mode
 * @var array     $payments
 * @var string    $mode_label
 * @var string    $comment
 * @var bool      $print_after_sale
 * @var bool      $email_receipt
 * @var bool      $price_work_orders
 * @var string    $invoice_number
 * @var int|null  $cash_mode
 * @var float     $non_cash_total
 * @var float     $cash_amount_due
 * @var array     $reference_code_payment_types
 * @var array     $keyboardShortcuts
 * @var int       $suspended_count
 * @var bool      $can_view_takings
 * @var array     $allowed_modules
 * @var object    $user_info
 * @var array     $config
 */
helper('url');

$numberFormatter  = new NumberFormatter($config['number_locale'], NumberFormatter::DECIMAL);
$decimalSeparator = $numberFormatter->getSymbol(NumberFormatter::DECIMAL_SEPARATOR_SYMBOL);
$groupSeparator   = empty($config['thousands_separator']) ? '' : $numberFormatter->getSymbol(NumberFormatter::GROUPING_SEPARATOR_SYMBOL);
$zeroAmount       = to_currency_no_money('0');
$zeroCurrency     = to_currency('0');
$amountStart      = strpos($zeroCurrency, $zeroAmount);
$currencyPrefix   = $amountStart === false ? '' : substr($zeroCurrency, 0, $amountStart);
$currencySuffix   = $amountStart === false ? '' : substr($zeroCurrency, $amountStart + strlen($zeroAmount));

$cartCount        = count($cart);
$hasCustomer      = isset($customer);
$customerInitials = '';
if ($hasCustomer) {
    foreach (array_slice(preg_split('/\s+/', trim($customer)) ?: [], 0, 2) as $namePart) {
        $customerInitials .= mb_strtoupper(mb_substr($namePart, 0, 1));
    }
}
$employeeName               = trim("{$user_info->first_name} {$user_info->last_name}");
$locationName               = $stock_locations[$stock_location] ?? '';
$tableName                  = $config['dinner_table_enable'] ? ($empty_tables[$selected_table] ?? '') : '';
$billDiscountBlock          = $cartCount > 0 ? ($bill_discount_block ?? null) : null;
$billDiscountAllowed        = $cartCount > 0 && $billDiscountBlock === null;
$hasBillDiscount            = bccomp((string) $bill_discount_total, '0', totals_decimals()) !== 0;
$subtotalBeforeBillDiscount = bcadd((string) $subtotal, (string) $bill_discount_total, totals_decimals());
$hasDuePayment              = false;

foreach ($payments as $payment) {
    if ($payment['payment_type'] === lang('Sales.due')) {
        $hasDuePayment = true;
    }
}
$canCompleteSale = $cartCount > 0 && ($pos_mode
    ? $payments_cover_total && (! $hasDuePayment || $hasCustomer)
    : $hasCustomer);
$cashDue = $cash_mode ? $cash_amount_due : $amount_due;

$billDiscountFormatter = new NumberFormatter($config['number_locale'], NumberFormatter::DECIMAL);
$billDiscountFormatter->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, 4);
$billDiscountFormatter->setAttribute(NumberFormatter::GROUPING_USED, 0);
$billDiscountValue = $billDiscountFormatter->format((float) ($bill_discount_settings['value'] ?? 0));
$billDiscountType  = $bill_discount_settings['type'] ?? 'fixed';
// A return's allocation is negative and adds back to the (negative) subtotal, so it shows with a plus sign.
$billDiscountSign   = bccomp((string) $bill_discount_total, '0', totals_decimals()) < 0 ? '+' : '−';
$billDiscountAmount = to_currency(ltrim((string) $bill_discount_total, '-'));
$billDiscountReapply      = $bill_discount_reapply ?? [];
$billDiscountReapplyValue = $billDiscountReapply === [] ? '' : $billDiscountFormatter->format((float) $billDiscountReapply['value']);
$billDiscountReapplyLabel = $billDiscountReapply === [] ? '' : lang('Sales.bill_discount_reapply', [
    $billDiscountReapply['type'] === 'percent' ? $billDiscountReapplyValue . '%' : to_currency((string) $billDiscountReapply['value']),
]);

$lines = [];

foreach ($cart as $line => $item) {
    $isTemp        = (int) $item['item_type'] === ITEM_TEMP;
    $discountValue = (float) $item['discount'];
    $discountLabel = '';
    if ($discountValue > 0) {
        $discountLabel = (int) $item['discount_type'] === PERCENT ? to_decimals($item['discount']) . '%' : to_currency($item['discount']);
    }
    $lines[] = [
        'line'     => $line,
        'item'     => $item,
        'discount' => $discountLabel,
        'data'     => [
            'line'            => $line,
            'itemId'          => $item['item_id'],
            'location'        => $item['item_location'],
            'name'            => $item['name'],
            'itemNumber'      => (string) $item['item_number'],
            'price'           => to_currency_no_money($item['price']),
            'quantity'        => to_quantity_decimals($item['quantity']),
            'discount'        => $item['discount_type'] ? to_currency_no_money($item['discount']) : to_decimals($item['discount']),
            'discountType'    => (int) $item['discount_type'],
            'description'     => (string) $item['description'],
            'serial'          => (string) $item['serialnumber'],
            'serialized'      => (bool) $item['is_serialized'],
            'temp'            => $isTemp,
            'amountEntry'     => (int) $item['item_type'] === ITEM_AMOUNT_ENTRY,
            'total'           => to_currency_no_money($item['discounted_total']),
            'editDescription' => $config['receipt_show_description'] && ($isTemp || $item['allow_alt_description']),
        ],
    ];
}

$paymentHints = [];

foreach ($payment_options as $paymentKey => $paymentLabel) {
    $paymentHints[$paymentKey] = match (true) {
        $paymentKey === lang('Sales.giftcard')                     => lang('Sales.giftcard_number'),
        $paymentKey === lang('Sales.rewards')                      => $rewards_redeemable == 0 ? lang('Customers.available_points') . ' ' . ($customer_rewards['points'] ?? 0) : to_currency((string) $rewards_redeemable),
        $paymentKey === lang('Sales.due')                          => lang('Sales.customer') . ' ' . lang('Sales.customer_required'),
        in_array($paymentKey, $reference_code_payment_types, true) => lang('Sales.reference_code'),
        $paymentKey === lang('Sales.cash')                         => to_currency((string) $cashDue),
        default                                                    => to_currency((string) $amount_due),
    };
}

$shortcutLabels = [];

foreach ($keyboardShortcuts as $shortcutName => $shortcut) {
    $shortcutLabels[$shortcutName] = $shortcut['label'];
}

$posConfig = [
    'layout'             => $posLayout,
    'siteUrl'            => rtrim(site_url(), '/') . '/',
    'cartCount'          => $cartCount,
    'mode'               => $mode,
    'posMode'            => (bool) $pos_mode,
    'paymentsCoverTotal' => (bool) $payments_cover_total,
    'canComplete'        => $canCompleteSale,
    'clearsBillDiscount' => (bool) ($bill_discount_confirm ?? false),
    'hasCustomer'        => $hasCustomer,
    'itemEditor'         => ! empty($config['sale_item_editor']),
    'cashMode'           => (int) $cash_mode === 1,
    'amountDue'          => to_currency_no_money((string) $amount_due),
    'cashAmountDue'      => to_currency_no_money((string) $cashDue),
    'currencyDecimals'   => totals_decimals(),
    'decimalSeparator'   => $decimalSeparator,
    'groupSeparator'     => $groupSeparator,
    'currencyPrefix'     => $currencyPrefix,
    'currencySuffix'     => $currencySuffix,
    'paymentType'        => $selected_payment_type,
    'cashType'           => lang('Sales.cash'),
    'giftcardType'       => lang('Sales.giftcard'),
    'rewardsType'        => lang('Sales.rewards'),
    'rewardsAmount'      => to_currency_no_money((string) $rewards_redeemable),
    'referenceTypes'     => array_values($reference_code_payment_types),
    'stockLocation'      => $stock_location,
    'dinnerTable'        => $config['dinner_table_enable'] ? $selected_table : null,
    'shortcuts'          => $keyboardShortcuts,
    'lang'               => [
        'amountTendered'     => lang('Sales.amount_tendered'),
        'catalogAll'         => lang('Sales.catalog_all'),
        'catalogEmpty'       => lang('Sales.catalog_empty'),
        'catalogKit'         => lang('Sales.catalog_kit'),
        'catalogKits'        => lang('Sales.catalog_kits'),
        'catalogLoadMore'    => lang('Sales.catalog_load_more'),
        'catalogUnavailable' => lang('Sales.catalog_unavailable'),
        'confirmBillClear'   => lang('Sales.bill_discount_confirm_clear'),
        'confirmCancel'      => lang('Sales.confirm_cancel_sale'),
        'exact'              => lang('Sales.pos_exact'),
        'giftcardNumber'     => lang('Sales.giftcard_number'),
        'inStock'            => lang('Sales.pos_in_stock'),
        'justScanned'        => lang('Sales.pos_just_scanned'),
        'leftInStock'        => lang('Sales.pos_left_in_stock'),
        'otherItems'         => lang('Sales.pos_other_items'),
        'pending'            => lang('Sales.pos_pending'),
        'pin'                => lang('Sales.pos_pin'),
        'pinFailed'          => lang('Sales.pos_pin_failed'),
        'pinned'             => lang('Sales.pos_pinned'),
        'unableToAdd'        => lang('Sales.unable_to_add_item'),
        'unpin'              => lang('Sales.pos_unpin'),
    ],
];
?>

<?php if (empty($registerFragment)): ?>
<?= view('partial/header') ?>
<link rel="stylesheet" href="<?= base_url('css/pos_modern.css?v=3') ?>">
<?php endif; ?>

<div id="sales-register" class="pm pm-<?= esc($posLayout, 'attr') ?>">
    <script type="application/json" class="pm-config"><?= json_encode($posConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR) ?></script>
    <?= view('sales/offline_cart', ['cart' => $cart, 'mode' => $mode, 'sale_uuid' => $sale_uuid]) ?>
    <div class="pm-flash" hidden>
        <?php if (isset($error)): ?><span data-type="danger"><?= esc($error) ?></span><?php endif; ?>
        <?php if (! empty($warning)): ?><span data-type="warning"><?= esc($warning) ?></span><?php endif; ?>
        <?php if (isset($success)): ?><span data-type="success"><?= esc($success) ?></span><?php endif; ?>
    </div>

    <?= form_open('sales/changeMode', ['class' => 'pm-hidden-form', 'id' => 'pm-mode-form']) ?>
        <input type="hidden" name="mode" value="<?= esc($mode, 'attr') ?>">
        <input type="hidden" name="stock_location" value="<?= esc((string) $stock_location, 'attr') ?>">
        <?php if ($config['dinner_table_enable']): ?>
            <input type="hidden" name="dinner_table" value="<?= esc((string) $selected_table, 'attr') ?>">
        <?php endif; ?>
    <?= form_close() ?>
    <?= form_open('sales/cancel', ['class' => 'pm-hidden-form', 'id' => 'pm-buttons-form']) ?>
        <input type="hidden" name="sale_uuid" value="<?= esc($sale_uuid, 'attr') ?>">
    <?= form_close() ?>

    <div class="pm-screen pm-screen-cart">
        <?php if ($posLayout === 'scanner'): ?>
            <?php include __DIR__ . '/modern/scanner.php'; ?>
        <?php else: ?>
            <?php include __DIR__ . '/modern/touch.php'; ?>
        <?php endif; ?>
    </div>

    <div class="pm-screen pm-screen-checkout">
        <?php include __DIR__ . '/modern/checkout.php'; ?>
    </div>

    <?php include __DIR__ . '/modern/dialogs.php'; ?>
    <?php if (isset($approval)): ?>
        <?= view('sales/approval_dialog', ['approval' => $approval, 'dialogClass' => 'pm-modal', 'sale_uuid' => $sale_uuid]) ?>
    <?php endif; ?>
</div>

<?php if (empty($registerFragment)): ?>
<script src="<?= base_url('js/pos_modern.js?v=7') ?>"></script>
<?= view('sales/sale_check') ?>
<?= view('partial/footer') ?>
<?php endif; ?>
