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
    let controller;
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
    const fillNames = (text, names) => text.replace(/\b(?:CUST|EMP)-\d+\b/g, (code) => Object.hasOwn(names, code) && typeof names[code] === 'string' ? names[code] : code);
    // After formatting, so that a name is always plain text.
    const fillNamesIn = (element, names) => {
        const walker = document.createTreeWalker(element, NodeFilter.SHOW_TEXT);
        while (walker.nextNode()) walker.currentNode.nodeValue = fillNames(walker.currentNode.nodeValue, names);
    };
    const appendLink = (output, url, label) => {
        const target = new URL(url, location.href);
        if (target.origin !== location.origin || typeof label !== 'string') return;
        const link = document.createElement('a');
        link.href = target.href;
        link.textContent = label;
        link.className = 'ai-chat-reference';
        output.appendChild(link);
    };
    const appendFigures = (output, chat, figure) => {
        const details = document.createElement('details');
        details.className = 'ai-chat-figures';
        const summary = document.createElement('summary');
        summary.textContent = chat.dataset.figuresUsed + ': ' + [figure.title, figure.period, figure.location].join(' · ');
        const table = document.createElement('table');
        figure.rows.forEach((cells) => {
            const row = table.insertRow();
            cells.slice(0, 2).forEach((cell) => { row.insertCell().textContent = String(cell); });
        });
        details.append(summary, table);
        output.appendChild(details);
        figure.links.forEach((link) => appendLink(output, link.url, chat.dataset.openReport + ': ' + link.label));
    };
    const append = (output, role, text, formatted = false) => {
        const line = document.createElement('div');
        line.className = 'ai-chat-message ai-chat-message-' + role;
        if (formatted) formatReply(line, text);
        else line.textContent = text;
        output.appendChild(line);
        return line;
    };
    const thumb = '<path d="M7 10v11H3V10zM7 10l4-8a3 3 0 0 1 3 3v4h6a2 2 0 0 1 2 2.3l-1.4 8A2 2 0 0 1 18.6 21H7"/>';
    const icons = {
        up: thumb,
        down: '<g transform="rotate(180 12 12)">' + thumb + '</g>',
        copy: '<rect x="9" y="9" width="12" height="12" rx="2"/><path d="M5 15V5a2 2 0 0 1 2-2h10"/>'
    };
    const iconButton = (paths, label) => {
        const button = document.createElement('button');
        button.type = 'button';
        button.title = label;
        button.setAttribute('aria-label', label);
        button.innerHTML = '<svg aria-hidden="true" viewBox="0 0 24 24">' + paths + '</svg>';
        return button;
    };
    const render = () => {
        const entries = history.read();
        const conversations = history.list();
        chats.forEach((chat) => {
            const selector = chat.querySelector('[data-ai-history]');
            selector.replaceChildren();
            selector.hidden = conversations.length === 0;
            if (conversations.length && !history.active()) {
                const current = document.createElement('option');
                current.value = '';
                current.textContent = chat.querySelector('[data-ai-new-label]').textContent;
                selector.appendChild(current);
            }
            conversations.forEach((conversation) => {
                const option = document.createElement('option');
                option.value = conversation.id;
                option.textContent = conversation.title.slice(0, 60) + ' · ' + new Date(conversation.time).toLocaleString() + ' → ' + new Date(conversation.lastTime + 24 * 60 * 60 * 1000).toLocaleString();
                selector.appendChild(option);
            });
            selector.value = history.active() ?? '';
            const output = chat.querySelector('[data-ai-messages]');
            const notice = chat.querySelector('[data-ai-notice]');
            const welcome = chat.querySelector('[data-ai-welcome]');
            chat.querySelector('[data-ai-prompts]').hidden = entries.length > 0;
            chat.querySelector('[data-ai-rename]').hidden = !history.active();
            output.replaceChildren(notice, welcome);
            const names = Object.assign({}, ...entries.map((entry) => entry.names));
            entries.forEach((entry) => {
                append(output, 'user', entry.user);
                fillNamesIn(append(output, 'assistant', entry.reply, true), names);
                if (Array.isArray(entry.figures)) entry.figures.forEach((figure) => { try { appendFigures(output, chat, figure); } catch { /* Ignore invalid saved figures. */ } });
                if (Array.isArray(entry.navigation)) entry.navigation.forEach((hint) => { if (typeof hint === 'string') append(output, 'assistant', hint); });
                if (Array.isArray(entry.references)) {
                    entry.references.forEach((reference) => {
                        try { appendLink(output, reference.url, reference.label); } catch { /* Ignore invalid saved links. */ }
                    });
                }
                const feedback = document.createElement('div');
                feedback.className = 'ai-chat-feedback';
                const status = document.createElement('span');
                status.setAttribute('role', 'status');
                const ratingButtons = [];
                if (Number.isSafeInteger(entry.requestId) && entry.requestId > 0) {
                    [1, -1].forEach((rating) => {
                        const label = rating === 1 ? chat.dataset.helpful : chat.dataset.unhelpful;
                        const button = iconButton(rating === 1 ? icons.up : icons.down, label);
                        button.setAttribute('aria-pressed', String(entry.rating === rating));
                        ratingButtons.push(button);
                        button.addEventListener('click', async () => {
                            ratingButtons.forEach((item) => { item.disabled = true; });
                            try {
                                const response = await fetch(chat.dataset.feedbackEndpoint, {
                                    method: 'POST',
                                    headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': chat.querySelector('[data-ai-form] input[type=hidden]').value },
                                    body: JSON.stringify({ requestId: entry.requestId, rating })
                                });
                                if (!response.ok) throw new Error();
                                history.rate(entry.requestId, rating);
                                ratingButtons.forEach((item) => { item.setAttribute('aria-pressed', String(item === button)); });
                                status.textContent = chat.dataset.feedbackSaved;
                            } catch {
                                status.textContent = chat.dataset.feedbackFailed;
                            } finally {
                                ratingButtons.forEach((item) => { item.disabled = false; });
                            }
                        });
                        feedback.appendChild(button);
                    });
                }
                if (navigator.clipboard) {
                    const copy = iconButton(icons.copy, chat.dataset.copy);
                    copy.addEventListener('click', async () => {
                        try {
                            await navigator.clipboard.writeText(fillNames(entry.reply, names));
                            status.textContent = chat.dataset.copied;
                        } catch {
                            status.textContent = '';
                        }
                    });
                    feedback.appendChild(copy);
                }
                if (feedback.childElementCount) {
                    feedback.appendChild(status);
                    output.appendChild(feedback);
                }
            });
            output.scrollTop = output.scrollHeight;
        });
        clearTimeout(expiryTimer);
        if (conversations.length) {
            const expiry = Math.min(...conversations.map((conversation) => conversation.time)) + 24 * 60 * 60 * 1000;
            expiryTimer = setTimeout(render, Math.max(1, expiry - Date.now()));
        }
    };
    const setBusy = (value) => {
        busy = value;
        chats.forEach((chat) => {
            chat.querySelector('[data-ai-send]').disabled = value;
            chat.querySelector('[data-ai-clear]').disabled = value;
            chat.querySelector('[data-ai-input]').disabled = value;
            chat.querySelector('[data-ai-new]').disabled = value;
            chat.querySelector('[data-ai-history]').disabled = value;
            chat.querySelector('[data-ai-rename]').disabled = value || !history.active();
            chat.querySelector('[data-ai-stop]').hidden = !value;
            chat.querySelector('[data-ai-prompts]').querySelectorAll('button').forEach((button) => { button.disabled = value; });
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
        chat.querySelector('[data-ai-rename]').addEventListener('click', () => {
            const title = window.prompt(chat.dataset.renamePrompt);
            if (title?.trim()) { history.rename(title); render(); }
        });
        chat.querySelectorAll('[data-ai-prompt]').forEach((button) => button.addEventListener('click', () => { input.value = button.textContent; input.focus(); }));
        chat.querySelector('[data-ai-stop]').addEventListener('click', () => controller?.abort());
        chat.querySelector('[data-ai-retry]').addEventListener('click', () => form.requestSubmit());
        chat.querySelector('[data-ai-new]').addEventListener('click', () => {
            history.newChat();
            render();
        });
        chat.querySelector('[data-ai-history]').addEventListener('change', (event) => {
            if (event.target.value) history.select(event.target.value);
            else history.newChat();
            render();
        });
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
            if (/(?:password|passcode|api[ _-]?key|secret|cvv)\s*[:=]|(?:\d[ -]?){13,19}/i.test(text) && !window.confirm(chat.dataset.sensitive)) return;
            const entries = history.read();
            const context = [];
            const answersFigures = chat.dataset.answersFigures === '1';
            for (const entry of entries.slice(-5).reverse()) {
                if (entry.user.length > 4000 || entry.reply.length > 4000) break;
                // Figures from before business questions were switched off do not go to the provider again.
                if (entry.figures?.length && !answersFigures) break;
                context.unshift({ role: 'user', text: entry.user }, { role: 'model', text: entry.reply });
            }
            const messages = context.concat([{ role: 'user', text }]);
            setBusy(true);
            chat.querySelector('[data-ai-retry]').hidden = true;
            controller = new AbortController();
            let timedOut = false;
            const timeout = setTimeout(() => { timedOut = true; controller.abort(); }, answersFigures ? 110000 : 35000);
            input.value = '';
            error.textContent = '';
            append(output, 'user', text);
            append(output, 'assistant', chat.dataset.thinking).classList.add('ai-chat-message-pending');
            output.scrollTop = output.scrollHeight;
            try {
                const response = await fetch(chat.dataset.endpoint, {
                    method: 'POST',
                    signal: controller.signal,
                    headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': form.querySelector('input[type=hidden]').value },
                    body: JSON.stringify({ messages })
                });
                const result = await response.json();
                if (!response.ok || typeof result.reply !== 'string') throw new Error(result.message || chat.dataset.unavailable);
                history.add(text, result.reply, result.navigation, result.requestId, result.references, result.figures, result.names);
            } catch (failure) {
                input.value = draft;
                error.textContent = failure.name === 'AbortError' ? (timedOut ? chat.dataset.timeout : chat.dataset.cancelled) : (failure.message || chat.dataset.unavailable);
                chat.querySelector('[data-ai-retry]').hidden = false;
            } finally {
                clearTimeout(timeout);
                controller = null;
                setBusy(false);
                render();
                input.focus();
            }
        });
    });
})();
