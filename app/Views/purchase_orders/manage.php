<?php
/**
 * @var string                                  $table_headers
 * @var App\Models\Enums\PurchaseOrderStatus[]  $statuses
 * @var int                                     $low_stock_count
 * @var array                                   $config
 * @var object                                  $user_info
 */
?>

<?= view('partial/header') ?>

<script type="text/javascript">
    $(document).ready(function() {
        <?= view('partial/bootstrap_tables_locale') ?>

        const headers = <?= $table_headers ?>;

        $.each(headers, function(index, column) {
            switch (column.field) {
                case 'purchase_order_id':
                    column.formatter = function(value) {
                        return '<a class="pl-id" href="purchase_orders/view/' + value + '">PO ' + value + '</a>';
                    };
                    break;
                case 'company_name':
                    column.formatter = function(value) {
                        return '<span class="pl-strong">' + value + '</span>';
                    };
                    break;
                case 'status':
                    column.formatter = function(value, row) {
                        return '<span class="pl-tag ' + row.status_class + '">' + value + '</span>';
                    };
                    break;
                case 'sent_at':
                    column.formatter = function(value) {
                        return value || '<span class="pl-none">—</span>';
                    };
                    break;
                case 'line_count':
                case 'total':
                    column.align = 'right';
                    column.halign = 'right';
                    break;
            }
        });

        table_support.init({
            employee_id: <?= (int) $user_info->person_id ?>,
            resource: 'purchase_orders',
            headers: headers,
            pageSize: <?= (int) $config['lines_per_page'] ?>,
            uniqueId: 'purchase_order_id',
            sortName: 'purchase_order_id',
            sortOrder: 'desc',
            queryParams: function(params) {
                return $.extend(params, {
                    'status': $('#pl-filters .pl-chip[aria-pressed="true"]').map(function() {
                        return $(this).attr('data-status');
                    }).get()
                });
            },
            onLoadSuccess: function(response) {
                response && response.total !== undefined && $('#pl-count').text(response.total);
            }
        });

        $('#pl-filters').insertAfter('#table_holder .fixed-table-toolbar').on('click', '.pl-chip', function() {
            $(this).attr('aria-pressed', String($(this).attr('aria-pressed') !== 'true'));
            table_support.refresh();
        });
    });
</script>

<div class="pl-page">
    <?= view('purchase_orders/messages') ?>

    <div id="title_bar" class="pl-head print_hide">
        <div>
            <h1 class="pl-title"><?= lang('Module.purchase_orders') ?> <span id="pl-count" class="pl-count"></span></h1>
            <p class="pl-sub"><?= lang('Purchase_orders.list_subtitle') ?></p>
        </div>
        <div class="pl-head-actions">
            <a class="btn pl-btn pl-btn-primary" id="low_stock_button" href="<?= site_url('purchase_orders/lowStock') ?>">
                <?= lang('Purchase_orders.low_stock') ?>
                <span class="pl-count"><?= $low_stock_count ?></span>
            </a>
        </div>
    </div>

    <div id="pl-filters" class="pl-filters print_hide">
        <span id="pl-filters-label" class="pl-eyebrow"><?= lang('Items.show_only') ?></span>
        <div class="pl-flag-chips" role="group" aria-labelledby="pl-filters-label">
            <?php foreach ($statuses as $status) { ?>
                <button type="button" class="pl-chip" data-status="<?= esc($status->value, 'attr') ?>" aria-pressed="false"><?= esc($status->label()) ?></button>
            <?php } ?>
        </div>
    </div>

    <div id="toolbar"></div>
    <div id="table_holder">
        <table id="table"></table>
    </div>
</div>

<?= view('partial/footer') ?>
