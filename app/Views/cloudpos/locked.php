<?php
/**
 * @var \App\Libraries\CloudposPlan $plan
 */
$deleteOn = gmdate('j F Y', $plan->deleteAt());
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Shop locked · CloudPOS</title>
    <style>
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; background: #f4f6f8; color: #1d2733; font: 16px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }
        main { max-width: 520px; margin: 24px; padding: 32px; background: #fff; border-radius: 12px; box-shadow: 0 2px 12px rgba(0, 0, 0, .08); }
        h1 { margin: 0 0 12px; font-size: 24px; }
        p { margin: 0 0 12px; }
        .warning { padding: 12px 14px; border-radius: 8px; background: #fdecea; color: #8a1c13; }
        a { color: #0b63c5; }
    </style>
</head>
<body>
<main id="cloudpos-locked">
    <h1>This shop is locked</h1>
    <p>The CloudPOS <?= $plan->isTrial() ? 'free trial' : 'plan' ?> for this shop has ended, so nobody can sign in.</p>
    <p class="warning">The shop and all its data will be <strong>permanently deleted on <?= esc($deleteOn) ?> UTC</strong>.</p>
    <p>Paid plans are coming soon. To keep this shop, write to <a href="mailto:<?= esc($plan->supportEmail(), 'attr') ?>"><?= esc($plan->supportEmail()) ?></a>.</p>
    <p><a href="<?= esc($plan->accountUrl(), 'attr') ?>">Sign in to your CloudPOS account</a></p>
</main>
</body>
</html>
