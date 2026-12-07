<section class="ai-chat" data-ai-chat data-history-user="<?= esc((string) $user_info->person_id, 'attr') ?>" data-endpoint="<?= esc(site_url('ai_chat/send'), 'attr') ?>" data-feedback-endpoint="<?= esc(site_url('ai_chat/feedback'), 'attr') ?>" data-helpful="<?= esc(lang('Ai.helpful'), 'attr') ?>" data-unhelpful="<?= esc(lang('Ai.unhelpful'), 'attr') ?>" data-feedback-saved="<?= esc(lang('Ai.feedback_saved'), 'attr') ?>" data-feedback-failed="<?= esc(lang('Ai.feedback_failed'), 'attr') ?>" data-you="<?= esc(lang('Ai.you'), 'attr') ?>" data-assistant="<?= esc(lang('Ai.assistant'), 'attr') ?>" data-unavailable="<?= esc(lang('Ai.unavailable'), 'attr') ?>" data-thinking="<?= esc(lang('Ai.thinking'), 'attr') ?>" data-timeout="<?= esc(lang('Ai.timeout'), 'attr') ?>" data-cancelled="<?= esc(lang('Ai.cancelled'), 'attr') ?>" data-sensitive="<?= esc(lang('Ai.sensitive'), 'attr') ?>" data-rename-prompt="<?= esc(lang('Ai.rename_prompt'), 'attr') ?>">
    <div class="ai-chat-head">
        <img src="<?= base_url('images/ai-chat.svg') ?>" alt="" class="ai-chat-avatar">
        <div><h2><?= esc(lang('Ai.title')) ?></h2><span><?= esc(lang('Ai.greeting')) ?></span></div>
        <?php if ($floating): ?>
            <button type="button" class="ai-chat-close" data-ai-close aria-label="<?= esc(lang('Common.close'), 'attr') ?>">&times;</button>
        <?php endif; ?>
    </div>
    <div class="ai-chat-history">
        <label class="sr-only" for="ai-history-<?= esc($chatId, 'attr') ?>"><?= esc(lang('Ai.history')) ?></label>
        <select id="ai-history-<?= esc($chatId, 'attr') ?>" data-ai-history aria-label="<?= esc(lang('Ai.history'), 'attr') ?>"></select>
        <button type="button" data-ai-rename><?= esc(lang('Ai.rename')) ?></button>
        <button type="button" data-ai-new><?= esc(lang('Ai.new_chat')) ?></button>
    </div>
    <div class="ai-chat-notice" data-ai-notice><?= esc(lang('Ai.notice')) ?> <?= esc(lang('Ai.retention')) ?></div>
    <div class="ai-chat-messages" role="log" aria-live="polite" data-ai-messages>
        <div class="ai-chat-message ai-chat-message-assistant" data-ai-welcome><?= esc(lang('Ai.greeting')) ?></div>
    </div>
    <div class="ai-chat-prompts" data-ai-prompts><button type="button" data-ai-prompt><?= esc(lang('Ai.prompt_return')) ?></button> <button type="button" data-ai-prompt><?= esc(lang('Ai.prompt_report')) ?></button></div>
    <p class="ai-chat-error" role="alert" data-ai-error></p>
    <form class="ai-chat-form" data-ai-form>
        <?= csrf_field() ?>
        <label class="sr-only" for="ai-input-<?= esc($chatId, 'attr') ?>"><?= esc(lang('Ai.message')) ?></label>
        <textarea id="ai-input-<?= esc($chatId, 'attr') ?>" data-ai-input rows="2" maxlength="4000" placeholder="<?= esc(lang('Ai.placeholder'), 'attr') ?>" required></textarea>
        <div class="ai-chat-actions">
            <button class="ai-chat-clear" data-ai-clear type="button"><?= esc(lang('Ai.clear')) ?></button>
            <button type="button" data-ai-stop hidden><?= esc(lang('Ai.stop')) ?></button>
            <button type="button" data-ai-retry hidden><?= esc(lang('Ai.retry')) ?></button>
            <button class="ai-chat-send" data-ai-send type="submit"><?= esc(lang('Ai.send')) ?> <span aria-hidden="true">&#8593;</span></button>
        </div>
    </form>
</section>
