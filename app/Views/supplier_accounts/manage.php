<?php
/**
 * Suppliers the store owes, or who hold a cheque that has not cleared.
 *
 * @var list<array<string, mixed>> $accounts
 * @var string                     $search
 * @var string                     $total
 * @var string                     $pendingTotal
 * @var int                        $attention_count
 */
?>

<?= view('partial/header') ?>

<div class="pl-page" id="supplier_accounts">
    <?= view('purchase_orders/messages', ['error' => null, 'success' => null]) ?>

    <div id="title_bar" class="pl-head print_hide">
        <div>
            <h1 class="pl-title"><?= lang('Supplier_accounts.title') ?> <span class="pl-count"><?= count($accounts) ?></span></h1>
            <p class="pl-sub">
                <?= lang('Supplier_accounts.you_owe') ?>: <strong id="owed_total"><?= to_currency($total) ?></strong>
                · <?= lang('Supplier_accounts.pending_cheques') ?>: <strong id="pending_total"><?= to_currency($pendingTotal) ?></strong>
            </p>
        </div>
        <div class="pl-head-actions">
            <a class="btn pl-btn" href="<?= site_url('suppliers') ?>"><?= lang('Module.suppliers') ?></a>
            <a class="btn pl-btn" href="<?= site_url('supplier_accounts/cheques') ?>">
                <?= lang('Supplier_accounts.cheques') ?>
                <?php if ($attention_count > 0) { ?><span class="pl-count" title="<?= esc(lang('Supplier_accounts.cheque_attention', [$attention_count]), 'attr') ?>"><?= $attention_count ?></span><?php } ?>
            </a>
            <button type="button" class="btn pl-btn" onclick="window.print()"><?= lang('Common.print') ?></button>
        </div>
    </div>

    <div class="pl-card">
        <div class="pl-card-row print_hide">
            <form method="get" action="<?= site_url('supplier_accounts') ?>" class="pl-add-line" role="search">
                <label class="sr-only" for="account_search"><?= lang('Supplier_accounts.search') ?></label>
                <input type="search" id="account_search" name="search" class="form-control" value="<?= esc($search, 'attr') ?>" placeholder="<?= esc(lang('Supplier_accounts.search'), 'attr') ?>">
                <button type="submit" class="btn pl-btn"><?= lang('Common.search') ?></button>
            </form>
        </div>
        <div class="table-responsive">
            <table class="pl-lines" id="open_accounts">
                <thead>
                    <tr>
                        <th><?= lang('Supplier_accounts.supplier') ?></th>
                        <th><?= lang('Supplier_accounts.phone') ?></th>
                        <th class="pl-number"><?= lang('Supplier_accounts.you_owe') ?></th>
                        <th class="pl-number"><?= lang('Supplier_accounts.pending_cheques') ?></th>
                        <th><?= lang('Supplier_accounts.next_due') ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($accounts === []) { ?>
                        <tr><td colspan="5"><span class="pl-none"><?= lang('Supplier_accounts.no_accounts') ?></span></td></tr>
                    <?php } ?>
                    <?php foreach ($accounts as $row) { ?>
                        <tr>
                            <td><a class="pl-strong" href="<?= site_url('supplier_accounts/view/' . (int) $row['person_id']) ?>"><?= esc(html_entity_decode((string) $row['company_name'], ENT_QUOTES)) ?></a></td>
                            <td><?= esc($row['phone_number'] ?? '') ?></td>
                            <td class="pl-number"><?= to_currency($row['balance']) ?></td>
                            <td class="pl-number"><?= to_currency($row['pending']) ?></td>
                            <td><?= $row['next_due'] === null ? '<span class="pl-none">—</span>' : esc(to_date(strtotime($row['next_due']))) ?></td>
                        </tr>
                    <?php } ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?= view('partial/footer') ?>
