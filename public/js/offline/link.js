/*
 * Runs on the normal pages of a computer that may sell offline: keeps its prices fresh, remembers the open sale in
 * case the connection drops, and sends the sales that were made offline. Settings come from partial/offline_link.php.
 */
(function (window, document) {
    'use strict';

    const REFRESH_EVERY = 5 * 60 * 1000;
    const RETRY_EVERY = 60 * 1000;
    const BATCH = 20;

    function startOfflineLink(settings) {
        const deviceKey = 'offlineDevice:' + settings.root;
        const cartKey = 'offlineCart:' + settings.root;
        let store;
        let device;
        let waiting = [];

        const url = (path) => settings.root + 'offline_sales/' + path;
        const clock = () => Math.floor(Date.now() / 1000);

        async function call(path, options = {}) {
            const response = await fetch(url(path), {
                cache: 'no-store', ...options,
                headers: {'X-Offline-Device': options.token ?? device.token, 'X-Requested-With': 'XMLHttpRequest', ...options.headers},
            });
            if (!response.ok || !(response.headers.get('Content-Type') ?? '').includes('json')) {
                throw new Error('status ' + response.status);
            }
            return response.json();
        }

        // Two tabs doing the same thing at once would only waste time; the second one skips it.
        function once(name, work) {
            return navigator.locks.request('cloudpos-offline-' + name, {ifAvailable: true}, (lock) => (lock === null ? undefined : work()));
        }

        // --- Prices -------------------------------------------------------------------------------------------------

        async function refresh() {
            const old = await store.get('list');
            const answer = await call('catalog?version=' + (old?.version ?? '') + '&listed_at=' + (old?.listed_at ?? 0));
            if (answer.off) {
                await store.stopSelling();
                return answer.off;
            }
            const {items, settings: rules, ...list} = answer;
            const receipt = (rules ?? old.settings).receipt;
            await keepReceipt(receipt).catch(() => {});
            await store.saveList({...list, settings: rules ?? old.settings, offset: answer.now - clock(), checked_at: answer.now}, items);
            await navigator.serviceWorker.register(settings.worker, {scope: settings.root});
            await keepFonts().catch(() => {});
            return null;
        }

        // --- The look of receipts -----------------------------------------------------------------------------------

        async function read(address, options = {}) {
            const response = await fetch(address, options);
            if (!response.ok) {
                throw new Error('status ' + response.status);
            }
            return response;
        }

        const asData = (blob) => new Promise((resolve, reject) => {
            const reader = new FileReader();
            reader.onload = () => resolve(reader.result);
            reader.onerror = () => reject(reader.error);
            reader.readAsDataURL(blob);
        });

        // The style sheets of this page and the logo are what the normal receipt is made with.
        async function keepReceipt(receipt) {
            const shop = new URL(settings.root, window.location.href).href;
            const sheets = Array.from(document.querySelectorAll('link[rel="stylesheet"]'), (link) => link.href)
                .filter((address) => address.startsWith(shop + 'resources/') || address.startsWith(shop + 'css/app_shell.css'));
            const key = JSON.stringify([settings.worker, receipt.logo, sheets]);
            if (sheets.length === 0 || (await store.get('receipt'))?.key === key) {
                return;
            }
            const imports = [];
            const css = (await Promise.all(sheets.map(async (address) => (await read(address)).text())))
                .map((sheet, index) => sheet.replace(/@import\s+url\(["']?([^"')]+)["']?\)[^;]*;/g, (all, address) => {
                    imports.push(new URL(address, sheets[index]).href);
                    return '';
                })).join('\n');
            const logo = receipt.logo === '' ? '' : await asData(await (await read(receipt.logo)).blob());
            await store.set('receipt', {key, css, logo, imports, fonts: ''});
        }

        // Themes take their font from another website. Until it answers, receipts have the font that comes next in line.
        async function keepFonts() {
            const kept = await store.get('receipt');
            if (!kept?.imports.length) {
                return;
            }
            const options = {credentials: 'omit', signal: AbortSignal.timeout(20000)};
            const fonts = await Promise.all(kept.imports.map(async (address) => {
                const css = await (await read(address, options)).text();
                const found = Array.from(new Set(Array.from(css.matchAll(/url\(["']?([^"')]+)["']?\)/g), (match) => match[1])));
                const data = new Map(await Promise.all(found.map(async (font) => [font, await asData(await (await read(new URL(font, address).href, options)).blob())])));
                return css.replace(/url\(["']?([^"')]+)["']?\)/g, (all, font) => 'url(' + data.get(font) + ')');
            }));
            await store.set('receipt', {...kept, imports: [], fonts: fonts.join('\n')});
        }

        // --- The open sale ------------------------------------------------------------------------------------------

        function openSale() {
            const element = document.getElementById('offline-cart');
            return element ? JSON.parse(element.textContent) : null;
        }

        let remembered = null;

        // A page that is being left can run this after the next page did. It must not bring back its older sale, so it
        // only writes what changed on it.
        function rememberSale() {
            try {
                const sale = openSale();
                const now = JSON.stringify(sale);
                if (now === remembered) {
                    return;
                }
                remembered = now;
                if (sale && sale.lines.length) {
                    window.localStorage.setItem(cartKey, now);
                } else {
                    window.localStorage.removeItem(cartKey);
                }
            } catch (error) {
                // Without storage the cashier rings the items up again.
            }
        }

        // --- Sending ------------------------------------------------------------------------------------------------

        let pill = null;

        function show(message, actions = [], tone = '#A34700') {
            pill?.remove();
            pill = null;
            if (message === '') {
                return;
            }
            pill = document.createElement('div');
            pill.id = 'offline-pill';
            pill.className = 'print_hide';
            pill.setAttribute('role', 'status');
            pill.style.cssText = 'position:fixed;left:50%;bottom:110px;transform:translateX(-50%);z-index:2000;display:flex;flex-wrap:wrap;gap:8px 12px;align-items:center;max-width:92vw;padding:10px 16px;border-radius:10px;color:#fff;font-size:14px;box-shadow:0 4px 16px rgba(0,0,0,.25);background:' + tone;
            const label = document.createElement('span');
            label.textContent = message;
            pill.append(label);
            actions.forEach(([name, action]) => {
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'btn btn-default btn-sm';
                button.textContent = name;
                button.addEventListener('click', action);
                pill.append(button);
            });
            document.body.append(pill);
        }

        // Covers the register while the sale it still shows is being sent, so nobody completes it a second time.
        function cover(on) {
            document.getElementById('offline-cover')?.remove();
            if (on) {
                const cover = document.createElement('div');
                cover.id = 'offline-cover';
                cover.textContent = settings.texts.sending;
                cover.style.cssText = 'position:fixed;inset:0;z-index:3000;display:flex;align-items:center;justify-content:center;background:rgba(30,43,56,.7);color:#fff;font-size:20px';
                document.body.append(cover);
            }
        }

        function showWaiting() {
            const refused = waiting.some((entry) => entry.refused);
            const count = settings.texts.waiting[waiting.length === 1 ? 'one' : 'other'].replace('#', String(waiting.length));
            show(waiting.length === 0 ? '' : (refused ? settings.texts.refused : count), refused ? [[settings.texts.saveCopy, () => window.saveOfflineCopy(waiting)]] : [], refused ? '#B42318' : undefined);
        }

        async function send() {
            const all = await store.sales();
            const open = openSale()?.uuid;
            let sent = 0;
            let toCheck = 0;
            let sentOpenSale = false;
            // Refused sales are tried again once on every page, because an update of the server may accept them.
            const batches = [];
            all.forEach((entry) => {
                const last = batches.at(-1);
                // The prices are signed for one computer, so sales from before it was set up again go separately.
                if (last && last.length < BATCH && last[0].device.token === entry.device.token) {
                    last.push(entry);
                } else {
                    batches.push([entry]);
                }
            });
            for (const batch of batches) {
                const {results} = await call('receive', {
                    token: batch[0].device.token,
                    method: 'POST',
                    headers: {'Content-Type': 'application/json', 'X-CSRF-TOKEN': settings.csrf},
                    body: JSON.stringify({sales: batch.map((entry) => entry.sale)}),
                });
                // Only an answer that names the sale counts; everything else stays here.
                const known = results.filter((result) => batch.some((entry) => entry.id === result.id));
                const received = known.filter((result) => result.status === 'saved' || result.status === 'held');
                await store.settle(received.map((result) => result.id), known.filter((result) => result.status === 'refused').map((result) => ({id: result.id, reason: result.reason})));
                sent += received.length;
                toCheck += received.filter((result) => result.status === 'held' || result.flags.length > 0).length;
                sentOpenSale ||= received.some((result) => result.id === open);
            }
            if (sentOpenSale) {
                window.localStorage.removeItem(cartKey);
                window.sessionStorage.setItem('offlineSent', JSON.stringify([sent, toCheck]));
                window.location.replace(settings.root + 'sales');
                return;
            }
            waiting = await store.sales();
            if (waiting.length) {
                showWaiting();
            } else if (sent) {
                showSent(sent, toCheck);
            }
        }

        function showSent(sent, toCheck) {
            const actions = toCheck && settings.list ? [[settings.texts.openList, () => window.location.assign(settings.list)]] : [];
            show((toCheck ? settings.texts.sentToCheck : settings.texts.sent).replace('{0}', sent).replace('{1}', toCheck), actions, '#0E7C66');
            const shown = pill;
            setTimeout(() => shown.remove(), toCheck ? 20000 : 6000);
        }

        async function sendWaiting() {
            waiting = await store.sales();
            if (waiting.length === 0) {
                return;
            }
            showWaiting();
            const open = openSale();
            cover(open !== null && waiting.some((entry) => entry.id === open.uuid));
            try {
                await once('send', send);
            } catch (error) {
                // Still no connection, or signed out. The sales stay here and the next try comes by itself.
            }
            cover(false);
        }

        // --- Signing out --------------------------------------------------------------------------------------------

        function guardSignOut(event) {
            if (!event.target.closest?.('#logout, a[href$="home/logout"]')) {
                return;
            }
            if (waiting.length && !window.confirm(settings.texts.logout)) {
                event.preventDefault();
                event.stopImmediatePropagation();
                return;
            }
            // Without a pass nobody can sell under this name after signing out.
            store.stopSelling().catch(() => {});
        }

        async function start() {
            try {
                if (window.localStorage.getItem(deviceKey) === null) {
                    return;
                }
                store = await window.openOfflineStore();
                device = await store.get('device');
            } catch (error) {
                return;
            }
            if (!device) {
                return;
            }
            document.addEventListener('click', guardSignOut, true);
            rememberSale();
            window.addEventListener('pagehide', rememberSale);
            // The modern register replaces its cart without loading a page.
            window.jQuery?.(document).on('ajaxComplete', () => setTimeout(rememberSale, 700));

            const done = JSON.parse(window.sessionStorage.getItem('offlineSent') ?? 'null');
            if (done) {
                window.sessionStorage.removeItem('offlineSent');
                showSent(...done);
            }
            const refreshing = () => once('refresh', refresh).catch(() => {});
            await sendWaiting();
            refreshing();
            setInterval(refreshing, REFRESH_EVERY);
            setInterval(() => waiting.length && sendWaiting(), RETRY_EVERY);
            window.addEventListener('online', sendWaiting);
        }

        return {
            start,
            isSupported: () => Boolean(window.isSecureContext && window.indexedDB && navigator.serviceWorker && navigator.locks && window.crypto?.randomUUID),
            device: async () => (await window.openOfflineStore()).get('device'),
            // Makes this browser the computer that was just registered. Returns why it cannot sell, or null.
            async adopt(newDevice) {
                store = await window.openOfflineStore();
                device = newDevice;
                await store.set('last_number', null);
                await store.set('device', device);
                window.localStorage.setItem(deviceKey, '1');
                const problem = await refresh();
                await navigator.serviceWorker.ready;
                return {problem, protected: await navigator.storage?.persist?.() ?? false};
            },
        };
    }

    window.startOfflineLink = startOfflineLink;
})(window, document);
