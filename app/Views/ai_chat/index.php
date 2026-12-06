<?= view('partial/header') ?>

<div class="col-md-8 col-md-offset-2 ai-chat-page">
    <?= view('ai_chat/content', ['chatId' => 'page', 'floating' => false]) ?>
</div>

<?= view('partial/footer') ?>
