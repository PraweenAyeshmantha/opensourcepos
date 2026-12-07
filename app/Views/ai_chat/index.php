<?= view('partial/header') ?>

<div class="col-md-8 col-md-offset-2 ai-chat-page">
    <?php if ($isAiAdmin): ?>
        <a href="<?= esc(site_url('ai_chat/usage'), 'attr') ?>"><?= esc(lang('Ai.usage_title')) ?></a>
    <?php endif; ?>
    <?= view('ai_chat/content', ['chatId' => 'page', 'floating' => false]) ?>
</div>

<?= view('partial/footer') ?>
