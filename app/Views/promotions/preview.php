<?= view('partial/header') ?>

<div class="container-fluid">
    <h2><?= esc(lang('Promotions.review')) ?></h2>
    <p><?= esc($name) ?> &middot; <?= esc($percent) ?>% &middot; <?= count($items) ?> <?= esc(lang('Promotions.affected_items')) ?></p>
    <p><?= esc(lang('Promotions.preview_note')) ?></p>
    <table class="table table-striped">
        <thead><tr><th><?= esc(lang('Promotions.item')) ?></th><th><?= esc(lang('Promotions.category')) ?></th><th><?= esc(lang('Promotions.regular_price')) ?></th><th><?= esc(lang('Promotions.discounted_price')) ?></th></tr></thead>
        <tbody>
        <?php foreach ($items as $item): ?>
            <?php $discountedPrice = bcsub((string) $item['unit_price'], bcdiv(bcmul((string) $item['unit_price'], $percent, 8), '100', 8), 8); ?>
            <tr><td><?= esc($item['name']) ?></td><td><?= esc($item['category']) ?></td><td><?= esc(to_currency($item['unit_price'])) ?></td><td><?= esc(to_currency($discountedPrice)) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?= form_open('promotions/create') ?>
    <?php foreach (['name' => $name, 'percent' => $percent, 'starts_on' => $startsOn, 'ends_on' => $endsOn, 'target_type' => $targetType, 'confirmed' => '1'] as $field => $value): ?>
        <input type="hidden" name="<?= esc($field, 'attr') ?>" value="<?= esc($value, 'attr') ?>">
    <?php endforeach; ?>
    <?php foreach ($targets as $target): ?>
        <input type="hidden" name="targets[]" value="<?= esc($target, 'attr') ?>">
    <?php endforeach; ?>
    <a class="btn btn-default" href="<?= site_url('promotions') ?>"><?= esc(lang('Promotions.back')) ?></a>
    <button class="btn btn-primary" type="submit"><?= esc(lang('Promotions.activate')) ?></button>
    <?= form_close() ?>
</div>

<?= view('partial/footer') ?>
