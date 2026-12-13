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

        // Cell values arrive already escaped (bootstrap-table escape option), so they are only wrapped here.
        const formatters = {
            expense_category_id: function(value) {
                return '<span class="pl-id">' + value + '</span>';
            },
            category_name: function(value) {
                return '<b>' + value + '</b>';
            },
            category_description: function(value) {
                return value ? value : '<span class="pl-none">—</span>';
            }
        };

        const headers = <?= $table_headers ?>;
        $.each(headers, function(index, column) {
            if (formatters[column.field]) {
                column.formatter = formatters[column.field];
            }
        });

        const selectedLabel = <?= json_encode(lang('Common.rows_selected', ['__COUNT__'])) ?>;

        table_support.init({
            resource: '<?= esc($controller_name) ?>',
            headers: headers,
            pageSize: <?= $config['lines_per_page'] ?>,
            uniqueId: 'expense_category_id',
            enableActions: function() {
                const count = $('#table tbody input[name="btSelectItem"]:checked').length;
                $('#pl-selected').text(selectedLabel.replace('__COUNT__', count)).prop('hidden', count === 0);
            },
            onLoadSuccess: function(response) {
                response && response.total !== undefined && $('#pl-count').text(response.total);
            }
        });

        // When any filter is clicked and the dropdown window is closed
        $('#filters').on('hidden.bs.select', function(e) {
            table_support.refresh();
        });
    });
</script>

<div class="pl-page">
    <div id="title_bar" class="pl-head print_hide">
        <div>
            <h1 class="pl-title"><?= lang('Module.expenses_categories') ?> <span id="pl-count" class="pl-count"></span></h1>
            <p class="pl-sub"><?= lang('Expenses_categories.list_subtitle') ?></p>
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
        <button id="delete" class="btn pl-btn pl-btn-danger print_hide">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 7h16M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7V4h6v3"/></svg>
            <?= lang('Common.delete') ?>
        </button>
    </div>

    <div id="table_holder">
        <table id="table"></table>
    </div>
</div>

<?= view('partial/footer') ?>
