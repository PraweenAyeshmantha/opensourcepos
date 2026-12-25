<?php
/**
 * Loads js/offline/link.js on every page of a shop that sells offline. It does nothing on computers that were not
 * set up under Settings > Offline register.
 *
 * @var object $user_info
 */

use App\Libraries\OfflinePriceList;
use App\Models\Employee;

$employees = model(Employee::class);

if (! $employees->has_module_grant('sales', (int) $user_info->person_id)) {
    return;
}

$waiting  = static fn (int $count): string => str_replace((string) $count, '#', lang('Offline.bar_waiting', ['count' => $count]));
$settings = [
    'root'   => base_url(),
    'worker' => site_url('offline_sales/worker') . '?v=' . OfflinePriceList::FILES_VERSION,
    'csrf'   => csrf_hash(),
    'list'   => $employees->has_grant('sales_offline', (int) $user_info->person_id) ? site_url('offline_sales') : null,
    'texts'  => [
        'waiting'     => ['one' => $waiting(1), 'other' => $waiting(2)],
        'sending'     => lang('Offline.bar_sending'),
        'sent'        => lang('Offline.bar_sent'),
        'sentToCheck' => lang('Offline.bar_sent_to_check'),
        'refused'     => lang('Offline.bar_refused'),
        'saveCopy'    => lang('Offline.bar_save_copy'),
        'openList'    => lang('Offline.bar_open_list'),
        'logout'      => lang('Offline.logout_waiting'),
    ],
];
?>
<script src="<?= base_url('js/offline/store.js?v=' . OfflinePriceList::FILES_VERSION) ?>"></script>
<script src="<?= base_url('js/offline/link.js?v=' . OfflinePriceList::FILES_VERSION) ?>"></script>
<script>
    window.offlineLink = startOfflineLink(<?= json_encode($settings, JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR) ?>);
    document.addEventListener('DOMContentLoaded', () => window.offlineLink.start());
</script>
