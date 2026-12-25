<?php
/**
 * Settings shell. manage.php renders every configuration form as a tab pane and includes this view last;
 * the script below moves those panes into the settings home and sidebar layout. Every form keeps its own
 * fields, validation and save endpoint.
 *
 * @var array $settingsGroups    Sections with key, panes, fields, attention, title and summary
 * @var array $settingsAttention Problems with section, icon (warning, mail or info), action and message
 * @var array $receiptPreview
 * @var array $config
 */
$sectionCount = array_sum(array_map(static fn (array $group): int => count($group['sections']), $settingsGroups));
$tints        = [
    ['#E7EEF5', '#2c3e50'], ['#E4F2EC', '#0E5C4C'], ['#FBEBDD', '#8A3B0B'],
    ['#F4EFDF', '#6B5412'], ['#EFE6E2', '#5A3424'], ['#EAE7F4', '#43337A'],
];
$attentionTint = ['#FDF3DC', '#6B4E06'];
$tileIndex     = 0;
$configUrl     = site_url('config');
$attentionIcons = [
    'warning' => '<path d="M12 9v4M12 17h.01"></path><path d="M10.3 3.9L1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"></path>',
    'mail'    => '<rect x="3" y="5" width="18" height="14" rx="2"></rect><path d="M3 7l9 6 9-6"></path>',
    'info'    => '<circle cx="12" cy="12" r="9"></circle><path d="M12 8v5M12 16h.01"></path>',
];
// Initials picked in the settings mockup; used while the (translated) title still starts and contains them.
$preferredArt = ['register' => 'RG', 'appearance' => 'AP', 'regional' => 'RE', 'ai_assistant' => 'AI'];
$tileArt      = [];
foreach ($settingsGroups as $group) {
    foreach ($group['sections'] as $section) {
        $words      = preg_split('/[^\p{L}\p{N}]+/u', mb_strtoupper($section['title']), -1, PREG_SPLIT_NO_EMPTY) ?: ['?'];
        $first      = mb_substr($words[0], 0, 1);
        $preferred  = $preferredArt[$section['key']] ?? '';
        $candidates = $preferred !== '' && str_starts_with($preferred, $first) && str_contains(mb_substr(implode('', $words), 1), mb_substr($preferred, 1)) ? [$preferred] : [];
        if (isset($words[1])) {
            $candidates[] = $first . mb_substr($words[1], 0, 1);
        }
        $rest       = mb_str_split(mb_substr(implode('', $words), 1));
        $consonants = array_filter($rest, static fn (string $letter): bool => !in_array($letter, ['A', 'E', 'I', 'O', 'U', 'Y'], true));
        foreach (array_merge($consonants, $rest) as $letter) {
            $candidates[] = $first . $letter;
        }
        $candidates[] = mb_substr($words[0], 0, 2);
        $tileArt[$section['key']] = current(array_diff($candidates, $tileArt)) ?: $candidates[0];
    }
}
?>
<div id="cfg-system-panes">
    <?php if (isset($storeSecurity)) : ?>
        <div class="tab-pane" id="security_tabs"><?= view('configs/security_config') ?></div>
    <?php endif; ?>
    <div class="tab-pane" id="approval_tab"><?= view('configs/approval_config') ?></div>
    <div class="tab-pane" id="customer_display_tab"><?= view('configs/customer_display_config') ?></div>
    <div class="tab-pane" id="offline_tab"><?= view('configs/offline_config') ?></div>
    <div class="tab-pane" id="system_tabs"><?= view('configs/system_info') ?></div>
    <div class="tab-pane" id="email_tabs"><?= view('configs/email_config') ?></div>
    <div class="tab-pane" id="message_tabs"><?= view('configs/message_config') ?></div>
    <div class="tab-pane" id="integrations_tabs"><?= view('configs/integrations_config') ?></div>
    <div class="tab-pane" id="ai_tabs"><?= view('configs/ai_config') ?></div>
    <div class="tab-pane" id="license_tabs"><?= view('configs/license_config') ?></div>
</div>

<div class="cfg" id="cfg" data-view="home" hidden>
<style>
    .cfg { --navy: #2c3e50; --navy-hover: #1a2633; --ink: #1E2B38; --muted: #5B6B7B; --line: #D5DCE3; --line-card: #DCE2E8; --line-soft: #E1E6EB; --line-faint: #EEF1F4; --page: #EEF1F4; --sunken: #F3F6F9; --danger: #B42318; --gold-tint: #FDF3DC; --gold-ink: #6B4E06; --blue-tint: #E7EEF5; --focus: 0 0 0 3px rgba(44, 62, 80, .12);
        position: fixed; top: var(--app-top, 0px); right: 0; bottom: var(--app-bottom, 0px); left: var(--app-rail-w, 0px); z-index: 1000; display: flex; margin: 0; background: var(--page); color: var(--ink); font-family: Inter, system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif; font-size: 14px; line-height: 1.4; }
    html.cfg-page, html.cfg-page body { height: 100%; overflow: hidden; }
    html.cfg-page body { background: #EEF1F4; }
    html.app-shell-ready .cfg { transition: left .18s ease; }
    .cfg-stage { flex: 1 1 auto; min-width: 0; min-height: 0; overflow: auto; }
    .cfg-home { padding: 28px 32px 40px; box-sizing: border-box; }
    .cfg[hidden], .cfg [hidden] { display: none !important; }
    .cfg a { color: var(--navy); }
    .cfg a:hover, .cfg a:focus { color: var(--navy-hover); }
    .cfg h1, .cfg h2, .cfg h3 { font-family: inherit; color: var(--ink); }
    .cfg-eyebrow { margin: 0 0 8px; font-size: 12px; font-weight: 600; letter-spacing: .04em; text-transform: uppercase; color: var(--muted); }
    .cfg-search { position: relative; }
    .cfg-search svg { position: absolute; left: 14px; top: 50%; transform: translateY(-50%); pointer-events: none; }
    .cfg-search input { width: 100%; box-sizing: border-box; height: 48px; padding: 0 48px 0 44px; border: 2px solid var(--navy); border-radius: 12px; background: #fff; font: inherit; font-size: 15px; color: var(--ink); }
    .cfg-search input:focus { outline: none; border-color: var(--navy); box-shadow: var(--focus); }
    .cfg-search kbd { position: absolute; right: 12px; top: 50%; transform: translateY(-50%); min-width: 22px; padding: 1px 6px; box-sizing: border-box; border: 1px solid var(--line); border-radius: 6px; background: var(--sunken); box-shadow: none; color: var(--muted); font: 600 12px/18px inherit; text-align: center; pointer-events: none; }
    .cfg-search input:not(:placeholder-shown) ~ kbd { display: none; }
    .cfg-side .cfg-search input { height: 38px; font-size: 13px; padding: 0 12px 0 36px; border-width: 1px; border-color: var(--line); border-radius: 10px; }
    .cfg-side .cfg-search svg { left: 12px; }
    .cfg-results { position: absolute; z-index: 20; left: 0; right: 0; top: calc(100% + 4px); background: #fff; border: 1px solid var(--line-card); border-radius: 10px; padding: 4px; max-height: 320px; overflow: auto; }
    .cfg-results a, .cfg-results p { display: block; margin: 0; padding: 8px 10px; border-radius: 6px; text-decoration: none; color: var(--ink); }
    .cfg-results a:hover, .cfg-results a:focus { background: var(--navy); color: #fff; outline: none; }
    .cfg-results small { display: block; font-size: 12px; opacity: .8; }
    .cfg-results p { color: var(--muted); }
    .cfg-home-head { display: flex; align-items: center; gap: 24px; flex-wrap: wrap; margin-bottom: 20px; }
    .cfg-home-head h1 { margin: 0 0 4px; font-size: 20px; font-weight: 700; }
    .cfg-home-head p { margin: 0; font-size: 14px; color: var(--muted); }
    .cfg-home-head .cfg-search { flex: 1 1 420px; max-width: 640px; margin-left: auto; }
    .cfg-attention { display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 12px; margin: 0 0 28px; padding: 0; list-style: none; }
    .cfg-attention li { display: flex; align-items: center; gap: 14px; min-height: 54px; padding: 12px 24px; box-sizing: border-box; border-radius: 14px; background: var(--gold-tint); color: var(--gold-ink); font-size: 14px; }
    .cfg-attention svg { flex: none; }
    .cfg-attention a { margin-left: auto; padding-left: 8px; font-weight: 600; color: var(--gold-ink); text-decoration: underline; white-space: nowrap; }
    .cfg-group { margin-bottom: 28px; }
    .cfg-group > .cfg-eyebrow { margin-bottom: 12px; font-size: 12px; letter-spacing: .06em; }
    .cfg-tiles { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; }
    .cfg-tile { display: flex; align-items: center; gap: 12px; min-height: 70px; padding: 12px 14px; box-sizing: border-box; background: #fff; border: 1px solid var(--line-soft); border-radius: 14px; text-decoration: none; color: var(--ink); min-width: 0; transition: border-color .12s; }
    .cfg-tile:hover, .cfg-tile:focus { border-color: var(--navy); outline: none; text-decoration: none; color: var(--ink); }
    .cfg-tile:focus-visible { box-shadow: var(--focus); }
    .cfg-tile-art { width: 40px; height: 40px; flex: none; border-radius: 10px; display: flex; align-items: center; justify-content: center; font-size: 13px; font-weight: 700; letter-spacing: .02em; }
    .cfg-tile-text { min-width: 0; }
    .cfg-tile b { display: block; font-size: 15px; font-weight: 600; line-height: 1.3; }
    .cfg-tile small { display: block; margin-top: 2px; font-size: 13px; line-height: 1.35; color: var(--muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .cfg-tile.is-attention small { color: var(--gold-ink); }
    .cfg-section { display: grid; grid-template-columns: 236px minmax(0, 1fr); height: 100%; }
    .cfg-side { display: flex; flex-direction: column; gap: 12px; min-height: 0; overflow: auto; box-sizing: border-box; background: #fff; border-right: 1px solid var(--line-card); padding: 20px 12px; }
    .cfg-side-head { display: flex; flex-direction: column; gap: 2px; padding: 0 4px; }
    .cfg-side-head h2 { margin: 0; font-size: 17px; font-weight: 700; }
    .cfg-back { display: inline-flex; align-items: center; gap: 4px; font-size: 12px; font-weight: 600; text-decoration: none; color: var(--muted) !important; }
    .cfg-back:hover, .cfg-back:focus { color: var(--navy) !important; }
    .cfg-nav { display: flex; flex-direction: column; gap: 2px; }
    .cfg-nav .cfg-eyebrow { margin: 10px 0 2px; padding: 0 10px; font-size: 11px; letter-spacing: .06em; }
    .cfg-nav a { display: flex; align-items: center; min-height: 32px; padding: 0 10px; border-radius: 8px; font-size: 13px; color: var(--ink); text-decoration: none; }
    .cfg-nav a:hover, .cfg-nav a:focus { background: var(--sunken); color: var(--ink); outline: none; }
    .cfg-nav a[aria-current="page"] { background: var(--navy); color: #fff; font-weight: 600; }
    .cfg-main { display: flex; flex-direction: column; min-width: 0; min-height: 0; overflow: auto; }
    .cfg-main > [data-cfg-panes] { flex: 1 0 auto; padding: 24px 32px 8px; }
    .cfg .tab-content > .tab-pane { display: none; }
    .cfg .tab-content > .tab-pane.active { display: block; }
    .cfg .tab-content > #receipt_tab.active { display: grid; grid-template-columns: minmax(0, 1fr) 330px; gap: 24px; align-items: start; }
    .cfg-pane-head { display: flex; align-items: flex-end; justify-content: space-between; gap: 16px; margin-bottom: 16px; }
    .cfg-pane-head h2 { margin: 2px 0 0; font-size: 18px; font-weight: 700; }
    .cfg-crumb, .cfg-legend { font-size: 13px; color: var(--muted); }
    .cfg-legend b { color: var(--danger); }
    .cfg .tab-pane + .tab-pane.active { margin-top: 8px; }
    .cfg .tab-pane > form, .cfg .tab-pane > .container-fluid, .cfg .tab-pane > div:not(.cfg-preview) { background: #fff; border: 1px solid var(--line-card); border-radius: 14px; padding: 20px 24px; margin: 0 0 16px; }
    .cfg .tab-pane fieldset { border: 0; margin: 0; padding: 0; min-width: 0; }
    /* Card forms (Store profile): stacked labels with a Required or Optional hint, grouped in cards as in the mockup. */
    .cfg .tab-pane > form.cfg-cards { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16px; align-items: start; background: none; border: 0; border-radius: 0; padding: 0; }
    .cfg form.cfg-cards > .error_message_box { grid-column: 1 / -1; margin: 0; padding: 0; list-style: none; }
    .cfg form.cfg-cards > .error_message_box:empty { display: none; }
    .cfg .tab-pane .cfg-card { display: flow-root; background: #fff; border: 1px solid var(--line-card); border-radius: 14px; padding: 20px 20px 4px; }
    .cfg .cfg-card-wide { grid-column: 1 / -1; }
    .cfg .tab-pane .cfg-card legend { float: left; display: flex; align-items: baseline; justify-content: space-between; gap: 12px; width: 100%; margin: 0 0 16px; padding: 0; border: 0; }
    .cfg .cfg-card legend small { font-size: 12px; font-weight: 400; letter-spacing: 0; text-transform: none; color: var(--muted); }
    .cfg .cfg-card legend + * { clear: both; }
    .cfg .cfg-field { margin-bottom: 16px; min-width: 0; }
    .cfg .cfg-field-head { display: flex; align-items: baseline; justify-content: space-between; gap: 8px; margin-bottom: 6px; }
    .cfg .cfg-field-head label { margin: 0; font-size: 13px; font-weight: 600; color: var(--ink); }
    .cfg .cfg-field-head label.required::after { content: none; }
    .cfg .cfg-field-head span { font-size: 12px; color: var(--muted); white-space: nowrap; }
    .cfg .cfg-field-pair { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
    .cfg .tab-pane .cfg-card .form-control { height: 40px; padding: 8px 12px; font-size: 14px; }
    .cfg .tab-pane .cfg-card textarea.form-control { height: auto; min-height: 76px; }
    .cfg .cfg-logo { display: flex; align-items: center; gap: 16px; margin: 0; }
    .cfg .cfg-logo-frame { width: 136px; height: 80px; margin: 0; padding: 4px; box-sizing: border-box; overflow: hidden; border: 1px solid var(--line-soft); border-radius: 10px; background: var(--sunken); color: var(--muted); font-size: 12px; line-height: 70px; text-align: center; }
    .cfg .cfg-logo-frame img { max-width: 100%; max-height: 100%; vertical-align: middle; }
    .cfg .cfg-logo-actions { display: flex; flex-direction: column; align-items: flex-start; gap: 8px; }
    .cfg .cfg-display-images { display: flex; flex-wrap: wrap; gap: 12px; margin-bottom: 16px; }
    .cfg .cfg-display-images:empty { display: none; }
    .cfg .cfg-display-image { display: flex; flex-direction: column; gap: 6px; margin: 0; font-size: 13px; font-weight: 400; cursor: pointer; }
    .cfg .cfg-logo-actions .btn { height: 36px; padding: 0 14px; font-size: 13px; font-weight: 600; line-height: 34px; }
    .cfg .tab-pane .cfg-btn-danger { border-color: #F1C2C2; color: var(--danger); }
    .cfg .tab-pane legend { font-size: 12px; font-weight: 600; letter-spacing: .04em; text-transform: uppercase; color: var(--muted); border-bottom: 1px solid var(--line-faint); padding-bottom: 8px; margin: 8px 0 16px; }
    .cfg #required_fields_message, .cfg [id^="submit_"] { display: none; }
    .cfg .form-horizontal .control-label { text-align: left; color: var(--ink); font-weight: 600; font-size: 13px; line-height: 18px; padding-top: 10px; }
    .cfg .form-horizontal .form-group { margin-bottom: 14px; }
    @media (min-width: 768px) {
        /* A fixed label column keeps long labels on one line; the Bootstrap columns after it keep their widths and shrink to fit. */
        .cfg .form-horizontal .form-group { display: flex; align-items: flex-start; }
        .cfg .form-horizontal .form-group::before, .cfg .form-horizontal .form-group::after { display: none; }
        .cfg .form-horizontal .form-group > .control-label { flex: 0 0 210px; width: 210px; }
        .cfg .form-horizontal .form-group > [class*="col-"]:not(.control-label) { flex: 0 1 auto; min-width: 0; }
    }
    .cfg .form-horizontal .form-group-sm .form-control-static { min-height: 38px; padding-top: 10px; font-size: 13px; }
    /* ospos.css zeroes every margin, so checkboxes sit at the top of their row. Centre them on the 38px field line. */
    .cfg .tab-pane input[type="checkbox"], .cfg .tab-pane input[type="radio"] { width: 18px; height: 18px; margin: 0; vertical-align: middle; cursor: pointer; }
    .cfg .form-horizontal [class*="col-"] > input[type="checkbox"], .cfg .form-horizontal [class*="col-"] > input[type="radio"] { margin-top: 10px; }
    .cfg .form-horizontal [class*="col-"] > input[type="checkbox"] + label, .cfg .form-horizontal [class*="col-"] > input[type="radio"] + label { margin: 10px 12px 0 6px; vertical-align: top; font-weight: 400; line-height: 18px; }
    .cfg .form-horizontal [class*="col-"] label.control-label:has(> .glyphicon:only-child) { padding: 0; margin: 10px 0 0 4px; line-height: 18px; vertical-align: top; color: var(--muted); }
    .cfg .tab-pane .checkbox, .cfg .tab-pane .radio { margin: 0; padding-top: 10px; min-height: 38px; box-sizing: border-box; }
    .cfg .tab-pane .checkbox label, .cfg .tab-pane .radio label, .cfg .tab-pane .checkbox-inline, .cfg .tab-pane .radio-inline { display: inline-flex; align-items: center; gap: 8px; min-height: 18px; padding-left: 0; font-weight: 400; line-height: 18px; }
    .cfg .tab-pane .checkbox input[type="checkbox"], .cfg .tab-pane .radio input[type="radio"], .cfg .tab-pane .checkbox-inline input, .cfg .tab-pane .radio-inline input { position: static; margin: 0; }
    .cfg .tab-pane .checkbox-inline, .cfg .tab-pane .radio-inline { padding-top: 10px; margin: 0 16px 0 0; }
    .cfg .tab-pane td > input[type="checkbox"], .cfg .tab-pane th > input[type="checkbox"] { margin: 0; }
    /* Bootstrap Toggle unit switches (discount in currency or percent) become a segmented field suffix. */
    .cfg .input-group-btn .toggle.btn { height: 38px !important; width: 64px !important; min-width: 64px; border: 1px solid var(--line); border-left: 0; border-radius: 0 10px 10px 0; overflow: hidden; box-shadow: none; }
    .cfg .toggle .toggle-group .btn { display: flex; align-items: center; justify-content: center; padding: 0 10px; border: 0; border-radius: 0; box-shadow: none; font-size: 13px; line-height: 1; }
    .cfg .tab-pane .toggle .toggle-on { background: var(--navy); color: #fff; }
    .cfg .tab-pane .toggle .toggle-off { background: var(--sunken); color: var(--ink); }
    .cfg .toggle .toggle-handle { display: none; }
    .cfg .toggle:focus-within { box-shadow: var(--focus); }
    .cfg label.text-danger.required, .cfg .control-label.text-danger { color: var(--ink); }
    .cfg label.required::after { content: " *"; color: var(--danger); }
    .cfg .form-control { min-height: 38px; border: 1px solid var(--line); border-radius: 10px; box-shadow: none; color: var(--ink); background-color: #fff; }
    .cfg .form-control:focus { border-color: var(--navy); box-shadow: var(--focus); }
    .cfg .tab-pane textarea.form-control { height: 88px; resize: vertical; }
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
    .cfg .cfg-off { display: none !important; }
    .cfg .cfg-flash { background: var(--blue-tint); border-radius: 10px; transition: background .6s; }
    .cfg-savebar { position: sticky; bottom: 0; z-index: 10; display: flex; align-items: center; justify-content: space-between; gap: 16px; min-height: 68px; padding: 12px 104px 12px 32px; box-sizing: border-box; background: #fff; border-top: 1px solid var(--line-card); }
    .cfg-status { display: flex; align-items: center; gap: 8px; min-width: 0; font-size: 13px; color: var(--muted); }
    .cfg-status::before { content: ""; flex: none; width: 8px; height: 8px; border-radius: 999px; background: var(--line); }
    .cfg-status.is-dirty { color: var(--ink); }
    .cfg-status.is-dirty::before { background: var(--navy); }
    .cfg-status b { font-weight: 600; }
    .cfg-status span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; color: var(--muted); }
    .cfg-actions { display: flex; flex: none; gap: 8px; }
    .cfg-save, .cfg-discard { height: 44px; padding: 0 22px; border-radius: 10px; font: inherit; font-weight: 600; }
    .cfg-save { border: 0; background: var(--navy); color: #fff; }
    .cfg-save:hover, .cfg-save:focus { background: var(--navy-hover); outline: none; box-shadow: var(--focus); }
    .cfg-discard { border: 1px solid var(--line); background: #fff; color: var(--ink); }
    .cfg-discard:hover, .cfg-discard:focus { border-color: var(--navy); outline: none; box-shadow: var(--focus); }
    .cfg-discard:disabled { opacity: .5; cursor: default; box-shadow: none; border-color: var(--line); }
    .cfg-preview { position: sticky; top: 12px; display: flex; flex-direction: column; gap: 10px; padding: 16px; background: var(--sunken); border: 1px solid var(--line-card); border-radius: 16px; }
    .cfg-preview p { margin: 0; font-size: 12px; color: var(--muted); }
    .cfg-receipt { background: #fff; border: 1px solid var(--line-soft); border-radius: 4px; padding: 16px; font-family: "JetBrains Mono", ui-monospace, "Cascadia Mono", Consolas, monospace; line-height: 1.45; overflow-wrap: anywhere; }
    .cfg-receipt .c { text-align: center; }
    .cfg-receipt table { width: 100%; border-collapse: collapse; margin: 6px 0; }
    .cfg-receipt th, .cfg-receipt td { padding: 1px 0; vertical-align: top; text-align: left; font-weight: 400; }
    .cfg-receipt th { border-bottom: 1px dashed #A9B4BF; }
    .cfg-receipt .r { text-align: right; white-space: nowrap; padding-left: 6px; }
    .cfg-receipt .m { color: var(--muted); }
    .cfg-receipt .rule { border-top: 1px dashed #A9B4BF; margin: 6px 0; }
    .cfg-receipt .row-total { display: flex; justify-content: space-between; gap: 8px; }
    .cfg-receipt .grand { font-weight: 700; }
    .cfg .cfg-ai-choices, .cfg .cfg-ai-providers { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; margin-bottom: 16px; }
    .cfg .cfg-ai-providers { grid-template-columns: repeat(3, minmax(0, 1fr)); }
    .cfg .cfg-ai-choice { display: flex; align-items: flex-start; gap: 12px; margin: 0; padding: 16px; border: 1px solid var(--line); border-radius: 12px; font-weight: 400; cursor: pointer; }
    .cfg .cfg-ai-choice:has(input:checked) { border-color: var(--navy); box-shadow: inset 0 0 0 1px var(--navy); background: var(--sunken); }
    .cfg .cfg-ai-choice:has(input:focus-visible) { box-shadow: var(--focus); }
    .cfg .cfg-ai-choice b, .cfg .cfg-ai-options b { display: block; font-size: 14px; font-weight: 600; }
    .cfg .cfg-ai-choice small, .cfg .cfg-ai-options small { display: block; margin-top: 2px; font-size: 13px; color: var(--muted); }
    .cfg .cfg-ai-facts { display: grid; grid-template-columns: 180px minmax(0, 1fr); gap: 10px 16px; margin: 0 0 16px; }
    .cfg .cfg-ai-facts dt { font-size: 13px; font-weight: 600; }
    .cfg .cfg-ai-facts dd { margin: 0; display: flex; align-items: center; gap: 8px; }
    .cfg .cfg-ai-muted, .cfg .cfg-ai-help { color: var(--muted); font-size: 13px; }
    .cfg .cfg-ai-help { margin: 6px 0 0; }
    .cfg .cfg-ai-dot { width: 8px; height: 8px; border-radius: 999px; background: var(--danger); }
    .cfg .cfg-ai-dot.is-ready { background: #1F7A4D; }
    .cfg .cfg-ai-saved { display: flex; gap: 8px; flex-wrap: wrap; }
    .cfg .cfg-ai-saved[hidden] { display: none; }
    .cfg .cfg-ai-saved-key { flex: 1 1 220px; width: auto; display: flex; align-items: center; background: var(--sunken); color: var(--muted); }
    .cfg .cfg-ai-saved .btn { height: 40px; padding: 0 14px; font-weight: 600; }
    .cfg .cfg-ai-test { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; margin-bottom: 16px; }
    .cfg .cfg-ai-test .btn { height: 40px; padding: 0 16px; font-weight: 600; }
    .cfg .cfg-ai-result { padding: 8px 12px; border-radius: 10px; font-size: 13px; font-weight: 600; }
    .cfg .cfg-ai-result.is-ok { background: #E4F2EC; color: #0E5C4C; }
    .cfg .cfg-ai-result.is-error, .cfg .cfg-ai-error { background: #FDECEC; color: var(--danger); }
    .cfg .cfg-ai-error { margin: 0 0 16px; padding: 10px 12px; border-radius: 10px; font-size: 13px; }
    .cfg .cfg-ai-custom { margin-top: 8px; }
    .cfg .cfg-ai-options { display: flex; flex-direction: column; gap: 12px; margin-bottom: 8px; }
    .cfg .cfg-ai-options label { display: flex; align-items: flex-start; gap: 10px; margin: 0; font-weight: 400; cursor: pointer; }
    @media (max-width: 1199px) {
        .cfg-tiles { grid-template-columns: repeat(3, minmax(0, 1fr)); }
    }
    @media (max-width: 991px) {
        .cfg-tiles { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        .cfg-section { grid-template-columns: minmax(0, 1fr); grid-template-rows: auto minmax(0, 1fr); }
        .cfg-side { max-height: 40vh; border-right: 0; border-bottom: 1px solid var(--line-card); }
        .cfg-home, .cfg-main > [data-cfg-panes] { padding-left: 16px; padding-right: 16px; }
        .cfg .tab-content > #receipt_tab.active { grid-template-columns: minmax(0, 1fr); }
        .cfg .tab-pane > form.cfg-cards { grid-template-columns: minmax(0, 1fr); }
        .cfg .cfg-ai-choices, .cfg .cfg-ai-providers, .cfg .cfg-ai-facts { grid-template-columns: minmax(0, 1fr); }
    }
    @media (max-width: 599px) {
        .cfg-tiles { grid-template-columns: minmax(0, 1fr); }
    }
    #security_tabs .cfg-ai-options label { min-height: 44px; }
    #security_tabs .security-reset-card { margin-top: 16px; padding-bottom: 20px; }
    #security_proof {
        position: fixed;
        inset: 0;
        margin: auto;
        width: min(500px, calc(100vw - 32px));
        height: fit-content;
        max-height: calc(100dvh - 32px);
        overflow: auto;
        padding: 0;
        border: 1px solid #DCE2E8;
        border-radius: 16px;
        background: #fff;
        color: #1E2B38;
        font: 14px/1.4 Inter, system-ui, -apple-system, "Segoe UI", sans-serif;
    }
    #security_proof::backdrop { background: rgba(30, 43, 56, .45); }
    #security_proof form { margin: 0; }
    #security_proof header, #security_proof footer { display: flex; align-items: center; gap: 10px; }
    #security_proof header { padding: 12px 20px; border-bottom: 1px solid #E1E6EB; color: #2c3e50; }
    #security_proof h2 { flex: 1; margin: 0; font: 700 18px/1.3 Inter, system-ui, sans-serif; color: #1E2B38; }
    #security_proof .proof-fields { display: grid; gap: 16px; padding: 20px; }
    #security_proof p { margin: 0; color: #5B6B7B; font-size: 13px; overflow-wrap: anywhere; }
    #security_proof p:empty, #security_proof label[hidden] { display: none; }
    #security_proof label { margin: 0; font-size: 13px; font-weight: 600; }
    #security_proof input:not([type=checkbox]) {
        display: block;
        width: 100%;
        height: 44px;
        padding: 0 12px;
        margin-top: 6px;
        border: 1px solid #D5DCE3;
        border-radius: 10px;
        font-size: 16px;
        font-weight: 400;
    }
    #security_proof input:not([type=checkbox]):focus {
        outline: none;
        border-color: #2c3e50;
        box-shadow: 0 0 0 3px rgba(44, 62, 80, .12);
    }
    #security_proof footer {
        justify-content: flex-end;
        flex-wrap: wrap;
        padding: 16px 20px;
        background: #F7F9FB;
        border-top: 1px solid #E1E6EB;
    }
    #security_proof button, #security_reset {
        border: 1px solid #D5DCE3;
        background: #fff;
        border-radius: 10px;
        min-height: 44px;
        padding: 0 20px;
        font-weight: 600;
        color: #2c3e50;
    }
    #security_proof header button { display: grid; place-items: center; width: 44px; padding: 0; }
    #security_proof button:hover { border-color: #2c3e50; }
    #security_proof button[type=submit]:not(.proof-danger) { background: #2c3e50; color: #fff; border-color: #2c3e50; }
    #security_proof button[type=submit]:not(.proof-danger):hover { background: #1a2633; }
    #security_reset, #security_proof .error, #security_proof button.proof-danger { color: #B42318; border-color: #F1C2C2; }
    #security_reset:disabled, #security_proof button:disabled { opacity: .5; cursor: not-allowed; }
</style>
    <div class="cfg-stage" data-cfg-stage>
    <div class="cfg-home" data-cfg-home>
        <div class="cfg-home-head">
            <div>
                <h1><?= lang('Config.settings_title') ?></h1>
                <p><?= esc($config['company']) ?> · <?= lang('Config.settings_section_count', [$sectionCount]) ?></p>
            </div>
            <div class="cfg-search" data-cfg-search>
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#5B6B7B" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"></circle><path d="M21 21l-4.3-4.3"></path></svg>
                <label for="cfg-search-home" class="sr-only"><?= lang('Config.settings_search_label') ?></label>
                <input type="search" id="cfg-search-home" autocomplete="off" placeholder="<?= esc(lang('Config.settings_search_placeholder'), 'attr') ?>" aria-controls="cfg-results-home" aria-keyshortcuts="/">
                <kbd aria-hidden="true">/</kbd>
                <div class="cfg-results" id="cfg-results-home" hidden></div>
            </div>
        </div>

        <?php if ($settingsAttention !== []): ?>
            <h2 class="sr-only"><?= lang('Config.settings_attention_title') ?></h2>
            <ul class="cfg-attention" data-cfg-attention>
                <?php foreach ($settingsAttention as $item): ?>
                    <li data-cfg-attention-icon="<?= esc($item['icon'], 'attr') ?>">
                        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><?= $attentionIcons[$item['icon']] ?? $attentionIcons['warning'] ?></svg>
                        <span><?= esc($item['message']) ?></span>
                        <a href="<?= esc($configUrl, 'attr') ?>#section-<?= esc($item['section'], 'attr') ?>"><?= esc($item['action']) ?></a>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>

        <?php foreach ($settingsGroups as $group): ?>
            <section class="cfg-group">
                <h2 class="cfg-eyebrow"><?= esc($group['title']) ?></h2>
                <div class="cfg-tiles">
                    <?php foreach ($group['sections'] as $section): ?>
                        <?php [$tint, $tintInk] = $section['attention'] ? $attentionTint : $tints[$tileIndex++ % count($tints)]; ?>
                        <a class="cfg-tile<?= $section['attention'] ? ' is-attention' : '' ?>" href="<?= esc($configUrl, 'attr') ?>#section-<?= esc($section['key'], 'attr') ?>" data-cfg-tile="<?= esc($section['key'], 'attr') ?>">
                            <span class="cfg-tile-art" style="background: <?= $tint ?>; color: <?= $tintInk ?>;" aria-hidden="true"><?= esc($tileArt[$section['key']]) ?></span>
                            <span class="cfg-tile-text">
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
            <div class="cfg-side-head">
                <a class="cfg-back" href="<?= esc($configUrl, 'attr') ?>">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 18l-6-6 6-6"></path></svg>
                    <?= lang('Config.settings_back_home') ?>
                </a>
                <h2><?= lang('Config.settings_title') ?></h2>
            </div>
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
                        <a href="<?= esc($configUrl, 'attr') ?>#section-<?= esc($section['key'], 'attr') ?>" data-cfg-key="<?= esc($section['key'], 'attr') ?>" data-cfg-pane="<?= esc(implode(' ', $section['panes']), 'attr') ?>" data-cfg-fields="<?= esc(implode(' ', $section['fields']), 'attr') ?>" data-cfg-group="<?= esc($group['title'], 'attr') ?>"><?= esc($section['title']) ?></a>
                    <?php endforeach; ?>
                <?php endforeach; ?>
            </nav>
        </aside>

        <div class="cfg-main">
            <div data-cfg-panes>
                <header class="cfg-pane-head" data-cfg-head>
                    <div>
                        <div class="cfg-crumb" data-cfg-crumb></div>
                        <h2 data-cfg-title></h2>
                    </div>
                    <span class="cfg-legend" data-cfg-legend><b>*</b> <?= lang('Common.required') ?></span>
                </header>
            </div>
            <div class="cfg-savebar" data-cfg-savebar>
                <span class="cfg-status" data-cfg-status role="status"><?= lang('Config.settings_no_changes') ?></span>
                <span class="cfg-actions">
                    <button type="button" class="cfg-discard" data-cfg-discard disabled><?= lang('Config.settings_discard') ?></button>
                    <button type="button" class="cfg-save" data-cfg-save><?= lang('Config.settings_save') ?></button>
                </span>
            </div>
        </div>
    </div>
    </div>

    <div hidden>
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
        const stage = shell.querySelector('[data-cfg-stage]');
        const content = document.getElementById('system_tab').parentElement;
        const links = Array.from(shell.querySelectorAll('.cfg-nav a[data-cfg-key]'));
        const sections = new Map(links.map((link) => [link.dataset.cfgKey, {
            panes: link.dataset.cfgPane.split(' '),
            fields: link.dataset.cfgFields.split(' ').filter((name) => name !== ''),
            group: link.dataset.cfgGroup,
            title: link.textContent.trim(),
            link: link,
        }]));
        const head = shell.querySelector('[data-cfg-head]');
        const status = shell.querySelector('[data-cfg-status]');
        const saveBar = shell.querySelector('[data-cfg-savebar]');
        const discardButton = shell.querySelector('[data-cfg-discard]');
        const dirty = new Map();
        let current = null;

        document.querySelectorAll('ul.nav-tabs[data-tabs]').forEach((tabs) => tabs.remove());
        content.parentElement.insertBefore(shell, content);
        shell.querySelector('[data-cfg-panes]').appendChild(content);
        Array.from(document.getElementById('cfg-system-panes').children).forEach((pane) => content.appendChild(pane));
        document.getElementById('system_tab').remove();

        content.querySelectorAll(':scope > .tab-pane').forEach((pane) => pane.classList.remove('active', 'in', 'fade'));
        document.documentElement.classList.add('config-ready');
        document.getElementById('receipt_tab').appendChild(document.getElementById('cfg-receipt-preview'));

        // A pane shared by two sections shows each one only its own rows: the section that names fields gets
        // the rows holding them, the other section the rest.
        const sharers = new Map();
        sections.forEach((section, key) => section.panes.forEach((paneId) => sharers.set(paneId, (sharers.get(paneId) || []).concat(key))));
        sharers.forEach((keys, paneId) => {
            if (keys.length < 2) {
                return;
            }
            const fallback = keys.find((key) => sections.get(key).fields.length === 0) || keys[0];
            document.getElementById(paneId).querySelectorAll('.form-group').forEach((row) => {
                if (row.parentElement.closest('.form-group') !== null) {
                    return;
                }
                const names = [row.id];
                row.querySelectorAll('[id], [name], label[for]').forEach((node) => {
                    names.push(node.id, (node.getAttribute('name') || '').replace(/\[.*$/, ''), node.htmlFor || '');
                });
                row.dataset.cfgOwner = keys.find((key) => sections.get(key).fields.some((field) => names.includes(field))) || fallback;
            });
        });

        const fieldIndex = [];
        const indexedPanes = new Set();
        sections.forEach((section, key) => {
            fieldIndex.push({ key: key, label: section.title, section: section.title, field: '' });
            if (key === 'security') {
                fieldIndex.push({ key, label: <?= json_encode(lang('Security2fa.title') . ' (2FA)') ?>, section: section.title, field: '' });
            }
            section.panes.filter((paneId) => !indexedPanes.has(paneId)).forEach((paneId) => {
                indexedPanes.add(paneId);
                document.getElementById(paneId).querySelectorAll('label').forEach((label) => {
                    const text = (label.querySelector('b') || label).textContent.replace(/\s+/g, ' ').trim();
                    const owner = label.closest('[data-cfg-owner]');
                    const ownerKey = owner === null ? key : owner.dataset.cfgOwner;
                    if (text !== '' && !label.classList.contains('sr-only')) {
                        fieldIndex.push({ key: ownerKey, label: text, section: sections.get(ownerKey).title, field: label.htmlFor || '' });
                    }
                });
            });
        });

        const panesOf = (key) => key === null ? [] : sections.get(key).panes.map((paneId) => document.getElementById(paneId));
        const submitsOf = (key) => panesOf(key).map((pane) => pane.querySelector('[id^="submit_"]')).filter((submit) => submit !== null);
        const dirtyPanesOf = (key) => panesOf(key).filter((pane) => dirty.has(pane.id));

        function updateStatus() {
            const dirtyPanes = dirtyPanesOf(current);
            const isDirty = dirtyPanes.length > 0;
            status.replaceChildren();
            if (isDirty) {
                const title = document.createElement('b');
                title.textContent = <?= json_encode(lang('Config.settings_unsaved')) ?>;
                status.appendChild(title);
                const fields = Array.from(new Set(dirtyPanes.flatMap((pane) => Array.from(dirty.get(pane.id).values())))).filter((name) => name !== '');
                if (fields.length > 0) {
                    const list = document.createElement('span');
                    list.textContent = '\u00B7 ' + fields.join(', ');
                    status.appendChild(list);
                }
            } else {
                status.textContent = <?= json_encode(lang('Config.settings_no_changes')) ?>;
            }
            status.classList.toggle('is-dirty', isDirty);
            discardButton.disabled = !isDirty;
        }

        function show(key, field) {
            if (!sections.has(key)) {
                key = null;
            }
            current = key;
            shell.dataset.view = key === null ? 'home' : 'section';
            shell.querySelector('[data-cfg-home]').hidden = key !== null;
            shell.querySelector('[data-cfg-section]').hidden = key === null;
            const section = key === null ? null : sections.get(key);
            const panes = panesOf(key);
            content.querySelectorAll(':scope > .tab-pane').forEach((pane) => pane.classList.toggle('active', panes.includes(pane)));
            content.querySelectorAll('[data-cfg-owner]').forEach((row) => row.classList.toggle('cfg-off', row.dataset.cfgOwner !== key));
            links.forEach((link) => link.dataset.cfgKey === key ? link.setAttribute('aria-current', 'page') : link.removeAttribute('aria-current'));
            if (section !== null) {
                head.querySelector('[data-cfg-crumb]').textContent = <?= json_encode(lang('Config.settings_title')) ?> + ' \u00B7 ' + section.group;
                head.querySelector('[data-cfg-title]').textContent = section.title;
                head.querySelector('[data-cfg-legend]').hidden = !panes.some((pane) => pane.querySelector('.cfg-cards') === null
                    && Array.from(pane.querySelectorAll('label.required')).some((label) => label.closest('.cfg-off') === null));
                saveBar.hidden = submitsOf(key).length === 0;
                updateStatus();
            }

            // Every section opens at its top; scrollIntoView can also move the page itself, so reset that too.
            stage.scrollTop = 0;
            shell.querySelector('.cfg-main').scrollTop = 0;
            const target = field ? document.getElementById(field) : null;
            if (target) {
                target.scrollIntoView({ block: 'center' });
                const row = target.closest('.form-group') || target;
                row.classList.add('cfg-flash');
                setTimeout(() => row.classList.remove('cfg-flash'), 1600);
                target.focus({ preventScroll: true });
            }
            document.documentElement.scrollTop = 0;
            document.body.scrollTop = 0;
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

        discardButton.addEventListener('click', () => {
            const dirtyPanes = dirtyPanesOf(current);
            if (dirtyPanes.length > 0) {
                dirtyPanes.forEach((pane) => dirty.delete(pane.id));
                window.location.reload();
            }
        });

        document.addEventListener('keydown', (event) => {
            const typing = event.target.closest('input, textarea, select, [contenteditable="true"]');
            if (event.key !== '/' || typing !== null || event.ctrlKey || event.metaKey || event.altKey) {
                return;
            }
            event.preventDefault();
            document.getElementById(current === null ? 'cfg-search-home' : 'cfg-search-side').focus();
        });

        shell.querySelector('[data-cfg-save]').addEventListener('click', () => {
            const dirtyPanes = dirtyPanesOf(current);
            (dirtyPanes.length > 0 ? dirtyPanes : panesOf(current))
                .map((pane) => pane.querySelector('[id^="submit_"]'))
                .filter((submit) => submit !== null)
                .forEach((submit) => submit.click());
        });

        $(document).ajaxSuccess((event, xhr, settings, data) => {
            if (!data || data.success !== true || !settings.url) {
                return;
            }
            const path = new URL(settings.url, window.location.href).pathname.replace(/\/$/, '');
            content.querySelectorAll(':scope > .tab-pane').forEach((pane) => {
                pane.querySelectorAll('form[action]').forEach((form) => {
                    if (new URL(form.action, window.location.href).pathname.replace(/\/$/, '') === path) {
                        dirty.delete(pane.id);
                        remember(pane);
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
        // The application shell (partial/app_shell.php) places the settings layout between its top bar, rail and footer.
        document.documentElement.classList.add('cfg-page', 'app-fill');
        shell.hidden = false;
        route();

        // A field counts as changed only while its value differs from the one the page loaded with, so events
        // fired by scripts or browser autofill that leave the value alone do not ask to save.
        const initialValues = new Map();
        const fieldsOf = (root) => root.querySelectorAll('form input, form select, form textarea');
        const valueOf = (field) => {
            if (field.type === 'checkbox' || field.type === 'radio') {
                return field.checked;
            }
            return field.multiple && field.selectedOptions ? Array.from(field.selectedOptions, (option) => option.value).join('\n') : field.value;
        };
        const remember = (root) => fieldsOf(root).forEach((field) => initialValues.set(field, valueOf(field)));
        const isChanged = (field) => !initialValues.has(field) || initialValues.get(field) !== valueOf(field);

        $(function() {
            remember(content);
            content.addEventListener('input', markDirty);
            content.addEventListener('change', markDirty);
        });

        function markDirty(event) {
            const field = event.target;
            const pane = field.closest('.tab-pane');
            const form = field.closest('form');
            if (pane === null || form === null || !field.matches('input, select, textarea') || field.type === 'search') {
                return;
            }
            const group = field.type === 'radio' && field.name !== ''
                ? Array.from(form.querySelectorAll('input[type="radio"]')).filter((radio) => radio.name === field.name)
                : [field];
            const key = group[0];
            const labelFor = field.id ? form.querySelector('label[for="' + CSS.escape(field.id) + '"]') : null;
            const label = labelFor || field.closest('.form-group')?.querySelector('.control-label') || null;
            const name = label ? (label.querySelector('b') || label).textContent.replace(/\s+/g, ' ').replace(/\s*\*$/, '').trim() : '';
            const changes = dirty.get(pane.id) || new Map();
            if (group.some(isChanged)) {
                changes.set(key, name);
            } else {
                changes.delete(key);
            }
            if (changes.size > 0) {
                dirty.set(pane.id, changes);
            } else {
                dirty.delete(pane.id);
            }
            updateStatus();
        }
    })();
</script>
