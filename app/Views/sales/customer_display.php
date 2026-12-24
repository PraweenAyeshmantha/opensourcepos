<?php
/**
 * The customer-facing screen. A page of its own, without the app shell, opened in a second window by
 * public/js/customer_display_link.js; public/js/customer_display.js fills it from sales/customerDisplayState.
 *
 * @var array    $config
 * @var string[] $images
 * @var string   $message
 */

use App\Libraries\CustomerDisplay;

$company = (string) ($config['company'] ?? '');
$logo    = empty($config['company_logo']) ? '' : base_url('uploads/' . $config['company_logo']);
$display = [
    'stateUrl'      => site_url('sales/customerDisplayState'),
    'thanksSeconds' => CustomerDisplay::THANKS_SECONDS,
    'fullscreen'    => CustomerDisplay::fullscreen($config),
    'images'        => array_map(static fn (string $name): string => base_url('uploads/' . CustomerDisplay::IMAGE_DIR . '/' . $name), $images),
    'lang'          => [
        'points'        => lang('Sales.pos_display_points'),
        'fullscreenTap' => lang('Sales.pos_display_fullscreen_tap'),
        'memberNew'     => lang('Sales.pos_display_member_new'),
        'memberTitle'   => lang('Sales.pos_display_member_title'),
        'memberAsk'     => lang('Sales.pos_display_member_ask'),
        'memberWait'    => lang('Sales.pos_display_member_wait'),
    ],
];
?>
<!doctype html>
<html lang="<?= current_language_code() ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?= esc(lang('Sales.pos_display_title') . ' | ' . $company) ?></title>
    <link rel="icon" type="image/svg+xml" href="<?= base_url('images/favicon.svg?v=2') ?>">
    <link rel="stylesheet" href="<?= base_url('css/customer_display.css?v=3') ?>">
</head>
<body>
<main class="cd" id="customer-display" data-phase="idle">
    <section class="cd-idle" aria-live="polite">
        <div class="cd-slides" id="cd-slides" hidden></div>
        <div class="cd-welcome">
            <?php if ($logo !== '') : ?>
                <img class="cd-logo" src="<?= esc($logo, 'attr') ?>" alt="<?= esc($company, 'attr') ?>">
            <?php else : ?>
                <div class="cd-shop"><?= esc($company) ?></div>
            <?php endif; ?>
            <p class="cd-message"><?= esc($message) ?></p>
        </div>
    </section>

    <section class="cd-sale">
        <div class="cd-lines">
            <div class="cd-lines-head">
                <span class="cd-shop-small"><?= esc($company) ?></span>
                <span class="cd-customer" id="cd-customer" hidden></span>
            </div>
            <ol class="cd-list" id="cd-list"></ol>
            <button type="button" class="cd-member-open" id="cd-member-open" hidden>
                <b><?= esc(lang('Sales.pos_display_member_open')) ?></b>
                <span><?= esc(lang('Sales.pos_display_member_title')) ?></span>
            </button>
        </div>
        <aside class="cd-summary" aria-live="polite">
            <dl class="cd-rows">
                <div data-row="subtotal"><dt><?= esc(lang('Sales.sub_total')) ?></dt><dd id="cd-subtotal"></dd></div>
                <div data-row="discount"><dt><?= esc(lang('Sales.pos_display_discount')) ?></dt><dd id="cd-discount"></dd></div>
                <div data-row="tax"><dt><?= esc(lang('Sales.tax')) ?></dt><dd id="cd-tax"></dd></div>
                <div data-row="paid"><dt><?= esc(lang('Sales.pos_display_paid')) ?></dt><dd id="cd-paid"></dd></div>
            </dl>
            <div class="cd-total">
                <span class="cd-total-label" id="cd-total-label" data-sale="<?= esc(lang('Sales.total'), 'attr') ?>" data-return="<?= esc(lang('Sales.pos_display_refund'), 'attr') ?>"><?= esc(lang('Sales.total')) ?></span>
                <span class="cd-total-value" id="cd-total" data-fit></span>
            </div>
            <div class="cd-due" data-row="due">
                <span><?= esc(lang('Sales.amount_due')) ?></span>
                <strong id="cd-due" data-fit></strong>
            </div>
        </aside>
    </section>

    <section class="cd-done" aria-live="polite">
        <h1 class="cd-thanks"><?= esc(lang('Sales.pos_display_thanks')) ?></h1>
        <dl class="cd-done-rows">
            <div><dt><?= esc(lang('Sales.total')) ?></dt><dd id="cd-done-total"></dd></div>
            <div><dt><?= esc(lang('Sales.pos_display_paid')) ?></dt><dd id="cd-done-paid"></dd></div>
        </dl>
        <div class="cd-change" id="cd-done-change-box" hidden>
            <span><?= esc(lang('Sales.pos_change')) ?></span>
            <strong id="cd-done-change" data-fit></strong>
        </div>
        <p class="cd-come-again"><?= esc(lang('Sales.pos_display_come_again')) ?></p>
    </section>

    <div class="cd-member" id="cd-member" role="dialog" aria-modal="true" aria-labelledby="cd-member-message" hidden>
        <div class="cd-member-card">
            <p class="cd-member-message" id="cd-member-message" aria-live="polite"></p>
            <div class="cd-member-number" id="cd-member-number"></div>
            <div class="cd-member-keys" id="cd-member-keys">
                <?php foreach (['1', '2', '3', '4', '5', '6', '7', '8', '9'] as $digit) : ?>
                    <button type="button" data-digit="<?= $digit ?>"><?= $digit ?></button>
                <?php endforeach; ?>
                <button type="button" class="cd-member-quiet" data-member="close"><?= esc(lang('Common.close')) ?></button>
                <button type="button" data-digit="0">0</button>
                <button type="button" class="cd-member-quiet" data-member="delete" aria-label="<?= esc(lang('Sales.pos_display_member_delete'), 'attr') ?>">⌫</button>
            </div>
            <div class="cd-member-actions">
                <button type="button" class="cd-member-quiet" data-member="change" id="cd-member-change" hidden><?= esc(lang('Sales.pos_display_member_change')) ?></button>
                <button type="button" class="cd-member-go" data-member="join" id="cd-member-join" hidden><?= esc(lang('Sales.pos_display_member_join')) ?></button>
                <button type="button" class="cd-member-go" data-member="find" id="cd-member-find"><?= esc(lang('Sales.pos_display_member_open')) ?></button>
            </div>
        </div>
    </div>

    <button type="button" class="cd-fullscreen" id="cd-fullscreen" hidden>
        <b><?= esc(lang('Sales.pos_display_fullscreen')) ?></b>
        <small><?= esc(lang('Sales.pos_display_fullscreen_hint')) ?></small>
    </button>
</main>
<script type="application/json" id="cd-config"><?= json_encode($display, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) ?></script>
<script src="<?= base_url('js/customer_display.js?v=4') ?>"></script>
</body>
</html>
