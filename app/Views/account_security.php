<?php
use App\Libraries\TwoFactor;

$label = static fn(string $key): string => esc(lang('Security2fa.' . $key));
$button = static fn(string $action, string $key): string =>
    '<button name="action" value="' . $action . '">' . $label($key) . '</button>';
$account = $flow['mode'] === 'account';
$locked = $account && empty($flow['unlocked']);
$challenge = in_array($flow['mode'], ['login', 'upgrade'], true);
$enabled = $security->enabled($state);
$required = $security->required($state);
$policy = $security->policy();
$options = $security->options();
$allow = $security->available() && ($policy !== 'disabled' || $required);
?>
<!doctype html>
<html lang="<?= esc(service('request')->getLocale(), 'attr') ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="referrer" content="no-referrer">
<title><?= $label('title') ?></title>
<style>
*{box-sizing:border-box}body{background:#f2f6fa;color:#162a42;font:16px/1.5 system-ui;margin:0;padding:4vh 14px}
main{max-width:510px;margin:auto;padding:clamp(18px,5vw,36px);background:white;border-radius:16px;box-shadow:0 8px 32px #17365412}
h1{font-size:1.55rem;margin:4px 0 14px}h2{font-size:1.05rem;margin:0 0 8px}section{border-top:1px solid #dae4ee;margin-top:20px;padding-top:18px}
p{margin:8px 0;color:#475f75}input,select,button{display:block;font:inherit;padding:10px 12px;border-radius:8px;margin:8px 0;width:100%;border:1px solid #9eafbf}
button{cursor:pointer;background:#075fae;color:white;border:none;font-weight:600}button:hover{background:#084982}
button[value=cancel],button[value=send],button[value^=remove],button[value=reset]{background:#edf3fa;color:#164573}
code,strong{overflow-wrap:anywhere}img{display:block;margin:auto;max-width:100%}aside{background:#eff8ff;padding:14px;border-radius:8px}
pre{font-size:1rem;white-space:pre-wrap}input[type=checkbox]{display:inline;width:auto}small{color:#096246;font-weight:bold}
</style>
</head>
<body><main>
<small>OSPOS &nbsp; / &nbsp; <?= $label('security') ?></small>
<h1><?= $label($challenge ? 'verify' : 'title') ?></h1>
<?php if ($message) : ?><aside role="status"><?= $label($message) ?></aside><?php endif; ?>
<?php if ($challenge || $locked) : ?>
    <?= form_open('security') ?>
    <?php if ($locked) : ?>
        <label><?= $label('password') ?><input name="password" type="password" autocomplete="current-password" required></label>
    <?php endif; ?>
    <?php if ($enabled) : ?>
        <p><?= $label('instructions') ?></p>
        <?php if ($state->secret) : ?><small><?= $label('app') ?></small><?php endif; ?>
        <label><?= $label('code') ?><input name="code" autocomplete="one-time-code" maxlength="32" required></label>
    <?php endif; ?>
    <?= $locked ? $button('unlock', 'manage') : $button('verify', 'verify') ?>
    <?= form_close() ?>
    <?php if ($state->email) : ?>
        <?= form_open('security') ?>
        <p><?= esc(substr($state->email, 0, 1) . '***@' . explode('@', $state->email)[1]) ?></p>
        <?= $button('send', 'send') ?>
        <?= form_close() ?>
    <?php endif; ?>
<?php else : ?>
    <?php if ($codes) : ?>
        <aside><strong><?= $label('saveCodes') ?></strong><pre><?= esc(implode("\n", $codes)) ?></pre></aside>
    <?php endif; ?>
    <p><?= $label($required ? 'required' : 'intro') ?></p>
    <?php if (!$allow) : ?><p><?= $label('unavailable') ?></p><?php endif; ?>
    <?php if ($state->secret || $options['app']) : ?>
    <section><h2><?= $label('app') ?></h2>
        <?php if ($state->secret) : ?>
            <small><?= $label('connected') ?></small>
            <?php if ($account && (!$required || $state->email)) : ?>
                <?= form_open('security') . $button('removeApp', 'remove') . form_close() ?>
            <?php endif; ?>
        <?php elseif ($qr) : ?>
            <p><?= $label('scan') ?></p>
            <img src="<?= esc($qr, 'attr') ?>" alt="<?= $label('app') ?>">
            <details><summary><?= $label('manual') ?></summary><code><?= esc($flow['secret']) ?></code></details>
        <?php elseif ($allow) : ?>
            <p><?= $label('apps') ?></p>
            <?= form_open('security') . $button('app', 'link') . form_close() ?>
        <?php endif; ?>
    </section>
    <?php endif; ?>
    <?php if (!$qr && ($state->email || $options['email'])) : ?>
        <section><h2><?= $label('email') ?></h2>
        <?php if ($state->email) : ?>
            <small><?= esc($state->email) ?></small>
            <?php if ($account && (!$required || $state->secret)) : ?>
                <?= form_open('security') . $button('removeEmail', 'remove') . form_close() ?>
            <?php endif; ?>
        <?php elseif ($allow) : ?>
            <?= form_open('security') ?>
            <label><?= $label('address') ?><input type="email" name="email" required maxlength="254" value="<?= esc($flow['mail']['email'] ?? $email, 'attr') ?>"></label>
            <?= $button('email', 'send') . form_close() ?>
        <?php endif; ?>
        </section>
    <?php endif; ?>
    <?php if ($qr || isset($flow['mail'])) : ?>
        <?= form_open('security') ?>
        <label><?= $label('code') ?><input name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" required></label>
        <?= $button('confirm', 'confirm') . form_close() ?>
        <?= form_open('security') . $button('discard', 'discard') . form_close() ?>
    <?php endif; ?>
    <?php if ($enabled && $account) : ?>
        <section><h2><?= $label('recovery') ?> (<?= count(json_decode($state->recovery ?? '[]', true)) ?>)</h2>
        <?= form_open('security') . $button('renew', 'renew') . form_close() ?></section>
    <?php endif; ?>
    <?php if ($admin) : ?>
        <section><h2><?= $label('policy') ?></h2>
        <?= form_open('security') ?>
        <select name="policy" aria-label="<?= $label('policy') ?>">
            <?php foreach (TwoFactor::POLICIES as $option) : ?>
                <option value="<?= $option ?>" <?= $policy === $option ? 'selected' : '' ?>><?= $label($option) ?></option>
            <?php endforeach; ?>
        </select>
        <?php foreach ($options as $key => $checked) : ?>
            <label><input type="checkbox" name="<?= esc($key, 'attr') ?>" <?= $checked ? 'checked' : '' ?>> <?= $label($key) ?></label><br>
        <?php endforeach; ?>
        <?= $button('policy', 'save') . form_close() ?>
        <?php if ($employees) : ?>
            <?= form_open('security') ?>
            <label><?= $label('reset') ?><select name="target" required>
                <option value="">—</option>
                <?php foreach ($employees as $employee) : ?>
                    <option value="<?= (int) $employee->person_id ?>"><?= esc($employee->username) ?> · <?= $employee->has_app ? $label('app') : '' ?> <?= $employee->has_email ? $label('email') : '' ?><?= !$employee->has_app && !$employee->has_email ? $label('inactive') : '' ?></option>
                <?php endforeach; ?>
            </select></label>
            <label><input type="checkbox" name="confirmed" required> <?= $label('identity') ?></label>
            <?= $button('reset', 'reset') . form_close() ?>
        <?php endif; ?>
        </section>
    <?php endif; ?>
    <?php if ($enabled || !$required) : ?>
        <section><?= form_open('security') . $button('continue', $enabled || $account ? 'continue' : 'skip') . form_close() ?></section>
    <?php endif; ?>
<?php endif; ?>
<?= form_open('security') . $button('cancel', $account ? 'back' : 'cancel') . form_close() ?>
</main></body></html>
