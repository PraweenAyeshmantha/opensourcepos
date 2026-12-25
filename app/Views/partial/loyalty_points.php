<?php
/**
 * Points a sale moved, for receipts and invoices. Styled inline because it is also sent by email.
 *
 * @var array{earned: float, used: float, balance: float, double?: bool, extra?: float, expires?: string}|null $loyaltyPoints
 */
if (empty($loyaltyPoints)) {
    return;
}

$earned = empty($loyaltyPoints['double']) ? 'rewards_earned' : 'rewards_double_earned';
$rows   = array_filter([
    $earned              => max(0, $loyaltyPoints['earned']),
    'rewards_extra'      => $loyaltyPoints['extra'] ?? 0,
    'rewards_taken_back' => max(0, -$loyaltyPoints['earned']),
    'rewards_used'       => max(0, $loyaltyPoints['used']),
    'rewards_refunded'   => max(0, -$loyaltyPoints['used']),
]);
$rows['rewards_balance'] = $loyaltyPoints['balance'];
?>
<table id="loyalty_points" style="margin: 8px 0 8px auto; font-size: inherit; border: 0;">
    <?php foreach ($rows as $label => $points): ?>
        <tr>
            <td style="text-align: right; padding: 0 8px 0 0; border: 0;"><?= esc(lang('Sales.' . $label)) ?></td>
            <td style="text-align: right; padding: 0 3px 0 0; border: 0;"><?= esc((string) $points) ?></td>
        </tr>
    <?php endforeach; ?>
    <?php if (isset($loyaltyPoints['expires'])): ?>
        <tr>
            <td colspan="2" style="text-align: right; padding: 0 3px 0 0; border: 0;"><?= esc(lang('Sales.rewards_expire_on', [to_date(strtotime($loyaltyPoints['expires']))])) ?></td>
        </tr>
    <?php endif; ?>
</table>
