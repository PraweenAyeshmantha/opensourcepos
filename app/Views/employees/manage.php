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

        const avatarTint = function(name) {
            let hash = 0;
            for (let i = 0; i < name.length; i++) {
                hash = (hash * 31 + name.charCodeAt(i)) >>> 0;
            }
            return 'pl-tint-' + (hash % 6 + 1);
        };

        const nameFormatter = function(value, row) {
            const first = String(row.first_name || '');
            const last = String(row.last_name || '');
            const initials = ((first.charAt(0) || '') + (last.charAt(0) || '')).toUpperCase();
            // The initials are drawn from an attribute so that exports and searches read only the name.
            return '<span class="pl-name"><span class="pl-avatar ' + avatarTint(first + ' ' + last) + '" data-initials="'
                + escapeHtml(initials).replace(/"/g, '&quot;') + '" aria-hidden="true"></span>'
                + escapeHtml((first + ' ' + last).trim()) + '</span>';
        };

        const headers = $.grep(<?= $table_headers ?>, function(column) {
            return column.field !== 'first_name';
        });
        $.each(headers, function(index, column) {
            if (column.field === 'last_name') {
                column.title = <?= json_encode(lang('Employees.name')) ?>;
                column.formatter = nameFormatter;
            } else if (column.field === 'people.person_id') {
                column.formatter = function(value) {
                    return '<span class="pl-id">' + value + '</span>';
                };
            }
        });

        const selectedLabel = <?= json_encode(lang('Common.rows_selected', ['__COUNT__'])) ?>;

        table_support.init({
            resource: '<?= esc($controller_name) ?>',
            headers: headers,
            pageSize: <?= $config['lines_per_page'] ?>,
            uniqueId: 'people.person_id',
            enableActions: function() {
                const count = $('#table tbody input[name="btSelectItem"]:checked').length;
                $('#pl-selected').text(selectedLabel.replace('__COUNT__', count)).prop('hidden', count === 0);
                const emailDisabled = $("td input:checkbox:checked").parents("tr").find("td a[href^='mailto:']").length == 0;
                $("#email").prop('disabled', emailDisabled);
            },
            onLoadSuccess: function(response) {
                response && response.total !== undefined && $('#pl-count').text(response.total);
            }
        });

        $("#email").click(function(event) {
            const recipients = $.map($("tr.selected a[href^='mailto:']"), function(element) {
                return $(element).attr('href').replace(/^mailto:/, '');
            });
            location.href = "mailto:" + recipients.join(",");
        });
    });
</script>

<div class="pl-page">
    <div id="title_bar" class="pl-head print_hide">
        <div>
            <h1 class="pl-title"><?= lang('Module.employees') ?> <span id="pl-count" class="pl-count"></span></h1>
            <p class="pl-sub"><?= lang('Employees.list_subtitle') ?></p>
        </div>
        <div class="pl-head-actions">
            <?php if (model('Employee')->canViewActiveUsers((int) session()->get('person_id'))) { ?>
                <a class="btn pl-btn" href="<?= site_url('home/activeUsers') ?>"><?= esc(lang('Employees.active_users')) ?></a>
            <?php } ?>
            <button class="btn pl-btn pl-btn-primary modal-dlg" data-btn-submit="<?= lang('Common.submit') ?>" data-href="<?= esc("$controller_name/view") ?>" title="<?= lang('Employees.new') ?>">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
                <?= lang('Employees.new') ?>
            </button>
        </div>
    </div>

    <div id="toolbar">
        <span id="pl-selected" class="pl-selected" role="status" hidden></span>
        <button id="delete" class="btn pl-btn pl-btn-danger">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 7h16M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7V4h6v3"/></svg>
            <?= lang('Common.delete') ?>
        </button>
        <button id="email" class="btn pl-btn">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 5h18v14H3zM3 6l9 7 9-7"/></svg>
            <?= lang('Common.email') ?>
        </button>
    </div>

    <div id="table_holder">
        <table id="table"></table>
    </div>
</div>

<?= view('partial/footer') ?>
