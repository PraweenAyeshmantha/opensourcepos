<?php
/**
 * The open sale, for a computer that may have to finish it without a connection (js/offline/link.js).
 *
 * @var array  $cart
 * @var string $mode
 * @var string $sale_uuid
 */

use App\Libraries\OfflinePriceList;
use Config\OSPOS;

if (! OfflinePriceList::enabled(config(OSPOS::class)->settings)) {
    return;
}

$openSale = ['uuid' => $sale_uuid, 'mode' => $mode, 'lines' => []];

foreach ($cart as $item) {
    $openSale['lines'][] = [
        'item_id'       => (int) $item['item_id'],
        'name'          => (string) $item['name'],
        'quantity'      => (string) $item['quantity'],
        'price'         => (string) $item['price'],
        'discount'      => (string) $item['discount'],
        'discount_type' => (int) $item['discount_type'],
        'serial'        => (string) ($item['serialnumber'] ?? ''),
        'bill_discount' => (string) ($item['bill_discount'] ?? '0'),
    ];
}
?>
<script type="application/json" id="offline-cart"><?= json_encode($openSale, JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) ?></script>
