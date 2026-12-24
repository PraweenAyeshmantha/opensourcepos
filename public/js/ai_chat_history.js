(() => {
    const maxAge = 24 * 60 * 60 * 1000;
    const maxExchanges = 50;

    window.createAiChatHistory = (storage, key, now = () => Date.now()) => {
        let conversations = [];
        let activeId = null;
        let available = true;
        const pruneEntries = (items) => Array.isArray(items) ? items.filter((item) => item && Number.isFinite(item.time)
            && item.time > now() - maxAge && item.time <= now()
            && typeof item.user === 'string' && item.user.length <= 4000
            && typeof item.reply === 'string' && item.reply.length <= 20000).slice(-maxExchanges) : [];
        const persist = () => {
            if (!available) return;
            try {
                if (conversations.length) storage.setItem(key, JSON.stringify({ conversations, activeId }));
                else storage.removeItem(key);
            } catch {
                available = false;
            }
        };
        const load = () => {
            if (available) {
                try {
                    const saved = storage.getItem(key);
                    const parsed = saved ? JSON.parse(saved) : null;
                    if (Array.isArray(parsed)) {
                        conversations = [{ id: 'legacy', entries: parsed }];
                        activeId = 'legacy';
                    } else {
                        conversations = Array.isArray(parsed?.conversations) ? parsed.conversations : [];
                        activeId = typeof parsed?.activeId === 'string' ? parsed.activeId : null;
                    }
                } catch {
                    available = false;
                }
            }
            conversations = conversations.filter((chat) => chat && typeof chat.id === 'string').map((chat) => ({ id: chat.id, title: typeof chat.title === 'string' ? chat.title.slice(0, 100) : '', entries: pruneEntries(chat.entries) })).filter((chat) => chat.entries.length);
            if (activeId && !conversations.some((chat) => chat.id === activeId)) activeId = null;
            persist();
        };
        const read = () => {
            load();
            return conversations.find((chat) => chat.id === activeId)?.entries.slice() ?? [];
        };
        return {
            read,
            list() {
                load();
                return conversations.map((chat) => ({ id: chat.id, title: chat.title || chat.entries[0].user, time: chat.entries[0].time, lastTime: Math.max(...chat.entries.map((entry) => entry.time)) })).reverse();
            },
            active() { return activeId; },
            select(id) {
                load();
                if (conversations.some((chat) => chat.id === id)) activeId = id;
                persist();
            },
            rename(title) {
                load();
                const chat = conversations.find((item) => item.id === activeId);
                if (chat && title.trim()) chat.title = title.trim().slice(0, 100);
                persist();
            },
            newChat() {
                load();
                activeId = null;
                persist();
            },
            add(user, reply, navigation = [], requestId = null, references = [], figures = null, names = null) {
                load();
                let chat = conversations.find((item) => item.id === activeId);
                if (!chat) {
                    activeId = `${now()}-${Math.random().toString(36).slice(2)}`;
                    chat = { id: activeId, entries: [] };
                    conversations.push(chat);
                }
                chat.entries = pruneEntries([...chat.entries, { time: now(), user, reply, navigation: Array.isArray(navigation) ? navigation.filter((item) => typeof item === 'string').slice(0, 10) : [], requestId: Number.isSafeInteger(requestId) && requestId > 0 ? requestId : null, references: Array.isArray(references) ? references.slice(0, 2) : [], ...(Array.isArray(figures) ? { figures: figures.slice(0, 6), names: names && typeof names === 'object' ? names : {} } : {}) }]);
                persist();
                return chat.entries.slice();
            },
            rate(requestId, rating) {
                load();
                const entry = conversations.flatMap((chat) => chat.entries).find((item) => item.requestId === requestId);
                if (entry && (rating === 1 || rating === -1)) entry.rating = rating;
                persist();
            },
            clear() {
                load();
                conversations = conversations.filter((chat) => chat.id !== activeId);
                activeId = null;
                persist();
            }
        };
    };
})();
