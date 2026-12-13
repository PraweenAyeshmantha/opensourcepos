<?php
/**
 * @var string $controller_name
 * @var string $table_headers
 * @var array $config
 */
?>

<?= view('partial/header') ?>

<script type="text/javascript">
    $(document).ready(function() {
        <?= view('partial/bootstrap_tables_locale') ?>

        const escapeHtml = function(text) {
            return $('<div>').text(text == null ? '' : String(text)).html();
        };

        const tint = function(name) {
            let hash = 0;
            for (let i = 0; i < name.length; i++) {
                hash = (hash * 31 + name.charCodeAt(i)) >>> 0;
            }
            return 'pl-tint-' + (hash % 6 + 1);
        };

        const orDash = function(value) {
            return value === '' || value == null ? '<span class="pl-none">—</span>' : value;
        };

        const kitIcon = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3l9 5-9 5-9-5zM3 13l9 5 9-5"/></svg>';

        const headers = <?= $table_headers ?>;
        $.each(headers, function(index, column) {
            switch (column.field) {
                case 'item_kit_id':
                case 'item_kit_number':
                    column.formatter = function(value) {
                        return value === '' || value == null ? orDash(value) : '<span class="pl-id">' + value + '</span>';
                    };
                    break;
                case 'name':
                    column.formatter = function(value, row) {
                        const name = String(row.name || '');
                        return '<span class="pl-name"><span class="pl-thumb ' + tint(name) + '">' + kitIcon + '</span>' + escapeHtml(name) + '</span>';
                    };
                    break;
                case 'description':
                    column.formatter = orDash;
                    break;
                case 'total_cost_price':
                    column.align = 'right';
                    column.halign = 'right';
                    break;
                case 'total_unit_price':
                    column.align = 'right';
                    column.halign = 'right';
                    column.formatter = function(value) {
                        return '<span class="pl-strong">' + value + '</span>';
                    };
                    break;
            }
        });

        const selectedLabel = <?= json_encode(lang('Common.rows_selected', ['__COUNT__'])) ?>;

        table_support.init({
            resource: '<?= esc($controller_name) ?>',
            headers: headers,
            pageSize: <?= $config['lines_per_page'] ?>,
            uniqueId: 'item_kit_id',
            enableActions: function() {
                const count = $('#table tbody input[name="btSelectItem"]:checked').length;
                $('#pl-selected').text(selectedLabel.replace('__COUNT__', count)).prop('hidden', count === 0);
            },
            onLoadSuccess: function(response) {
                response && response.total !== undefined && $('#pl-count').text(response.total);
            }
        });

        $('#generate_barcodes').click(function() {
            window.open(
                'index.php/item_kits/generateBarcodes/' + table_support.selected_ids().join(':'),
                '_blank'
            );
        });
    });
</script>

<div class="pl-page">
    <div id="title_bar" class="pl-head print_hide">
        <div>
            <h1 class="pl-title"><?= lang('Module.item_kits') ?> <span id="pl-count" class="pl-count"></span></h1>
            <p class="pl-sub"><?= lang('Item_kits.list_subtitle') ?></p>
        </div>
        <div class="pl-head-actions">
            <button class="btn pl-btn pl-btn-primary modal-dlg" data-btn-submit="<?= lang('Common.submit') ?>" data-href="<?= esc("$controller_name/view") ?>" title="<?= lang(ucfirst($controller_name) . '.new') ?>">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
                <?= lang(ucfirst($controller_name) . '.new') ?>
            </button>
        </div>
    </div>

    <div id="toolbar">
        <span id="pl-selected" class="pl-selected" role="status" hidden></span>
        <button id="delete" class="btn pl-btn pl-btn-danger">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 7h16M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7V4h6v3"/></svg>
            <?= lang('Common.delete') ?>
        </button>
        <button id="generate_barcodes" class="btn pl-btn" data-href="<?= esc("$controller_name/generateBarcodes") ?>">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M4 6v12M7 6v12M10 6v12M14 6v12M17 6v12M20 6v12"/></svg>
            <?= lang('Items.generate_barcodes') ?>
        </button>
    </div>

    <div id="table_holder">
        <table id="table"></table>
    </div>
</div>

<?= view('partial/footer') ?>
