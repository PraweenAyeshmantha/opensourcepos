<?php

use App\Libraries\AiChatSettings;
use Config\OSPOS;

$aiSettings = new AiChatSettings(config(OSPOS::class)->settings);
$figures    = $aiSettings->answersBusinessQuestions();
?>
<section class="ai-chat" data-ai-chat data-answers-figures="<?= $figures ? '1' : '0' ?>" data-figures-used="<?= esc(lang('Ai.figures_used'), 'attr') ?>" data-open-report="<?= esc(lang('Ai.open_report'), 'attr') ?>" data-history-user="<?= esc((string) $user_info->person_id, 'attr') ?>" data-endpoint="<?= esc(site_url('ai_chat/send'), 'attr') ?>" data-feedback-endpoint="<?= esc(site_url('ai_chat/feedback'), 'attr') ?>" data-helpful="<?= esc(lang('Ai.helpful'), 'attr') ?>" data-unhelpful="<?= esc(lang('Ai.unhelpful'), 'attr') ?>" data-copy="<?= esc(lang('Ai.copy'), 'attr') ?>" data-copied="<?= esc(lang('Ai.copied'), 'attr') ?>" data-feedback-saved="<?= esc(lang('Ai.feedback_saved'), 'attr') ?>" data-feedback-failed="<?= esc(lang('Ai.feedback_failed'), 'attr') ?>" data-you="<?= esc(lang('Ai.you'), 'attr') ?>" data-assistant="<?= esc(lang('Ai.assistant'), 'attr') ?>" data-unavailable="<?= esc(lang('Ai.unavailable'), 'attr') ?>" data-thinking="<?= esc(lang('Ai.thinking'), 'attr') ?>" data-timeout="<?= esc(lang('Ai.timeout'), 'attr') ?>" data-cancelled="<?= esc(lang('Ai.cancelled'), 'attr') ?>" data-sensitive="<?= esc(lang('Ai.sensitive'), 'attr') ?>" data-rename-prompt="<?= esc(lang('Ai.rename_prompt'), 'attr') ?>">
    <div class="ai-chat-head">
        <span class="ai-chat-avatar" aria-hidden="true"></span>
        <div class="ai-chat-title">
            <h2><?= esc(lang('Ai.title')) ?></h2>
            <span><?= esc(lang('Ai.greeting')) ?></span>
        </div>
        <?php if ($floating): ?>
            <button type="button" class="ai-chat-icon-button ai-chat-close" data-ai-close aria-label="<?= esc(lang('Common.close'), 'attr') ?>" title="<?= esc(lang('Common.close'), 'attr') ?>">
                <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M6 6l12 12M18 6L6 18"/></svg>
            </button>
        <?php endif; ?>
        <div class="ai-chat-history">
            <label class="sr-only" for="ai-history-<?= esc($chatId, 'attr') ?>"><?= esc(lang('Ai.history')) ?></label>
            <select id="ai-history-<?= esc($chatId, 'attr') ?>" data-ai-history></select>
            <button type="button" class="ai-chat-icon-button" data-ai-rename aria-label="<?= esc(lang('Ai.rename'), 'attr') ?>" title="<?= esc(lang('Ai.rename'), 'attr') ?>">
                <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M4 20h4L19 9l-4-4L4 16z"/></svg>
            </button>
            <button type="button" class="ai-chat-new" data-ai-new>
                <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M12 5v14M5 12h14"/></svg>
                <span data-ai-new-label><?= esc(lang('Ai.new_chat')) ?></span>
            </button>
        </div>
    </div>
    <div class="ai-chat-messages" role="log" aria-live="polite" data-ai-messages>
        <p class="ai-chat-notice" data-ai-notice><?= esc(lang('Ai.provider_notice', [$aiSettings->providerName()])) ?> <?= $figures ? esc(lang('Ai.figures_notice', [$aiSettings->providerName()])) . ' ' : '' ?><?= esc(lang('Ai.notice')) ?> <?= esc(lang('Ai.retention')) ?></p>
        <div class="ai-chat-message ai-chat-message-assistant" data-ai-welcome><?= esc(lang('Ai.greeting')) ?></div>
    </div>
    <div class="ai-chat-bottom">
        <div class="ai-chat-prompts" data-ai-prompts>
            <?php if ($figures): ?>
                <button type="button" data-ai-prompt><?= esc(lang('Ai.prompt_figures')) ?></button>
            <?php endif; ?>
            <button type="button" data-ai-prompt><?= esc(lang('Ai.prompt_return')) ?></button>
            <button type="button" data-ai-prompt><?= esc(lang('Ai.prompt_report')) ?></button>
        </div>
        <p class="ai-chat-error" role="alert" data-ai-error></p>
        <form class="ai-chat-form" data-ai-form>
            <?= csrf_field() ?>
            <div class="ai-chat-composer">
                <label class="sr-only" for="ai-input-<?= esc($chatId, 'attr') ?>"><?= esc(lang('Ai.message')) ?></label>
                <textarea id="ai-input-<?= esc($chatId, 'attr') ?>" data-ai-input rows="2" maxlength="4000" placeholder="<?= esc(lang('Ai.placeholder'), 'attr') ?>" required></textarea>
                <button class="ai-chat-send" data-ai-send type="submit" aria-label="<?= esc(lang('Ai.send'), 'attr') ?>" title="<?= esc(lang('Ai.send'), 'attr') ?>">
                    <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M12 19V5M5 12l7-7 7 7"/></svg>
                </button>
            </div>
            <div class="ai-chat-actions">
                <div class="ai-chat-action-buttons">
                    <button type="button" class="ai-chat-link-button" data-ai-stop hidden><?= esc(lang('Ai.stop')) ?></button>
                    <button type="button" class="ai-chat-link-button" data-ai-retry hidden><?= esc(lang('Ai.retry')) ?></button>
                    <button type="button" class="ai-chat-link-button ai-chat-clear" data-ai-clear><?= esc(lang('Ai.clear')) ?></button>
                </div>
            </div>
        </form>
    </div>
</section>
