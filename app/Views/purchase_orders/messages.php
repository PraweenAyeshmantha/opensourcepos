<?php
/**
 * @var string|null $error
 * @var string|null $success
 */
$error ??= session()->getFlashdata('error');
$success ??= session()->getFlashdata('success');
?>
<?php if (! empty($error)) { ?>
    <div class="pl-notice pl-notice-danger" role="alert"><?= esc($error) ?></div>
<?php } ?>
<?php if (! empty($success)) { ?>
    <div class="pl-notice pl-notice-success" role="status"><?= esc($success) ?></div>
<?php } ?>
