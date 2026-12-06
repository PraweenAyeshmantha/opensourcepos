<?= view('partial/header') ?>

<div class="container-fluid">
    <h2><?= esc(lang('Promotions.title')) ?></h2>
    <?php if (session()->getFlashdata('error')): ?>
        <div class="alert alert-danger"><?= esc(session()->getFlashdata('error')) ?></div>
    <?php endif; ?>
    <?php if (session()->getFlashdata('success')): ?>
        <div class="alert alert-success"><?= esc(session()->getFlashdata('success')) ?></div>
    <?php endif; ?>

    <h3><?= esc(lang('Promotions.create')) ?></h3>
    <?= form_open('promotions/create', ['class' => 'form-horizontal']) ?>
    <div class="form-group"><label class="control-label col-sm-2" for="promotion-name"><?= esc(lang('Promotions.name')) ?></label><div class="col-sm-6"><input class="form-control" id="promotion-name" name="name" maxlength="150" required></div></div>
    <div class="form-group"><label class="control-label col-sm-2" for="promotion-percent"><?= esc(lang('Promotions.percent')) ?></label><div class="col-sm-3"><input class="form-control" id="promotion-percent" name="percent" type="number" min="0.0001" max="100" step="0.0001" required></div></div>
    <div class="form-group"><label class="control-label col-sm-2" for="promotion-start"><?= esc(lang('Promotions.starts_on')) ?></label><div class="col-sm-3"><input class="form-control" id="promotion-start" name="starts_on" type="date"></div></div>
    <div class="form-group"><label class="control-label col-sm-2" for="promotion-end"><?= esc(lang('Promotions.ends_on')) ?></label><div class="col-sm-3"><input class="form-control" id="promotion-end" name="ends_on" type="date"></div></div>
    <div class="form-group"><label class="control-label col-sm-2" for="promotion-type"><?= esc(lang('Promotions.target_type')) ?></label><div class="col-sm-4"><select class="form-control" id="promotion-type" name="target_type"><option value="categories"><?= esc(lang('Promotions.categories')) ?></option><option value="items"><?= esc(lang('Promotions.items')) ?></option></select></div></div>
    <div class="form-group"><label class="control-label col-sm-2" id="promotion-target-label" for="promotion-categories"><?= esc(lang('Promotions.targets')) ?></label><div class="col-sm-6"><select class="form-control" id="promotion-categories" name="targets[]" multiple required><?php foreach ($categories as $category): ?><option value="<?= esc($category, 'attr') ?>"><?= esc($category) ?></option><?php endforeach; ?></select><select class="form-control" id="promotion-items" name="targets[]" multiple disabled style="display: none;"><?php foreach ($items as $item): ?><option value="<?= esc((string) $item['item_id'], 'attr') ?>"><?= esc($item['name']) ?> (<?= esc($item['category']) ?>)</option><?php endforeach; ?></select></div></div>
    <div class="form-group"><div class="col-sm-offset-2 col-sm-6"><button class="btn btn-primary" type="submit"><?= esc(lang('Promotions.preview')) ?></button></div></div>
    <?= form_close() ?>

    <h3><?= esc(lang('Promotions.title')) ?></h3>
    <table class="table table-striped"><thead><tr><th><?= esc(lang('Promotions.name')) ?></th><th><?= esc(lang('Promotions.percent')) ?></th><th><?= esc(lang('Promotions.starts_on')) ?></th><th><?= esc(lang('Promotions.ends_on')) ?></th><th><?= esc(lang('Promotions.status')) ?></th><th></th></tr></thead><tbody>
    <?php foreach ($promotions as $promotion): ?><tr><td><?= esc($promotion['name']) ?></td><td><?= esc($promotion['percent']) ?>%</td><td><?= esc($promotion['starts_on'] ?? '') ?></td><td><?= esc($promotion['ends_on'] ?? '') ?></td><td><?= esc(lang($promotion['active'] ? 'Promotions.active' : 'Promotions.inactive')) ?></td><td><?php if ($promotion['active']): ?><?= form_open('promotions/deactivate/' . (int) $promotion['id']) ?><button class="btn btn-default btn-sm" type="submit"><?= esc(lang('Promotions.deactivate')) ?></button><?= form_close() ?><?php endif; ?></td></tr><?php endforeach; ?>
    </tbody></table>
</div>
<script>
    const promotionType = document.getElementById('promotion-type');
    const promotionCategories = document.getElementById('promotion-categories');
    const promotionItems = document.getElementById('promotion-items');
    promotionType.addEventListener('change', () => {
        const showItems = promotionType.value === 'items';
        document.getElementById('promotion-target-label').htmlFor = showItems ? 'promotion-items' : 'promotion-categories';
        promotionCategories.style.display = showItems ? 'none' : '';
        promotionCategories.disabled = showItems;
        promotionCategories.required = !showItems;
        promotionItems.style.display = showItems ? '' : 'none';
        promotionItems.disabled = !showItems;
        promotionItems.required = showItems;
    });
</script>
<?= view('partial/footer') ?>
