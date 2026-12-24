<?php
/**
 * @var string $transaction_time
 * @var int $sale_id
 * @var string $employee
 * @var array $cart
 * @var float $discount
 * @var float $subtotal
 * @var array $taxes
 * @var float $total
 * @var array $payments
 * @var float $amount_change
 * @var string $barcode
 * @var array $config
 */
?>

<div id="receipt_wrapper" style="width: 100%;">
    <div id="receipt_header" style="text-align: center;">
        <?php if ($config['company_logo'] != '') { ?>
            <div id="company_name">
                <?= $img_tag ?>
            </div>
        <?php } ?>

        <?php if ($config['receipt_show_company_name']) { ?>
            <div id="company_name" style="font-size: 150%; font-weight: bold;"><?= esc($config['company']) ?></div>
        <?php } ?>

        <div id="company_address"><?= nl2br(esc($config['address'])) ?></div>
        <div id="company_phone"><?= esc($config['phone']) ?></div>
        <br>
        <div id="sale_receipt"><?= lang('Sales.receipt') ?></div>
        <div id="sale_time"><?= esc($transaction_time) ?></div>
    </div>

    <br>

    <div id="receipt_general_info" style="text-align: left;">
        <?php if (isset($customer)) { ?>
            <div id="customer"><?= lang('Customers.customer') . esc(": $customer") ?></div>
        <?php } ?>

        <div id="sale_id"><?= lang('Sales.id') . esc(": $sale_id") ?></div>
        <div id="employee"><?= lang('Employees.employee') . esc(": $employee") ?></div>
    </div>

    <br>

    <table id="receipt_items" style="text-align: left; width: 100%;">
        <tr>
            <th style="width: 40%;"><?= lang('Sales.item_name') ?></th>
            <th style="width: 20%;"><?= lang('Sales.price') ?></th>
            <th style="width: 20%;"><?= lang('Sales.quantity') ?></th>
            <th style="width: 20%; text-align: right;"><?= lang('Sales.total') ?></th>
        </tr>
        <?php
        foreach ($cart as $line => $item) {
            if ($item['print_option'] == PRINT_YES) {
        ?>
                <tr>
                    <td style=" padding-top: 4px; padding-bottom: 0;"><?= esc(ucfirst($item['name'] . ' ' . $item['attribute_values'])) ?></td>
                    <td style=" padding-top: 4px; padding-bottom: 0;"><?= to_currency($item['price']) ?></td>
                    <td style=" padding-top: 4px; padding-bottom: 0;"><?= to_quantity_decimals($item['quantity']) ?></td>
                    <td style="text-align: right;  padding-top: 4px; padding-bottom: 0;"><?= to_currency($item[($config['receipt_show_total_discount'] ? 'total' : 'discounted_total')]) ?></td>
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
                        <td class="total-value" style="text-align: right; padding-top: 0;"><?= to_currency($item['discounted_total']) ?></td>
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
                    <td colspan="3" style="text-align: right;"><?= (float)$tax['tax_rate'] . '% ' . esc($tax['tax_group']) ?>:</td>
                    <td style="text-align: right;"><?= to_currency_tax($tax['sale_tax_amount']) ?></td>
                </tr>
        <?php
            }
        }
        ?>

        <tr></tr>

        <?php $border = (!$config['receipt_show_taxes'] && !$showReceiptDiscount) ?>
        <tr>
            <td colspan="3" style="text-align: right;<?= $border ? ' border-top: 2px solid black;' : '' ?>"><?= lang('Sales.total') ?></td>
            <td style="text-align: right;<?= $border ? ' border-top: 2px solid black;' : '' ?>"><?= to_currency($total) ?></td>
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
                <td style="text-align: right; white-space: nowrap;"><?= to_currency($payment['payment_amount'] * -1) ?></td>
            </tr>
        <?php } ?>

        <?php if (isset($cur_giftcard_value) && $showGiftcardRemainder) { ?>
            <tr>
                <td colspan="3" style="text-align: right;"><?= lang('Sales.giftcard_balance') ?></td>
                <td style="text-align: right;"><?= to_currency($cur_giftcard_value) ?></td>
            </tr>
        <?php } ?>
        <?php if (!($config['hide_cash_change'] ?? false) || $amount_change < 0 || $onlySaleCheck) { ?>
        <tr>
            <td colspan="3" style="text-align: right;"> <?= lang($amount_change >= 0 ? ($onlySaleCheck ? 'Sales.check_balance' : 'Sales.change_due') : 'Sales.amount_due') ?> </td>
            <td style="text-align: right;"><?= to_currency($amount_change) ?></td>
        </tr>
        <?php } ?>

        <tr>
            <td colspan="4">&nbsp;</td>
        </tr>
    </table>

    <?= view('partial/loyalty_points', ['loyaltyPoints' => $loyalty_points ?? null]) ?>

    <div id="terms">
        <div id="sale_return_policy" style="text-align: center;">
            <?= nl2br(esc($config['return_policy'])) ?>
        </div>

        <div id="barcode" style="text-align: center;">
            <img alt=<?= '$sale_id' ?> src="data:image/svg+xml;base64,<?= base64_encode($barcode) ?>"><br>
            <?= $sale_id ?>
        </div>
    </div>
</div>
