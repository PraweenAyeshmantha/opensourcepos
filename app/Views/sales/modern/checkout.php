<?php
/** Checkout and tender screen (layout C). Included by sales/register_modern.php, which prepares the variables used here. */
$completeLabel   = $pos_mode ? lang('Sales.complete_sale') : $mode_label;
$completeEnabled = $canCompleteSale || ($pos_mode && $cartCount > 0 && ! $payments_cover_total);
?>
<div class="pm-checkout">
    <header class="pm-co-head">
        <button type="button" class="pm-back" data-pm-action="back">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M15 6l-6 6 6 6"></path></svg><?= esc(lang('Sales.pos_back_to_cart')) ?>
        </button>
        <div>
            <div class="pm-co-title"><?= esc(lang('Sales.pos_checkout')) ?></div>
            <div class="pm-co-sub"><?= esc(implode(' · ', array_filter([$mode_label, $hasCustomer ? $customer : lang('Sales.pos_walk_in'), lang('Sales.pos_item_count', [$total_units])]))) ?></div>
        </div>
    </header>

    <div class="pm-co-body">
        <section class="pm-co-main" aria-label="<?= esc(lang('Sales.add_payment'), 'attr') ?>">
            <div class="pm-co-cards">
                <div class="pm-co-card pm-co-due">
                    <div class="pm-co-label"><?= esc($payments_cover_total && bccomp((string) $amount_due, '0', totals_decimals()) < 0 ? lang('Sales.change_due') : lang('Sales.amount_due')) ?></div>
                    <div class="pm-co-amount" data-pm-due><?= to_currency((string) abs((float) $amount_due)) ?></div>
                    <div class="pm-co-label"><?= esc(lang('Sales.pos_of_total', [to_currency((string) $total)])) ?></div>
                </div>
                <div class="pm-co-card">
                    <div class="pm-co-label"><?= esc(lang('Sales.pos_paid_so_far')) ?></div>
                    <div class="pm-co-amount"><?= to_currency((string) $payments_total) ?></div>
                    <div class="pm-co-label"><?= esc(lang('Sales.pos_payment_count', [count($payments)])) ?></div>
                </div>
            </div>

            <?= form_open('sales/addPayment', ['id' => 'pm-payment-form', 'class' => 'pm-co-pay', 'autocomplete' => 'off']) ?>
                <div>
                    <div class="pm-co-section"><?= esc(lang('Sales.pos_payment_method')) ?></div>
                    <div class="pm-methods" role="radiogroup" aria-label="<?= esc(lang('Sales.pos_payment_method'), 'attr') ?>">
                        <?php foreach ($payment_options as $paymentKey => $paymentLabel): ?>
                            <button type="button" role="radio" class="pm-method" aria-checked="false" data-pm-method="<?= esc((string) $paymentKey, 'attr') ?>"<?= $payments_cover_total && $pos_mode ? ' disabled' : '' ?>>
                                <span class="pm-method-name"><?= esc($paymentLabel) ?></span>
                                <span class="pm-method-hint"><?= esc($paymentHints[$paymentKey] ?? '') ?></span>
                            </button>
                        <?php endforeach; ?>
                    </div>
                    <input type="hidden" name="payment_type" value="<?= esc((string) $selected_payment_type, 'attr') ?>">
                </div>

                <div class="pm-tender">
                    <div class="pm-tender-left">
                        <label class="pm-field">
                            <span data-pm-amount-label><?= esc(lang('Sales.amount_tendered')) ?></span>
                            <input class="pm-amount" id="amount_tendered" name="amount_tendered" type="text" inputmode="decimal" value="<?= esc(to_currency_no_money((string) $amount_due), 'attr') ?>"<?= $payments_cover_total && $pos_mode ? ' disabled' : '' ?>>
                        </label>
                        <label class="pm-field pm-reference" hidden>
                            <span><?= esc(lang('Sales.reference_code')) ?></span>
                            <input class="pm-input" id="reference_code" name="reference_code" type="text" disabled>
                        </label>
                        <div class="pm-quick"></div>
                        <div class="pm-change" hidden>
                            <span><?= esc(lang('Sales.pos_change_to_give')) ?></span><span data-pm-change></span>
                        </div>
                        <button type="submit" class="pm-add-payment" id="add_payment_button"<?= $payments_cover_total && $pos_mode ? ' disabled' : '' ?>><?= esc(lang('Sales.add_payment')) ?></button>
                    </div>
                    <div class="pm-keypad">
                        <?php foreach (['1', '2', '3', '4', '5', '6', '7', '8', '9', '00', '0'] as $digit): ?>
                            <button type="button" data-pm-digit="<?= $digit ?>"><?= $digit ?></button>
                        <?php endforeach; ?>
                        <button type="button" data-pm-digit="back" aria-label="<?= esc(lang('Sales.pos_delete_digit'), 'attr') ?>">⌫</button>
                    </div>
                </div>
            <?= form_close() ?>
        </section>

        <aside class="pm-co-side" aria-label="<?= esc(lang('Sales.pos_receipt'), 'attr') ?>">
            <div class="pm-card">
                <div class="pm-card-title"><?= esc(lang('Sales.pos_payments')) ?></div>
                <table class="pm-pay-table">
                    <thead>
                        <tr>
                            <th scope="col"><?= esc(lang('Sales.payment_type')) ?></th>
                            <th scope="col" class="pm-c-total"><?= esc(lang('Sales.payment_amount')) ?></th>
                            <th scope="col" class="pm-c-total"><span class="pm-sr-only"><?= esc(lang('Common.delete')) ?></span></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($payments as $paymentId => $payment): ?>
                            <tr>
                                <td><div class="pm-strong"><?= esc($payment['payment_type']) ?></div></td>
                                <td class="pm-c-total pm-strong"><?= to_currency($payment['payment_amount']) ?></td>
                                <td class="pm-c-total">
                                    <button type="button" class="pm-remove" data-pm-action="delete-payment" data-payment="<?= esc(base64url_encode((string) $paymentId), 'attr') ?>"
                                        aria-label="<?= esc(lang('Common.delete') . ' ' . $payment['payment_type'], 'attr') ?>">×</button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <tr class="pm-pending" hidden>
                            <td><div class="pm-muted pm-strong" data-pm-pending-label></div></td>
                            <td class="pm-c-total pm-muted" data-pm-pending-amount></td>
                            <td></td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div class="pm-card pm-options">
                <div class="pm-card-title"><?= esc(lang('Sales.pos_receipt')) ?></div>
                <label class="pm-option">
                    <span><?= esc(lang('Sales.print_after_sale')) ?></span>
                    <input type="checkbox" id="sales_print_after_sale" name="sales_print_after_sale" value="1"<?= $print_after_sale ? ' checked' : '' ?>>
                </label>
                <?php if (! empty($customer_email)): ?>
                    <label class="pm-option">
                        <span><?= esc(lang('Sales.email_receipt')) ?></span>
                        <input type="checkbox" id="email_receipt" name="email_receipt" value="1"<?= $email_receipt ? ' checked' : '' ?>>
                    </label>
                <?php endif; ?>
                <?php if ($mode === 'sale_work_order'): ?>
                    <label class="pm-option">
                        <span><?= esc(lang('Sales.include_prices')) ?></span>
                        <input type="checkbox" id="price_work_orders" name="price_work_orders" value="1"<?= $price_work_orders ? ' checked' : '' ?>>
                    </label>
                <?php endif; ?>
                <?php if ($mode === 'sale_invoice' && $config['invoice_enable']): ?>
                    <label class="pm-field pm-field-sm">
                        <span><?= esc(lang('Sales.invoice_enable')) ?></span>
                        <input class="pm-input" id="sales_invoice_number" name="sales_invoice_number" type="text" value="<?= esc((string) $invoice_number, 'attr') ?>">
                    </label>
                <?php endif; ?>
                <label class="pm-field pm-field-sm">
                    <span><?= esc(lang('Common.comments')) ?></span>
                    <textarea id="comment" name="comment" rows="2" placeholder="<?= esc(lang('Sales.pos_comment_placeholder'), 'attr') ?>"><?= esc($comment) ?></textarea>
                </label>
            </div>

            <button type="button" class="pm-complete" id="finish_sale_button" data-pm-action="complete"<?= $completeEnabled ? '' : ' disabled' ?>><?= esc($completeLabel . ' · ' . to_currency((string) $total)) ?></button>
            <?php if (! $canCompleteSale && $cartCount > 0 && (! $pos_mode || $hasDuePayment) && ! $hasCustomer): ?>
                <div class="pm-co-note"><?= esc(lang('Sales.select_customer') . ' ' . lang('Sales.customer_required')) ?></div>
            <?php endif; ?>
        </aside>
    </div>
</div>
