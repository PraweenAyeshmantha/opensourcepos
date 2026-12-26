<?php
/**
 * Greeting shown once the home page opens while a seasonal theme that has one is active.
 *
 * @var string $theme
 * @var object $user_info
 */

// "Do not show again" lasts for one season. A Christmas period that runs into January still belongs to the year before.
$year      = (int) seasonalGreetingYear();
$greetings = [
    'christmas' => ['year' => $year - 1, 'still' => 'christmas-greeting.png', 'animated' => 'christmas-greeting.gif'],
    'newyear'   => ['year' => $year, 'still' => 'new-year-greeting.png', 'animated' => 'new-year-greeting.webp'],
];

if (! isset($greetings[$theme])) {
    return;
}

$greeting = $greetings[$theme];
?>
<link rel="stylesheet" href="<?= base_url('css/seasonal-greeting.css') ?>">
<div class="modal fade seasonal-greeting <?= $theme ?>" id="<?= $theme ?>-greeting" tabindex="-1" role="dialog" aria-modal="true" aria-labelledby="greeting-title" data-preference="<?= esc("$theme-{$greeting['year']}-$user_info->person_id", 'attr') ?>">
    <div class="modal-dialog" role="document"><div class="modal-content">
        <h4 class="sr-only" id="greeting-title"><?= esc(lang("Common.{$theme}_title")) ?></h4><button type="button" class="seasonal-close" data-dismiss="modal" aria-label="<?= esc(lang('Common.close'), 'attr') ?>">&times;</button>
        <picture><source media="(prefers-reduced-motion: reduce)" srcset="<?= base_url("images/{$greeting['still']}") ?>"><img src="<?= base_url("images/{$greeting['animated']}") ?>" width="900" height="430" alt="<?= esc(lang("Common.{$theme}_message"), 'attr') ?>"></picture>
        <div class="seasonal-actions"><label><input type="checkbox" id="greeting-dismiss"> <?= esc(lang('Common.christmas_hide')) ?></label><button type="button" class="btn seasonal-continue" data-dismiss="modal"><?= esc(lang('Common.christmas_continue')) ?></button></div>
    </div></div>
</div>
<script src="<?= base_url('js/seasonal-greeting.js') ?>"></script>
