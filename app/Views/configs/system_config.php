<?php
/**
 * Settings shell. manage.php renders every configuration form as a tab pane and includes this view last;
 * the script below moves those panes into the settings home and sidebar layout. Every form keeps its own
 * fields, validation and save endpoint.
 *
 * @var array $settingsGroups
 * @var array $settingsAttention
 * @var array $receiptPreview
 * @var array $config
 */
$sectionCount = array_sum(array_map(static fn (array $group): int => count($group['sections']), $settingsGroups));
$tints        = [
    ['#E7EEF5', '#2c3e50'], ['#E4F2EC', '#0E5C4C'], ['#FBEBDD', '#8A3B0B'],
    ['#F4EFDF', '#6B5412'], ['#EFE6E2', '#5A3424'], ['#EAE7F4', '#43337A'],
];
$tileIndex = 0;
$configUrl = site_url('config');
?>
<div id="cfg-system-panes">
    <div class="tab-pane" id="system_tabs"><?= view('configs/system_info') ?></div>
    <div class="tab-pane" id="email_tabs"><?= view('configs/email_config') ?></div>
    <div class="tab-pane" id="message_tabs"><?= view('configs/message_config') ?></div>
    <div class="tab-pane" id="integrations_tabs"><?= view('configs/integrations_config') ?></div>
    <div class="tab-pane" id="license_tabs"><?= view('configs/license_config') ?></div>
</div>

<div class="cfg" id="cfg" data-view="home" hidden>
<style>
    .cfg { --navy: #2c3e50; --navy-hover: #1a2633; --ink: #1E2B38; --muted: #5B6B7B; --line: #D5DCE3; --line-card: #DCE2E8; --line-soft: #E1E6EB; --line-faint: #EEF1F4; --page: #EEF1F4; --sunken: #F3F6F9; --danger: #B42318; --gold-tint: #FDF3DC; --gold-ink: #6B4E06; --blue-tint: #E7EEF5; --focus: 0 0 0 3px rgba(44, 62, 80, .12);
        margin: 16px 0 24px; padding: 24px; background: var(--page); border-radius: 16px; color: var(--ink); font-family: Inter, system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif; font-size: 14px; line-height: 1.4; }
    .cfg[hidden], .cfg [hidden] { display: none !important; }
    .cfg a { color: var(--navy); }
    .cfg a:hover, .cfg a:focus { color: var(--navy-hover); }
    .cfg h1, .cfg h2, .cfg h3 { font-family: inherit; color: var(--ink); }
    .cfg-eyebrow { margin: 0 0 8px; font-size: 12px; font-weight: 600; letter-spacing: .04em; text-transform: uppercase; color: var(--muted); }
    .cfg-search { position: relative; }
    .cfg-search svg { position: absolute; left: 14px; top: 50%; transform: translateY(-50%); pointer-events: none; }
    .cfg-search input { width: 100%; box-sizing: border-box; height: 48px; padding: 0 16px 0 44px; border: 1px solid var(--line); border-radius: 12px; background: #fff; font: inherit; font-size: 15px; color: var(--ink); }
    .cfg-search input:focus { outline: none; border-color: var(--navy); box-shadow: var(--focus); }
    .cfg-side .cfg-search input { height: 40px; font-size: 14px; padding-left: 38px; }
    .cfg-side .cfg-search svg { left: 12px; }
    .cfg-results { position: absolute; z-index: 20; left: 0; right: 0; top: calc(100% + 4px); background: #fff; border: 1px solid var(--line-card); border-radius: 10px; padding: 4px; max-height: 320px; overflow: auto; }
    .cfg-results a, .cfg-results p { display: block; margin: 0; padding: 8px 10px; border-radius: 6px; text-decoration: none; color: var(--ink); }
    .cfg-results a:hover, .cfg-results a:focus { background: var(--navy); color: #fff; outline: none; }
    .cfg-results small { display: block; font-size: 12px; opacity: .8; }
    .cfg-results p { color: var(--muted); }
    .cfg-home-head { display: flex; align-items: center; gap: 24px; flex-wrap: wrap; margin-bottom: 20px; }
    .cfg-home-head h1 { margin: 0; font-size: 18px; font-weight: 700; }
    .cfg-home-head p { margin: 0; font-size: 13px; color: var(--muted); }
    .cfg-home-head .cfg-search { flex: 1 1 360px; max-width: 640px; margin-left: auto; }
    .cfg-attention { display: grid; grid-template-columns: repeat(auto-fill, minmax(280px, 1fr)); gap: 12px; margin: 0 0 24px; padding: 0; list-style: none; }
    .cfg-attention li { display: flex; align-items: center; gap: 12px; min-height: 56px; padding: 8px 16px; border-radius: 14px; background: var(--gold-tint); color: var(--gold-ink); font-size: 13px; }
    .cfg-attention a { margin-left: auto; font-weight: 600; color: var(--gold-ink); white-space: nowrap; }
    .cfg-group { margin-bottom: 20px; }
    .cfg-tiles { display: grid; grid-template-columns: repeat(auto-fill, minmax(250px, 1fr)); gap: 12px; }
    .cfg-tile { display: flex; align-items: center; gap: 12px; min-height: 72px; padding: 12px 14px; box-sizing: border-box; background: #fff; border: 1px solid var(--line-soft); border-radius: 14px; text-decoration: none; color: var(--ink); min-width: 0; }
    .cfg-tile:hover, .cfg-tile:focus { border-color: var(--navy); outline: none; text-decoration: none; color: var(--ink); }
    .cfg-tile-art { width: 40px; height: 40px; flex: none; border-radius: 10px; display: flex; align-items: center; justify-content: center; font-weight: 700; }
    .cfg-tile b { display: block; font-weight: 600; }
    .cfg-tile small { display: block; font-size: 13px; color: var(--muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .cfg-section { display: grid; grid-template-columns: 240px minmax(0, 1fr); gap: 24px; align-items: start; }
    .cfg-side { position: sticky; top: 12px; display: flex; flex-direction: column; gap: 12px; background: #fff; border: 1px solid var(--line-card); border-radius: 14px; padding: 16px 12px; }
    .cfg-back { display: inline-flex; align-items: center; gap: 6px; font-weight: 600; text-decoration: none; padding: 0 4px; }
    .cfg-nav { display: flex; flex-direction: column; gap: 2px; }
    .cfg-nav .cfg-eyebrow { margin: 8px 0 2px; padding: 0 10px; }
    .cfg-nav a { display: flex; align-items: center; min-height: 34px; padding: 0 10px; border-radius: 8px; color: var(--ink); text-decoration: none; }
    .cfg-nav a:hover, .cfg-nav a:focus { background: var(--sunken); color: var(--ink); outline: none; }
    .cfg-nav a[aria-current="page"] { background: var(--navy); color: #fff; font-weight: 600; }
    .cfg-main { min-width: 0; }
    .cfg .tab-content > .tab-pane { display: none; }
    .cfg .tab-content > .tab-pane.active { display: block; }
    .cfg .tab-content > #receipt_tab.active { display: grid; grid-template-columns: minmax(0, 1fr) 300px; gap: 24px; align-items: start; }
    .cfg-pane-head { grid-column: 1 / -1; display: flex; align-items: flex-end; justify-content: space-between; gap: 16px; margin-bottom: 16px; }
    .cfg-pane-head h2 { margin: 2px 0 0; font-size: 18px; font-weight: 700; }
    .cfg-crumb, .cfg-legend { font-size: 13px; color: var(--muted); }
    .cfg-legend b { color: var(--danger); }
    .cfg .tab-pane > form, .cfg .tab-pane > .container-fluid, .cfg .tab-pane > div:not(.cfg-pane-head):not(.cfg-preview) { background: #fff; border: 1px solid var(--line-card); border-radius: 14px; padding: 20px 24px; margin: 0 0 16px; }
    .cfg .tab-pane fieldset { border: 0; margin: 0; padding: 0; min-width: 0; }
    .cfg .tab-pane legend { font-size: 12px; font-weight: 600; letter-spacing: .04em; text-transform: uppercase; color: var(--muted); border-bottom: 1px solid var(--line-faint); padding-bottom: 8px; margin: 8px 0 16px; }
    .cfg #required_fields_message, .cfg [id^="submit_"] { display: none; }
    .cfg .form-horizontal .control-label { text-align: left; color: var(--ink); font-weight: 600; font-size: 13px; }
    .cfg label.text-danger.required, .cfg .control-label.text-danger { color: var(--ink); }
    .cfg label.required::after { content: " *"; color: var(--danger); }
    .cfg .form-control { min-height: 38px; border: 1px solid var(--line); border-radius: 10px; box-shadow: none; color: var(--ink); background-color: #fff; }
    .cfg .form-control:focus { border-color: var(--navy); box-shadow: var(--focus); }
    .cfg .input-group .form-control:not(:first-child) { border-top-left-radius: 0; border-bottom-left-radius: 0; }
    .cfg .input-group .form-control:not(:last-child) { border-top-right-radius: 0; border-bottom-right-radius: 0; }
    .cfg .input-group-addon { min-height: 38px; background: var(--sunken); border-color: var(--line); color: var(--muted); border-radius: 10px; }
    .cfg .input-group-addon:first-child { border-top-right-radius: 0; border-bottom-right-radius: 0; }
    .cfg .input-group-addon:last-child { border-top-left-radius: 0; border-bottom-left-radius: 0; }
    .cfg input[type="checkbox"], .cfg input[type="radio"] { accent-color: var(--navy); }
    .cfg .btn { border-radius: 8px; }
    .cfg .tab-pane .btn-primary { background: var(--navy); border-color: var(--navy); color: #fff; }
    .cfg .tab-pane .btn-default { background: #fff; border-color: var(--line); color: var(--ink); }
    .cfg .error_message_box { color: var(--danger); }
    .cfg .cfg-flash { background: var(--blue-tint); border-radius: 10px; transition: background .6s; }
    .cfg-savebar { position: sticky; bottom: 0; z-index: 10; display: flex; align-items: center; justify-content: space-between; gap: 16px; min-height: 64px; padding: 10px 96px 10px 20px; box-sizing: border-box; background: #fff; border: 1px solid var(--line-card); border-radius: 14px; }
    .cfg-status { display: flex; align-items: center; gap: 8px; font-size: 13px; color: var(--muted); }
    .cfg-status::before { content: ""; width: 8px; height: 8px; border-radius: 999px; background: var(--line); }
    .cfg-status.is-dirty { color: var(--ink); font-weight: 600; }
    .cfg-status.is-dirty::before { background: var(--navy); }
    .cfg-save { height: 44px; padding: 0 22px; border: 0; border-radius: 10px; background: var(--navy); color: #fff; font: inherit; font-weight: 600; }
    .cfg-save:hover, .cfg-save:focus { background: var(--navy-hover); outline: none; box-shadow: var(--focus); }
    .cfg-preview { position: sticky; top: 12px; display: flex; flex-direction: column; gap: 10px; padding: 16px; background: var(--sunken); border: 1px solid var(--line-card); border-radius: 16px; }
    .cfg-preview p { margin: 0; font-size: 12px; color: var(--muted); }
    .cfg-receipt { background: #fff; border: 1px solid var(--line-soft); border-radius: 4px; padding: 16px; font-family: "JetBrains Mono", ui-monospace, "Cascadia Mono", Consolas, monospace; line-height: 1.45; overflow-wrap: anywhere; }
    .cfg-receipt .c { text-align: center; }
    .cfg-receipt table { width: 100%; border-collapse: collapse; margin: 6px 0; }
    .cfg-receipt th, .cfg-receipt td { padding: 1px 0; vertical-align: top; text-align: left; font-weight: 400; }
    .cfg-receipt th { border-bottom: 1px dashed #A9B4BF; }
    .cfg-receipt .r { text-align: right; }
    .cfg-receipt .m { color: var(--muted); }
    .cfg-receipt .rule { border-top: 1px dashed #A9B4BF; margin: 6px 0; }
    .cfg-receipt .row-total { display: flex; justify-content: space-between; gap: 8px; }
    .cfg-receipt .grand { font-weight: 700; }
    @media (max-width: 991px) {
        .cfg-section { grid-template-columns: minmax(0, 1fr); }
        .cfg-side { position: static; }
        .cfg .tab-content > #receipt_tab.active { grid-template-columns: minmax(0, 1fr); }
        .cfg-savebar { padding-right: 20px; }
    }
</style>
    <div class="cfg-home" data-cfg-home>
        <div class="cfg-home-head">
            <div>
                <h1><?= lang('Config.settings_title') ?></h1>
                <p><?= esc($config['company']) ?> · <?= lang('Config.settings_section_count', [$sectionCount]) ?></p>
            </div>
            <div class="cfg-search" data-cfg-search>
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#5B6B7B" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"></circle><path d="M21 21l-4.3-4.3"></path></svg>
                <label for="cfg-search-home" class="sr-only"><?= lang('Config.settings_search_label') ?></label>
                <input type="search" id="cfg-search-home" autocomplete="off" placeholder="<?= esc(lang('Config.settings_search_placeholder'), 'attr') ?>" aria-controls="cfg-results-home">
                <div class="cfg-results" id="cfg-results-home" hidden></div>
            </div>
        </div>

        <?php if ($settingsAttention !== []): ?>
            <h2 class="cfg-eyebrow"><?= lang('Config.settings_attention_title') ?></h2>
            <ul class="cfg-attention" data-cfg-attention>
                <?php foreach ($settingsAttention as $item): ?>
                    <li>
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M12 9v4M12 17h.01"></path><path d="M10.3 3.9L1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"></path></svg>
                        <span><?= esc($item['message']) ?></span>
                        <a href="<?= esc($configUrl, 'attr') ?>#section-<?= esc($item['section'], 'attr') ?>"><?= lang('Config.settings_fix') ?></a>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>

        <?php foreach ($settingsGroups as $group): ?>
            <section class="cfg-group">
                <h2 class="cfg-eyebrow"><?= esc($group['title']) ?></h2>
                <div class="cfg-tiles">
                    <?php foreach ($group['sections'] as $section): ?>
                        <?php [$tint, $tintInk] = $tints[$tileIndex++ % count($tints)]; ?>
                        <a class="cfg-tile" href="<?= esc($configUrl, 'attr') ?>#section-<?= esc($section['key'], 'attr') ?>" data-cfg-tile="<?= esc($section['key'], 'attr') ?>">
                            <span class="cfg-tile-art" style="background: <?= $tint ?>; color: <?= $tintInk ?>;" aria-hidden="true"><?= esc(mb_strtoupper(mb_substr($section['title'], 0, 2))) ?></span>
                            <span style="min-width: 0;">
                                <b><?= esc($section['title']) ?></b>
                                <small><?= esc($section['summary']) ?></small>
                            </span>
                        </a>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endforeach; ?>
    </div>

    <div class="cfg-section" data-cfg-section hidden>
        <aside class="cfg-side">
            <a class="cfg-back" href="<?= esc($configUrl, 'attr') ?>">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 18l-6-6 6-6"></path></svg>
                <?= lang('Config.settings_back_home') ?>
            </a>
            <div class="cfg-search" data-cfg-search>
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#5B6B7B" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"></circle><path d="M21 21l-4.3-4.3"></path></svg>
                <label for="cfg-search-side" class="sr-only"><?= lang('Config.settings_search_label') ?></label>
                <input type="search" id="cfg-search-side" autocomplete="off" placeholder="<?= esc(lang('Common.search'), 'attr') ?>…" aria-controls="cfg-results-side">
                <div class="cfg-results" id="cfg-results-side" hidden></div>
            </div>
            <nav class="cfg-nav" aria-label="<?= esc(lang('Config.settings_title'), 'attr') ?>">
                <?php foreach ($settingsGroups as $group): ?>
                    <div class="cfg-eyebrow"><?= esc($group['title']) ?></div>
                    <?php foreach ($group['sections'] as $section): ?>
                        <a href="<?= esc($configUrl, 'attr') ?>#section-<?= esc($section['key'], 'attr') ?>" data-cfg-key="<?= esc($section['key'], 'attr') ?>" data-cfg-pane="<?= esc($section['pane'], 'attr') ?>"><?= esc($section['title']) ?></a>
                    <?php endforeach; ?>
                <?php endforeach; ?>
            </nav>
        </aside>

        <div class="cfg-main">
            <div data-cfg-panes></div>
            <div class="cfg-savebar" data-cfg-savebar>
                <span class="cfg-status" data-cfg-status role="status"><?= lang('Config.settings_no_changes') ?></span>
                <button type="button" class="cfg-save" data-cfg-save><?= lang('Config.settings_save') ?></button>
            </div>
        </div>
    </div>

    <div hidden>
        <?php foreach ($settingsGroups as $group): ?>
            <?php foreach ($group['sections'] as $section): ?>
                <header class="cfg-pane-head" data-cfg-head="<?= esc($section['pane'], 'attr') ?>">
                    <div>
                        <div class="cfg-crumb"><?= lang('Config.settings_title') ?> · <?= esc($group['title']) ?></div>
                        <h2><?= esc($section['title']) ?></h2>
                    </div>
                    <span class="cfg-legend" data-cfg-legend><b>*</b> <?= lang('Common.required') ?></span>
                </header>
            <?php endforeach; ?>
        <?php endforeach; ?>

        <aside class="cfg-preview" id="cfg-receipt-preview" aria-label="<?= esc(lang('Config.settings_preview_title'), 'attr') ?>">
            <h3 class="cfg-eyebrow" style="margin: 0;"><?= lang('Config.settings_preview_title') ?></h3>
            <div class="cfg-receipt" data-preview="receipt" style="font-size: <?= (int) $config['receipt_font_size'] ?>px;">
                <div class="c" style="font-weight: 700; font-size: 120%;" data-preview="company"><?= esc($config['company']) ?></div>
                <div class="c" data-preview="address" style="white-space: pre-line;"><?= esc($config['address']) ?></div>
                <div class="c" data-preview="phone"><?= esc($config['phone']) ?></div>
                <table>
                    <thead>
                        <tr>
                            <th><?= lang('Sales.item_name') ?></th>
                            <th class="r" data-preview="price"><?= lang('Sales.price') ?></th>
                            <th class="r"><?= lang('Sales.quantity') ?></th>
                            <th class="r"><?= lang('Sales.total') ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($receiptPreview['lines'] as $index => $line): ?>
                            <tr>
                                <td><?= esc($line['name']) ?><span data-preview="tax_ind"> T</span></td>
                                <td class="r" data-preview="price"><?= esc($line['price']) ?></td>
                                <td class="r"><?= esc($line['quantity']) ?></td>
                                <td class="r"><?= esc($line['total']) ?></td>
                            </tr>
                            <?php if ($index === 0): ?>
                                <tr data-preview="description"><td colspan="4" class="m"><?= lang('Config.settings_preview_description') ?></td></tr>
                                <tr data-preview="serial"><td colspan="4" class="m"><?= lang('Config.settings_preview_serial', ['000123']) ?></td></tr>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <div class="row-total"><span><?= lang('Sales.sub_total') ?></span><span><?= esc($receiptPreview['subtotal']) ?></span></div>
                <div class="row-total" data-preview="total_discount"><span><?= lang('Sales.discount') ?></span><span><?= esc($receiptPreview['discount']) ?></span></div>
                <div class="row-total" data-preview="taxes"><span><?= esc($receiptPreview['taxLabel']) ?></span><span><?= esc($receiptPreview['tax']) ?></span></div>
                <div class="row-total grand"><span><?= lang('Sales.total') ?></span><span><?= esc($receiptPreview['total']) ?></span></div>
                <div class="rule"></div>
                <div class="c m" data-preview="return_policy" style="white-space: pre-line;"><?= esc($config['return_policy']) ?></div>
            </div>
            <p><?= lang('Config.settings_preview_note') ?></p>
        </aside>
    </div>
</div>

<script type="text/javascript">
    (function() {
        const shell = document.getElementById('cfg');
        const content = document.getElementById('system_tab').parentElement;
        const links = Array.from(shell.querySelectorAll('.cfg-nav a[data-cfg-key]'));
        const sections = new Map(links.map((link) => [link.dataset.cfgKey, { pane: link.dataset.cfgPane, title: link.textContent.trim(), link: link }]));
        const status = shell.querySelector('[data-cfg-status]');
        const saveBar = shell.querySelector('[data-cfg-savebar]');
        const dirty = new Set();
        let current = null;

        document.querySelectorAll('ul.nav-tabs[data-tabs]').forEach((tabs) => tabs.remove());
        content.parentElement.insertBefore(shell, content);
        shell.querySelector('[data-cfg-panes]').appendChild(content);
        Array.from(document.getElementById('cfg-system-panes').children).forEach((pane) => content.appendChild(pane));
        document.getElementById('system_tab').remove();

        content.querySelectorAll(':scope > .tab-pane').forEach((pane) => {
            pane.classList.remove('active', 'in', 'fade');
            const head = shell.querySelector('[data-cfg-head="' + pane.id + '"]');
            if (head) {
                head.querySelector('[data-cfg-legend]').hidden = pane.querySelector('label.required') === null;
                pane.insertBefore(head, pane.firstChild);
            }
        });
        document.getElementById('receipt_tab').appendChild(document.getElementById('cfg-receipt-preview'));

        const fieldIndex = [];
        sections.forEach((section, key) => {
            fieldIndex.push({ key: key, label: section.title, section: section.title, field: '' });
            document.getElementById(section.pane).querySelectorAll('label').forEach((label) => {
                const text = label.textContent.replace(/\s+/g, ' ').trim();
                if (text !== '' && !label.classList.contains('sr-only')) {
                    fieldIndex.push({ key: key, label: text, section: section.title, field: label.htmlFor || '' });
                }
            });
        });

        const paneOf = (key) => document.getElementById(sections.get(key).pane);
        const submitOf = (key) => paneOf(key).querySelector('[id^="submit_"]');

        function updateStatus() {
            const isDirty = current !== null && dirty.has(current);
            status.textContent = isDirty ? <?= json_encode(lang('Config.settings_unsaved')) ?> : <?= json_encode(lang('Config.settings_no_changes')) ?>;
            status.classList.toggle('is-dirty', isDirty);
        }

        function show(key, field) {
            if (!sections.has(key)) {
                key = null;
            }
            current = key;
            shell.dataset.view = key === null ? 'home' : 'section';
            shell.querySelector('[data-cfg-home]').hidden = key !== null;
            shell.querySelector('[data-cfg-section]').hidden = key === null;
            content.querySelectorAll(':scope > .tab-pane').forEach((pane) => pane.classList.toggle('active', key !== null && pane.id === sections.get(key).pane));
            links.forEach((link) => link.dataset.cfgKey === key ? link.setAttribute('aria-current', 'page') : link.removeAttribute('aria-current'));
            if (key !== null) {
                saveBar.hidden = submitOf(key) === null;
                updateStatus();
            }

            const target = field ? document.getElementById(field) : null;
            if (target) {
                target.scrollIntoView({ block: 'center' });
                const row = target.closest('.form-group') || target;
                row.classList.add('cfg-flash');
                setTimeout(() => row.classList.remove('cfg-flash'), 1600);
                target.focus({ preventScroll: true });
            } else {
                shell.scrollIntoView({ block: 'start' });
            }
        }

        function route() {
            const match = /^#section-([a-z_]+)$/.exec(window.location.hash);
            show(match ? match[1] : null, null);
        }

        // The page sets <base href> to the site root, so links carry the full config URL and are routed here.
        const configUrl = <?= json_encode($configUrl, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const sectionUrl = (key) => configUrl + (key === null ? '' : '#section-' + key);
        const configTarget = new URL(configUrl, window.location.href);
        const configPage = configTarget.origin + configTarget.pathname;

        function navigate(key, field) {
            history.pushState(null, '', sectionUrl(key));
            show(key, field);
        }

        shell.addEventListener('click', (event) => {
            const link = event.target.closest('a[href]');
            if (link === null || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
                return;
            }
            const target = new URL(link.href, window.location.href);
            if (target.origin + target.pathname !== configPage) {
                return;
            }
            const match = /^#section-([a-z_]+)$/.exec(target.hash);
            event.preventDefault();
            navigate(match ? match[1] : null, null);
        });

        shell.querySelectorAll('[data-cfg-search]').forEach((box) => {
            const input = box.querySelector('input');
            const results = box.querySelector('.cfg-results');

            function render() {
                const terms = input.value.toLowerCase().split(/\s+/).filter((term) => term !== '');
                results.replaceChildren();
                if (terms.length === 0) {
                    results.hidden = true;
                    return;
                }
                const matches = fieldIndex.filter((entry) => {
                    const haystack = (entry.label + ' ' + entry.section).toLowerCase();
                    return terms.every((term) => haystack.includes(term));
                }).slice(0, 8);
                matches.forEach((entry) => {
                    const item = document.createElement('a');
                    item.href = sectionUrl(entry.key);
                    item.textContent = entry.label;
                    if (entry.label !== entry.section) {
                        const where = document.createElement('small');
                        where.textContent = entry.section;
                        item.appendChild(where);
                    }
                    item.addEventListener('click', (event) => {
                        event.preventDefault();
                        input.value = '';
                        results.hidden = true;
                        navigate(entry.key, entry.field);
                    });
                    results.appendChild(item);
                });
                if (matches.length === 0) {
                    const empty = document.createElement('p');
                    empty.textContent = <?= json_encode(lang('Config.settings_no_results')) ?>;
                    results.appendChild(empty);
                }
                results.hidden = false;
            }

            input.addEventListener('input', render);
            input.addEventListener('keydown', (event) => {
                if (event.key === 'Enter') {
                    event.preventDefault();
                    const first = results.querySelector('a');
                    if (first) {
                        first.click();
                    }
                } else if (event.key === 'Escape') {
                    input.value = '';
                    render();
                }
            });
            input.addEventListener('blur', () => setTimeout(() => { results.hidden = true; }, 150));
            input.addEventListener('focus', render);
        });

        shell.querySelector('[data-cfg-save]').addEventListener('click', () => {
            const submit = current !== null ? submitOf(current) : null;
            if (submit) {
                submit.click();
            }
        });

        $(document).ajaxSuccess((event, xhr, settings, data) => {
            if (!data || data.success !== true || !settings.url) {
                return;
            }
            const path = new URL(settings.url, window.location.href).pathname.replace(/\/$/, '');
            sections.forEach((section, key) => {
                paneOf(key).querySelectorAll('form[action]').forEach((form) => {
                    if (new URL(form.action, window.location.href).pathname.replace(/\/$/, '') === path) {
                        dirty.delete(key);
                    }
                });
            });
            updateStatus();
        });

        window.addEventListener('beforeunload', (event) => {
            if (dirty.size > 0) {
                event.preventDefault();
                event.returnValue = '';
            }
        });

        const preview = document.getElementById('cfg-receipt-preview');
        const receiptForm = document.getElementById('receipt_config_form');

        function updatePreview() {
            const checked = (id) => {
                const box = document.getElementById(id);
                return box !== null && box.checked;
            };
            const toggle = (name, visible) => preview.querySelectorAll('[data-preview="' + name + '"]').forEach((node) => { node.hidden = !visible; });
            const copy = (name, sourceId) => {
                const source = document.getElementById(sourceId);
                if (source) {
                    preview.querySelector('[data-preview="' + name + '"]').textContent = source.value;
                }
            };
            const template = receiptForm.querySelector('[name="receipt_template"]');
            const fontSize = parseInt(document.getElementById('receipt_font_size').value, 10);

            toggle('company', checked('receipt_show_company_name'));
            toggle('taxes', checked('receipt_show_taxes'));
            toggle('tax_ind', checked('receipt_show_tax_ind'));
            toggle('total_discount', checked('receipt_show_total_discount'));
            toggle('description', checked('receipt_show_description'));
            toggle('serial', checked('receipt_show_serialnumber'));
            toggle('price', !template || template.value !== 'receipt_short');
            copy('company', 'company');
            copy('address', 'address');
            copy('phone', 'phone');
            copy('return_policy', 'return_policy');
            if (fontSize >= 6 && fontSize <= 32) {
                preview.querySelector('[data-preview="receipt"]').style.fontSize = fontSize + 'px';
            }
        }

        updatePreview();
        content.addEventListener('input', updatePreview);
        content.addEventListener('change', updatePreview);
        window.addEventListener('hashchange', route);
        window.addEventListener('popstate', route);
        shell.hidden = false;
        route();

        $(function() {
            content.addEventListener('input', markDirty);
            content.addEventListener('change', markDirty);
        });

        function markDirty(event) {
            const pane = event.target.closest('.tab-pane');
            const form = event.target.closest('form');
            if (pane === null || form === null) {
                return;
            }
            sections.forEach((section, key) => {
                if (section.pane === pane.id) {
                    dirty.add(key);
                }
            });
            updateStatus();
        }
    })();
</script>
