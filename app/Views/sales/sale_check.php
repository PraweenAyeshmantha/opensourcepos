<?php
/**
 * Loaded by both registers: when the answer to the last Complete never arrived, it says whether the sale was saved.
 */
$settings = [
    'key'    => 'pendingSale:' . base_url(),
    'status' => site_url('sales/saleStatus'),
    'open'   => lang('Sales.already_saved_open'),
    'close'  => lang('Common.close'),
];
?>
<script src="<?= base_url('js/sale_check.js?v=1') ?>"></script>
<script type="text/javascript">
    startSaleCheck(<?= json_encode($settings, JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR) ?>);
</script>
