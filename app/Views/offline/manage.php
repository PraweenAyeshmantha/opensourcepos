<?php
/**
 * Sales made while a computer was offline, and what to check about them.
 *
 * @var list<object> $sales
 * @var int          $toCheck
 * @var int          $limit
 */
?>

<?= view('partial/header') ?>

<div class="pl-page" id="offline_sales">
    <?= view('purchase_orders/messages', ['error' => null, 'success' => null]) ?>

    <div id="title_bar" class="pl-head print_hide">
        <div>
            <h1 class="pl-title"><?= lang('Offline.title') ?> <span class="pl-count" id="offline_to_check"><?= lang('Offline.to_check', [$toCheck]) ?></span></h1>
            <p class="pl-sub"><?= lang('Offline.subtitle') ?></p>
        </div>
        <div class="pl-head-actions">
            <a class="btn pl-btn" href="<?= site_url('sales') ?>"><?= lang('Offline.register') ?></a>
        </div>
    </div>

    <div class="pl-card">
        <div class="table-responsive">
            <table class="pl-lines" id="offline_sales_table">
                <thead>
                    <tr>
                        <th><?= lang('Offline.number') ?></th>
                        <th><?= lang('Offline.sale') ?></th>
                        <th><?= lang('Offline.made_at') ?></th>
                        <th><?= lang('Offline.computer') ?></th>
                        <th><?= lang('Offline.cashier') ?></th>
                        <th><?= lang('Offline.to_look_at') ?></th>
                        <th class="print_hide"></th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($sales === []) { ?>
                        <tr><td colspan="7"><span class="pl-none"><?= lang('Offline.none') ?></span></td></tr>
                    <?php } ?>
                    <?php foreach ($sales as $sale) { ?>
                        <?php $flags = $sale->flags === '' ? [] : explode(',', $sale->flags); ?>
                        <tr data-offline-sale="<?= (int) $sale->offline_sale_id ?>">
                            <td><span class="pl-strong"><?= esc($sale->offline_number) ?></span></td>
                            <td>
                                <?php if ($sale->sale_id === null) { ?>
                                    <span class="pl-tag pl-tag-danger"><?= lang('Offline.held') ?></span>
                                <?php } else { ?>
                                    <a href="<?= site_url('sales/receipt/' . (int) $sale->sale_id) ?>">POS <?= (int) $sale->sale_id ?></a>
                                <?php } ?>
                            </td>
                            <td>
                                <?= $sale->made_at === null ? '—' : esc(to_datetime(strtotime($sale->made_at))) ?>
                                <div class="pl-sub"><?= lang('Offline.received_at') ?> <?= esc(to_datetime(strtotime($sale->received_at))) ?></div>
                            </td>
                            <td><?= esc($sale->device) ?> <span class="pl-sub"><?= esc((string) $sale->code) ?></span></td>
                            <td><?= esc((string) $sale->cashier) ?></td>
                            <td>
                                <?php foreach ($flags as $flag) { ?>
                                    <div><?= lang('Offline.flag_' . $flag) ?></div>
                                <?php } ?>
                                <?php foreach (['typed_price', 'one_off'] as $note) { ?>
                                    <?php if ($sale->{'has_' . $note}) { ?>
                                        <div class="pl-sub"><?= lang('Offline.note_' . $note) ?></div>
                                    <?php } ?>
                                <?php } ?>
                                <?php if ($sale->sale_id === null) { ?>
                                    <div><?= lang($sale->held_reason === 'item' ? 'Offline.held_item' : 'Offline.held_other') ?></div>
                                <?php } ?>
                                <?php if ($sale->checked_at !== null) { ?>
                                    <div class="pl-sub"><?= esc(lang('Offline.checked', [(string) $sale->checker])) ?></div>
                                <?php } ?>
                            </td>
                            <td class="pl-number print_hide">
                                <?php if ($sale->sale_id === null) { ?>
                                    <?= form_open('offline_sales/retry/' . (int) $sale->offline_sale_id, ['class' => 'pl-inline-form']) ?>
                                        <button type="submit" class="btn pl-btn btn-xs"><?= lang('Offline.retry') ?></button>
                                    <?= form_close() ?>
                                <?php } elseif ($flags !== [] && $sale->checked_at === null) { ?>
                                    <?= form_open('offline_sales/check/' . (int) $sale->offline_sale_id, ['class' => 'pl-inline-form']) ?>
                                        <button type="submit" class="btn pl-btn btn-xs"><?= lang('Offline.mark_checked') ?></button>
                                    <?= form_close() ?>
                                <?php } ?>
                            </td>
                        </tr>
                    <?php } ?>
                </tbody>
            </table>
        </div>
        <?php if (count($sales) === $limit) { ?>
            <p class="pl-sub"><?= lang('Offline.latest_only', [$limit]) ?></p>
        <?php } ?>
    </div>

    <div class="pl-card print_hide">
        <div class="pl-card-row">
            <?= form_open_multipart('offline_sales/load', ['class' => 'pl-add-line', 'id' => 'offline_load_form']) ?>
                <label for="offline_copy"><?= lang('Offline.load') ?></label>
                <input type="file" id="offline_copy" name="copy" accept="application/json,.json" required>
                <button type="submit" class="btn pl-btn"><?= lang('Common.submit') ?></button>
            <?= form_close() ?>
        </div>
        <p class="pl-sub"><?= lang('Offline.load_help') ?></p>
    </div>
</div>

<?= view('partial/footer') ?>
