/*
 * The offline screen: rings up ordinary items for cash with the prices this computer received while online. Every
 * sale is stored here first and sent later by link.js, from a normal page.
 */
(function (window, document) {
    'use strict';

    const LIST_HOURS = 24;
    const MATCHES = 60;
    const PING_EVERY = 10000;
    const DOWN = [502, 503, 504, 520, 521, 522, 523, 524, 530];
    const root = document.baseURI;
    const element = (id) => document.getElementById(id);

    let store;
    let device;
    let list;
    let money;
    let items = [];
    let cart;
    let waiting = [];
    let busy = false;
    let connection = 'offline';

    const text = (key, value) => (list?.settings.texts[key] ?? '').replace('{0}', () => value ?? '');
    const clock = () => Math.floor(Date.now() / 1000);
    const sellUntil = () => Math.min(list.expires_at, list.listed_at + LIST_HOURS * 3600);

    function make(tag, className = '', content = '') {
        const node = document.createElement(tag);
        node.className = className;
        node.textContent = content;
        return node;
    }

    function button(label, className, action) {
        const node = make('button', className, label);
        node.type = 'button';
        node.addEventListener('click', action);
        return node;
    }

    function notice(message, danger = false) {
        element('notices').appendChild(make('div', danger ? 'is-danger' : '', message));
    }

    // Writes a time the way the shop does, in the shop's time zone. The format is PHP's.
    function writeTime(seconds) {
        const parts = {};
        new Intl.DateTimeFormat('en-GB', {
            timeZone: list.settings.timezone, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23',
        }).formatToParts(new Date(seconds * 1000)).forEach((part) => {
            parts[part.type] = part.value;
        });
        const month = (style) => new Intl.DateTimeFormat(list.settings.language, {timeZone: list.settings.timezone, month: style}).format(new Date(seconds * 1000));
        const hour = Number(parts.hour);
        const twelve = String(hour % 12 || 12);
        const values = {
            d: parts.day, j: String(Number(parts.day)), m: parts.month, n: String(Number(parts.month)), M: month('short'), F: month('long'),
            Y: parts.year, y: parts.year.slice(-2), H: parts.hour, G: String(hour), h: twelve.padStart(2, '0'), g: twelve,
            i: parts.minute, s: parts.second, A: hour < 12 ? 'AM' : 'PM', a: hour < 12 ? 'am' : 'pm',
        };
        return list.settings.date_format.replace(/[djmnMFYyHGhgisAa]/g, (letter) => values[letter]);
    }

    // --- Cart -----------------------------------------------------------------------------------------------------

    function newCart() {
        return {uuid: window.crypto.randomUUID(), lines: []};
    }

    function keepCart() {
        store.set('cart', cart.lines.length ? cart : null).catch(() => {});
        renderCart();
    }

    function addItem(item, quantity = '1', scanned = null) {
        if (item.blocked) {
            search.message(text('not_offline', item.name));
            return false;
        }
        // Packets with their own price stay apart; other pieces of the same item are counted together.
        const same = scanned || item.separate ? null : cart.lines.find((line) => line.item_id === item.id && line.barcode === undefined);
        if (same) {
            same.quantity = money.add(same.quantity, quantity);
        } else {
            const line = {
                item_id: item.id, name: item.name, quantity, price: item.price, discount: item.discount, discount_type: item.discount_type,
                taxes: item.taxes, listed_at: list.listed_at, signature: item.signature,
            };
            if (scanned) {
                const cap = item.discount_type === 1 && money.compare(item.discount, scanned.price) > 0;
                Object.assign(line, {barcode: scanned.barcode, listed_price: item.price, listed_discount: item.discount, price: scanned.price, discount: cap ? scanned.price : item.discount});
            }
            cart.lines.push(line);
        }
        keepCart();
        element('lines').scrollTop = element('lines').scrollHeight;
        return true;
    }

    function setQuantity(line, quantity) {
        if (quantity === null || money.compare(quantity, '0') <= 0) {
            renderCart();
            return;
        }
        line.quantity = quantity;
        keepCart();
    }

    function removeLine(line) {
        cart.lines = cart.lines.filter((other) => other !== line);
        keepCart();
    }

    function discountLabel(line) {
        if (money.compare(line.discount, '0') === 0) {
            return '';
        }
        return (Number(line.discount_type) === 1 ? money.currency(line.discount) : money.format(line.discount, 2) + '%') + ' ' + text('discount');
    }

    function renderCart() {
        const lines = element('lines');
        const position = lines.scrollTop;
        lines.replaceChildren(...cart.lines.map((line) => {
            const row = make('div', 'line');
            row.append(make('div', 'line-name', line.name), make('div', 'line-total', money.currency(money.lineTotal(line))));
            const tools = make('div', 'line-tools');
            const quantity = make('input');
            quantity.inputMode = 'decimal';
            quantity.value = money.quantity(line.quantity);
            quantity.setAttribute('aria-label', text('quantity') + ', ' + line.name);
            quantity.addEventListener('focus', () => quantity.select());
            quantity.addEventListener('change', () => setQuantity(line, money.read(quantity.value, list.settings.quantity_decimals)));
            tools.append(
                button('−', 'button', () => setQuantity(line, money.subtract(line.quantity, '1'))),
                quantity,
                button('+', 'button', () => setQuantity(line, money.add(line.quantity, '1'))),
                make('span', 'muted', ['× ' + money.currency(line.price), discountLabel(line)].filter(Boolean).join(', ')),
                button(text('remove'), 'link', () => removeLine(line)),
            );
            row.append(tools);
            return row;
        }));
        if (cart.lines.length === 0) {
            lines.append(make('p', 'line muted', text('empty_cart')));
        }
        lines.scrollTop = position;
        renderSums();
    }

    function sum(label, amount, className = '') {
        const row = make('div', 'sum ' + className);
        row.append(make('span', '', label), make('span', '', amount));
        return row;
    }

    function renderSums() {
        const totals = money.totals(cart.lines);
        const rows = [];
        if (totals.taxes.length) {
            rows.push(sum(text('subtotal'), money.currency(totals.subtotal)));
            totals.taxes.forEach((tax) => rows.push(sum(tax.label, money.currency(tax.amount))));
        }
        if (money.compare(totals.rounding, '0') !== 0) {
            rows.push(sum(text('rounding'), money.currency(totals.rounding)));
        }
        rows.push(sum(text('total'), money.currency(totals.payable), 'sum-total'));
        element('sums').replaceChildren(...rows);
        element('clear').hidden = cart.lines.length === 0;
        renderChange(totals.payable);
        renderBar();
    }

    function renderChange(payable = money.totals(cart.lines).payable) {
        const tendered = money.read(element('cash').value);
        const change = element('change');
        const enough = tendered !== null && money.compare(tendered, payable) >= 0;
        change.replaceChildren();
        if (cart.lines.length && tendered !== null) {
            const amount = enough ? money.subtract(tendered, payable) : money.subtract(payable, tendered);
            change.append(make('span', '', text(enough ? 'change' : 'missing')), make('span', '', money.currency(amount)));
        }
        element('complete').disabled = busy || !cart.lines.length || !enough;
    }

    // --- Finding items ----------------------------------------------------------------------------------------------

    const search = {
        // The barcode is tried first, then what a weighed-item label holds, then the name.
        exact(term) {
            const byNumber = (number) => items.filter((item) => item.number.toLowerCase() === number.toLowerCase());
            const byId = (number) => (/^[1-9]\d*$/.test(number) ? items.filter((item) => String(item.id) === number) : []);
            const found = byNumber(term);
            if (found.length) {
                return {found, quantity: '1', price: null};
            }
            const label = window.readOfflineBarcode(term, list.settings.barcodes);
            const labelled = byNumber(label.item);
            return {found: labelled.length ? labelled : byId(label.item), quantity: label.quantity, price: label.price};
        },

        byName(term) {
            const words = term.toLowerCase().split(/\s+/);
            return items.filter((item) => words.every((word) => item.name.toLowerCase().includes(word) || item.number.toLowerCase().includes(word)));
        },

        submit() {
            const term = element('search').value.trim();
            if (term === '') {
                return;
            }
            const {found, quantity, price} = search.exact(term);
            const matches = found.length ? found : search.byName(term);
            if (matches.length !== 1) {
                search.show(matches, term, found.length ? {quantity, price, barcode: term} : null);
                return;
            }
            search.pick(matches[0], found.length ? {quantity, price, barcode: term} : null);
        },

        pick(item, label = null) {
            if (label && money.compare(label.quantity, '0') === 0) {
                search.message(text('no_match', label.barcode));
                return;
            }
            const added = addItem(item, label?.quantity ?? '1', label && label.price !== null ? label : null);
            if (added) {
                search.message('');
            }
            element('search').value = '';
            search.focus();
        },

        show(matches, term, label = null) {
            const area = element('matches');
            area.replaceChildren(...matches.slice(0, MATCHES).map((item) => {
                const tile = button('', 'match', () => search.pick(item, label));
                tile.append(make('b', '', item.name), make('span', '', item.blocked ? '' : money.currency(label?.price ?? item.price)));
                tile.append(make('span', 'muted', item.blocked ? text('not_offline', '').trim() : [item.number, item.stock === null ? '' : text('in_stock', money.quantity(item.stock))].filter(Boolean).join(' · ')));
                tile.disabled = item.blocked;
                return tile;
            }));
            if (matches.length === 0 && term !== '') {
                search.message(text('no_match', term));
            } else if (matches.length > MATCHES) {
                area.append(make('p', 'message', text('more_items')));
            }
        },

        message(message) {
            if (message) {
                element('matches').replaceChildren(make('p', 'message', message));
            } else {
                search.show(items, '');
            }
        },

        focus() {
            if (!window.matchMedia('(pointer: coarse)').matches) {
                element('search').focus();
            }
        },
    };

    // --- Completing -------------------------------------------------------------------------------------------------

    async function complete() {
        const totals = money.totals(cart.lines);
        const tendered = money.read(element('cash').value);
        if (busy || !cart.lines.length || tendered === null || money.compare(tendered, totals.payable) < 0 || !maySell()) {
            return;
        }
        busy = true;
        element('complete').disabled = true;
        const change = money.subtract(tendered, totals.payable);
        const madeAt = clock();
        const entry = {
            id: cart.uuid,
            device: {code: device.code, token: device.token},
            sale: {
                v: 1, id: cart.uuid, number: '', made_at: madeAt, clock_offset: list.offset, pass: list.pass,
                lines: cart.lines.map(({name, ...line}) => line), tendered, change,
            },
            receipt: {
                time: madeAt + list.offset, cashier: list.cashier, totals, tendered, change,
                lines: cart.lines.map((line) => ({name: line.name, price: line.price, quantity: line.quantity, total: money.lineTotal(line), discount: discountLabel(line)})),
            },
        };
        const sold = cart.lines.map((line) => ({id: line.item_id, take: (stock) => money.subtract(stock, line.quantity)}));
        try {
            await store.saveSale(entry, device.code, sold);
        } catch (error) {
            busy = false;
            renderChange();
            notice(text('save_failed'), true);
            return;
        }
        busy = false;
        cart = newCart();
        element('cash').value = '';
        items = await sortedItems();
        await refreshWaiting();
        renderCart();
        search.message('');
        showReceipt(entry, list.settings.print);
    }

    function receiptRow(...cells) {
        const row = make('tr');
        cells.forEach((cell) => row.append(make('td', '', cell)));
        return row;
    }

    function showReceipt(entry, print = false) {
        const {receipt, sale} = entry;
        const shop = list.settings.receipt;
        const area = element('receipt');
        area.style.fontSize = shop.font_size + 'px';
        area.replaceChildren(
            make('div', 'receipt-center receipt-company', shop.company),
            make('div', 'receipt-center', [shop.address, shop.phone, text('receipt'), writeTime(receipt.time)].filter(Boolean).join('\n')),
            make('div', '', text('receipt_number') + ': ' + sale.number),
            make('div', '', text('cashier') + ': ' + receipt.cashier),
        );
        const table = make('table');
        const head = make('tr');
        ['item', 'price', 'quantity', 'total'].forEach((key) => head.append(make('th', '', text(key))));
        table.append(head);
        receipt.lines.forEach((line) => {
            table.append(receiptRow(line.name, money.currency(line.price), money.quantity(line.quantity), money.currency(line.total)));
            if (line.discount) {
                table.append(receiptRow(line.discount, '', '', ''));
            }
        });
        if (shop.show_taxes) {
            table.append(receiptRow(text('subtotal'), '', '', money.currency(receipt.totals.subtotal)));
            receipt.totals.taxes.forEach((tax) => table.append(receiptRow(tax.label, '', '', money.currency(tax.amount))));
        }
        if (money.compare(receipt.totals.rounding, '0') !== 0) {
            table.append(receiptRow(text('rounding'), '', '', money.currency(receipt.totals.rounding)));
        }
        const total = receiptRow(text('total'), '', '', money.currency(receipt.totals.payable));
        total.className = 'receipt-total';
        table.append(total, receiptRow(text('cash'), '', '', money.currency(receipt.tendered)), receiptRow(text('change'), '', '', money.currency(receipt.change)));
        area.append(table, make('div', 'receipt-center', shop.return_policy));
        element('waiting-dialog').close();
        element('receipt-dialog').showModal();
        element('new-sale').focus();
        if (print) {
            window.print();
        }
    }

    // --- Waiting sales and the connection ---------------------------------------------------------------------------

    async function refreshWaiting() {
        waiting = await store.sales();
        renderBar();
    }

    function showWaiting() {
        element('waiting-list').replaceChildren(...waiting.map((entry) => {
            const row = make('div', 'waiting-sale');
            row.append(
                make('span', '', entry.sale.number + ' · ' + writeTime(entry.receipt.time)),
                make('span', '', money.currency(entry.receipt.totals.payable)),
                button(text('receipt'), 'button', () => showReceipt(entry)),
            );
            return row;
        }));
        element('waiting-dialog').showModal();
    }

    function renderBar() {
        const online = connection !== 'offline';
        element('bar').classList.toggle('is-online', online);
        element('online').hidden = !online;
        if (list) {
            element('waiting').hidden = waiting.length === 0;
            element('waiting').textContent = text('waiting', String(waiting.length));
        }
        if (!online) {
            return;
        }
        const open = Boolean(cart?.lines.length);
        const signIn = connection === 'sign_in';
        element('online-text').textContent = text(open ? 'finish_first' : (signIn ? 'sign_in' : 'back_online')) || 'The connection is back.';
        element('online-link').textContent = text(signIn ? 'sign_in_button' : 'back_button') || 'Continue';
        element('online-link').href = root + (signIn ? 'login' : 'sales');
        element('online-link').hidden = open;
    }

    async function ping() {
        try {
            const answer = await fetch(root + 'offline_sales/ping', {cache: 'no-store', headers: {'X-Requested-With': 'XMLHttpRequest'}, signal: AbortSignal.timeout(8000)});
            await answer.text();
            connection = DOWN.includes(answer.status) ? 'offline' : (answer.status === 401 ? 'sign_in' : 'online');
        } catch (error) {
            connection = 'offline';
        }
        renderBar();
        if (list && !element('register').hidden) {
            maySell();
        }
    }

    // --- Opening ----------------------------------------------------------------------------------------------------

    function block(message) {
        element('blocked-text').textContent = message;
        element('blocked').hidden = false;
        element('register').hidden = true;
    }

    function maySell() {
        if (clock() + list.offset <= sellUntil()) {
            return true;
        }
        block(text('expired'));
        return false;
    }

    // Only one tab may sell. Right after a reload the old page may still hold the lock for a moment.
    function claimScreen() {
        const attempt = () => new Promise((resolve) => {
            navigator.locks.request('cloudpos-offline-screen', {ifAvailable: true}, (lock) => {
                resolve(lock !== null);
                return lock === null ? null : new Promise(() => {});
            });
        });
        const again = async (left) => {
            if (await attempt()) {
                return true;
            }
            if (left === 0) {
                return false;
            }
            await new Promise((resolve) => setTimeout(resolve, 250));
            return again(left - 1);
        };
        return again(6);
    }

    async function sortedItems() {
        return (await store.items()).sort((a, b) => a.name.localeCompare(b.name));
    }

    function remembered(key) {
        try {
            return window.localStorage.getItem(key);
        } catch (error) {
            return null;
        }
    }

    /*
     * Takes over the sale that was open when the connection dropped (link.js keeps a copy of it). It keeps its ID, so
     * the server recognises it later. A sale whose Complete was already pressed is never taken over: it may be saved.
     */
    async function carryOver() {
        const pending = remembered('pendingSale:' + root);
        const copy = JSON.parse(remembered('offlineCart:' + root) ?? 'null');
        if (pending !== null) {
            notice(text('maybe_saved'), true);
        }
        const used = (await store.get('used_ids')) ?? [];
        if (copy === null || copy.uuid === pending || cart.lines.length || used.includes(copy.uuid)) {
            return;
        }
        const missed = [];
        copy.lines.forEach((line) => {
            const item = items.find((other) => other.id === line.item_id);
            const plain = item && !item.blocked && copy.mode === 'sale' && money.compare(line.quantity, '0') > 0 && money.compare(line.bill_discount, '0') === 0
                && money.compare(line.price, item.price) === 0 && money.compare(line.discount, item.discount) === 0
                && (Number(line.discount_type) === item.discount_type || money.compare(item.discount, '0') === 0);
            if (plain) {
                addItem(item, line.quantity);
            } else {
                missed.push(line.name);
            }
        });
        if (cart.lines.length) {
            cart.uuid = copy.uuid;
            keepCart();
            notice(text('carried'));
        }
        if (missed.length) {
            notice(text('not_carried', missed.join(', ')));
        }
    }

    function listen() {
        element('search-form').addEventListener('submit', (event) => {
            event.preventDefault();
            search.submit();
        });
        element('search').addEventListener('input', () => {
            const term = element('search').value.trim();
            if (term.length < 2) {
                search.message('');
            } else {
                search.show(search.byName(term), term);
            }
        });
        element('clear').addEventListener('click', () => {
            if (window.confirm(text('clear_confirm'))) {
                cart = newCart();
                element('cash').value = '';
                keepCart();
                search.focus();
            }
        });
        element('cash').addEventListener('input', () => renderChange());
        element('exact').addEventListener('click', () => {
            element('cash').value = money.format(money.totals(cart.lines).payable);
            renderChange();
            element('complete').focus();
        });
        element('pay-form').addEventListener('submit', (event) => {
            event.preventDefault();
            complete();
        });
        element('print').addEventListener('click', () => window.print());
        element('new-sale').addEventListener('click', () => element('receipt-dialog').close());
        element('receipt-dialog').addEventListener('close', () => search.focus());
        element('waiting').addEventListener('click', showWaiting);
        element('waiting-close').addEventListener('click', () => element('waiting-dialog').close());
        element('save-copy').addEventListener('click', () => window.saveOfflineCopy(waiting));
    }

    async function start() {
        element('try-again').addEventListener('click', () => window.location.assign(root + 'sales'));
        setInterval(ping, PING_EVERY);
        window.addEventListener('online', ping);
        ping();

        try {
            store = await window.openOfflineStore();
            device = await store.get('device');
            list = await store.get('list');
        } catch (error) {
            return; // The page already says that there is no connection.
        }
        if (!device || !list) {
            block('There is no connection, and this computer is not ready to sell offline.');
            return;
        }
        document.documentElement.lang = list.settings.language;
        document.querySelectorAll('[data-text]').forEach((node) => {
            node.textContent = text(node.dataset.text);
        });
        element('search').placeholder = text('search');
        element('search').setAttribute('aria-label', text('search'));
        element('cashier').textContent = text('cashier') + ': ' + list.cashier;
        element('bar-prices').textContent = text('prices_from', writeTime(list.checked_at));
        money = window.createOfflineMoney(list.settings);
        listen();
        cart = newCart();
        await refreshWaiting();
        if (!maySell()) {
            return;
        }
        if (!await claimScreen()) {
            block(text('other_tab'));
            return;
        }
        items = await sortedItems();
        cart = (await store.get('cart')) ?? cart;
        element('blocked').hidden = true;
        element('register').hidden = false;
        renderCart();
        search.message('');
        await carryOver();
        search.focus();
    }

    start();
})(window, document);
