<?php
/**
 * @var string $controller_name
 * @var string $table_headers
 * @var array $filters
 * @var array $stock_locations
 * @var int $stock_location
 * @var array $config
 * @var string|null $start_date
 * @var string|null $end_date
 * @var array $selected_filters
 */

use App\Models\Employee;

$selectedFilters = $selected_filters ?? [];
?>

<?= view('partial/header') ?>

<script type="text/javascript">
    $(document).ready(function() {
        $('#generate_barcodes').click(function() {
            window.open(
                'index.php/items/generateBarcodes/' + table_support.selected_ids().join(':'),
                '_blank'
            );
        });

        $('#filters').on('hidden.bs.select', function(e) {
            table_support.refresh();
        });

        if ($('#stock_location').length) {
            $('#stock_location').on('change', function() {
                table_support.refresh();
            });
        }

        // Load the preset daterange picker
        <?= view('partial/daterangepicker') ?>

        $("#daterangepicker").on('apply.daterangepicker', function(ev, picker) {
            table_support.refresh();
        });

        // Set the beginning of time as starting date
        $('#daterangepicker').data('daterangepicker').setStartDate("<?= date($config['dateformat'], mktime(0, 0, 0, 01, 01, 2010)) ?>");
        // Update the hidden inputs with the selected dates before submitting the search data
        start_date = "<?= date('Y-m-d', mktime(0, 0, 0, 01, 01, 2010)) ?>";

        // Override dates from server if provided
        <?php if (isset($start_date) && $start_date): ?>
        start_date = "<?= esc($start_date) ?>";
        <?php endif; ?>
        <?php if (isset($end_date) && $end_date): ?>
        end_date = "<?= esc($end_date) ?>";
        <?php endif; ?>

        <?php
        echo view('partial/bootstrap_tables_locale');
        $employee = model(Employee::class);
        ?>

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

        const initialsOf = function(name) {
            const words = name.trim().split(/\s+/);
            return ((words[0] || '').charAt(0) + (words.length > 1 ? words[1].charAt(0) : '')).toUpperCase();
        };

        const orDash = function(value) {
            return value === '' || value == null ? '<span class="pl-none">—</span>' : value;
        };

        // The picture cell is built by the server; without one, the item's initials stand in, as on the register.
        const nameFormatter = function(value, row) {
            const name = String(row.name || '');
            const art = row.item_pic
                ? '<span class="pl-thumb">' + row.item_pic + '</span>'
                : '<span class="pl-thumb ' + tint(name) + '" data-initials="' + escapeHtml(initialsOf(name)).replace(/"/g, '&quot;') + '" aria-hidden="true"></span>';
            return '<span class="pl-name">' + art + escapeHtml(name) + '</span>';
        };

        const headers = $.grep(<?= $table_headers ?>, function(column) {
            return column.field !== 'item_pic';
        });
        $.each(headers, function(index, column) {
            switch (column.field) {
                case 'items.item_id':
                case 'item_number':
                    column.formatter = function(value) {
                        return value === '' || value == null ? orDash(value) : '<span class="pl-id">' + value + '</span>';
                    };
                    break;
                case 'name':
                    column.formatter = nameFormatter;
                    break;
                case 'category':
                    column.formatter = function(value) {
                        return value ? '<span class="pl-tag">' + value + '</span>' : orDash(value);
                    };
                    break;
                case 'company_name':
                    column.formatter = orDash;
                    break;
                case 'cost_price':
                case 'tax_percents':
                    column.align = 'right';
                    column.halign = 'right';
                    break;
                case 'unit_price':
                    column.align = 'right';
                    column.halign = 'right';
                    column.formatter = function(value) {
                        return '<span class="pl-strong">' + value + '</span>';
                    };
                    break;
                case 'quantity':
                    column.align = 'right';
                    column.halign = 'right';
                    column.formatter = function(value) {
                        const text = String(value == null ? '' : value);
                        const empty = /^-/.test(text) || !/[1-9]/.test(text);
                        return '<span class="' + (empty ? 'pl-qty-low' : 'pl-strong') + '">' + text + '</span>';
                    };
                    break;
            }
        });

        const selectedLabel = <?= json_encode(lang('Common.rows_selected', ['__COUNT__'])) ?>;

        table_support.init({
            employee_id: <?= $employee->get_logged_in_employee_info()->person_id ?>,
            resource: '<?= esc($controller_name) ?>',
            headers: headers,
            pageSize: <?= $config['lines_per_page'] ?>,
            uniqueId: 'items.item_id',
            queryParams: function() {
                return $.extend(arguments[0], {
                    "start_date": start_date,
                    "end_date": end_date,
                    "stock_location": $("#stock_location").val(),
                    "filters": $("#filters").val()
                });
            },
            enableActions: function() {
                const count = $('#table tbody input[name="btSelectItem"]:checked').length;
                $('#pl-selected').text(selectedLabel.replace('__COUNT__', count)).prop('hidden', count === 0);
            },
            onLoadSuccess: function(response) {
                response && response.total !== undefined && $('#pl-count').text(response.total);
                $('a.rollover').imgPreview({
                    imgCSS: {
                        width: 200
                    },
                    distanceFromCursor: {
                        top: 10,
                        left: -210
                    }
                })
            }
        });

        // The filter strip sits inside the table card, under the toolbar. It stays out of #toolbar, whose buttons
        // table_support disables while no row is selected.
        $('#pl-filters').insertAfter('#table_holder .fixed-table-toolbar');

        // Each chip toggles one option of the original multiselect, which still carries the filters.
        const $filters = $('#filters');
        $('#pl-filters').on('click', '.pl-chip', function() {
            const $chip = $(this);
            const $option = $filters.find('option').filter(function() {
                return this.value === $chip.attr('data-filter');
            });
            const selected = !$option.prop('selected');
            $option.prop('selected', selected);
            $chip.attr('aria-pressed', String(selected));
            $filters.selectpicker('refresh');
            $filters.trigger('hidden.bs.select');
        });
    });
</script>

<?= view('partial/table_filter_persistence', ['additional_params' => ['stock_location']]) ?>

<div class="pl-page">
    <div id="title_bar" class="pl-head print_hide">
        <div>
            <h1 class="pl-title"><?= lang('Module.items') ?> <span id="pl-count" class="pl-count"></span></h1>
            <p class="pl-sub"><?= lang('Items.list_subtitle') ?></p>
        </div>
        <div class="pl-head-actions">
            <a class="btn pl-btn" href="<?= site_url('promotions') ?>"><?= esc(lang('Promotions.title')) ?></a>
            <button class="btn pl-btn modal-dlg" data-btn-submit="<?= lang('Common.submit') ?>" data-href="<?= "$controller_name/csvImport" ?>" title="<?= lang('Items.import_items_csv') ?>">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 15V4M7 9l5-5 5 5M5 20h14"/></svg>
                <?= lang('Common.import_csv') ?>
            </button>
            <button class="btn pl-btn pl-btn-primary modal-dlg" data-btn-new="<?= lang('Common.new') ?>" data-btn-submit="<?= lang('Common.submit') ?>" data-href="<?= "$controller_name/view" ?>" title="<?= lang(ucfirst($controller_name) . '.new') ?>">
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
        <button id="bulk_edit" class="btn pl-btn modal-dlg print_hide" data-btn-submit="<?= lang('Common.submit') ?>" data-href="<?= "items/bulkEdit" ?>" title="<?= lang('Items.edit_multiple_items') ?>">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round" aria-hidden="true"><path d="M4 20h4L19 9l-4-4L4 16z"/></svg>
            <?= lang('Items.bulk_edit') ?>
        </button>
        <button id="generate_barcodes" class="btn pl-btn print_hide" data-href="<?= "$controller_name/generateBarcodes" ?>" title="<?= lang('Items.generate_barcodes') ?>">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M4 6v12M7 6v12M10 6v12M14 6v12M17 6v12M20 6v12"/></svg>
            <?= lang('Items.generate_barcodes') ?>
        </button>
    </div>

    <div id="pl-filters" class="pl-filters print_hide">
        <?= form_input(['name' => 'daterangepicker', 'class' => 'form-control input-sm', 'id' => 'daterangepicker', 'aria-label' => lang('Common.date')]) ?>
        <?php
        if (count($stock_locations) > 1) {
            echo form_dropdown(
                'stock_location',
                esc($stock_locations),
                $stock_location,
                [
                    'id'         => 'stock_location',
                    'class'      => 'selectpicker show-menu-arrow',
                    'data-style' => 'btn-default btn-sm',
                    'data-width' => 'fit'
                ]
            );
        }
        ?>
        <span class="pl-filters-sep" aria-hidden="true"></span>
        <span id="pl-filters-label" class="pl-eyebrow"><?= lang('Items.show_only') ?></span>
        <div class="pl-flag-chips" role="group" aria-labelledby="pl-filters-label">
            <?php foreach ($filters as $filterKey => $filterLabel) { ?>
                <button type="button" class="pl-chip" data-filter="<?= esc($filterKey, 'attr') ?>" aria-pressed="<?= in_array($filterKey, $selectedFilters, true) ? 'true' : 'false' ?>"><?= esc($filterLabel) ?></button>
            <?php } ?>
        </div>
        <div hidden>
            <?= form_multiselect('filters[]', $filters, $selectedFilters, [
                'id'                        => 'filters',
                'class'                     => 'selectpicker show-menu-arrow',
                'data-none-selected-text'   => lang('Common.none_selected_text'),
                'data-selected-text-format' => 'count > 1',
                'data-style'                => 'btn-default btn-sm',
                'data-width'                => 'fit',
                'tabindex'                  => '-1'
            ]) ?>
        </div>
    </div>

    <div id="table_holder">
        <table id="table"></table>
    </div>
</div>

<?= view('partial/footer') ?>
