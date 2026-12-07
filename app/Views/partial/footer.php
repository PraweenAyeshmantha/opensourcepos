<?php

use App\Models\Employee;
use Config\OSPOS;

?>

            </div>
        </div>

        <div id="footer">
            <div class="jumbotron push-spaces">
                <strong>
                    <?= lang('Common.copyrights', [date('Y')]) ?> ·
                    <a href="https://opensourcepos.org" target="_blank"><?= lang('Common.website') ?></a> ·
                    <?= esc(config('App')->application_version) ?> -
                    <a target="_blank" href="https://github.com/opensourcepos/opensourcepos/commit/<?= esc(config(OSPOS::class)->commit_sha1) ?>">
                        <?= esc(substr(config(OSPOS::class)->commit_sha1, 0, 6)); ?>
                    </a>
                </strong>.
            </div>
        </div>
    <?php if (isset($user_info) && model(Employee::class)->has_module_grant('config', (int) $user_info->person_id)): ?>
        <link rel="stylesheet" href="<?= base_url('css/ai_chat.css?v=2') ?>">
        <div class="ai-chat-widget">
            <div class="ai-chat-popover" id="ai-chat-popover" hidden>
                <?= view('ai_chat/content', ['chatId' => 'widget', 'floating' => true]) ?>
            </div>
            <button type="button" class="ai-chat-launcher" data-ai-launcher aria-label="<?= esc(lang('Ai.title'), 'attr') ?>" aria-controls="ai-chat-popover" aria-expanded="false">
                <img src="<?= base_url('images/ai-chat.svg') ?>" alt="">
            </button>
        </div>
        <script src="<?= base_url('resources/marked/marked.umd.js') ?>" defer></script>
        <script src="<?= base_url('js/ai_chat_history.js') ?>" defer></script>
        <script src="<?= base_url('js/ai_chat.js') ?>" defer></script>
    <?php endif; ?>
    </body>
</html>
