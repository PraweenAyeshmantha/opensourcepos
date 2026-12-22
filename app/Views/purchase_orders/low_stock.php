<?php
/**
 * @var string                                                      $table_headers
 * @var array<int, string>                                          $stock_locations
 * @var array{suppliers: array<int, string>, categories: string[]}  $filter_options
 * @var array                                                       $config
 * @var object                                                      $user_info
 */
$selectAttributes = [
    'class'      => 'selectpicker show-menu-arrow low-stock-filter',
    'data-style' => 'btn-default btn-sm',
    'data-width' => 'fit',
];
$suppliers  = ['' => lang('Purchase_orders.all_suppliers'), 'none' => lang('Purchase_orders.no_supplier')] + $filter_options['suppliers'];
$categories = ['' => lang('Purchase_orders.all_categories')] + array_combine($filter_options['categories'], $filter_options['categories']);
$locations  = ['' => lang('Purchase_orders.all_locations')] + $stock_locations;
?>

<?= view('partial/header') ?>

<script type="text/javascript">
    $(document).ready(function() {
        <?= view('partial/bootstrap_tables_locale', ['no_matches_key' => 'Purchase_orders.no_low_stock_items']) ?>

        const headers = <?= $table_headers ?>;
        const dash = '<span class="pl-none">—</span>';
        const selectedLabel = <?= json_encode(lang('Common.rows_selected', ['__COUNT__']), JSON_HEX_TAG | JSON_HEX_AMP) ?>;
        const confirmAll = <?= json_encode(lang('Purchase_orders.confirm_create_all'), JSON_HEX_TAG | JSON_HEX_AMP) ?>;

        const filters = function() {
            return {
                'supplier_id': $('#supplier_filter').val(),
                'category': $('#category_filter').val(),
                'location_id': $('#location_filter').val() || ''
            };
        };

        $.each(headers, function(index, column) {
            switch (column.field) {
                case 'name':
                    column.formatter = function(value) {
                        return '<span class="pl-strong">' + value + '</span>';
                    };
                    break;
                case 'item_number':
                    column.formatter = function(value) {
                        return value ? '<span class="pl-id">' + value + '</span>' : dash;
                    };
                    break;
                case 'category':
                    column.formatter = function(value) {
                        return value ? '<span class="pl-tag">' + value + '</span>' : dash;
                    };
                    break;
                case 'company_name':
                    column.formatter = function(value) {
                        return value || dash;
                    };
                    break;
                case 'quantity':
                case 'reorder_level':
                case 'on_order':
                case 'suggested':
                case 'cost_price':
                    column.align = 'right';
                    column.halign = 'right';
                    if (column.field === 'quantity') {
                        column.formatter = function(value) {
                            return '<span class="pl-qty-low">' + value + '</span>';
                        };
                    } else if (column.field === 'suggested') {
                        column.formatter = function(value) {
                            return '<span class="pl-strong">' + value + '</span>';
                        };
                    } else if (column.field === 'on_order') {
                        column.formatter = function(value) {
                            return value || dash;
                        };
                    }
                    break;
            }
        });

        table_support.init({
            employee_id: <?= (int) $user_info->person_id ?>,
            resource: 'purchase_orders/lowStock',
            headers: headers,
            pageSize: <?= (int) $config['lines_per_page'] ?>,
            uniqueId: 'id',
            queryParams: function(params) {
                return $.extend(params, filters());
            },
            enableActions: function() {
                const count = $('#table tbody input[name="btSelectItem"]:checked').length;
                $('#pl-selected').text(selectedLabel.replace('__COUNT__', count)).prop('hidden', count === 0);
            },
            onLoadSuccess: function(response) {
                if (response && response.total !== undefined) {
                    $('#pl-count').text(response.total);
                    $('#create_drafts').prop('disabled', response.total === 0);
                }
            }
        });

        $('#pl-filters').insertAfter('#table_holder .fixed-table-toolbar');
        $('.low-stock-filter').on('change', function() {
            table_support.refresh();
        });

        $('#create_drafts').on('click', function() {
            const $button = $(this);
            const ids = table_support.selected_ids();

            if (ids.length === 0 && !confirm(confirmAll)) {
                return;
            }

            const data = $.extend(filters(), {'search': $('#table_holder .search input').val() || ''});
            if (ids.length > 0) {
                data['ids'] = ids;
            }

            $button.prop('disabled', true);
            $.post('purchase_orders/createDrafts', data, function(response) {
                if (response.success) {
                    window.location.href = response.url;
                    return;
                }
                $.notify(response.message, {type: 'danger'});
                $button.prop('disabled', false);
            }, 'json').fail(function() {
                $button.prop('disabled', false);
            });
        });
    });
</script>

<div class="pl-page">
    <div id="title_bar" class="pl-head print_hide">
        <div>
            <h1 class="pl-title"><?= lang('Purchase_orders.low_stock') ?> <span id="pl-count" class="pl-count"></span></h1>
            <p class="pl-sub"><?= lang('Purchase_orders.low_stock_subtitle') ?></p>
        </div>
        <div class="pl-head-actions">
            <a class="btn pl-btn" href="<?= site_url('purchase_orders') ?>"><?= lang('Module.purchase_orders') ?></a>
            <button type="button" id="create_drafts" class="btn pl-btn pl-btn-primary">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
                <?= lang('Purchase_orders.create_drafts') ?>
            </button>
        </div>
    </div>

    <div id="toolbar">
        <span id="pl-selected" class="pl-selected" role="status" hidden></span>
    </div>

    <div id="pl-filters" class="pl-filters print_hide">
        <?php if (count($stock_locations) > 1) { ?>
            <?= form_dropdown('location_id', esc($locations), '', ['id' => 'location_filter', 'aria-label' => lang('Purchase_orders.location')] + $selectAttributes) ?>
        <?php } ?>
        <?= form_dropdown('supplier_id', esc($suppliers), '', ['id' => 'supplier_filter', 'aria-label' => lang('Suppliers.supplier')] + $selectAttributes) ?>
        <?= form_dropdown('category', esc($categories), '', ['id' => 'category_filter', 'aria-label' => lang('Items.category')] + $selectAttributes) ?>
    </div>

    <div id="table_holder">
        <table id="table"></table>
    </div>
</div>

<?= view('partial/footer') ?>
