<?php
/**
 * Left navigation rail shared by the modern register and the settings page. It collapses to icons or expands
 * to show module names; the choice is remembered per browser.
 *
 * @var string $activeModule
 * @var array  $allowed_modules
 * @var object $user_info
 */
$railIcons     = include APPPATH . 'Views/sales/modern/rail_icons.php';
$employeeName  = trim("{$user_info->first_name} {$user_info->last_name}");
$userInitials  = mb_strtoupper(mb_substr((string) $user_info->first_name, 0, 1) . mb_substr((string) $user_info->last_name, 0, 1));
$logoutLabel   = lang('Login.logout') ?: 'Logout';
$expandLabel   = lang('Common.rail_expand');
$collapseLabel = lang('Common.rail_collapse');
?>
<nav class="app-rail" id="app-rail" aria-label="<?= esc(lang('Common.rail_label'), 'attr') ?>">
    <div class="app-rail-head">
        <a class="app-rail-logo" href="<?= site_url() ?>" title="OSPOS">OS</a>
        <button type="button" class="app-rail-toggle" data-rail-toggle aria-controls="app-rail" aria-expanded="false"
            data-label-expand="<?= esc($expandLabel, 'attr') ?>" data-label-collapse="<?= esc($collapseLabel, 'attr') ?>"
            title="<?= esc($expandLabel, 'attr') ?>" aria-label="<?= esc($expandLabel, 'attr') ?>">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 6l6 6-6 6"></path></svg>
        </button>
    </div>
    <div class="app-rail-modules">
        <?php foreach ($allowed_modules ?? [] as $module): ?>
            <?php
            $moduleId   = $module->module_id;
            $moduleName = lang('Module.' . $moduleId);
            $isActive   = $moduleId === $activeModule;
            ?>
            <a href="<?= base_url($moduleId) ?>" class="app-rail-link<?= $isActive ? ' is-active' : '' ?>" title="<?= esc($moduleName, 'attr') ?>"<?= $isActive ? ' aria-current="page"' : '' ?>>
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><?= $railIcons[$moduleId] ?? $railIcons['expenses_categories'] ?></svg>
                <span class="app-rail-text"><?= esc($moduleName) ?></span>
            </a>
        <?php endforeach; ?>
    </div>
    <div class="app-rail-foot">
        <a class="app-rail-link app-rail-me modal-dlg" href="<?= site_url("home/changePassword/{$user_info->person_id}") ?>" data-btn-submit="<?= lang('Common.submit') ?>" title="<?= esc($employeeName, 'attr') ?>">
            <span class="app-rail-user" aria-hidden="true"><?= esc($userInitials) ?></span>
            <span class="app-rail-text"><?= esc($employeeName) ?></span>
        </a>
        <a class="app-rail-link" href="<?= site_url('home/logout') ?>" title="<?= esc($logoutLabel, 'attr') ?>">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 4h4v16h-4"></path><path d="M10 8l-4 4 4 4"></path><path d="M6 12h10"></path></svg>
            <span class="app-rail-text"><?= esc($logoutLabel) ?></span>
        </a>
    </div>
</nav>
<script>
    (function() {
        const rail = document.getElementById('app-rail');
        const toggle = rail.querySelector('[data-rail-toggle]');
        const storageKey = 'ospos.rail.expanded';

        function apply(expanded) {
            const label = expanded ? toggle.dataset.labelCollapse : toggle.dataset.labelExpand;
            rail.classList.toggle('is-expanded', expanded);
            toggle.setAttribute('aria-expanded', expanded ? 'true' : 'false');
            toggle.setAttribute('aria-label', label);
            toggle.title = label;
        }

        let stored = null;
        try {
            stored = window.localStorage.getItem(storageKey);
        } catch (error) {
            stored = null;
        }
        apply(stored === '1');
        window.requestAnimationFrame(() => rail.classList.add('is-ready'));

        toggle.addEventListener('click', () => {
            const expanded = !rail.classList.contains('is-expanded');
            apply(expanded);
            try {
                window.localStorage.setItem(storageKey, expanded ? '1' : '0');
            } catch (error) {
                // Private browsing can refuse storage; the rail still toggles for this page.
            }
        });
    })();
</script>
