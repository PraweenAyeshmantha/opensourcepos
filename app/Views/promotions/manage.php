<?= view('partial/header') ?>
<?php
$editing ??= null;
$editType    = $editing['target_type'] ?? 'categories';
$editTargets = array_flip($editing['target_values'] ?? []);
?>
<div class="container-fluid promotion-page">
    <div class="promotion-heading"><div><h2><?= esc(lang('Promotions.title')) ?></h2><p><?= esc(lang('Promotions.manage_description')) ?></p></div></div>
    <?php if (session()->getFlashdata('error')): ?><div class="alert alert-danger"><?= esc(session()->getFlashdata('error')) ?></div><?php endif; ?>
    <?php if (session()->getFlashdata('success')): ?><div class="alert alert-success"><?= esc(session()->getFlashdata('success')) ?></div><?php endif; ?>
    <div class="panel panel-default promotion-panel">
        <div class="panel-heading"><h3 class="panel-title"><?= esc($editing === null ? lang('Promotions.create') : lang('Promotions.edit_title')) ?></h3></div>
        <div class="panel-body">
            <?= form_open($editing === null ? 'promotions/create' : 'promotions/update/' . (int) $editing['id'], ['id' => 'promotion-form']) ?>
            <div class="row">
                <div class="col-sm-6 form-group"><label for="promotion-name"><?= esc(lang('Promotions.name')) ?></label><input class="form-control" id="promotion-name" name="name" maxlength="150" value="<?= esc($editing['name'] ?? '', 'attr') ?>" required></div>
                <div class="col-sm-3 form-group"><label for="promotion-percent"><?= esc(lang('Promotions.percent')) ?></label><div class="input-group"><input class="form-control" id="promotion-percent" name="percent" type="number" min="0" max="100" step="0.0001" value="<?= esc((float) ($editing['percent'] ?? 0) > 0 ? (string) (float) $editing['percent'] : '', 'attr') ?>"<?= $withPoints ? '' : ' required' ?>><span class="input-group-addon">%</span></div></div>
                <?php if ($withPoints): ?>
                    <div class="col-sm-3 form-group"><label for="promotion-points"><?= esc(lang('Promotions.bonus_points')) ?></label><input class="form-control" id="promotion-points" name="bonus_points" type="number" min="0" max="99999" step="0.01" value="<?= esc((float) ($editing['bonus_points'] ?? 0) > 0 ? (string) (float) $editing['bonus_points'] : '', 'attr') ?>"><span class="help-block"><?= esc(lang('Promotions.bonus_points_help')) ?></span></div>
                <?php endif; ?>
            </div>
            <div class="row">
                <div class="col-sm-3 form-group"><label for="promotion-start"><?= esc(lang('Promotions.starts_on')) ?></label><input class="form-control" id="promotion-start" name="starts_on" type="date" value="<?= esc($editing['starts_on'] ?? '', 'attr') ?>"></div>
                <div class="col-sm-3 form-group"><label for="promotion-end"><?= esc(lang('Promotions.ends_on')) ?></label><input class="form-control" id="promotion-end" name="ends_on" type="date" value="<?= esc($editing['ends_on'] ?? '', 'attr') ?>"></div>
                <div class="col-sm-3 form-group"><label for="promotion-type"><?= esc(lang('Promotions.target_type')) ?></label><select class="form-control" id="promotion-type" name="target_type"><option value="categories"<?= $editType === 'categories' ? ' selected' : '' ?>><?= esc(lang('Promotions.categories')) ?></option><option value="items"<?= $editType === 'items' ? ' selected' : '' ?>><?= esc(lang('Promotions.items')) ?></option></select></div>
            </div>
            <div class="promotion-selection"><button class="btn btn-default" id="open-promotion-selector" type="button" data-toggle="modal" data-target="#promotion-selector"><span class="glyphicon glyphicon-search" aria-hidden="true"></span> <?= esc(lang('Promotions.choose_targets')) ?></button><span id="promotion-selection-count" aria-live="polite"><?= esc(lang('Promotions.none_selected')) ?></span></div>
            <div id="promotion-selection-error" class="text-danger" role="alert" style="display:none"><?= esc(lang('Promotions.select_required')) ?></div>
            <div id="promotion-targets"></div>
            <div class="promotion-actions"><?php if ($editing !== null): ?><a class="btn btn-default" href="<?= site_url('promotions') ?>"><?= esc(lang('Promotions.cancel')) ?></a> <?php endif; ?><button class="btn btn-primary" type="submit"><?= esc(lang('Promotions.preview')) ?> <span class="glyphicon glyphicon-arrow-right" aria-hidden="true"></span></button></div>
            <?= form_close() ?>
        </div>
    </div>
    <div class="panel panel-default promotion-panel">
        <div class="panel-heading"><h3 class="panel-title"><?= esc(lang('Promotions.existing')) ?></h3></div>
        <div class="table-responsive"><table class="table promotion-table"><thead><tr><th><?= esc(lang('Promotions.name')) ?></th><th><?= esc(lang('Promotions.offer')) ?></th><th><?= esc(lang('Promotions.starts_on')) ?></th><th><?= esc(lang('Promotions.ends_on')) ?></th><th><?= esc(lang('Promotions.status')) ?></th><th></th></tr></thead><tbody>
        <?php if ($promotions === []): ?><tr><td colspan="6" class="text-muted"><?= esc(lang('Promotions.empty')) ?></td></tr><?php endif; ?>
        <?php foreach ($promotions as $promotion): ?><tr><td><strong><?= esc($promotion['name']) ?></strong></td><td><?= esc(\App\Models\Promotion::offer($promotion['percent'], $promotion['bonus_points'])) ?></td><td><?= esc($promotion['starts_on'] ?: '—') ?></td><td><?= esc($promotion['ends_on'] ?: '—') ?></td><td><span class="label <?= $promotion['active'] ? 'label-success' : 'label-default' ?>"><?= esc(lang($promotion['active'] ? 'Promotions.active' : 'Promotions.inactive')) ?></span></td><td class="promotion-row-actions"><a class="btn btn-default btn-sm" href="<?= site_url('promotions/details/' . (int) $promotion['id']) ?>"><?= esc(lang('Promotions.view')) ?></a> <a class="btn btn-default btn-sm" href="<?= site_url('promotions/edit/' . (int) $promotion['id']) ?>"><?= esc(lang('Promotions.edit')) ?></a><?php if ($promotion['active']): ?> <?= form_open('promotions/deactivate/' . (int) $promotion['id'], ['class' => 'promotion-inline-form']) ?><button class="btn btn-default btn-sm" type="submit"><?= esc(lang('Promotions.deactivate')) ?></button><?= form_close() ?><?php endif; ?></td></tr><?php endforeach; ?>
        </tbody></table></div>
    </div>
</div>
<div class="modal fade" id="promotion-selector" tabindex="-1" role="dialog" aria-labelledby="promotion-selector-title">
    <div class="modal-dialog modal-lg" role="document"><div class="modal-content">
        <div class="modal-header"><button type="button" class="close" data-dismiss="modal" aria-label="<?= esc(lang('Promotions.close'), 'attr') ?>">&times;</button><h4 class="modal-title" id="promotion-selector-title"><?= esc(lang('Promotions.choose_targets')) ?></h4></div>
        <div class="modal-body">
            <label class="sr-only" for="promotion-search"><?= esc(lang('Promotions.search')) ?></label><input id="promotion-search" class="form-control" type="search" placeholder="<?= esc(lang('Promotions.search'), 'attr') ?>">
            <div class="promotion-selector-toolbar"><button id="promotion-select-visible" type="button" class="btn btn-default btn-sm"><?= esc(lang('Promotions.select_visible')) ?></button> <button id="promotion-clear" type="button" class="btn btn-default btn-sm"><?= esc(lang('Promotions.clear_selection')) ?></button> <span id="promotion-modal-count" aria-live="polite"></span></div>
            <div class="promotion-selector-list"><table class="table table-hover"><thead><tr><th><?= esc(lang('Promotions.select')) ?></th><th><?= esc(lang('Promotions.item_or_category')) ?></th><th><?= esc(lang('Promotions.item_number')) ?></th><th><?= esc(lang('Promotions.regular_price')) ?></th></tr></thead><tbody>
                <?php foreach ($categories as $category): ?><tr data-kind="categories"><td><input type="checkbox" value="<?= esc($category, 'attr') ?>"<?= $editType === 'categories' && isset($editTargets[$category]) ? ' checked' : '' ?> aria-label="<?= esc($category, 'attr') ?>"></td><td><?= esc($category) ?></td><td>—</td><td>—</td></tr><?php endforeach; ?>
                <?php foreach ($items as $item): ?><tr data-kind="items" style="display:none"><td><input type="checkbox" value="<?= esc((string) $item['item_id'], 'attr') ?>"<?= $editType === 'items' && isset($editTargets[(string) $item['item_id']]) ? ' checked' : '' ?> aria-label="<?= esc($item['name'], 'attr') ?>"></td><td><?= esc($item['name']) ?><br><small class="text-muted"><?= esc($item['category']) ?></small></td><td><?= esc($item['item_number'] ?? '') ?></td><td><?= esc(to_currency($item['unit_price'])) ?></td></tr><?php endforeach; ?>
            </tbody></table><p id="promotion-no-results" class="text-muted" style="display:none"><?= esc(lang('Promotions.no_results')) ?></p></div>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-primary" data-dismiss="modal"><?= esc(lang('Promotions.done')) ?></button></div>
    </div></div>
</div>
<style>
    .promotion-heading{margin-bottom:20px}.promotion-heading h2{margin-bottom:5px}.promotion-heading p{color:#687583}.promotion-panel{margin-bottom:24px}.promotion-panel .panel-heading{padding:14px 18px}.promotion-panel .panel-body{padding:20px 28px}.promotion-selection{display:flex;align-items:center;gap:12px;flex-wrap:wrap}.promotion-actions{margin-top:18px}.promotion-table{margin-bottom:0}.promotion-table>tbody>tr>td{vertical-align:middle;padding:14px 10px}.promotion-row-actions{white-space:nowrap;text-align:right}.promotion-inline-form{display:inline}.promotion-selector-toolbar{margin:14px 0}.promotion-selector-list{max-height:45vh;overflow-y:auto}.promotion-selector-list td{vertical-align:middle!important}.promotion-selector-list th:first-child{width:70px}@media(max-width:767px){.promotion-panel .panel-body{padding:18px 28px}.promotion-row-actions{white-space:normal}}
</style>
<script>
    const promotionType = document.getElementById('promotion-type');
    const promotionRows = Array.from(document.querySelectorAll('#promotion-selector tbody tr'));
    const promotionSearch = document.getElementById('promotion-search');
    const promotionTargets = document.getElementById('promotion-targets');
    const promotionCount = document.getElementById('promotion-selection-count');
    const promotionModalCount = document.getElementById('promotion-modal-count');
    function updatePromotionSelector() {
        const query = promotionSearch.value.trim().toLocaleLowerCase();
        let visible = 0;
        promotionRows.forEach(row => {
            const match = row.dataset.kind === promotionType.value && row.textContent.toLocaleLowerCase().includes(query);
            row.style.display = match ? '' : 'none';
            if (match) visible++;
        });
        document.getElementById('promotion-no-results').style.display = visible ? 'none' : '';
        promotionTargets.replaceChildren();
        const selected = promotionRows.filter(row => row.dataset.kind === promotionType.value && row.querySelector('input').checked);
        selected.forEach(row => {
            const input = document.createElement('input');
            input.type = 'hidden'; input.name = 'targets[]'; input.value = row.querySelector('input').value;
            promotionTargets.appendChild(input);
        });
        const label = selected.length ? `${selected.length} ${<?= json_encode(lang('Promotions.selected'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>}` : <?= json_encode(lang('Promotions.none_selected'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        promotionCount.textContent = label;
        promotionModalCount.textContent = label;
        if (selected.length) document.getElementById('promotion-selection-error').style.display = 'none';
    }
    promotionSearch.addEventListener('input', updatePromotionSelector);
    promotionType.addEventListener('change', () => { promotionRows.forEach(row => { row.querySelector('input').checked = false; }); promotionSearch.value = ''; updatePromotionSelector(); });
    promotionRows.forEach(row => row.querySelector('input').addEventListener('change', updatePromotionSelector));
    document.getElementById('promotion-select-visible').addEventListener('click', () => { promotionRows.filter(row => row.style.display !== 'none').forEach(row => { row.querySelector('input').checked = true; }); updatePromotionSelector(); });
    document.getElementById('promotion-clear').addEventListener('click', () => { promotionRows.forEach(row => { row.querySelector('input').checked = false; }); updatePromotionSelector(); });
    document.getElementById('promotion-form').addEventListener('submit', event => { if (!promotionTargets.children.length) { event.preventDefault(); document.getElementById('promotion-selection-error').style.display = ''; } });
    $('#promotion-selector').on('shown.bs.modal', () => promotionSearch.focus());
    updatePromotionSelector();
</script>
<?= view('partial/footer') ?>
