<?php
/**
 * @var list<array<string, string|null>> $points_history
 */

use App\Models\LoyaltyTransaction;
?>

<table class="table table-condensed table-striped">
    <thead>
        <tr>
            <th><?= lang('Customers.date') ?></th>
            <th><?= lang('Customers.points_history') ?></th>
            <th class="text-right"><?= lang('Customers.points_change') ?></th>
            <th class="text-right"><?= lang('Customers.points_balance') ?></th>
        </tr>
    </thead>
    <tbody>
        <?php foreach ($points_history as $entry) { ?>
            <tr>
                <td><?= esc(to_datetime(strtotime($entry['created_at']))) ?></td>
                <td>
                    <?= esc(lang('Customers.points_type_' . $entry['type'])) ?>
                    <?= $entry['sale_id'] === null ? '' : 'POS ' . esc($entry['sale_id']) ?>
                    <?php if (!empty($entry['note'])) { ?>
                        <br><small class="text-muted"><?= esc($entry['note'] . ($entry['employee'] === null ? '' : " ({$entry['employee']})")) ?></small>
                    <?php } ?>
                </td>
                <td class="text-right"><?= $entry['type'] === LoyaltyTransaction::TIER ? '' : ($entry['points'] > 0 ? '+' : '') . (float) $entry['points'] ?></td>
                <td class="text-right"><?= (float) $entry['balance_after'] ?></td>
            </tr>
        <?php } ?>
    </tbody>
</table>
