<?= view('partial/header') ?>
<h3><?= esc(lang('Employees.active_users')) ?></h3>
<p><?= esc(lang('Employees.active_users_explanation')) ?></p>
<p><a class="btn btn-default" href="<?= site_url('employees/activeUsers') ?>"><?= esc(lang('Employees.active_users_refresh')) ?></a></p>
<table class="table table-striped">
    <thead><tr><th><?= esc(lang('Employees.active_users_name')) ?></th><th><?= esc(lang('Employees.active_users_username')) ?></th><th><?= esc(lang('Employees.active_users_signed_in')) ?></th><th><?= esc(lang('Employees.active_users_last_activity')) ?></th><th><?= esc(lang('Employees.active_users_status')) ?></th></tr></thead>
    <tbody>
    <?php foreach ($sessions as $activeSession) { ?>
        <tr><td><?= esc($activeSession['first_name'] . ' ' . $activeSession['last_name']) ?></td><td><?= esc($activeSession['username']) ?></td><td><?= esc(date('Y-m-d H:i:s', (int) $activeSession['signed_in_at'])) ?></td><td><?= esc(date('Y-m-d H:i:s', (int) $activeSession['last_activity_at'])) ?></td><td><?= esc(lang(time() - (int) $activeSession['last_activity_at'] <= 300 ? 'Employees.active_users_recent' : 'Employees.active_users_idle')) ?></td></tr>
    <?php } ?>
    <?php if ($sessions === []) { ?><tr><td colspan="5"><?= esc(lang('Employees.active_users_none')) ?></td></tr><?php } ?>
    </tbody>
</table>
<?= view('partial/footer') ?>
