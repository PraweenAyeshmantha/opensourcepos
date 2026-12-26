/*
 * The offline screen: rings up everything the shop sells, for cash, with the prices this computer received while online. Every
 * sale is stored here first and sent later by link.js, from a normal page.
 */
(function (window, document) {
    'use strict';

    const LIST_HOURS = 24;
    const MATCHES = 60;
    const TINTS = [['#E7EEF5', '#2c3e50'], ['#E4F2EC', '#0E5C4C'], ['#FBEBDD', '#8A3B0B'], ['#F4EFDF', '#6B5412'], ['#EFE6E2', '#5A3424'], ['#EAE7F4', '#43337A']];
    const KITS = 5;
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
    let step = 'cart';
    let category = null;
    let lastSale = null;
    let asking = null;
    let connection = 'offline';
    let stillOffline;
    let files;
    let fontsReady;

    const text = (key, value) => (list?.settings.texts[key] ?? '').replace('{0}', () => value ?? '');
    const isTouch = () => window.matchMedia('(pointer: coarse)').matches;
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
        return element('notices').appendChild(make('div', danger ? 'is-danger' : '', message));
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

    // The normal register's tiles use the same colours and letters.
    function tint(item) {
        let hash = 0;
        for (let index = 0; index < item.name.length; index += 1) {
            hash = ((hash << 5) - hash + item.name.charCodeAt(index)) | 0;
        }
        return TINTS[item.parts ? KITS : Math.abs(hash) % KITS];
    }

    function letters(name) {
        const words = name.replace(/[^\p{L}\p{N}\s]/gu, ' ').trim().split(/\s+/).filter(Boolean);
        return (words.length > 1 ? words[0][0] + words[1][0] : (words[0] ?? '?').slice(0, 2)).toUpperCase();
    }

    // The sale is shown, then paid, then finished.
    function showStep(name) {
        step = name;
        ['cart', 'pay', 'done'].forEach((other) => {
            element('step-' + other).hidden = other !== name;
        });
        renderBar();
    }

    // --- Cart -----------------------------------------------------------------------------------------------------

    /*
     * A line is an item with its signed price, or a kit: then "parts" are the lines that are sold, each with the
     * quantity of one kit. "single" lines have their own serial number or amount and cannot be counted together.
     */
    function newCart() {
        return {uuid: window.crypto.randomUUID(), lines: []};
    }

    function soldLines(line) {
        return line.parts ? line.parts.map((part) => ({...part, quantity: money.multiply(part.quantity, line.quantity)})) : [line];
    }

    const allSold = () => money.merge(cart.lines.flatMap(soldLines));
    const lineTotal = (line) => soldLines(line).reduce((total, sold) => money.add(total, money.lineTotal(sold)), '0');

    function keepCart() {
        const kept = store.set('cart', cart.lines.length ? cart : null).catch(() => {});
        renderCart();
        return kept;
    }

    function lineOf(item, quantity, extra = {}) {
        return {
            item_id: item.id, name: item.name, quantity, price: item.price, discount: item.discount, discount_type: item.discount_type,
            taxes: item.taxes, listed_at: list.listed_at, signature: item.signature, ...(item.hidden ? {hidden: true} : {}),
            description: item.description, attributes: item.attributes, stocked: item.stocked, separate: item.separate, ...extra,
        };
    }

    // A price that is not the listed one. The listed one goes along, because that is what the server signed.
    function otherPrice(item, price) {
        const cap = item.discount_type === 1 && money.compare(item.discount, price) > 0;
        return {listed_price: item.price, listed_discount: item.discount, price, discount: cap ? price : item.discount};
    }

    function addLine(line) {
        if (step !== 'cart') {
            showStep('cart');
        }
        cart.lines.push(line);
        keepCart();
        element('lines').scrollTop = element('lines').scrollHeight;
    }

    function addItem(item, quantity = '1', scanned = null) {
        if (item.blocked) {
            search.message(text('not_offline', item.name));
            return false;
        }
        if (item.ask) {
            ask(item.ask, item, quantity, scanned);
            return true;
        }
        // Packets with their own price stay apart; other pieces of the same item are counted together.
        const same = scanned || item.separate ? null : cart.lines.find((line) => (item.parts ? line.kit === item.id : line.item_id === item.id && line.barcode === undefined && !line.single));
        if (same) {
            same.quantity = money.add(same.quantity, quantity);
            showStep('cart');
            keepCart();
        } else if (item.parts) {
            addLine({kit: item.id, name: item.name, quantity, parts: item.parts.map((part) => lineOf(part, part.quantity, {own: part.own}))});
        } else {
            addLine(lineOf(item, quantity, scanned ? {barcode: scanned.barcode, ...otherPrice(item, scanned.price)} : {}));
        }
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
        search.focus();
    }

    function discountLabel(line) {
        if (line.parts || money.compare(line.discount, '0') === 0) {
            return '';
        }
        return (Number(line.discount_type) === 1 ? money.currency(line.discount) : money.format(line.discount, 2) + '%') + ' ' + text('discount');
    }

    function lineNote(line) {
        if (line.parts) {
            // The item that only stands for the kit is not part of what is inside.
            return line.parts.filter((part) => !part.own).map((part) => (money.compare(part.quantity, '1') === 0 ? '' : money.quantity(part.quantity) + ' × ') + part.name).join(', ');
        }
        const note = line.serial === undefined ? '' : (line.serial === '' ? text('no_serial') : text('serial') + ' ' + line.serial);
        const kind = line.one_off ? text('one_off') : (line.amount ? text('typed') : text('each', money.currency(line.price)));
        return [note || kind, discountLabel(line)].filter(Boolean).join(', ');
    }

    function renderCart() {
        const lines = element('lines');
        const position = lines.scrollTop;
        lines.replaceChildren(...cart.lines.map((line) => {
            const row = make('div', 'line');
            const about = make('div', 'line-about');
            about.append(make('div', 'line-name', line.name), make('div', 'muted', lineNote(line)));
            row.append(about);
            if (line.single) {
                row.append(button(text('remove'), 'button line-remove', () => removeLine(line)));
            } else {
                const quantity = make('input');
                quantity.inputMode = 'decimal';
                quantity.value = money.quantity(line.quantity);
                quantity.setAttribute('aria-label', text('quantity') + ', ' + line.name);
                quantity.addEventListener('focus', () => quantity.select());
                quantity.addEventListener('change', () => setQuantity(line, money.read(quantity.value, line.parts ? 0 : list.settings.quantity_decimals)));
                // One less than the last piece takes the line away.
                const less = button('−', '', () => (money.compare(line.quantity, '1') <= 0 ? removeLine(line) : setQuantity(line, money.subtract(line.quantity, '1'))));
                const more = button('+', '', () => setQuantity(line, money.add(line.quantity, '1')));
                less.setAttribute('aria-label', text('less') + ', ' + line.name);
                more.setAttribute('aria-label', text('more') + ', ' + line.name);
                const counter = make('div', 'counter');
                counter.append(less, quantity, more);
                row.append(counter);
            }
            row.append(make('div', 'line-total', money.currency(lineTotal(line))));
            return row;
        }));
        if (cart.lines.length === 0) {
            lines.append(make('p', 'empty', text('empty_cart')));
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
        const totals = money.totals(allSold());
        const rows = [];
        if (totals.taxes.length) {
            rows.push(sum(text('subtotal'), money.currency(totals.subtotal)));
            totals.taxes.forEach((tax) => rows.push(sum(tax.label, money.currency(tax.amount))));
        }
        if (money.compare(totals.rounding, '0') !== 0) {
            rows.push(sum(text('rounding'), money.currency(totals.rounding)));
        }
        rows.push(sum(text('total'), money.currency(totals.payable), 'sum-total'));
        const refund = money.compare(totals.payable, '0') < 0;
        element('sums').replaceChildren(...rows);
        element('clear').hidden = cart.lines.length === 0;
        element('take-cash').disabled = !cart.lines.length || refund;
        element('cart-note').textContent = text(refund ? 'below_zero' : 'cash_only');
        element('to-pay').textContent = money.currency(totals.payable);
        renderChange(totals.payable);
        renderBar();
    }

    // --- Paying -----------------------------------------------------------------------------------------------------

    function setCash(amount) {
        element('cash').value = amount;
        renderChange();
    }

    // The exact amount, and the next round amounts a customer is likely to hand over.
    function renderQuick(payable) {
        const amount = Number(payable);
        const size = 10 ** Math.max(0, Math.floor(Math.log10(Math.max(amount, 1))));
        const round = [size / 2, size, size * 5, size * 10, size * 50].filter((unit) => unit >= 1)
            .map((unit) => (Math.floor(amount / unit) + 1) * unit);
        const choices = [[text('exact'), payable], ...Array.from(new Set(round)).sort((a, b) => a - b).slice(0, 3).map((value) => [money.format(String(value), 0), String(value)])];
        element('quick').replaceChildren(...choices.map(([label, value]) => button(label, 'button', () => {
            setCash(money.format(value));
            element('cash').setSelectionRange(0, element('cash').value.length); // So that the next key replaces it.
            element('complete').focus();
        })));
    }

    function renderKeys() {
        const decimal = list.settings.number.decimal;
        element('keys').replaceChildren(...['1', '2', '3', '4', '5', '6', '7', '8', '9', decimal, '0', '⌫'].map((key) => {
            const cash = element('cash');
            const node = button(key, 'button', () => {
                // The first key replaces an amount that is still selected.
                const chosen = cash.selectionEnd > cash.selectionStart && cash.selectionEnd === cash.value.length && cash.selectionStart === 0;
                const value = chosen ? '' : cash.value;
                setCash(key === '⌫' ? value.slice(0, -1) : value + key);
                cash.setSelectionRange(cash.value.length, cash.value.length);
            });
            if (key === '⌫') {
                node.setAttribute('aria-label', text('delete_digit'));
            }
            node.disabled = key === decimal && list.settings.currency_decimals === 0;
            return node;
        }));
    }

    function pay() {
        if (element('take-cash').disabled || !maySell()) {
            return;
        }
        element('cash').value = '';
        renderQuick(money.totals(allSold()).payable);
        renderChange();
        showStep('pay');
        element(isTouch() ? 'complete' : 'cash').focus();
    }

    function renderChange(payable = money.totals(allSold()).payable) {
        const tendered = money.read(element('cash').value);
        const change = element('change');
        const enough = tendered !== null && money.compare(tendered, payable) >= 0;
        const amount = enough ? money.subtract(tendered, payable) : money.subtract(payable, tendered ?? '0');
        change.classList.toggle('is-enough', enough);
        change.replaceChildren(make('span', '', text(enough ? 'change' : 'missing')), make('strong', '', money.currency(amount)));
        element('complete').disabled = busy || !cart.lines.length || !enough;
    }

    // --- Asking for what an item needs ------------------------------------------------------------------------------

    function ask(kind, item = null, quantity = '1', scanned = null) {
        const needsText = kind !== 'amount';
        asking = {kind, item, quantity, scanned};
        element('ask-title').textContent = item?.name ?? text('one_off');
        element('ask-help').textContent = text(kind + '_help');
        element('ask-text-field').hidden = !needsText;
        element('ask-text-label').textContent = text(kind === 'serial' ? 'serial' : 'name');
        element('ask-text').maxLength = kind === 'serial' ? 30 : 255;
        element('ask-text').value = '';
        element('ask-amount-field').hidden = kind === 'serial';
        element('ask-amount-label').textContent = text(kind === 'amount' ? 'amount' : 'price');
        element('ask-amount').value = '';
        askProblem('');
        element('ask-dialog').showModal();
        element(needsText ? 'ask-text' : 'ask-amount').focus();
    }

    function askProblem(message) {
        element('ask-problem').textContent = message;
        const noNumber = asking.kind === 'serial' && element('ask-text').value.trim() === '';
        element('ask-add').textContent = text(noNumber ? 'add_without' : 'add');
    }

    function answer() {
        const {kind, item, quantity, scanned} = asking;
        const typed = element('ask-text').value.trim();
        const amount = money.read(element('ask-amount').value);
        if (kind === 'one_off' && typed === '') {
            askProblem(text('name_needed'));
            element('ask-text').focus();
            return;
        }
        if (kind !== 'serial' && (amount === null || money.compare(amount, '0') <= 0)) {
            askProblem(text('amount_needed'));
            element('ask-amount').focus();
            return;
        }
        element('ask-dialog').close();
        if (kind === 'serial') {
            addLine(lineOf(item, quantity, {single: true, serial: typed, ...(scanned ? {barcode: scanned.barcode, ...otherPrice(item, scanned.price)} : {})}));
        } else if (kind === 'one_off') {
            addLine({item_id: 0, one_off: true, single: true, name: typed, quantity: '1', price: amount, discount: '0', discount_type: 0, taxes: list.settings.one_off_taxes, listed_at: list.listed_at, signature: ''});
        } else {
            // Like the normal register, the amount decides the quantity. When that does not come out even, one piece is
            // sold for the amount, so the customer always pays what was typed.
            const pieces = money.compare(item.price, '0') > 0 ? money.pieces(amount, item.price) : '0';
            const even = money.compare(pieces, '0') > 0 && money.compare(money.multiply(pieces, item.price), amount) === 0;
            addLine(even ? lineOf(item, pieces, {single: true, amount: true}) : lineOf(item, '1', {single: true, amount: true, typed: true, ...otherPrice(item, amount)}));
        }
        search.message('');
    }

    // --- Finding items ----------------------------------------------------------------------------------------------

    const search = {
        // The barcode is tried first, then what a weighed-item label holds, then the name.
        exact(term) {
            const kits = items.filter((item) => item.parts && (item.number.toLowerCase() === term.toLowerCase() || item.id === term.toUpperCase()));
            if (kits.length) {
                return {found: kits, quantity: '1', price: null};
            }
            const byNumber = (number) => items.filter((item) => !item.parts && item.number.toLowerCase() === number.toLowerCase());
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
            return items.filter((item) => item.listed !== false && words.every((word) => item.name.toLowerCase().includes(word) || item.number.toLowerCase().includes(word)));
        },

        submit() {
            const term = element('search').value.trim();
            if (term === '') {
                if (step === 'done') {
                    nextSale();
                }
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
            // Empty first: a question may open, and the scanner must not type behind it.
            element('search').value = '';
            const added = addItem(item, label?.quantity ?? '1', label && label.price !== null ? label : null);
            if (added) {
                search.message('');
            }
            if (!element('ask-dialog').open) {
                search.focus();
            }
        },

        show(matches, term, label = null) {
            const area = element('matches');
            area.replaceChildren(...matches.slice(0, MATCHES).map((item) => {
                const tile = button('', 'match', () => search.pick(item, label));
                const [background, colour] = tint(item);
                const art = make('span', 'match-art', letters(item.name));
                art.style.background = background;
                art.style.color = colour;
                const foot = make('span', 'match-foot');
                foot.append(make('b', '', search.price(item, label)), make('span', 'match-info' + (search.isLow(item) ? ' is-low' : ''), search.about(item)));
                tile.append(art, make('span', 'match-name', item.name), foot);
                return tile;
            }));
            if (matches.length === 0 && term !== '') {
                search.message(text('no_match', term));
            } else if (matches.length > MATCHES) {
                area.append(make('p', 'message', text('more_items')));
            }
        },

        price(item, label) {
            if (item.ask === 'amount') {
                return text('any_price');
            }
            const lines = item.parts?.map((part) => ({...part}));
            return money.currency(label?.price ?? (lines ? lines.reduce((total, line) => money.add(total, money.lineTotal(line)), '0') : item.price));
        },

        isLow: (item) => (item.stock ?? null) !== null && item.reorder !== undefined && money.compare(item.stock, item.reorder) <= 0,

        about(item) {
            if (item.ask) {
                return text(item.ask === 'serial' ? 'serial' : 'type_price');
            }
            return item.parts ? text('kit') : (item.stock === null ? '' : text('in_stock', money.quantity(item.stock)));
        },

        // What the chosen category holds, pinned items first.
        browse() {
            const pins = list.settings.pinned ?? [];
            const place = (item) => (pins.includes(String(item.id)) ? 0 : 1);
            const shown = items.filter((item) => item.listed !== false && (category === null || (category === KITS ? item.parts : item.category === category)));
            return shown.sort((a, b) => place(a) - place(b));
        },

        categories() {
            const names = Array.from(new Set(items.filter((item) => item.listed !== false && item.category).map((item) => item.category))).sort((a, b) => a.localeCompare(b));
            const choices = [[null, text('all_items')], ...(items.some((item) => item.parts) ? [[KITS, text('kits')]] : []), ...names.map((name) => [name, name])];
            element('categories').replaceChildren(...choices.map(([value, label]) => {
                const chip = button(label, 'chip', () => {
                    category = value;
                    element('search').value = '';
                    search.categories();
                    search.message('');
                });
                chip.setAttribute('aria-pressed', String(value === category));
                return chip;
            }));
        },

        message(message) {
            if (message) {
                element('matches').replaceChildren(make('p', 'message', message));
            } else {
                search.show(search.browse(), '');
            }
        },

        focus() {
            if (!isTouch()) {
                element('search').focus();
            }
        },
    };

    // --- Completing -------------------------------------------------------------------------------------------------

    async function complete() {
        const lines = allSold();
        const totals = money.totals(lines);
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
                lines: lines.map(({name, single, amount, own, description, attributes, stocked, separate, ...line}) => (line.one_off ? {...line, name} : line)), tendered, change,
            },
            receipt: {
                time: madeAt + list.offset, cashier: list.receipt_name ?? list.cashier, totals, tendered, change,
                lines: lines.map(({name, attributes, description, serial, price, quantity, discount, discount_type, taxes, hidden, stocked}) => (
                    {name, attributes, description, serial, price, quantity, discount, discount_type, taxes, hidden, stocked}
                )),
            },
        };
        // Once for each item, because an item can be on several lines.
        const taken = new Map();
        lines.filter((line) => !line.one_off).forEach((line) => taken.set(line.item_id, money.add(taken.get(line.item_id) ?? '0', line.quantity)));
        const sold = Array.from(taken, ([id, quantity]) => ({id, take: (stock) => money.subtract(stock, quantity)}));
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
        document.querySelectorAll('#notices div:not(.is-danger)').forEach((node) => node.remove()); // They were about this sale.
        items = await sortedItems();
        await refreshWaiting();
        renderCart();
        search.message('');
        showDone(entry);
    }

    function showDone(entry) {
        lastSale = entry;
        element('done-change').textContent = money.currency(entry.receipt.change);
        showPaper(element('done-receipt'), entry);
        showStep('done');
        if (isTouch()) {
            element('new-sale').focus();
        } else {
            // The next customer's first item can be scanned right away; Enter alone starts an empty sale.
            search.focus();
        }
        if (list.settings.print) {
            print(entry);
        }
    }

    function nextSale() {
        showStep('cart');
        search.focus();
    }

    // The same page as the normal receipt, with the style sheets, fonts and logo that link.js kept.
    function receiptPage(entry) {
        const {receipt, sale} = entry;
        // A sale from before version 1.23.0 only kept its totals for each line.
        const lines = receipt.lines.map((line) => (line.taxes ? line : {...line, discount: '0', taxes: []}));
        const html = window.writeOfflineReceipt(list.settings.receipt, money, {...receipt, lines, number: sale.number, time: writeTime(receipt.time)}, files.logo);
        return '<div class="wrapper"><div class="navbar"></div><div class="container"><div class="row">' + html + '</div></div></div>';
    }

    function showPaper(area, entry) {
        const frame = make('iframe');
        frame.title = text('receipt');
        frame.setAttribute('sandbox', '');
        frame.srcdoc = '<!doctype html><style>' + files.css + '</style><style>' + files.fonts + '</style>'
            + '<style>html, body {height: auto; background: #fff; color: #000;} .container {width: auto;} .navbar {display: none;}</style>' + receiptPage(entry);
        area.replaceChildren(frame);
    }

    async function print(entry) {
        const paper = element('paper');
        paper.innerHTML = receiptPage(entry); // receipt.js escapes everything in it.
        const title = document.title;
        document.title = list.settings.receipt.title;
        await Promise.all([fontsReady, ...Array.from(paper.querySelectorAll('img'), (image) => image.decode().catch(() => {}))]);
        window.print();
        document.title = title;
    }

    async function prepareReceipts() {
        files = {css: '', fonts: '', logo: '', ...await store.get('receipt')};
        element('receipt-style').textContent = files.css;
        element('receipt-fonts').textContent = files.fonts;
        // Nothing on the screen uses these fonts, so the browser would only start loading them while printing.
        fontsReady = Promise.all(Array.from(document.fonts, (font) => font.load().catch(() => {})));
    }

    function showReceipt(entry) {
        lastSale = entry;
        showPaper(element('old-receipt'), entry);
        element('waiting-dialog').close();
        element('receipt-dialog').showModal();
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
        element('offline').hidden = online;
        element('online').hidden = !online;
        if (list) {
            element('waiting').hidden = waiting.length === 0;
            element('waiting').textContent = text('waiting', String(waiting.length));
        }
        const signIn = connection === 'sign_in';
        element('go-back').classList.toggle('button-main', online);
        element('go-back').textContent = signIn ? (text('sign_in_button') || 'Sign in') : (text('back_button') || 'Go back to the register');
        if (!online) {
            return;
        }
        stillOffline?.remove();
        const open = Boolean(cart?.lines.length) || busy;
        element('online-hint').hidden = !open && !signIn;
        element('online-text').textContent = text('back_online') || 'The connection is back.';
        element('online-hint').textContent = text(open ? 'finish_first' : 'sign_in');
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

    // Always possible, so nobody is stuck here. The connection is checked first, because the last check may be old.
    async function goBack() {
        element('go-back').disabled = true;
        await ping();
        element('go-back').disabled = false;
        if (connection === 'offline') {
            stillOffline?.remove();
            stillOffline = notice(text('still_offline') || 'There is still no connection. Try again in a moment.');
            return;
        }
        if (busy) {
            return; // The sale is being stored.
        }
        if (cart?.lines.length) {
            if (!window.confirm(text('leave_confirm') || 'This sale is not finished. Remove its items and go back to the register?')) {
                return;
            }
            cart = newCart();
            await keepCart();
        }
        window.location.assign(root + (connection === 'sign_in' ? 'login' : 'sales'));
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
        const sources = items.filter((item) => !item.blocked).flatMap((item) => item.parts ?? [{listed: true, ...item}]);
        const isSame = (item, line) => money.compare(line.price, item.price) === 0 && money.compare(line.discount, item.discount) === 0
            && (Number(line.discount_type) === item.discount_type || money.compare(item.discount, '0') === 0);
        copy.lines.forEach((line) => {
            // A part of a kit has its own price, so it is looked for among the parts as well.
            const item = sources.find((other) => other.id === line.item_id && isSame(other, line));
            const plain = item && copy.mode === 'sale' && money.compare(line.quantity, '0') > 0 && money.compare(line.bill_discount, '0') === 0;
            if (plain && item.ask) {
                addLine(lineOf(item, line.quantity, {single: true, ...(item.ask === 'serial' ? {serial: (line.serial ?? '').slice(0, 30)} : {amount: true})}));
            } else if (plain && item.listed === undefined) {
                addLine(lineOf(item, line.quantity));
            } else if (plain) {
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
            if (category !== null && term !== '') {
                category = null;
                search.categories();
            }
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
        element('take-cash').addEventListener('click', pay);
        element('back').addEventListener('click', nextSale);
        element('cash').addEventListener('input', () => renderChange());
        element('step-pay').addEventListener('submit', (event) => {
            event.preventDefault();
            complete();
        });
        element('one-off').addEventListener('click', () => ask('one_off'));
        element('ask-form').addEventListener('submit', (event) => {
            event.preventDefault();
            answer();
        });
        element('ask-text').addEventListener('input', () => askProblem(''));
        element('ask-amount').addEventListener('input', () => askProblem(''));
        element('ask-cancel').addEventListener('click', () => element('ask-dialog').close());
        element('ask-dialog').addEventListener('close', () => search.focus());
        element('new-sale').addEventListener('click', nextSale);
        element('print').addEventListener('click', () => print(lastSale));
        element('print-old').addEventListener('click', () => print(lastSale));
        element('receipt-close').addEventListener('click', () => element('receipt-dialog').close());
        element('waiting').addEventListener('click', showWaiting);
        element('waiting-close').addEventListener('click', () => element('waiting-dialog').close());
        element('save-copy').addEventListener('click', () => window.saveOfflineCopy(waiting));
    }

    async function start() {
        element('try-again').addEventListener('click', () => window.location.assign(root + 'sales'));
        setInterval(ping, PING_EVERY);
        window.addEventListener('online', ping);
        document.addEventListener('visibilitychange', () => document.hidden || ping()); // Browsers slow down hidden tabs.
        element('go-back').addEventListener('click', goBack);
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
        element('cashier').textContent = list.cashier;
        element('shop').textContent = list.settings.receipt.company;
        element('bar-prices').textContent = text('prices_from', writeTime(list.checked_at)) + '. ' + text('sell_until', writeTime(sellUntil()));
        element('one-off').hidden = !list.one_off;
        if (isTouch()) {
            element('cash').inputMode = 'none'; // The screen has its own keys.
        }
        money = window.createOfflineMoney(list.settings);
        await prepareReceipts();
        listen();
        renderKeys();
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
        search.categories();
        search.message('');
        await carryOver();
        search.focus();
    }

    start();
})(window, document);
