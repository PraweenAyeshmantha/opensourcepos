<?php
/**
 * CloudPOS plan banner (trial days left, grace period) for signed-in pages. Renders nothing for self-hosted
 * installs. Like app_shell.php (which renders it), it is output in <head> because header.php carries gulp
 * inject blocks, then moved into the fixed top bar, whose height app_shell.php already tracks.
 */

$cloudposBanner = \App\Libraries\CloudposPlan::current()?->banner();
if ($cloudposBanner === null) {
    return;
}
?>
<template id="cloudpos-plan-banner-template">
    <div id="cloudpos-plan-banner" class="alert alert-<?= esc($cloudposBanner['level'], 'attr') ?>" role="status" style="margin: 0; border-radius: 0; padding: 4px 15px; text-align: center; font-size: 13px;">
        <?= esc($cloudposBanner['text']) ?>
    </div>
</template>
<script>
    document.addEventListener('DOMContentLoaded', () => {
        const template = document.getElementById('cloudpos-plan-banner-template');
        const topbar = document.querySelector('.wrapper > .topbar');
        if (template && topbar && !document.getElementById('cloudpos-plan-banner')) {
            topbar.appendChild(template.content.cloneNode(true));
        }
    });
</script>
