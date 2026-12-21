<?php
/**
 * Purchase order row of the receivings register: pick an open order, or see which one the cart belongs to.
 *
 * @var int|null $purchase_order_id
 * @var array    $open_purchase_orders
 * @var array    $over_receipts
 * @var array    $cart
 */
?>

<div class="panel panel-default" id="purchase_order_panel">
    <div class="panel-body form-group">
        <?php if ($purchase_order_id === null) { ?>
            <?php
            $options = [];
            foreach ($open_purchase_orders as $order) {
                $options[$order['purchase_order_id']] = "PO {$order['purchase_order_id']} – {$order['company_name']}";
            }
            ?>
            <?= form_open('receivings/selectPurchaseOrder', ['id' => 'select_purchase_order_form', 'class' => 'form-inline']) ?>
                <label for="purchase_order_id" class="control-label"><?= lang('Receivings.receive_purchase_order') ?></label>
                <?= form_dropdown('purchase_order_id', esc($options), [], ['id' => 'purchase_order_id', 'class' => 'form-control input-sm']) ?>
                <button type="submit" class="btn btn-info btn-sm"><?= lang('Receivings.load_purchase_order') ?></button>
            <?= form_close() ?>
        <?php } else { ?>
            <?= form_open('receivings/removePurchaseOrder', ['id' => 'remove_purchase_order_form', 'class' => 'form-inline']) ?>
                <span class="glyphicon glyphicon-list-alt" aria-hidden="true"></span>
                <strong><?= lang('Receivings.purchase_order_loaded', [(string) $purchase_order_id]) ?></strong>
                <button type="submit" class="btn btn-default btn-sm"><?= lang('Receivings.remove_purchase_order') ?></button>
            <?= form_close() ?>
        <?php } ?>
    </div>
</div>

<?php if ($over_receipts !== []) { ?>
    <div class="alert alert-warning" id="over_receipt_warning" role="alert">
        <strong><?= lang('Receivings.over_receipt_warning') ?></strong>
        <ul class="list-unstyled">
            <?php foreach ($over_receipts as $line) { ?>
                <li><?= esc(lang('Receivings.over_receipt_line', [
                    $line['name'],
                    $line['location'],
                    to_quantity_decimals($line['receiving']),
                    to_quantity_decimals($line['outstanding']),
                ])) ?></li>
            <?php } ?>
        </ul>
    </div>
<?php } ?>

<?php if ($purchase_order_id === null && $cart !== []) { ?>
    <script type="text/javascript">
        $('#select_purchase_order_form').on('submit', function() {
            return confirm(<?= json_encode(lang('Receivings.confirm_replace_cart'), JSON_HEX_TAG | JSON_HEX_AMP) ?>);
        });
    </script>
<?php } ?>
