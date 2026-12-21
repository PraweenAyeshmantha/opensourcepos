<?php
/**
 * Home and Office tile of the module. Its icon is drawn here because the other tiles' icons are copied from an
 * npm package when the assets are built.
 *
 * @var int|null $lowStockCount
 */
?>

<div class="module_item" title="<?= esc(lang('Module.purchase_orders_desc'), 'attr') ?>">
    <div class="module-icon">
        <a href="<?= base_url('purchase_orders') ?>" aria-hidden="true" tabindex="-1">
            <svg width="64" height="64" viewBox="0 0 64 64" aria-hidden="true">
                <circle cx="32" cy="32" r="32" fill="#76C2AF"></circle>
                <path d="M20 16h24a2 2 0 0 1 2 2v32a2 2 0 0 1-2 2H20a2 2 0 0 1-2-2V18a2 2 0 0 1 2-2z" fill="#231F20" opacity=".2"></path>
                <path d="M20 14h24a2 2 0 0 1 2 2v32a2 2 0 0 1-2 2H20a2 2 0 0 1-2-2V16a2 2 0 0 1 2-2z" fill="#fff"></path>
                <path d="M26 11h12v6H26z" fill="#4F5D73"></path>
                <path d="M24 25h16M24 32h16M24 39h9" stroke="#77B3D4" stroke-width="3" stroke-linecap="round"></path>
            </svg>
        </a>
        <?php if (! empty($lowStockCount)) { ?>
            <a class="module-badge" id="low-stock-badge" href="<?= base_url('purchase_orders/lowStock') ?>" title="<?= esc(lang('Purchase_orders.low_stock_count', [$lowStockCount]), 'attr') ?>" aria-label="<?= esc(lang('Purchase_orders.low_stock_count', [$lowStockCount]), 'attr') ?>"><?= $lowStockCount > 999 ? '999+' : $lowStockCount ?></a>
        <?php } ?>
    </div>
    <a href="<?= base_url('purchase_orders') ?>"><?= lang('Module.purchase_orders') ?></a>
</div>
