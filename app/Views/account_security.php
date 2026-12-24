<?php
use App\Libraries\TwoFactor;

$label = static fn(string $key): string => esc(lang('Security2fa.' . $key));
$button = static function (string $action, string $key) use ($label): string {
    $variant = match ($action) {
        'removeApp', 'removeEmail' => ' pl-btn-danger',
        'confirm', 'unlock', 'verify', 'app' => ' pl-btn-primary',
        'continue' => $key === 'skip' ? '' : ' pl-btn-primary',
        default => '',
    };
    return '<button type="submit" class="pl-btn' . $variant . '" name="action" value="' . $action . '">' . $label($key) . '</button>';
};
$icon = static function (string $name): string {
    $path = match ($name) {
        'app' => 'M7 2h10a2 2 0 0 1 2 2v16a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2Zm5 17h.01M9 10l2 2 4-4',
        'email' => 'M4 4h16a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2Zm-2 2 10 7L22 6',
        default => 'M12 2 3.5 5v6c0 5 4 9 8.5 11 4.5-2 8.5-6 8.5-11V5L12 2Zm-4 10 3 3 5-6',
    };
    return '<svg aria-hidden="true" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="' . $path . '"/></svg>';
};
$account = $flow['mode'] === 'account';
$locked = $account && empty($flow['unlocked']);
$challenge = in_array($flow['mode'], ['login', 'upgrade'], true);
$enabled = $security->enabled($state);
$required = $security->required($state);
$policy = $security->policy();
$options = $security->options();
$on = $security->active();
$allow = $security->available() && $on;
$askCode = $enabled && ($challenge || $on);
$settingUp = !$challenge && !$locked && ($qr || isset($flow['mail']));
$error = in_array($message, ['invalid', 'unavailable', 'sendError', 'sendFailed', 'sendRetry', 'sendWait', 'policyError'], true);
?>
<?php if ($account) : ?>
    <?= view('partial/header') ?>
    <script>
        document.addEventListener('DOMContentLoaded', () => dialog_support.init('a.modal-dlg'));
    </script>
<?php else : ?>
<!doctype html>
<html lang="<?= esc(service('request')->getLocale(), 'attr') ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title><?= $label('security') ?> | <?= esc($config['company']) ?></title>
    <link rel="icon" type="image/svg+xml" href="<?= base_url('images/favicon.svg?v=2') ?>">
    <link rel="icon" href="<?= base_url('images/favicon.ico?v=2') ?>" sizes="48x48">
    <link rel="stylesheet" href="<?= base_url('css/people_lists.css?v=5') ?>">
    <link rel="stylesheet" href="<?= base_url('css/account_security.css?v=2') ?>">
</head>
<body class="security-login">
<?php endif; ?>
<main class="pl-page security-page <?= $locked || $challenge ? 'security-narrow' : '' ?>">
    <header class="security-heading">
        <span class="security-icon"><?= $icon('shield') ?></span>
        <div>
            <div class="pl-eyebrow"><?= $account ? $label('security') : esc($config['company']) ?></div>
            <h1 class="pl-title"><?= $label($challenge ? 'verify' : 'title') ?></h1>
        </div>
    </header>
    <?php if ($message) : ?>
        <div class="security-notice <?= $error ? 'security-error' : '' ?>" role="<?= $error ? 'alert' : 'status' ?>"><?= $label($message) ?></div>
    <?php endif; ?>
    <?php if (!$on && $account) : ?>
        <div class="security-notice" role="status"><?= $label(TwoFactor::switchedOff() ? 'cloudposOff' : 'off') ?></div>
    <?php endif; ?>
    <?php if ($challenge || $locked) : ?>
        <section class="pl-card security-panel">
            <?= form_open('security') ?>
            <?php if ($locked) : ?>
                <label><?= $label('password') ?><input name="password" type="password" autocomplete="current-password" required></label>
            <?php endif; ?>
            <?php if ($askCode) : ?>
                <p class="pl-sub"><?= $label('instructions') ?></p>
                <label><?= $label('code') ?><input name="code" autocomplete="one-time-code" maxlength="32" required></label>
            <?php endif; ?>
            <?= $locked ? $button('unlock', 'manage') : $button('verify', 'verify') ?>
            <?= form_close() ?>
            <?php if ($state->email && $askCode) : ?>
                <?= form_open('security', ['class' => 'security-row security-reset']) ?>
                <span><?= esc(substr($state->email, 0, 1) . '***@' . explode('@', $state->email)[1]) ?></span>
                <?= $button('send', 'send') . form_close() ?>
            <?php endif; ?>
        </section>
    <?php elseif ($settingUp) : ?>
        <section class="pl-card security-panel">
            <h2><?= $label($qr ? 'app' : 'email') ?></h2>
            <div class="<?= $qr ? 'security-scan' : '' ?>">
                <?php if ($qr) : ?>
                    <img width="208" height="208" src="<?= esc($qr, 'attr') ?>" alt="<?= $label('app') ?>">
                <?php endif; ?>
                <div>
                    <?php if ($qr) : ?>
                        <p class="pl-sub"><?= $label('scan') ?></p>
                        <details><summary><?= $label('manual') ?></summary><code><?= esc($flow['secret']) ?></code></details>
                    <?php else : ?>
                        <p class="pl-sub"><?= esc($flow['mail']['email']) ?></p>
                    <?php endif; ?>
                    <?= form_open('security') ?>
                    <label><?= $label('code') ?><input name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required></label>
                    <?= $button('confirm', 'confirm') . form_close() ?>
                </div>
            </div>
            <div class="security-row security-reset">
                <?= form_open('security') . $button('discard', 'discard') . form_close() ?>
                <?php if (!$qr) : ?>
                    <?= form_open('security', [], ['email' => $flow['mail']['email']]) . $button('email', 'send') . form_close() ?>
                <?php endif; ?>
            </div>
        </section>
    <?php else : ?>
        <?php if ($codes) : ?>
            <section class="pl-card security-panel">
                <h2><?= $label('recovery') ?></h2>
                <p class="pl-sub"><?= $label('saveCodes') ?></p>
                <div class="security-codes">
                    <?php foreach ($codes as $code) : ?><code><?= esc($code) ?></code><?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>
        <section class="pl-card security-methods">
            <?php if ($on) : ?><p class="security-intro"><?= $label($required ? 'required' : 'intro') ?></p><?php endif; ?>
            <?php if (!$allow && $on) : ?><p class="security-intro"><?= $label('unavailable') ?></p><?php endif; ?>
            <?php foreach (['app' => $state->secret, 'email' => $state->email] as $method => $active) : ?>
                <?php if (!$active && (!$allow || !$options[$method])) { continue; } ?>
                <div class="security-method">
                    <span class="security-icon"><?= $icon($method) ?></span>
                    <div>
                        <h2><?= $label($method) ?></h2>
                        <?php if ($active) : ?>
                            <p class="pl-sub"><?= $label('connected') ?><?= $method === 'email' ? ' · ' . esc($active) : '' ?></p>
                        <?php elseif ($method === 'app') : ?>
                            <p class="pl-sub"><?= $label('apps') ?></p>
                        <?php endif; ?>
                    </div>
                    <?php if ($active) : ?>
                        <?php if ($account && (!$required || ($state->secret && $state->email))) : ?>
                            <?= form_open('security') . $button($method === 'app' ? 'removeApp' : 'removeEmail', 'remove') . form_close() ?>
                        <?php endif; ?>
                    <?php elseif ($method === 'app') : ?>
                        <?= form_open('security') . $button('app', 'link') . form_close() ?>
                    <?php else : ?>
                        <?= form_open('security', ['class' => 'security-email']) ?>
                        <label><?= $label('address') ?><input type="email" name="email" autocomplete="email" required maxlength="254" value="<?= esc($email, 'attr') ?>"></label>
                        <?= $button('email', 'send') . form_close() ?>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
            <?php if ($enabled && $account) : ?>
                <div class="security-row security-recovery">
                    <h2><?= $label('recovery') ?> <span class="pl-count"><?= count(json_decode($state->recovery ?? '[]', true)) ?></span></h2>
                    <?= form_open('security') . $button('renew', 'renew') . form_close() ?>
                </div>
                <div class="security-row security-recovery">
                    <div>
                        <h2><?= $label('browsers') ?></h2>
                        <p class="pl-sub"><?= $label('browsersHelp') ?></p>
                    </div>
                    <?= form_open('security') . $button('forget', 'forget') . form_close() ?>
                </div>
            <?php endif; ?>
        </section>
    <?php endif; ?>
    <footer class="security-row">
        <?= form_open('security') . $button('cancel', $account ? 'back' : 'cancel') . form_close() ?>
        <?php if (!$account && !$challenge && !$settingUp && ($enabled || !$required)) : ?>
            <?= form_open('security') . $button('continue', $enabled ? 'continue' : 'skip') . form_close() ?>
        <?php endif; ?>
    </footer>
</main>
<?php if ($account) : ?>
    <?= view('partial/footer') ?>
<?php else : ?>
</body>
</html>
<?php endif; ?>
