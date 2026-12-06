<section class="ai-chat" data-ai-chat data-history-user="<?= esc((string) $user_info->person_id, 'attr') ?>" data-endpoint="<?= esc(site_url('ai_chat/send'), 'attr') ?>" data-you="<?= esc(lang('Ai.you'), 'attr') ?>" data-assistant="<?= esc(lang('Ai.assistant'), 'attr') ?>" data-unavailable="<?= esc(lang('Ai.unavailable'), 'attr') ?>" data-thinking="<?= esc(lang('Ai.thinking'), 'attr') ?>">
    <div class="ai-chat-head">
        <img src="<?= base_url('images/ai-chat.svg') ?>" alt="" class="ai-chat-avatar">
        <div><h2><?= esc(lang('Ai.title')) ?></h2><span><?= esc(lang('Ai.greeting')) ?></span></div>
        <?php if ($floating): ?>
            <button type="button" class="ai-chat-close" data-ai-close aria-label="<?= esc(lang('Common.close'), 'attr') ?>">&times;</button>
        <?php endif; ?>
    </div>
    <div class="ai-chat-notice"><?= esc(lang('Ai.notice')) ?><br><?= esc(lang('Ai.source_notice')) ?><br><?= esc(lang('Ai.retention')) ?></div>
    <div class="ai-chat-messages" role="log" aria-live="polite" data-ai-messages>
        <div class="ai-chat-message ai-chat-message-assistant" data-ai-welcome><?= esc(lang('Ai.greeting')) ?></div>
    </div>
    <p class="ai-chat-error" role="alert" data-ai-error></p>
    <form class="ai-chat-form" data-ai-form>
        <?= csrf_field() ?>
        <label class="sr-only" for="ai-input-<?= esc($chatId, 'attr') ?>"><?= esc(lang('Ai.message')) ?></label>
        <textarea id="ai-input-<?= esc($chatId, 'attr') ?>" data-ai-input rows="2" maxlength="4000" placeholder="<?= esc(lang('Ai.placeholder'), 'attr') ?>" required></textarea>
        <div class="ai-chat-actions">
            <button class="ai-chat-clear" data-ai-clear type="button"><?= esc(lang('Ai.clear')) ?></button>
            <button class="ai-chat-send" data-ai-send type="submit"><?= esc(lang('Ai.send')) ?> <span aria-hidden="true">&#8593;</span></button>
        </div>
    </form>
</section>
