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
        const typeTints = {
            DROPDOWN: 'pl-tint-1',
            TEXT: 'pl-tint-4',
            DECIMAL: 'pl-tint-6',
            DATE: 'pl-tint-3',
            CHECKBOX: 'pl-tint-5'
        };
        const none = '<span class="pl-none">—</span>';
        const formatters = {
            definition_id: function(value) {
                return '<span class="pl-id">' + value + '</span>';
            },
            definition_name: function(value) {
                return '<b>' + value + '</b>';
            },
            definition_type: function(value) {
                return value === 'GROUP'
                    ? '<span class="pl-tag pl-tag-outline">' + value + '</span>'
                    : '<span class="pl-tag ' + (typeTints[value] || '') + '">' + value + '</span>';
            },
            definition_flags: function(value) {
                if (!value || value === '-') {
                    return none;
                }
                const flags = String(value).split(', ');
                return flags.length === 1 && flags[0] === <?= json_encode(esc(lang('Common.none_selected_text'))) ?>
                    ? '<span class="pl-none">' + value + '</span>'
                    : '<span class="pl-tags">' + $.map(flags, function(flag) {
                        return '<span class="pl-tag">' + flag + '</span>';
                    }).join('') + '</span>';
            },
            definition_group: function(value) {
                return value ? '<span class="pl-tag pl-tag-group">' + value + '</span>' : none;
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
            uniqueId: 'definition_id',
            enableActions: function() {
                const count = $('#table tbody input[name="btSelectItem"]:checked').length;
                $('#pl-selected').text(selectedLabel.replace('__COUNT__', count)).prop('hidden', count === 0);
            },
            onLoadSuccess: function(response) {
                response && response.total !== undefined && $('#pl-count').text(response.total);
            }
        });
    });
</script>

<div class="pl-page">
    <div id="title_bar" class="pl-head print_hide">
        <div>
            <h1 class="pl-title"><?= lang('Module.attributes') ?> <span id="pl-count" class="pl-count"></span></h1>
            <p class="pl-sub"><?= lang('Attributes.list_subtitle') ?></p>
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
