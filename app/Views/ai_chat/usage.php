<?= view('partial/header') ?>
<div class="container">
    <h2><?= esc(lang('Ai.usage_title')) ?></h2>
    <p><?= esc(lang('Ai.usage_notice')) ?></p>
    <table class="table table-striped">
        <thead><tr>
            <?php foreach (['usage_date', 'usage_requests', 'usage_input', 'usage_output', 'usage_measured', 'usage_helpful', 'usage_unhelpful', 'usage_cost'] as $heading): ?>
                <th><?= esc(lang('Ai.' . $heading)) ?></th>
            <?php endforeach; ?>
        </tr></thead>
        <tbody>
        <?php
        $inputRate = env('aiChat.inputPricePerMillion', '');
        $outputRate = env('aiChat.outputPricePerMillion', '');
        foreach ($rows as $row):
            $cost = is_numeric($inputRate) && is_numeric($outputRate) && (float) $inputRate >= 0 && (float) $outputRate >= 0 && (int) $row['measured'] > 0
                ? number_format(((int) $row['input_tokens'] * (float) $inputRate + (int) $row['output_tokens'] * (float) $outputRate) / 1000000, 4)
                : lang('Ai.usage_unavailable');
            ?>
            <tr>
                <?php foreach (['usage_date', 'requests', 'input_tokens', 'output_tokens', 'measured', 'helpful', 'unhelpful'] as $field): ?>
                    <td><?= esc((string) ($row[$field] ?? '—')) ?></td>
                <?php endforeach; ?>
                <td><?= esc($cost) ?><?= (int) $row['measured'] < (int) $row['requests'] && is_numeric($inputRate) && is_numeric($outputRate) && (int) $row['measured'] > 0 ? ' (' . esc(lang('Ai.usage_incomplete')) . ')' : '' ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?= view('partial/footer') ?>
