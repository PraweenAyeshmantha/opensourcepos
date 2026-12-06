(() => {
    const launcher = document.querySelector('[data-ai-launcher]');
    const popover = document.getElementById('ai-chat-popover');
    const chats = [...document.querySelectorAll('[data-ai-chat]')];
    const firstChat = chats[0];
    if (!launcher || !popover || !firstChat) return;

    const storageKey = 'ospos.ai-chat.v1:' + firstChat.dataset.endpoint + ':' + firstChat.dataset.historyUser;
    let storage;
    try {
        storage = window.localStorage;
    } catch {
        storage = null;
    }
    const history = window.createAiChatHistory(storage, storageKey);
    let busy = false;
    let expiryTimer;
    const setOpen = (open) => {
        popover.hidden = !open;
        launcher.setAttribute('aria-expanded', String(open));
        if (open) popover.querySelector('[data-ai-input]').focus();
        else launcher.focus();
    };
    launcher.addEventListener('click', () => setOpen(popover.hidden));
    popover.querySelector('[data-ai-close]').addEventListener('click', () => setOpen(false));
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && !popover.hidden) setOpen(false);
    });

    const formatReply = (element, text) => {
        if (window.marked && window.DOMPurify) {
            element.innerHTML = window.DOMPurify.sanitize(window.marked.parse(text), {
                ALLOWED_TAGS: ['p', 'br', 'strong', 'em', 'del', 'ul', 'ol', 'li', 'pre', 'code', 'blockquote', 'h1', 'h2', 'h3', 'h4', 'a'],
                ALLOWED_ATTR: ['href', 'title']
            });
        } else {
            element.textContent = text;
        }
    };
    const append = (output, role, text, formatted = false) => {
        const line = document.createElement('div');
        line.className = 'ai-chat-message ai-chat-message-' + role;
        if (formatted) formatReply(line, text);
        else line.textContent = text;
        output.appendChild(line);
        return line;
    };
    const render = () => {
        const entries = history.read();
        chats.forEach((chat) => {
            const output = chat.querySelector('[data-ai-messages]');
            const welcome = chat.querySelector('[data-ai-welcome]');
            output.replaceChildren(welcome);
            entries.forEach((entry) => {
                append(output, 'user', entry.user);
                append(output, 'assistant', entry.reply, true);
            });
            output.scrollTop = output.scrollHeight;
        });
        clearTimeout(expiryTimer);
        if (entries.length) {
            const expiry = Math.min(...entries.map((entry) => entry.time)) + 24 * 60 * 60 * 1000;
            expiryTimer = setTimeout(render, Math.max(1, expiry - Date.now()));
        }
    };
    const setBusy = (value) => {
        busy = value;
        chats.forEach((chat) => {
            chat.querySelector('[data-ai-send]').disabled = value;
            chat.querySelector('[data-ai-clear]').disabled = value;
            chat.querySelector('[data-ai-input]').disabled = value;
        });
    };
    window.addEventListener('storage', (event) => {
        if ((event.key === storageKey || event.key === null) && !busy) render();
    });
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden && !busy) render();
    });
    render();

    chats.forEach((chat) => {
        const form = chat.querySelector('[data-ai-form]');
        const input = chat.querySelector('[data-ai-input]');
        const clear = chat.querySelector('[data-ai-clear]');
        const output = chat.querySelector('[data-ai-messages]');
        const error = chat.querySelector('[data-ai-error]');
        clear.addEventListener('click', () => {
            history.clear();
            chats.forEach((item) => { item.querySelector('[data-ai-error]').textContent = ''; });
            render();
        });
        input.addEventListener('keydown', (event) => {
            if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
                event.preventDefault();
                form.requestSubmit();
            }
        });
        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            const draft = input.value;
            const text = draft.trim();
            if (!text || busy) return;
            const entries = history.read();
            const context = [];
            for (const entry of entries.slice(-5).reverse()) {
                if (entry.user.length > 4000 || entry.reply.length > 4000) break;
                context.unshift({ role: 'user', text: entry.user }, { role: 'model', text: entry.reply });
            }
            const messages = context.concat([{ role: 'user', text }]);
            setBusy(true);
            input.value = '';
            error.textContent = '';
            append(output, 'user', text);
            append(output, 'assistant', chat.dataset.thinking);
            output.scrollTop = output.scrollHeight;
            try {
                const response = await fetch(chat.dataset.endpoint, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': form.querySelector('input[type=hidden]').value },
                    body: JSON.stringify({ messages })
                });
                const result = await response.json();
                if (!response.ok || typeof result.reply !== 'string') throw new Error(result.message || chat.dataset.unavailable);
                history.add(text, result.reply);
            } catch (failure) {
                input.value = draft;
                error.textContent = failure.message || chat.dataset.unavailable;
            } finally {
                setBusy(false);
                render();
                input.focus();
            }
        });
    });
})();
