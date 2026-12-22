<?php
/**
 * The order as the supplier sees it: the PDF attached to the email, and the print view. Uses the same style
 * sheet as the emailed invoice.
 *
 * @var array                                $order
 * @var App\Models\Enums\PurchaseOrderStatus $status
 * @var string[]                             $supplier_lines
 * @var bool                                 $show_locations
 * @var bool                                 $printable
 * @var string                               $logo
 * @var array                                $config
 */
$columns = $show_locations ? 6 : 5;
?>
<!doctype html>
<html>
    <head>
        <meta charset="utf-8">
        <title><?= esc(lang('Purchase_orders.document_title') . ' ' . $order['purchase_order_id']) ?></title>
        <link rel="icon" type="image/svg+xml" href="<?= base_url('images/favicon.svg?v=2') ?>">
        <link rel="icon" href="<?= base_url('images/favicon.ico?v=2') ?>" sizes="48x48">
        <style><?= file_get_contents(ROOTPATH . 'public/css/invoice_email.css') ?></style>
        <style>
            #items th { text-align: left; }
            #items th.number, #items td.number { text-align: right; }
            #print-bar { padding: 12px; text-align: center; }
            #print-bar button { padding: 8px 24px; font-size: 14px; }
            #status-note { margin: 0 0 12px; text-align: center; font-weight: bold; }
            @media print { #print-bar { display: none; } }
        </style>
    </head>
    <body>
        <?php if ($printable) { ?>
            <div id="print-bar"><button type="button" onclick="window.print()"><?= lang('Common.print') ?></button></div>
        <?php } ?>
        <div id="page-wrap">
            <div id="header"><?= lang('Purchase_orders.document_title') ?></div>
            <?php if (! $status->isOpen()) { ?>
                <p id="status-note"><?= esc($status->label()) ?></p>
            <?php } ?>
            <table id="info">
                <tr>
                    <td id="logo"><?= $logo ?></td>
                    <td id="customer-title">
                        <strong><?= esc($order['company_name']) ?></strong><br>
                        <?= implode('<br>', array_map(static fn (string $line): string => esc($line), $supplier_lines)) ?>
                    </td>
                </tr>
                <tr>
                    <td id="company-title">
                        <?= esc($config['company']) ?><br>
                        <?= nl2br(esc($config['address'])) ?><br>
                        <?= esc($config['phone']) ?>
                    </td>
                    <td id="meta">
                        <table id="meta-content" style="text-align: right;">
                            <tr>
                                <td class="meta-head"><?= lang('Purchase_orders.number') ?></td>
                                <td>PO <?= (int) $order['purchase_order_id'] ?></td>
                            </tr>
                            <tr>
                                <td class="meta-head"><?= lang('Common.date') ?></td>
                                <td><?= esc(to_date(strtotime($order['sent_at'] ?? $order['created_at']))) ?></td>
                            </tr>
                        </table>
                    </td>
                </tr>
            </table>

            <table id="items">
                <tr>
                    <th><?= lang('Items.item_number') ?></th>
                    <th><?= lang('Items.name') ?></th>
                    <?php if ($show_locations) { ?><th><?= lang('Purchase_orders.location') ?></th><?php } ?>
                    <th class="number"><?= lang('Purchase_orders.quantity') ?></th>
                    <th class="number"><?= lang('Items.cost_price') ?></th>
                    <th class="number"><?= lang('Purchase_orders.total') ?></th>
                </tr>
                <?php foreach ($order['lines'] as $line) { ?>
                    <tr class="item-row">
                        <td><?= esc($line['item_number'] ?? '') ?></td>
                        <td class="item-name"><?= esc($line['name']) ?></td>
                        <?php if ($show_locations) { ?><td><?= esc($line['location_name']) ?></td><?php } ?>
                        <td class="number"><?= to_quantity_decimals($line['quantity']) ?></td>
                        <td class="number"><?= to_currency($line['cost_price']) ?></td>
                        <td class="number"><?= to_currency(bcmul($line['quantity'], $line['cost_price'], 5)) ?></td>
                    </tr>
                <?php } ?>
                <tr>
                    <td colspan="<?= $columns - 1 ?>" class="total-line"><?= lang('Purchase_orders.total') ?></td>
                    <td id="total" class="total-value"><?= to_currency($order['total']) ?></td>
                </tr>
            </table>
        </div>
    </body>
</html>
