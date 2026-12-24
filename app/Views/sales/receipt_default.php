<?php
/**
 * @var string $transaction_time
 * @var int $sale_id
 * @var string $invoice_number
 * @var string $employee
 * @var array $cart
 * @var float $discount
 * @var float $prediscount_subtotal
 * @var float $subtotal
 * @var array $taxes
 * @var float $total
 * @var array $payments
 * @var float $amount_change
 * @var string $barcode
 * @var array $config
 */
?>

<div id="receipt_wrapper" style="font-size: <?= $config['receipt_font_size'] ?>px;">
    <div id="receipt_header">
        <?php if ($config['company_logo'] != '') { ?>
            <div id="company_name">
                <img id="image" src="<?= base_url('uploads/' . esc($config['company_logo'], 'url')) ?>" alt="company_logo">
            </div>
        <?php } ?>

        <?php if ($config['receipt_show_company_name']) { ?>
            <div id="company_name"><?= nl2br(esc($config['company'])) ?></div>
        <?php } ?>

        <div id="company_address"><?= nl2br(esc($config['address'])) ?></div>
        <div id="company_phone"><?= esc($config['phone']) ?></div>
        <div id="sale_receipt"><?= lang('Sales.receipt') ?></div>
        <div id="sale_time"><?= ($transaction_time) ?></div>
    </div>

    <div id="receipt_general_info">
        <?php if (isset($customer)) { ?>
            <div id="customer"><?= lang('Customers.customer') . esc(": $customer") ?></div>
        <?php } ?>

        <div id="sale_id"><?= lang('Sales.id') . esc(": $sale_id") ?></div>

        <?php if (!empty($invoice_number)) { ?>
            <div id="invoice_number"><?= lang('Sales.invoice_number') . esc(": $invoice_number") ?></div>
        <?php } ?>

        <div id="employee"><?= lang('Employees.employee') . esc(": $employee") ?></div>
    </div>

    <table id="receipt_items">
        <tr>
            <th style="width: 40%;"><?= lang('Sales.item_name') ?></th>
            <th style="width: 20%;"><?= lang('Sales.price') ?></th>
            <th style="width: 20%;"><?= lang('Sales.quantity') ?></th>
            <th style="width: 20%;" class="total-value"><?= lang('Sales.total') ?></th>
            <?php if ($config['receipt_show_tax_ind']) { ?>
                <th style="width: 20%;"></th>
            <?php } ?>
        </tr>
        <?php
        foreach ($cart as $line => $item) {
            if ($item['print_option'] == PRINT_YES) {
        ?>
                <tr class="receipt-item">
                    <td style="padding-top: 4px; padding-bottom: 0;"><?= esc(ucfirst($item['name'] . ' ' . $item['attribute_values'])) ?></td>
                    <td style="padding-top: 4px; padding-bottom: 0;"><?= to_currency($item['price']) ?></td>
                    <td style="padding-top: 4px; padding-bottom: 0;"><?= to_quantity_decimals($item['quantity']) ?></td>
                    <td class="total-value" style="padding-top: 4px; padding-bottom: 0;"><?= to_currency($item[($config['receipt_show_total_discount'] ? 'total' : 'discounted_total')]) ?></td>
                    <?php if ($config['receipt_show_tax_ind']) { ?>
                        <td style="padding-top: 4px; padding-bottom: 0;"><?= esc($item['taxed_flag']) ?></td>
                    <?php } ?>
                </tr>
                <?php if (($config['receipt_show_description'] && (string) $item['description'] !== '') || ($config['receipt_show_serialnumber'] && (string) $item['serialnumber'] !== '')) { ?>
                <tr>
                    <?php if ($config['receipt_show_description']) { ?>
                        <td colspan="2"><?= esc($item['description']) ?></td>
                    <?php } ?>

                    <?php if ($config['receipt_show_serialnumber']) { ?>
                        <td><?= esc($item['serialnumber']) ?></td>
                    <?php } ?>
                </tr>
                <?php } ?>
                <?php if ($item['discount'] > 0) { ?>
                    <tr>
                        <?php if ($item['discount_type'] == FIXED) { ?>
                            <td colspan="3" class="discount" style="padding-top: 0;"><?= to_currency($item['discount']) . " " . lang('Sales.discount') ?></td>
                        <?php } elseif ($item['discount_type'] == PERCENT) { ?>
                            <td colspan="3" class="discount" style="padding-top: 0;"><?= to_decimals($item['discount']) . " " . lang('Sales.discount_included') ?></td>
                        <?php } ?>
                        <td class="total-value" style="padding-top: 0;"><?= to_currency($item['discounted_total']) ?></td>
                    </tr>
        <?php
                }
            }
        }
        ?>

        <?php
        $receiptDiscount = $config['receipt_show_total_discount'] ? (string) $discount : (string) $bill_discount;
        $showReceiptDiscount = bccomp($receiptDiscount, '0', totals_decimals()) !== 0;
        ?>
        <?php if ($showReceiptDiscount || $config['receipt_show_taxes']): ?>
            <tr>
                <td colspan="3" class="total-value" style="padding-top: 4px;"><?= lang('Sales.sub_total') ?>:</td>
                <td class="total-value" style="padding-top: 4px;"><?= to_currency(bcadd((string) $subtotal, $receiptDiscount)) ?></td>
            </tr>
        <?php endif; ?>
        <?php if ($showReceiptDiscount): ?>
            <tr>
                <td colspan="3" class="total-value"><?= lang('Sales.customer_discount') ?>:</td>
                <td class="total-value"><?= to_currency(bcsub('0', $receiptDiscount)) ?></td>
            </tr>
        <?php endif; ?>

        <?php if ($config['receipt_show_taxes']) { ?>
            <?php foreach ($taxes as $tax_group_index => $tax) { ?>
                <tr>
                    <td colspan="3" class="total-value"><?= (float)$tax['tax_rate'] . '% ' . esc($tax['tax_group']) ?>:</td>
                    <td class="total-value"><?= to_currency_tax($tax['sale_tax_amount']) ?></td>
                </tr>
        <?php
            }
        }
        ?>

        <tr></tr>

        <?php $border = (!$config['receipt_show_taxes'] && !$showReceiptDiscount); ?>
        <tr>
            <td colspan="3" style="text-align: right;<?= $border ? ' border-top: 2px solid black;' : '' ?>"><?= lang('Sales.total') ?></td>
            <td style="text-align: right;<?= $border ? ' border-top: 2px solid black;' : '' ?>"><?= to_currency($total) ?></td>
        </tr>

        <tr>
            <td colspan="4">&nbsp;</td>
        </tr>

        <?php
        $onlySaleCheck = false;
        $showGiftcardRemainder = false;
        foreach ($payments as $payment) {
            $onlySaleCheck |= $payment['payment_type'] == lang('Sales.check');
            $splitPayment = explode(':', $payment['payment_type']);
            $showGiftcardRemainder |= $splitPayment[0] == lang('Sales.giftcard');
            if (($config['hide_cash_change'] ?? false) && $splitPayment[0] == lang('Sales.cash')) {
                continue;
            }
        ?>
            <tr>
                <td colspan="3" style="text-align: right;"><?= esc($splitPayment[0]) ?> </td>
                <td class="total-value" style="white-space: nowrap;"><?= to_currency($payment['payment_amount'] * -1) ?></td>
            </tr>
        <?php } ?>

        <tr>
            <td colspan="4">&nbsp;</td>
        </tr>

        <?php if (isset($cur_giftcard_value) && $showGiftcardRemainder) { ?>
            <tr>
                <td colspan="3" style="text-align: right;"><?= lang('Sales.giftcard_balance') ?></td>
                <td class="total-value"><?= to_currency($cur_giftcard_value) ?></td>
            </tr>
        <?php } ?>
        <?php if (!($config['hide_cash_change'] ?? false) || $amount_change < 0 || $onlySaleCheck) { ?>
        <tr>
            <td colspan="3" style="text-align: right;"> <?= lang($amount_change >= 0 ? ($onlySaleCheck ? 'Sales.check_balance' : 'Sales.change_due') : 'Sales.amount_due') ?> </td>
            <td class="total-value"><?= to_currency($amount_change) ?></td>
        </tr>
        <?php } ?>
    </table>

    <?= view('partial/loyalty_points', ['loyaltyPoints' => $loyalty_points ?? null]) ?>

    <div id="sale_return_policy">
        <?= nl2br(esc($config['return_policy'])) ?>
    </div>

    <div id="barcode">
        <?= $barcode ?><br>
        <?= $sale_id ?>
    </div>
</div>
