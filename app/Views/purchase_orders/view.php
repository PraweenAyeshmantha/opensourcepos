<?php
/**
 * One purchase order. A draft is a form; from the moment it is sent, the lines are read-only.
 *
 * @var array                                $order
 * @var App\Models\Enums\PurchaseOrderStatus $status
 * @var string|null                          $error
 * @var string|null                          $success
 * @var string                               $created_by
 * @var string                               $supplier_email
 * @var array                                $receivings
 * @var array<int, string>                   $stock_locations
 * @var bool                                 $can_receive
 * @var bool                                 $receiving_in_progress
 */

use App\Models\Enums\PurchaseOrderStatus;

$orderId   = (int) $order['purchase_order_id'];
$isDraft   = $status === PurchaseOrderStatus::Draft;
$isOpen    = $status->isOpen();
$jsonFlags = JSON_HEX_TAG | JSON_HEX_AMP;
$noEmail   = $supplier_email === '' || $supplier_email === null;
$emailHint = $noEmail ? lang('Purchase_orders.no_supplier_email') : $supplier_email;
?>

<?= view('partial/header') ?>

<div class="pl-page" id="purchase_order">
    <?= view('purchase_orders/messages', ['error' => $error, 'success' => $success]) ?>

    <div id="title_bar" class="pl-head print_hide">
        <div>
            <h1 class="pl-title">PO <?= $orderId ?> <span class="pl-tag <?= $status->tagClass() ?>" id="order_status"><?= esc($status->label()) ?></span></h1>
            <p class="pl-sub"><?= esc($order['company_name']) ?></p>
        </div>
        <div class="pl-head-actions">
            <a class="btn pl-btn" href="<?= site_url('purchase_orders') ?>"><?= lang('Purchase_orders.back_to_list') ?></a>
            <a class="btn pl-btn" href="<?= site_url("purchase_orders/document/{$orderId}") ?>" target="_blank" rel="noopener"><?= lang('Common.print') ?></a>
            <a class="btn pl-btn" href="<?= site_url("purchase_orders/pdf/{$orderId}") ?>"><?= lang('Purchase_orders.download_pdf') ?></a>
            <?php if ($status->canBecome(PurchaseOrderStatus::Cancelled)) { ?>
                <?= form_open("purchase_orders/cancel/{$orderId}", ['class' => 'pl-inline-form', 'data-confirm' => lang('Purchase_orders.confirm_cancel')]) ?>
                    <button type="submit" class="btn pl-btn pl-btn-danger" id="cancel_order"><?= lang('Purchase_orders.cancel_order') ?></button>
                <?= form_close() ?>
            <?php } ?>
            <?php if ($isOpen) { ?>
                <?= form_open("purchase_orders/email/{$orderId}", ['class' => 'pl-inline-form']) ?>
                    <button type="submit" class="btn pl-btn" id="email_order" title="<?= esc($emailHint, 'attr') ?>"<?= $noEmail ? ' disabled' : '' ?>><?= lang('Purchase_orders.email_again') ?></button>
                <?= form_close() ?>
            <?php } ?>
            <?php if ($can_receive) { ?>
                <?= form_open('receivings/selectPurchaseOrder', ['class' => 'pl-inline-form'] + ($receiving_in_progress ? ['data-confirm' => lang('Receivings.confirm_replace_cart')] : [])) ?>
                    <?= form_hidden('purchase_order_id', (string) $orderId) ?>
                    <button type="submit" class="btn pl-btn pl-btn-primary" id="receive_order"><?= lang('Purchase_orders.receive') ?></button>
                <?= form_close() ?>
            <?php } ?>
        </div>
    </div>

    <div class="pl-card">
        <div class="pl-card-row">
            <dl class="pl-facts">
                <div><dt><?= lang('Suppliers.supplier') ?></dt><dd><?= esc($order['company_name']) ?></dd></div>
                <div><dt><?= lang('Purchase_orders.created_at') ?></dt><dd><?= esc(to_datetime(strtotime($order['created_at']))) ?></dd></div>
                <div><dt><?= lang('Purchase_orders.created_by') ?></dt><dd><?= esc($created_by) ?></dd></div>
                <?php if ($order['sent_at'] !== null) { ?>
                    <div><dt><?= lang('Purchase_orders.sent_at') ?></dt><dd><?= esc(to_datetime(strtotime($order['sent_at']))) ?></dd></div>
                <?php } ?>
            </dl>
        </div>
    </div>

    <?php if ($isDraft) { ?>
        <?= form_open("purchase_orders/save/{$orderId}", ['id' => 'purchase_order_form']) ?>
            <div class="pl-card">
                <div class="pl-card-row">
                    <div class="pl-add-line">
                        <label class="sr-only" for="add_item"><?= lang('Purchase_orders.add_item') ?></label>
                        <input type="text" id="add_item" class="form-control" autocomplete="off" placeholder="<?= esc(lang('Purchase_orders.add_item'), 'attr') ?>">
                        <?php if (count($stock_locations) > 1) { ?>
                            <?= form_dropdown('', esc($stock_locations), '', ['id' => 'add_location', 'class' => 'form-control', 'aria-label' => lang('Purchase_orders.location')]) ?>
                        <?php } ?>
                    </div>
                </div>
                <div class="table-responsive">
                    <table class="pl-lines" id="order_lines">
                        <thead>
                            <tr>
                                <th><?= lang('Items.item_number') ?></th>
                                <th><?= lang('Items.name') ?></th>
                                <th><?= lang('Purchase_orders.location') ?></th>
                                <th class="pl-number"><?= lang('Purchase_orders.quantity') ?></th>
                                <th class="pl-number"><?= lang('Items.cost_price') ?></th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($order['lines'] as $index => $line) { ?>
                                <tr data-line="<?= esc($line['id'], 'attr') ?>">
                                    <td><span class="pl-id"><?= esc($line['item_number'] ?? '') ?></span></td>
                                    <td>
                                        <span class="pl-strong"><?= esc($line['name']) ?></span>
                                        <?= form_hidden("lines[{$index}][item_id]", (string) $line['item_id']) ?>
                                        <?= form_hidden("lines[{$index}][location_id]", (string) $line['location_id']) ?>
                                    </td>
                                    <td><?= esc($stock_locations[$line['location_id']] ?? '') ?></td>
                                    <td class="pl-number"><input type="text" inputmode="decimal" class="form-control" name="lines[<?= $index ?>][quantity]" value="<?= esc($line['quantity_input'] ?? to_quantity_decimals($line['quantity']), 'attr') ?>" aria-label="<?= esc(lang('Purchase_orders.quantity') . ' ' . $line['name'], 'attr') ?>"></td>
                                    <td class="pl-number"><input type="text" inputmode="decimal" class="form-control" name="lines[<?= $index ?>][cost_price]" value="<?= esc($line['cost_input'] ?? to_currency_no_money($line['cost_price']), 'attr') ?>" aria-label="<?= esc(lang('Items.cost_price') . ' ' . $line['name'], 'attr') ?>"></td>
                                    <td class="pl-number"><button type="button" class="pl-row-remove" title="<?= esc(lang('Common.remove'), 'attr') ?>" aria-label="<?= esc(lang('Common.remove') . ' ' . $line['name'], 'attr') ?>">&times;</button></td>
                                </tr>
                            <?php } ?>
                        </tbody>
                    </table>
                </div>
                <div class="pl-card-row">
                    <span class="pl-total"><?= lang('Purchase_orders.total') ?>: <span id="order_total"><?= to_currency($order['total']) ?></span></span>
                    <div class="pl-head-actions">
                        <button type="submit" class="btn pl-btn" name="next" value="save"><?= lang('Purchase_orders.save_draft') ?></button>
                        <button type="submit" class="btn pl-btn" name="next" value="sent" id="mark_sent"><?= lang('Purchase_orders.mark_sent') ?></button>
                        <button type="submit" class="btn pl-btn pl-btn-primary" name="next" value="email" id="email_order" title="<?= esc($emailHint, 'attr') ?>"<?= $noEmail ? ' disabled' : '' ?>><?= lang('Purchase_orders.email_supplier') ?></button>
                    </div>
                </div>
            </div>
        <?= form_close() ?>
        <?php if ($noEmail) { ?><p class="pl-sub"><?= lang('Purchase_orders.no_supplier_email') ?></p><?php } ?>
    <?php } else { ?>
        <div class="pl-card">
            <div class="table-responsive">
                <table class="pl-lines" id="order_lines">
                    <thead>
                        <tr>
                            <th><?= lang('Items.item_number') ?></th>
                            <th><?= lang('Items.name') ?></th>
                            <th><?= lang('Purchase_orders.location') ?></th>
                            <th class="pl-number"><?= lang('Purchase_orders.ordered') ?></th>
                            <th class="pl-number"><?= lang('Purchase_orders.received') ?></th>
                            <th class="pl-number"><?= lang('Purchase_orders.outstanding') ?></th>
                            <th class="pl-number"><?= lang('Items.cost_price') ?></th>
                            <th class="pl-number"><?= lang('Purchase_orders.total') ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($order['lines'] as $line) { ?>
                            <tr>
                                <td><span class="pl-id"><?= esc($line['item_number'] ?? '') ?></span></td>
                                <td><span class="pl-strong"><?= esc($line['name']) ?></span></td>
                                <td><?= esc($line['location_name']) ?></td>
                                <td class="pl-number"><?= to_quantity_decimals($line['quantity']) ?></td>
                                <td class="pl-number"><?= to_quantity_decimals($line['received']) ?></td>
                                <td class="pl-number<?= $line['outstanding'] === '0' ? '' : ' pl-strong' ?>"><?= to_quantity_decimals($line['outstanding']) ?></td>
                                <td class="pl-number"><?= to_currency($line['cost_price']) ?></td>
                                <td class="pl-number"><?= to_currency(bcmul($line['quantity'], $line['cost_price'], 5)) ?></td>
                            </tr>
                        <?php } ?>
                    </tbody>
                </table>
            </div>
            <div class="pl-card-row">
                <span class="pl-total"><?= lang('Purchase_orders.total') ?>: <?= to_currency($order['total']) ?></span>
            </div>
        </div>
    <?php } ?>

    <?php if ($receivings !== []) { ?>
        <div class="pl-card" id="order_receivings">
            <table class="pl-lines">
                <thead>
                    <tr>
                        <th><?= lang('Purchase_orders.linked_receivings') ?></th>
                        <th><?= lang('Common.date') ?></th>
                        <th><?= lang('Receivings.reference') ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($receivings as $receiving) { ?>
                        <tr>
                            <td><span class="pl-id">RECV <?= (int) $receiving['receiving_id'] ?></span></td>
                            <td><?= esc(to_datetime(strtotime($receiving['receiving_time']))) ?></td>
                            <td><?= esc($receiving['reference'] ?? '') ?></td>
                        </tr>
                    <?php } ?>
                </tbody>
            </table>
        </div>
    <?php } ?>
</div>

<script type="text/javascript">
    $(document).ready(function() {
        $('form[data-confirm]').on('submit', function() {
            return confirm($(this).attr('data-confirm'));
        });

        <?php if ($isDraft) { ?>
        const $form = $('#purchase_order_form');
        const $body = $('#order_lines tbody');
        const locations = <?= json_encode($stock_locations, $jsonFlags | JSON_FORCE_OBJECT) ?>;
        const labels = {
            quantity: <?= json_encode(lang('Purchase_orders.quantity'), $jsonFlags) ?>,
            cost: <?= json_encode(lang('Items.cost_price'), $jsonFlags) ?>,
            remove: <?= json_encode(lang('Common.remove'), $jsonFlags) ?>
        };
        let nextIndex = $body.children().length;
        let edited = <?= json_encode(! empty($error)) ?>;

        // The total is that of the saved lines, so an edit greys it out until the next save.
        const markEdited = function() {
            edited = true;
            $('#order_total').addClass('pl-none');
        };

        const input = function(field, value, label) {
            return $('<input type="text" inputmode="decimal" class="form-control">')
                .attr({name: 'lines[' + nextIndex + '][' + field + ']', 'aria-label': label})
                .val(value);
        };

        const addLine = function(line) {
            const $row = $('<tr></tr>').attr('data-line', line.id);
            $('<td></td>').append($('<span class="pl-id"></span>').text(line.item_number)).appendTo($row);
            $('<td></td>').append(
                $('<span class="pl-strong"></span>').text(line.name),
                $('<input type="hidden">').attr('name', 'lines[' + nextIndex + '][item_id]').val(line.item_id),
                $('<input type="hidden">').attr('name', 'lines[' + nextIndex + '][location_id]').val(line.location_id)
            ).appendTo($row);
            $('<td></td>').text(locations[line.location_id] || '').appendTo($row);
            $('<td class="pl-number"></td>').append(input('quantity', line.quantity, labels.quantity + ' ' + line.name)).appendTo($row);
            $('<td class="pl-number"></td>').append(input('cost_price', line.cost_price, labels.cost + ' ' + line.name)).appendTo($row);
            $('<td class="pl-number"></td>').append(
                $('<button type="button" class="pl-row-remove">&times;</button>').attr({title: labels.remove, 'aria-label': labels.remove + ' ' + line.name})
            ).appendTo($row);
            nextIndex++;
            $body.append($row);
            markEdited();
            $row.find('input[inputmode]').first().trigger('focus').trigger('select');
        };

        $('#add_item').autocomplete({
            source: 'purchase_orders/itemSearch',
            minChars: 0,
            delay: 10,
            autoFocus: false,
            select: function(event, ui) {
                const locationId = $('#add_location').val() || Object.keys(locations)[0];
                const $existing = $body.children('[data-line="' + ui.item.value + '-' + locationId + '"]');
                $(this).val('');
                if ($existing.length > 0) {
                    $existing.find('input[inputmode]').first().trigger('focus').trigger('select');
                    return false;
                }
                $.get('purchase_orders/lineInfo/' + encodeURIComponent(ui.item.value) + '/' + locationId, function(response) {
                    response.success ? addLine(response) : $.notify(response.message, {type: 'danger'});
                }, 'json');
                return false;
            }
        }).on('keydown', function(event) {
            if (event.key === 'Enter') {
                event.preventDefault();
            }
        });

        $body.on('input', 'input', markEdited).on('click', '.pl-row-remove', function() {
            $(this).closest('tr').remove();
            markEdited();
        });

        $form.on('submit', function() {
            edited = false;
        });
        $(window).on('beforeunload', function() {
            return edited ? '' : undefined;
        });
        <?php } ?>
    });
</script>

<?= view('partial/footer') ?>
