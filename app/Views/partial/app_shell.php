<?php
/**
 * Application shell for every signed-in page: the module rail on the left, the top bar fixed above the page
 * and the footer kept visible. header.php carries gulp inject blocks and cannot change, so this partial is
 * rendered from its <head> (through header_js.php) and moves the rail into <body> as soon as it exists.
 *
 * @var array  $allowed_modules
 * @var object $user_info
 */

use App\Libraries\CustomerDisplay;
use App\Libraries\OfflinePriceList;
use Config\OSPOS;
use Config\Services;

if (! isset($user_info, $allowed_modules)) {
    return;
}

$activeModule = (string) Services::request()->getUri()->getSegment(1);
// The register needs every pixel, so it always opens with the rail collapsed and leaves the saved choice alone.
$autoCollapse = $activeModule === 'sales';
?>
<link rel="stylesheet" href="<?= base_url('css/app_rail.css?v=4') ?>">
<link rel="stylesheet" href="<?= base_url('css/app_shell.css?v=4') ?>">
<?php if (in_array($activeModule, ['home', 'employees', 'attributes', 'expenses_categories', 'customers', 'suppliers', 'supplier_accounts', 'items', 'item_kits', 'purchase_orders', 'offline_sales', 'security'], true)) : ?>
    <link rel="stylesheet" href="<?= base_url('css/people_lists.css?v=5') ?>">
<?php endif; ?>
<?php if ($activeModule === 'sales' && CustomerDisplay::enabled(config(OSPOS::class)->settings)) : ?>
    <script src="<?= base_url('js/customer_display_link.js?v=4') ?>" defer
        data-url="<?= esc(site_url('sales/customerDisplay'), 'attr') ?>"
        data-auto-open="<?= CustomerDisplay::autoOpen(config(OSPOS::class)->settings) ? '1' : '0' ?>"
        data-fullscreen="<?= CustomerDisplay::fullscreen(config(OSPOS::class)->settings) ? '1' : '0' ?>"
        data-label="<?= esc(lang('Sales.pos_display_title'), 'attr') ?>"
        data-hint="<?= esc(lang('Sales.pos_display_open_hint'), 'attr') ?>"
        data-blocked="<?= esc(lang('Sales.pos_display_blocked'), 'attr') ?>"></script>
<?php endif; ?>
<?php if ($activeModule === 'security' || ($activeModule === 'home' && strtolower(Services::request()->getUri()->getSegment(2)) === 'changepassword')) : ?>
    <link rel="stylesheet" href="<?= base_url('css/account_security.css?v=3') ?>">
<?php endif; ?>
<?php if ($activeModule === 'config') : ?>
    <style>
        /* configs/system_config.php rebuilds the tab panes into the settings shell; keep the raw tabs hidden until then. */
        html:not(.config-ready) ul.nav-tabs[data-tabs] { display: none !important; }
        html:not(.config-ready) .tab-content > .tab-pane:not(#system_tab) { display: none !important; }
    </style>
<?php endif; ?>
<template id="app-shell-rail"><?= view('partial/app_rail', ['activeModule' => match ($activeModule) {
    'supplier_accounts' => 'suppliers',
    'offline_sales'     => 'sales',
    default             => $activeModule,
}, 'allowed_modules' => $allowed_modules, 'user_info' => $user_info]) ?></template>
<script>
    (function() {
        const html = document.documentElement;
        const storageKey = 'ospos.rail.expanded';
        const autoCollapse = <?= json_encode($autoCollapse) ?>;
        let expanded = false;
        try {
            expanded = !autoCollapse && window.localStorage.getItem(storageKey) === '1';
        } catch (error) {
            expanded = false;
        }
        html.classList.add('app-shell');
        html.classList.toggle('app-rail-expanded', expanded);

        function apply(rail, toggle, isExpanded) {
            const label = isExpanded ? toggle.dataset.labelCollapse : toggle.dataset.labelExpand;
            html.classList.toggle('app-rail-expanded', isExpanded);
            rail.classList.toggle('is-expanded', isExpanded);
            toggle.setAttribute('aria-expanded', isExpanded ? 'true' : 'false');
            toggle.setAttribute('aria-label', label);
            toggle.title = label;
        }

        function measure() {
            const topbar = document.querySelector('.wrapper > .topbar');
            const footer = document.getElementById('footer');
            html.style.setProperty('--app-top', (topbar ? topbar.offsetHeight : 0) + 'px');
            html.style.setProperty('--app-bottom', (footer && html.classList.contains('app-fill') ? footer.offsetHeight : 0) + 'px');
        }

        function mountRail() {
            const template = document.getElementById('app-shell-rail');
            if (!template || document.getElementById('app-rail')) {
                return;
            }
            document.body.insertBefore(template.content.cloneNode(true), document.body.firstChild);
            const rail = document.getElementById('app-rail');
            const toggle = rail.querySelector('[data-rail-toggle]');
            apply(rail, toggle, expanded);
            window.requestAnimationFrame(() => html.classList.add('app-shell-ready'));
            toggle.addEventListener('click', () => {
                expanded = !rail.classList.contains('is-expanded');
                apply(rail, toggle, expanded);
                if (autoCollapse) {
                    return;
                }
                try {
                    window.localStorage.setItem(storageKey, expanded ? '1' : '0');
                } catch (error) {
                    // Private browsing can refuse storage; the rail still toggles for this page.
                }
            });
        }

        if (document.body) {
            mountRail();
        } else {
            const observer = new MutationObserver(() => {
                if (document.body) {
                    observer.disconnect();
                    mountRail();
                }
            });
            observer.observe(html, {childList: true});
        }

        document.addEventListener('DOMContentLoaded', () => {
            mountRail();
            measure();
            if ('ResizeObserver' in window) {
                const observer = new ResizeObserver(measure);
                ['.wrapper > .topbar', '#footer'].forEach((selector) => {
                    const element = document.querySelector(selector);
                    if (element) {
                        observer.observe(element);
                    }
                });
            }
            new MutationObserver(measure).observe(html, {attributes: true, attributeFilter: ['class']});
        });
    })();
</script>
<?= view('partial/cloudpos_plan') ?>
<?php if (OfflinePriceList::used(config(OSPOS::class)->settings)) : ?>
    <?= view('partial/offline_link', ['user_info' => $user_info]) ?>
<?php endif; ?>
