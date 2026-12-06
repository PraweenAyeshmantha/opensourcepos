(() => {
    const maxAge = 24 * 60 * 60 * 1000;
    const maxExchanges = 50;

    window.createAiChatHistory = (storage, key, now = () => Date.now()) => {
        let entries = [];
        let available = true;
        const prune = (items) => {
            if (!Array.isArray(items)) return [];
            const cutoff = now() - maxAge;
            return items.filter((item) => item && Number.isFinite(item.time) && item.time > cutoff && item.time <= now()
                && typeof item.user === 'string' && item.user.length <= 4000
                && typeof item.reply === 'string' && item.reply.length <= 20000).slice(-maxExchanges);
        };
        const persist = () => {
            if (!available) return;
            try {
                if (entries.length) storage.setItem(key, JSON.stringify(entries));
                else storage.removeItem(key);
            } catch {
                available = false;
            }
        };
        const read = () => {
            if (available) {
                try {
                    const saved = storage.getItem(key);
                    let parsed = [];
                    if (saved) {
                        try {
                            parsed = JSON.parse(saved);
                        } catch {
                            storage.removeItem(key);
                        }
                    }
                    entries = prune(parsed);
                    if (saved && JSON.stringify(entries) !== saved) persist();
                } catch {
                    available = false;
                }
            } else {
                entries = prune(entries);
            }
            return entries.slice();
        };
        return {
            read,
            add(user, reply) {
                read();
                entries = prune([...entries, { time: now(), user, reply }]);
                persist();
                return entries.slice();
            },
            clear() {
                entries = [];
                persist();
            }
        };
    };
})();
