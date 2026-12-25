<?= view('partial/header') ?>
<div class="container-fluid">
    <h2><?= esc($promotion['name']) ?></h2>
    <p><strong><?= esc(\App\Models\Promotion::offer($promotion['percent'], $promotion['bonus_points'])) ?></strong> &middot; <?= esc(lang($promotion['active'] ? 'Promotions.active' : 'Promotions.inactive')) ?></p>
    <p><?= esc(lang('Promotions.starts_on')) ?>: <?= esc($promotion['starts_on'] ?: '—') ?> &nbsp; | &nbsp; <?= esc(lang('Promotions.ends_on')) ?>: <?= esc($promotion['ends_on'] ?: '—') ?></p>
    <?php if ($targets['categories'] !== []): ?>
        <div class="panel panel-default"><div class="panel-heading"><strong><?= esc(lang('Promotions.categories')) ?></strong></div><div class="panel-body"><?= esc(implode(', ', $targets['categories'])) ?></div></div>
        <p class="text-muted"><?= esc(lang('Promotions.dynamic_category')) ?></p>
    <?php endif; ?>
    <p class="text-muted"><?= esc(lang('Promotions.preview_note')) ?></p>
    <div class="panel panel-default"><div class="panel-heading"><strong><?= esc(lang('Promotions.affected_items')) ?>: <?= count($targets['items']) ?></strong></div>
        <div class="table-responsive"><table class="table table-striped"><thead><tr><th><?= esc(lang('Promotions.item')) ?></th><th><?= esc(lang('Promotions.item_number')) ?></th><th><?= esc(lang('Promotions.category')) ?></th><th><?= esc(lang('Promotions.regular_price')) ?></th><th><?= esc(lang('Promotions.discounted_price')) ?></th></tr></thead><tbody>
        <?php if ($targets['items'] === []): ?><tr><td colspan="5"><?= esc(lang('Promotions.no_results')) ?></td></tr><?php endif; ?>
        <?php foreach ($targets['items'] as $item): ?><?php $discountedPrice = bcsub((string) $item['unit_price'], bcdiv(bcmul((string) $item['unit_price'], (string) $promotion['percent'], 8), '100', 8), 8); ?><tr><td><?= esc($item['name']) ?></td><td><?= esc($item['item_number'] ?? '') ?></td><td><?= esc($item['category']) ?></td><td><?= esc(to_currency($item['unit_price'])) ?></td><td><?= esc(to_currency($discountedPrice)) ?></td></tr><?php endforeach; ?>
        </tbody></table></div>
    </div>
    <a class="btn btn-default" href="<?= site_url('promotions') ?>"><?= esc(lang('Promotions.back')) ?></a>
    <a class="btn btn-primary" href="<?= site_url('promotions/edit/' . (int) $promotion['id']) ?>"><?= esc(lang('Promotions.edit')) ?></a>
</div>
<?= view('partial/footer') ?>
