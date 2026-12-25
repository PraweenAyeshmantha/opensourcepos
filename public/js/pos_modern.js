(($) => {
    'use strict';

    const SCREEN_KEY = 'osposModernScreen';
    const SELECT_ON_FOCUS = '.pm-modal input.form-control';
    const PIN_ICON = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 3h6l-1 7 4 4H6l4-4z"></path><path d="M12 14v7"></path></svg>';
    const TINTS = [
        ['#E7EEF5', '#2c3e50'],
        ['#E4F2EC', '#0E5C4C'],
        ['#FBEBDD', '#8A3B0B'],
        ['#F4EFDF', '#6B5412'],
        ['#EFE6E2', '#5A3424'],
        ['#EAE7F4', '#43337A'],
    ];

    const state = {
        screen: sessionStorage.getItem(SCREEN_KEY) === 'checkout' ? 'checkout' : 'cart',
        busy: false,
        method: null,
        amountFresh: true,
        completeAfterPayment: false,
        selectedLine: null,
        lastLine: null,
        suggestion: null,
        searchText: '',
        lookupPending: false,
        selectedItemId: null,
        editorTerm: '',
        pendingMultiplier: 1,
        heldMultiplier: 1,
        queue: [],
        catalog: {category: '', kits: false, term: '', items: [], more: false, categories: [], hasKits: false, loaded: false, error: false, location: null, scroll: 0, request: 0},
    };

    let root = null;
    let cfg = null;
    let catalogTimer = null;
    let commentTimer = null;
    let commentRequest = $.Deferred().resolve().promise();

    const url = (path) => cfg.siteUrl + path;
    const text = (key, ...values) => values.reduce((result, value, index) => result.replace(`{${index}}`, value), cfg.lang[key] ?? '');
    const isTouch = () => cfg.layout === 'touch';
    const coarsePointer = () => matchMedia('(pointer: coarse)').matches;
    const isEditable = (element) => Boolean(element && element.closest && element.closest('input, textarea, select, [contenteditable="true"]'));
    const notify = (message, type) => $.notify({message: message}, {type: type});

    function parseNumber(value) {
        let normalized = String(value ?? '').replace(/[\s  ]/g, '');
        if (cfg.groupSeparator && cfg.groupSeparator.trim() !== '') {
            normalized = normalized.split(cfg.groupSeparator).join('');
        }
        if (cfg.decimalSeparator !== '.') {
            normalized = normalized.replace(cfg.decimalSeparator, '.');
        }
        const number = parseFloat(normalized);
        return Number.isFinite(number) ? number : 0;
    }

    function formatNumber(value, decimals, grouped) {
        const [integer, fraction] = Math.abs(value).toFixed(decimals).split('.');
        const groupedInteger = grouped && cfg.groupSeparator ? integer.replace(/\B(?=(\d{3})+(?!\d))/g, cfg.groupSeparator) : integer;
        return (value < 0 ? '-' : '') + groupedInteger + (fraction ? cfg.decimalSeparator + fraction : '');
    }

    const formatAmount = (value) => formatNumber(value, cfg.currencyDecimals, false);
    const formatMoney = (value) => (value < 0 ? '-' : '') + cfg.currencyPrefix + formatNumber(Math.abs(value), cfg.currencyDecimals, true) + cfg.currencySuffix;
    const formatQuantity = (value) => String(Math.round(value * 1000) / 1000).replace('.', cfg.decimalSeparator);

    function lineData(row) {
        return JSON.parse(row.getAttribute('data-item'));
    }

    function cartSnapshot() {
        const snapshot = {};
        root.querySelectorAll('.pm-line').forEach((row) => {
            snapshot[row.dataset.line] = parseNumber(lineData(row).quantity);
        });
        return snapshot;
    }

    function rememberScroll() {
        const grid = root && root.querySelector('.pm-grid');
        if (grid) {
            state.catalog.scroll = grid.scrollTop;
        }
    }

    function destroyWidgets() {
        ['#item', '#customer', '#amount_tendered'].forEach((selector) => {
            const input = $(selector);
            if (input.length && input.autocomplete('instance')) {
                input.autocomplete('destroy');
            }
        });
    }

    function replace(response) {
        const deferred = $.Deferred();
        if (!response || typeof response.register !== 'string' || !response.register.includes('id="sales-register"')) {
            return deferred.reject().promise();
        }
        const swap = () => {
            rememberScroll();
            destroyWidgets();
            $('body > .pm-modal').remove();
            // Keep a scan that is being typed while the register is redrawn.
            const typed = $('#item').val() || '';
            const typing = document.activeElement && document.activeElement.id === 'item';
            $('#sales-register').replaceWith(response.register);
            mount(document.getElementById('sales-register'));
            const input = document.getElementById('item');
            if (input && typed !== '') {
                input.value = typed;
            }
            if (input && typing && document.activeElement !== input) {
                input.focus({preventScroll: true});
                input.setSelectionRange(input.value.length, input.value.length);
            }
            deferred.resolve();
        };
        const open = $('.pm-modal.in');
        if (open.length) {
            open.one('hidden.bs.modal', swap).modal('hide');
        } else {
            swap();
        }
        return deferred.promise();
    }

    function reconcile() {
        return $.ajax({url: url('sales'), data: {register_fragment: '1'}, dataType: 'json', timeout: 20000})
            .then(replace)
            .catch(() => window.location.assign(url('sales')));
    }

    let requestChain = $.Deferred().resolve().promise();

    function send(path, data = {}, method = 'POST') {
        const run = () => sendNow(path, data, method);
        const result = requestChain.then(run, run);
        requestChain = result.then(() => null, () => null);
        return result;
    }

    function sendNow(path, data, method) {
        state.busy = true;
        root.classList.add('is-busy');
        const payload = typeof data === 'function' ? data() : data;
        if (payload === null) {
            state.busy = false;
            root.classList.remove('is-busy');
            return $.Deferred().reject().promise();
        }
        return $.ajax({url: url(path), type: method, data: {...payload, register_fragment: '1'}, dataType: 'json', timeout: 20000})
            .then((response) => {
                state.busy = false;
                if (Array.isArray(response.matches) || response.unknown_mobile) {
                    root.classList.remove('is-busy');
                    return response;
                }
                return replace(response).then(() => response, () => {
                    reconcile();
                    return $.Deferred().reject().promise();
                });
            }, () => {
                state.busy = false;
                reconcile();
                return $.Deferred().reject().promise();
            });
    }

    function submitDocument(path) {
        const form = document.getElementById('pm-buttons-form');
        commentRequest.always(() => {
            sessionStorage.setItem(SCREEN_KEY, 'cart');
            form.action = url(path);
            // form.submit() raises no submit event, so the sale check is told here.
            window.saleCheck?.submitting(form);
            form.submit();
        });
    }

    function setScreen(screen, focus = true) {
        state.screen = cfg.cartCount === 0 ? 'cart' : screen;
        sessionStorage.setItem(SCREEN_KEY, state.screen);
        root.setAttribute('data-screen', state.screen);
        document.documentElement.classList.toggle('pm-screen-checkout', state.screen === 'checkout');
        if (!focus) {
            return;
        }
        if (state.screen === 'checkout') {
            const amount = document.getElementById('amount_tendered');
            if (amount && !amount.disabled && !coarsePointer()) {
                amount.focus();
                amount.select();
            }
        } else {
            focusSearch();
        }
    }

    function showFlash() {
        root.querySelectorAll('.pm-flash [data-type]').forEach((message) => {
            const value = message.textContent.trim();
            if (value !== '') {
                notify(value, message.dataset.type);
            }
        });
    }

    function markLines() {
        const rows = Array.from(root.querySelectorAll('.pm-line'));
        rows.forEach((row) => {
            row.classList.toggle('is-selected', row.dataset.line === state.selectedLine);
            row.classList.toggle('is-new', row.dataset.line === state.lastLine);
        });
        const latest = rows.find((row) => row.dataset.line === state.lastLine);
        if (latest && cfg.layout === 'scanner') {
            const sub = latest.querySelector('.pm-line-sub');
            if (sub && sub.dataset.base === undefined) {
                sub.dataset.base = sub.textContent.trim();
                sub.textContent = [sub.dataset.base, text('justScanned')].filter(Boolean).join(' · ');
            }
        }
        const target = rows.find((row) => row.dataset.line === state.selectedLine) || latest || rows[rows.length - 1];
        if (target) {
            target.scrollIntoView({block: 'nearest'});
        }
    }

    function afterAdd(snapshot, multiplier) {
        const rows = Array.from(root.querySelectorAll('.pm-line'));
        let changed = null;
        rows.forEach((row) => {
            const quantity = parseNumber(lineData(row).quantity);
            if (!(row.dataset.line in snapshot) || snapshot[row.dataset.line] !== quantity) {
                changed = {row: row, before: snapshot[row.dataset.line] ?? 0, after: quantity};
            }
        });
        if (!changed) {
            return;
        }
        state.lastLine = changed.row.dataset.line;
        state.selectedLine = null;
        markLines();
        if (multiplier > 1) {
            const step = changed.after - changed.before;
            saveLine(lineData(changed.row), {quantity: formatQuantity(changed.after + step * (multiplier - 1))});
        }
    }

    function linePayload(data, overrides = {}) {
        const payload = {
            location: data.location,
            item_id: data.itemId,
            name: data.name,
            price: data.price,
            quantity: data.quantity,
            discount: data.discount,
            discount_type: String(data.discountType),
            description: data.description,
            serialnumber: data.serialized ? data.serial : '',
            ...overrides,
        };
        if (data.amountEntry && payload.discounted_total === undefined) {
            payload.discounted_total = data.total;
        }
        return payload;
    }

    // Changing a line's price, quantity or discount (or removing it, overrides === null) clears an entered
    // bill discount and the payments on the server, so the cashier confirms first. Cancel sends nothing.
    function confirmBillDiscountChange(data, overrides) {
        if (!cfg.clearsBillDiscount) {
            return true;
        }
        const changed = overrides === null
            || ['price', 'quantity', 'discount'].some((key) => overrides[key] !== undefined && parseNumber(overrides[key]) !== parseNumber(data[key]))
            || (overrides.discount_type !== undefined && String(overrides.discount_type) !== String(data.discountType))
            || (overrides.discounted_total !== undefined && parseNumber(overrides.discounted_total) !== parseNumber(data.total));
        if (!changed) {
            return true;
        }
        if (!window.confirm(text('confirmBillClear'))) {
            return false;
        }
        cfg.clearsBillDiscount = false;
        return true;
    }

    function deleteLine(data) {
        if (confirmBillDiscountChange(data, null)) {
            send('sales/deleteItem/' + encodeURIComponent(data.line), {}, 'GET');
        }
    }

    function saveLine(data, overrides) {
        if (!confirmBillDiscountChange(data, overrides)) {
            return $.Deferred().reject().promise();
        }
        return send('sales/editItem/' + encodeURIComponent(data.line), linePayload(data, overrides));
    }

    function stepQuantity(row, direction) {
        const line = row.dataset.line;
        const quantity = parseNumber(lineData(row).quantity);
        state.selectedLine = line;
        if (direction < 0 && Math.abs(quantity) <= 1) {
            deleteLine(lineData(row));
            return;
        }
        if (!confirmBillDiscountChange(lineData(row), {quantity: formatQuantity(quantity + direction)})) {
            return;
        }
        send('sales/editItem/' + encodeURIComponent(line), () => {
            const current = root.querySelector(`.pm-line[data-line="${CSS.escape(line)}"]`);
            if (!current) {
                return null;
            }
            const data = lineData(current);
            const sign = cfg.mode === 'return' ? -1 : 1;
            const next = parseNumber(data.quantity) + direction * sign;
            return Math.abs(next) < 1e-9 ? null : linePayload(data, {quantity: formatQuantity(next)});
        });
    }

    function openLineEditor(row, focus = 'quantity') {
        const data = lineData(row);
        const modal = $('#pm-line-editor');
        state.selectedLine = data.line;
        modal.data('line', data);
        $('#pm-line-name').val(data.name);
        $('#pm-line-price').val(data.price);
        $('#pm-line-quantity').val(data.quantity).prop('readonly', data.serialized);
        $('#pm-line-discount').val(data.discount);
        $('#pm-line-discount-type').val(String(data.discountType));
        $('#pm-line-total').val(data.total).prop('disabled', !data.amountEntry);
        $('#pm-line-description').val(data.description);
        $('#pm-line-serial').val(data.serial);
        $('#pm-line-item-number').val(data.itemNumber);
        modal.find('[data-pm-field="total"]').prop('hidden', !data.amountEntry);
        modal.find('[data-pm-field="description"]').prop('hidden', !data.editDescription);
        modal.find('[data-pm-field="serial"]').prop('hidden', !data.serialized);
        modal.find('[data-pm-field="itemNumber"]').prop('hidden', !data.temp);
        modal.one('shown.bs.modal', () => {
            const field = {discount: '#pm-line-discount', name: '#pm-line-name'}[focus] || '#pm-line-quantity';
            $(field).trigger('focus').trigger('select');
        });
        modal.modal({backdrop: 'static', keyboard: true});
    }

    function submitLineEditor(event) {
        event.preventDefault();
        const modal = $('#pm-line-editor');
        const data = modal.data('line');
        if (!data) {
            return;
        }
        const overrides = {
            name: $('#pm-line-name').val(),
            price: $('#pm-line-price').val(),
            quantity: $('#pm-line-quantity').val(),
            discount: $('#pm-line-discount').val(),
            discount_type: $('#pm-line-discount-type').val(),
        };
        if (data.editDescription) {
            overrides.description = $('#pm-line-description').val();
        }
        if (data.serialized) {
            overrides.serialnumber = $('#pm-line-serial').val();
        }
        if (data.amountEntry) {
            overrides.discounted_total = $('#pm-line-total').val();
        }
        if (!confirmBillDiscountChange(data, overrides)) {
            modal.modal('hide');
            return;
        }
        const updates = [];
        if (data.temp && $('#pm-line-item-number').val() !== data.itemNumber) {
            updates.push($.ajax({url: url('sales/changeItemNumber'), type: 'POST', data: {item_id: data.itemId, item_number: $('#pm-line-item-number').val()}, dataType: 'json'}));
        }
        if (data.temp && data.editDescription && overrides.description !== data.description) {
            updates.push($.ajax({url: url('sales/changeItemDescription'), type: 'POST', data: {item_id: data.itemId, item_description: overrides.description}, dataType: 'json'}));
        }
        modal.modal('hide');
        $.when(...updates).always(() => saveLine(data, overrides));
    }

    function selectedItemField(id) {
        state.selectedItemId = id ? String(id) : null;
    }

    function addPayload(term, matchAndAdd) {
        const payload = {item: term};
        if (matchAndAdd) {
            payload.match_and_add = '1';
            payload.suggested_item_id = state.suggestion ?? '';
        }
        if (state.selectedItemId) {
            payload.selected_item_id = state.selectedItemId;
        }
        return payload;
    }

    function submitItem(term, matchAndAdd = false, extra = {}) {
        const snapshot = cartSnapshot();
        const multiplier = state.pendingMultiplier;
        return send('sales/add', {...addPayload(term, matchAndAdd), ...extra})
            .then((response) => {
                if (response && Array.isArray(response.matches)) {
                    showMatchesInSearch(term, multiplier);
                    return;
                }
                state.suggestion = null;
                clearFilter();
                afterAdd(snapshot, multiplier);
            });
    }

    function clearFilter() {
        if (!isTouch() || state.catalog.term === '') {
            return;
        }
        const input = $('#item');
        if (input.val().trim() === state.catalog.term) {
            input.val('');
            state.searchText = '';
        }
        clearTimeout(catalogTimer);
        state.catalog.term = '';
        loadCatalog();
    }

    function clearSearch() {
        clearTimeout(catalogTimer);
        $('#item').val('');
        state.searchText = '';
        if (isTouch() && state.catalog.term !== '') {
            state.catalog.term = '';
            loadCatalog();
        }
    }

    function continueAdd(term) {
        if (cfg.itemEditor) {
            openItemEditor(term);
            return;
        }
        submitItem(term);
    }

    // Touch devices are not focused automatically so the on-screen keyboard stays closed; scans still reach the search through handleShortcut.
    function focusSearch(force = false) {
        if (state.screen !== 'cart' || $('.modal.in').length || (!force && coarsePointer())) {
            return;
        }
        const input = document.getElementById('item');
        if (input && document.activeElement !== input) {
            input.focus({preventScroll: true});
            input.select();
        }
    }

    // A term that matches several items stays in the search so the cashier picks one from the filtered results.
    function showMatchesInSearch(term, multiplier) {
        state.suggestion = null;
        state.heldMultiplier = multiplier;
        clearTimeout(catalogTimer);
        const input = $('#item');
        input.val(multiplier > 1 ? `${formatQuantity(multiplier)}*${term}` : term);
        state.searchText = term;
        if (isTouch()) {
            const catalog = state.catalog;
            catalog.kits = false;
            catalog.category = '';
            catalog.term = term;
            loadCatalog();
        } else if (input.autocomplete('instance')) {
            input.autocomplete('search', term);
        }
        focusSearch();
        if (document.activeElement === input[0]) {
            input.trigger('select');
        }
    }

    function addItem(rawTerm, suggestion = null) {
        if (state.busy || state.lookupPending || $('.pm-modal.in').length) {
            return;
        }
        let term = String(rawTerm ?? '').trim();
        const multiplier = /^(\d+(?:[.,]\d+)?)\s*\*\s*(.+)$/.exec(term);
        const picked = suggestion !== null && /^\d+$/.test(String(suggestion));
        state.pendingMultiplier = picked ? state.heldMultiplier : 1;
        state.heldMultiplier = 1;
        if (multiplier) {
            state.pendingMultiplier = Math.max(1, parseNumber(multiplier[1]));
            term = multiplier[2].trim();
        }
        if (!term) {
            return;
        }
        state.suggestion = suggestion;
        selectedItemField(null);
        if (picked || (suggestion !== null && String(suggestion).startsWith('KIT '))) {
            state.suggestion = null;
            if (picked) {
                selectedItemField(suggestion);
            }
            continueAdd(String(suggestion));
            return;
        }
        if (!cfg.itemEditor) {
            submitItem(term, true);
            return;
        }
        state.lookupPending = true;
        $.getJSON(url('sales/itemMatches'), {term: term, item_id: suggestion === null ? '' : suggestion})
            .done((matches) => {
                if (matches.length > 1) {
                    showMatchesInSearch(term, state.pendingMultiplier);
                    return;
                }
                let addTerm = term;
                if (matches.length === 1) {
                    selectedItemField(matches[0].id);
                } else if (suggestion !== null) {
                    addTerm = String(suggestion);
                }
                state.suggestion = null;
                continueAdd(addTerm);
            })
            .fail(() => notify(text('unableToAdd'), 'danger'))
            .always(() => {
                state.lookupPending = false;
                drainQueue();
            });
    }

    function queueItem(term, suggestion = null) {
        state.queue.push({term: term, suggestion: suggestion});
        drainQueue();
    }

    function drainQueue() {
        if (!state.queue.length || state.busy || state.lookupPending || $('.pm-modal.in').length) {
            return;
        }
        const entry = state.queue.shift();
        addItem(entry.term, entry.suggestion);
    }

    function openItemEditor(term) {
        state.editorTerm = term;
        $.ajax({url: url('sales/itemEditor'), type: 'POST', data: addPayload(term, false), dataType: 'json'})
            .done((data) => {
                if (data.legacy) {
                    submitItem(term);
                    return;
                }
                $('#editor-name').val(data.name);
                $('#editor-price').val(data.price);
                $('#editor-quantity').val(data.quantity).prop('readonly', data.serialized);
                $('#editor-discount').val(data.discount);
                $('#editor-discount-type').val(String(data.discountType));
                $('#sale-item-editor').modal({backdrop: 'static', keyboard: true});
            })
            .fail(focusSearch);
    }

    function confirmItemEditor() {
        if (state.busy) {
            return;
        }
        const values = {
            editor_confirmed: '1',
            editor_name: $('#editor-name').val(),
            editor_price: $('#editor-price').val(),
            editor_quantity: $('#editor-quantity').val(),
            editor_discount: $('#editor-discount').val(),
            editor_discount_type: $('#editor-discount-type').val(),
        };
        if (!values.editor_name.trim() || !values.editor_price.trim() || !values.editor_quantity.trim() || !values.editor_discount.trim()) {
            return;
        }
        submitItem(state.editorTerm, false, values);
    }

    function changeRegister(field, value) {
        const form = $('#pm-mode-form');
        form.find(`[name="${field}"]`).val(value);
        const data = {};
        form.serializeArray().forEach((entry) => {
            data[entry.name] = entry.value;
        });
        send('sales/changeMode', data);
    }

    function initItemSearch() {
        const input = $('#item');
        if (!input.length) {
            return;
        }
        if (isTouch()) {
            input.val(state.catalog.term);
            return;
        }
        input.autocomplete({
            source: url('sales/itemSearch'),
            minChars: 0,
            autoFocus: false,
            delay: 100,
            select: function (event, ui) {
                const typed = state.searchText || ui.item.value;
                $(this).val('');
                queueItem(typed, ui.item.value);
                return false;
            },
        });
        input.autocomplete('widget').addClass('sales-item-suggestions pm-suggestions');
    }

    function initCustomerSearch() {
        const input = $('#customer');
        if (!input.length) {
            return;
        }
        input.autocomplete({
            source: url('customers/suggest'),
            minChars: 0,
            delay: 10,
            select: (event, ui) => {
                send('sales/selectCustomer', {customer: ui.item.value});
                return false;
            },
        });
        input.autocomplete('widget').addClass('pm-suggestions');
    }

    function selectMember(typed) {
        const mobile = typed.trim();
        if (state.busy || !/^\+?[\d\s().-]+$/.test(mobile) || mobile.replace(/\D/g, '').length < 9) {
            return;
        }
        $('#customer').autocomplete('close');
        send('sales/selectMember', {mobile}).then((response) => {
            if (response.unknown_mobile) {
                $('#pm-member-mobile').val(response.unknown_mobile);
                $('#pm-member-name').val('');
                $('#pm-member').modal({backdrop: 'static', keyboard: true});
            }
        });
    }

    // A number typed on the customer display. The cashier's unfinished work comes first: with a dialog open the
    // customer is asked to tell the number, and a payment being typed is put back after the redraw.
    function takeDisplayMember(event) {
        event.preventDefault();
        const {mobile, join, answer} = event.detail;
        if ($('.modal.in').length) {
            answer('busy');
            return;
        }
        let pending = null;
        const data = () => {
            pending = pendingPayment();
            return {mobile, enroll: join ? '1' : '0'};
        };
        send('sales/selectMember', data).then((response) => {
            if (response.unknown_mobile) {
                answer('unknown');
                return;
            }
            restorePayment(pending);
            answer(response.error ? 'invalid' : 'found');
        }, () => answer('busy'));
    }

    function pendingPayment() {
        const amount = document.getElementById('amount_tendered');
        if (state.screen !== 'checkout' || !amount) {
            return null;
        }
        const reference = document.getElementById('reference_code');
        return {
            method: state.method,
            amount: amount.value === formatAmount(dueFor(state.method)) ? null : amount.value,
            fresh: state.amountFresh,
            reference: reference ? reference.value : '',
        };
    }

    function restorePayment(pending) {
        if (pending === null || state.screen !== 'checkout') {
            return;
        }
        selectMethod(pending.method);
        const reference = document.getElementById('reference_code');
        if (reference) {
            reference.value = pending.reference;
        }
        if (pending.amount !== null) {
            const amount = document.getElementById('amount_tendered');
            amount.value = pending.amount;
            state.amountFresh = pending.fresh;
            $(amount).trigger('input');
        }
    }

    function initDialogs() {
        if (window.dialog_support) {
            dialog_support.init('#sales-register a.modal-dlg, #sales-register button.modal-dlg, #app-rail a.modal-dlg, .topbar a.modal-dlg');
        }
        if (window.table_support) {
            table_support.handle_submit = function (resource, response, stayOpen) {
                notify(response.message, response.success ? 'success' : 'danger');
                if (!response.success) {
                    return;
                }
                if (resource.match(/customers$/)) {
                    send('sales/selectCustomer', {customer: response.id});
                } else if (!stayOpen) {
                    queueItem(String(response.id));
                } else {
                    send('sales/add', {item: String(response.id)});
                }
            };
        }
    }

    function catalogKey() {
        const catalog = state.catalog;
        return [catalog.kits ? 'kits' : catalog.category, catalog.term].join('\u0000');
    }

    function loadCatalog(append = false) {
        const catalog = state.catalog;
        const request = ++catalog.request;
        const key = catalogKey();
        catalog.error = false;
        if (!append) {
            catalog.items = [];
            catalog.more = false;
            catalog.scroll = 0;
        }
        catalog.loading = true;
        renderCatalog();
        $.ajax({
            url: url('sales/catalog'),
            data: {category: catalog.kits ? '' : catalog.category, term: catalog.term, kits: catalog.kits ? '1' : '', offset: append ? catalog.items.length : 0},
            dataType: 'json',
            timeout: 20000,
        }).done((response) => {
            if (request !== catalog.request || key !== catalogKey()) {
                return;
            }
            catalog.items = append ? catalog.items.concat(response.items) : response.items;
            catalog.more = Boolean(response.more);
            if (Array.isArray(response.categories)) {
                catalog.categories = response.categories;
                catalog.hasKits = Boolean(response.hasKits);
            }
            catalog.loaded = true;
        }).fail(() => {
            if (request === catalog.request) {
                catalog.error = true;
            }
        }).always(() => {
            if (request === catalog.request) {
                catalog.loading = false;
                renderCatalog();
            }
        });
    }

    function hash(value) {
        let result = 0;
        for (let index = 0; index < value.length; index++) {
            result = ((result << 5) - result + value.charCodeAt(index)) | 0;
        }
        return Math.abs(result);
    }

    function abbreviation(name) {
        const words = name.replace(/[^\p{L}\p{N}\s]/gu, ' ').trim().split(/\s+/).filter(Boolean);
        const letters = words.length > 1 ? words[0][0] + words[1][0] : (words[0] || '?').slice(0, 2);
        return letters.toUpperCase();
    }

    function renderCatalog() {
        const chips = root.querySelector('.pm-chips');
        const grid = root.querySelector('.pm-grid');
        if (!chips || !grid) {
            return;
        }
        const catalog = state.catalog;
        chips.textContent = '';
        const chip = (label, active, apply) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'pm-chip';
            button.setAttribute('role', 'tab');
            button.setAttribute('aria-selected', active ? 'true' : 'false');
            button.textContent = label;
            button.addEventListener('click', () => {
                apply();
                loadCatalog();
                focusSearch();
            });
            chips.appendChild(button);
        };
        chip(text('catalogAll'), !catalog.kits && catalog.category === '', () => {
            catalog.kits = false;
            catalog.category = '';
        });
        catalog.categories.forEach((category) => chip(category, !catalog.kits && catalog.category === category, () => {
            catalog.kits = false;
            catalog.category = category;
        }));
        if (catalog.hasKits) {
            chip(text('catalogKits'), catalog.kits, () => {
                catalog.kits = true;
                catalog.category = '';
            });
        }

        grid.textContent = '';
        const grouped = catalog.term === '' && catalog.items.some((entry) => entry.pinned);
        const head = (label) => {
            const element = document.createElement('div');
            element.className = 'pm-grid-head';
            element.textContent = label;
            grid.appendChild(element);
        };
        catalog.items.forEach((entry, index) => {
            if (grouped && index === 0) {
                head(text('pinned'));
            } else if (grouped && !entry.pinned && catalog.items[index - 1].pinned) {
                head(text('otherItems'));
            }
            const isKit = entry.value.startsWith('KIT ');
            const [tint, ink] = TINTS[isKit ? 5 : hash(entry.name) % 5];
            const tile = document.createElement('button');
            tile.type = 'button';
            tile.className = 'pm-tile';
            tile.dataset.value = entry.value;
            const art = document.createElement('div');
            art.className = 'pm-tile-art';
            art.style.background = tint;
            art.style.color = ink;
            art.textContent = abbreviation(entry.name);
            const name = document.createElement('div');
            name.className = 'pm-tile-name';
            name.textContent = entry.name;
            const foot = document.createElement('div');
            foot.className = 'pm-tile-foot';
            const price = document.createElement('span');
            price.className = 'pm-tile-price';
            price.textContent = entry.price;
            const stock = document.createElement('span');
            stock.className = 'pm-tile-stock' + (entry.low ? ' is-low' : '');
            stock.textContent = isKit ? text('catalogKit') : entry.stock === null ? '' : text(entry.low ? 'leftInStock' : 'inStock', entry.stock);
            foot.append(price, stock);
            tile.append(art, name, foot);
            tile.addEventListener('click', () => queueItem(entry.value, entry.value));
            const pin = document.createElement('button');
            pin.type = 'button';
            pin.className = 'pm-tile-pin';
            pin.setAttribute('aria-pressed', entry.pinned ? 'true' : 'false');
            pin.setAttribute('aria-label', (entry.pinned ? text('unpin') : text('pin')) + ': ' + entry.name);
            pin.title = entry.pinned ? text('unpin') : text('pin');
            const mark = document.createElement('span');
            mark.className = 'pm-tile-pin-mark';
            mark.innerHTML = PIN_ICON;
            pin.appendChild(mark);
            pin.addEventListener('click', () => togglePin(entry));
            const wrap = document.createElement('div');
            wrap.className = 'pm-tile-wrap';
            wrap.append(tile, pin);
            grid.appendChild(wrap);
        });
        if (catalog.more) {
            const more = document.createElement('button');
            more.type = 'button';
            more.className = 'pm-tile pm-tile-more';
            more.textContent = text('catalogLoadMore');
            more.disabled = catalog.loading;
            more.addEventListener('click', () => {
                loadCatalog(true);
                focusSearch();
            });
            grid.appendChild(more);
        }
        if (!catalog.loading && catalog.items.length === 0) {
            const empty = document.createElement('div');
            empty.className = 'pm-grid-empty';
            empty.textContent = catalog.error ? text('catalogUnavailable') : text('catalogEmpty');
            grid.appendChild(empty);
        }
        grid.classList.toggle('is-loading', catalog.loading);
        grid.scrollTop = catalog.scroll;
    }

    function togglePin(entry) {
        const pinned = !entry.pinned;
        $.ajax({
            url: url('sales/pinCatalogItem'),
            type: 'post',
            data: {item: entry.value, pinned: pinned ? '1' : '0'},
            dataType: 'json',
            timeout: 20000,
        }).done((response) => {
            if (!response || response.success !== true) {
                notify(text('pinFailed'), 'danger');
                return;
            }
            entry.pinned = pinned;
            if (state.catalog.term === '') {
                loadCatalog();
            } else {
                renderCatalog();
            }
        }).fail(() => notify(text('pinFailed'), 'danger'));
        focusSearch();
    }

    function initCatalog() {
        if (!isTouch()) {
            return;
        }
        const catalog = state.catalog;
        if (!catalog.loaded || String(catalog.location) !== String(cfg.stockLocation)) {
            catalog.location = cfg.stockLocation;
            loadCatalog();
        } else {
            renderCatalog();
        }
    }

    function currentMethod() {
        const methods = Array.from(root.querySelectorAll('.pm-method'));
        const names = methods.map((button) => button.dataset.pmMethod);
        if (state.method && names.includes(state.method)) {
            return state.method;
        }
        return names.includes(cfg.paymentType) ? cfg.paymentType : names[0] ?? null;
    }

    function dueFor(method) {
        if (method === cfg.rewardsType) {
            return parseNumber(cfg.rewardsAmount);
        }
        return parseNumber(method === cfg.cashType && cfg.cashMode ? cfg.cashAmountDue : cfg.amountDue);
    }

    function quickAmounts(due) {
        if (due <= 0) {
            return [];
        }
        const values = [];
        const smallest = 5 * 10 ** (Math.floor(Math.log10(due)) - 1);
        for (let power = -2; power <= 7 && values.length < 3; power++) {
            [1, 2, 5].forEach((factor) => {
                const step = factor * 10 ** power;
                const value = Math.round(Math.ceil(due / step) * step * 100) / 100;
                if (step >= smallest && value > due && !values.includes(value) && values.length < 3) {
                    values.push(value);
                }
            });
        }
        return values;
    }

    function renderTender() {
        const method = state.method;
        const isGiftcard = method === cfg.giftcardType;
        const needsReference = cfg.referenceTypes.includes(method);
        const isCash = method === cfg.cashType;
        const amountInput = document.getElementById('amount_tendered');
        if (!amountInput) {
            return;
        }
        root.querySelectorAll('.pm-method').forEach((button) => {
            button.setAttribute('aria-checked', button.dataset.pmMethod === method ? 'true' : 'false');
        });
        $('#pm-payment-form [name="payment_type"]').val(method ?? '');
        root.querySelector('[data-pm-amount-label]').textContent = isGiftcard ? text('giftcardNumber') : text('amountTendered');
        amountInput.setAttribute('inputmode', isGiftcard ? 'text' : 'decimal');
        const reference = root.querySelector('.pm-reference');
        reference.hidden = !needsReference;
        reference.querySelector('input').disabled = !needsReference;

        const due = dueFor(method);
        const quick = root.querySelector('.pm-quick');
        quick.textContent = '';
        if (isCash && !amountInput.disabled) {
            const exact = document.createElement('button');
            exact.type = 'button';
            exact.textContent = text('exact');
            exact.dataset.pmQuick = formatAmount(due);
            quick.appendChild(exact);
            quickAmounts(due).forEach((value) => {
                const button = document.createElement('button');
                button.type = 'button';
                button.textContent = formatMoney(value);
                button.dataset.pmQuick = formatAmount(value);
                quick.appendChild(button);
            });
        }
        quick.hidden = quick.childElementCount === 0;
        updateChange();
    }

    function updateChange() {
        const amountInput = document.getElementById('amount_tendered');
        if (!amountInput) {
            return;
        }
        const method = state.method;
        const box = root.querySelector('.pm-change');
        const pending = root.querySelector('.pm-pending');
        const isGiftcard = method === cfg.giftcardType;
        const due = dueFor(method);
        const tendered = isGiftcard ? 0 : parseNumber(amountInput.value);
        const change = tendered - due;
        box.hidden = !(method === cfg.cashType && change > 0 && !amountInput.disabled);
        root.querySelector('[data-pm-change]').textContent = formatMoney(change);
        const showPending = !amountInput.disabled && amountInput.value.trim() !== '' && method !== null && (isGiftcard || tendered > 0);
        pending.hidden = !showPending;
        if (showPending) {
            root.querySelector('[data-pm-pending-label]').textContent = text('pending', method);
            root.querySelector('[data-pm-pending-amount]').textContent = isGiftcard ? amountInput.value : formatMoney(Math.min(tendered, due));
        }
    }

    function selectMethod(method, resetAmount = true) {
        state.method = method;
        const amountInput = document.getElementById('amount_tendered');
        if (resetAmount && amountInput && !amountInput.disabled) {
            amountInput.value = method === cfg.giftcardType ? '' : formatAmount(dueFor(method));
            state.amountFresh = true;
        }
        const giftcardInput = $('#amount_tendered');
        if (giftcardInput.autocomplete('instance')) {
            giftcardInput.autocomplete('destroy');
        }
        if (method === cfg.giftcardType) {
            giftcardInput.autocomplete({
                source: url('giftcards/suggest'),
                minChars: 0,
                delay: 10,
                select: function (event, ui) {
                    $(this).val(ui.item.value);
                    submitPayment();
                    return false;
                },
            });
            giftcardInput.autocomplete('widget').addClass('pm-suggestions');
        }
        renderTender();
    }

    function initCheckout() {
        const amountInput = document.getElementById('amount_tendered');
        if (!amountInput) {
            return;
        }
        selectMethod(currentMethod());
        if (state.completeAfterPayment) {
            state.completeAfterPayment = false;
            if (cfg.canComplete) {
                submitDocument('sales/complete');
            }
        }
    }

    function keypad(digit) {
        const input = document.getElementById('amount_tendered');
        if (!input || input.disabled) {
            return;
        }
        if (state.method === cfg.giftcardType) {
            input.value = digit === 'back' ? input.value.slice(0, -1) : input.value + digit;
        } else {
            let digits = state.amountFresh ? '' : String(Math.round(parseNumber(input.value) * 10 ** cfg.currencyDecimals));
            digits = digit === 'back' ? digits.slice(0, -1) : (digits === '0' ? '' : digits) + digit;
            input.value = formatAmount((parseInt(digits || '0', 10) || 0) / 10 ** cfg.currencyDecimals);
        }
        state.amountFresh = false;
        updateChange();
    }

    function submitPayment(completeAfter = false) {
        const form = $('#pm-payment-form');
        const amountInput = document.getElementById('amount_tendered');
        if (!amountInput || amountInput.disabled || state.method === null) {
            return;
        }
        state.completeAfterPayment = completeAfter;
        const data = {payment_type: state.method, amount_tendered: amountInput.value};
        if (cfg.referenceTypes.includes(state.method)) {
            data.reference_code = form.find('[name="reference_code"]').val();
        }
        send('sales/addPayment', data).fail(() => {
            state.completeAfterPayment = false;
        });
    }

    function completeSale() {
        if (cfg.canComplete) {
            submitDocument('sales/complete');
            return;
        }
        const amountInput = document.getElementById('amount_tendered');
        if (cfg.posMode && amountInput && !amountInput.disabled) {
            submitPayment(true);
        }
    }

    function saveComment(value) {
        clearTimeout(commentTimer);
        commentTimer = setTimeout(() => {
            commentRequest = $.post(url('sales/setComment'), {comment: value});
        }, 250);
    }

    function selectLine(offset) {
        const rows = Array.from(root.querySelectorAll('.pm-line'));
        if (!rows.length) {
            return;
        }
        let index = rows.findIndex((row) => row.dataset.line === state.selectedLine);
        index = index === -1 ? (offset < 0 ? rows.length - 1 : 0) : Math.min(rows.length - 1, Math.max(0, index + offset));
        state.selectedLine = rows[index].dataset.line;
        markLines();
        const scroller = root.querySelector('.pm-lines-scroll') || root.querySelector('.pm-cart');
        if (scroller && document.activeElement !== scroller) {
            scroller.setAttribute('tabindex', '-1');
            scroller.focus({preventScroll: true});
        }
    }

    function selectedRow() {
        return Array.from(root.querySelectorAll('.pm-line')).find((row) => row.dataset.line === state.selectedLine) || null;
    }

    function openCustomerSearch() {
        const form = root.querySelector('.pm-customer-search');
        if (!form) {
            return;
        }
        setScreen('cart', false);
        form.classList.add('is-open');
        $('#customer').trigger('focus').trigger('select');
    }

    function runAction(action, element) {
        const row = element ? element.closest('.pm-line') : null;
        switch (action) {
            case 'find':
                setScreen('cart');
                $('#item').trigger('focus').trigger('select');
                break;
            case 'customer':
            case 'change-customer':
                openCustomerSearch();
                break;
            case 'remove-customer':
                send('sales/removeCustomer', {}, 'GET');
                break;
            case 'bill-discount':
                if (!root.querySelector('[data-pm-action="bill-discount"]:not([disabled])')) {
                    break;
                }
                $('#pm-bill-discount').one('shown.bs.modal', () => $('#pm-bill-discount-value').trigger('focus').trigger('select'))
                    .modal({backdrop: 'static', keyboard: true});
                break;
            case 'suspend':
                if (cfg.cartCount > 0) {
                    submitDocument('sales/suspend');
                }
                break;
            case 'suspended':
                $('#show_suspended_sales_button').trigger('click');
                break;
            case 'cancel':
                if (cfg.cartCount > 0 && window.confirm(text('confirmCancel'))) {
                    submitDocument('sales/cancel');
                }
                break;
            case 'comment':
                if (cfg.cartCount > 0) {
                    setScreen('checkout', false);
                    $('#comment').trigger('focus');
                }
                break;
            case 'checkout':
                if (state.screen === 'checkout') {
                    completeSale();
                } else {
                    setScreen('checkout');
                }
                break;
            case 'back':
                setScreen('cart');
                break;
            case 'complete':
                completeSale();
                break;
            case 'edit-line':
                if (row) {
                    openLineEditor(row);
                }
                break;
            case 'qty-up':
            case 'qty-down':
                if (row) {
                    stepQuantity(row, action === 'qty-up' ? 1 : -1);
                }
                break;
            case 'delete-line': {
                const data = $('#pm-line-editor').data('line');
                $('#pm-line-editor').modal('hide');
                if (data) {
                    deleteLine(data);
                }
                break;
            }
            case 'bill-discount-reapply':
                send('sales/applyBillDiscount', {bill_discount_value: element.dataset.value, bill_discount_type: element.dataset.type});
                break;
            case 'delete-payment':
                send('sales/deletePayment/' + element.dataset.payment, {}, 'GET');
                break;
        }
    }

    function handleShortcut(event) {
        if ($('.modal.in').length) {
            return;
        }
        const functionKeys = {F1: 'find', F2: 'customer', F3: 'new-customer', F4: 'bill-discount', F6: 'suspend', F7: 'suspended', F8: 'cancel', F9: 'comment', F12: 'checkout'};
        if (functionKeys[event.key] && !event.altKey && !event.ctrlKey && !event.metaKey) {
            event.preventDefault();
            if (functionKeys[event.key] === 'new-customer') {
                $('#sales-register .modal-dlg[data-href="customers/view"]').first().trigger('click');
            } else {
                runAction(functionKeys[event.key]);
            }
            return;
        }

        const shortcuts = cfg.shortcuts || {};
        const code = event.keyCode;
        if (event.altKey) {
            const altActions = {
                items: () => runAction('find'),
                customers: () => runAction('customer'),
                suspend: () => runAction('suspend'),
                suspended: () => runAction('suspended'),
                amount: () => {
                    setScreen('checkout', false);
                    $('#amount_tendered').trigger('focus').trigger('select');
                },
                payment: () => (state.screen === 'checkout' ? submitPayment() : setScreen('checkout')),
                complete: () => completeSale(),
                finish: () => completeSale(),
                help: () => $('#show_keyboard_help').trigger('click'),
            };
            const name = Object.keys(altActions).find((key) => shortcuts[key] && shortcuts[key].code === code);
            if (name) {
                event.preventDefault();
                altActions[name]();
            }
            return;
        }

        const inLines = event.target.closest && event.target.closest('.pm-lines-scroll, .pm-cart');
        const inEmptySearch = event.target.id === 'item' && event.target.value === '' && !$('.ui-autocomplete:visible').length;
        if (state.screen === 'cart' && (inLines || inEmptySearch) && (event.key === 'ArrowDown' || event.key === 'ArrowUp')) {
            event.preventDefault();
            selectLine(event.key === 'ArrowDown' ? 1 : -1);
            return;
        }
        if (inLines && !event.ctrlKey && !event.metaKey) {
            const row = selectedRow();
            if (event.key === 'Escape') {
                event.preventDefault();
                state.selectedLine = null;
                markLines();
                $('#item').trigger('focus');
                return;
            }
            if (row && (event.key === 'Enter' || event.key.toLowerCase() === 'q')) {
                event.preventDefault();
                openLineEditor(row, 'quantity');
                return;
            }
            if (row && event.key.toLowerCase() === 'd') {
                event.preventDefault();
                openLineEditor(row, 'discount');
                return;
            }
            if (row && event.key === 'Delete') {
                event.preventDefault();
                deleteLine(lineData(row));
                return;
            }
            if (event.key.length === 1) {
                $('#item').trigger('focus');
            }
            return;
        }

        if (state.screen === 'cart' && !isEditable(event.target) && event.key.length === 1 && event.key !== ' ' && !event.ctrlKey && !event.metaKey) {
            focusSearch(true);
            return;
        }

        if (shortcuts.cancel && code === shortcuts.cancel.code) {
            if ($('.ui-autocomplete:visible').length) {
                return;
            }
            if (state.screen === 'checkout') {
                event.preventDefault();
                setScreen('cart');
                return;
            }
            runAction('cancel');
        }
    }

    function bindDocument() {
        $(document).on('click', '#sales-register [data-pm-action], .pm-modal [data-pm-action]', function (event) {
            event.preventDefault();
            if (this.disabled) {
                return;
            }
            runAction(this.dataset.pmAction, this);
        });
        $(document).on('click', '#sales-register .pm-line', function (event) {
            if (event.target.closest('button, a, input')) {
                return;
            }
            state.selectedLine = this.dataset.line;
            markLines();
            if (isTouch()) {
                openLineEditor(this);
            }
        });
        $(document).on('dblclick', '#sales-register .pm-lines .pm-line', function () {
            openLineEditor(this);
        });
        $(document).on('click', '#sales-register [data-pm-mode]', function (event) {
            event.preventDefault();
            if (this.getAttribute('aria-checked') !== 'true' && !this.closest('li.active')) {
                changeRegister('mode', this.dataset.pmMode);
            }
        });
        $(document).on('click', '#sales-register [data-pm-location]', function (event) {
            event.preventDefault();
            changeRegister('stock_location', this.dataset.pmLocation);
        });
        $(document).on('click', '#sales-register [data-pm-table]', function (event) {
            event.preventDefault();
            changeRegister('dinner_table', this.dataset.pmTable);
        });
        $(document).on('submit', '#pm-add-form', function (event) {
            event.preventDefault();
            const value = $('#item').val();
            const suggestion = state.suggestion;
            clearSearch();
            queueItem(value, suggestion);
            state.suggestion = null;
        });
        $(document).on('input', '#sales-register #item', function () {
            state.suggestion = null;
            state.heldMultiplier = 1;
            state.searchText = this.value;
            if (!isTouch()) {
                return;
            }
            clearTimeout(catalogTimer);
            const term = this.value.trim();
            catalogTimer = setTimeout(() => {
                if (term !== state.catalog.term && !/^\d+(?:[.,]\d+)?\s*\*/.test(term)) {
                    state.catalog.term = term;
                    loadCatalog();
                }
            }, 250);
        });
        $(document).on('keydown', '#sales-register #item', function (event) {
            const widget = $(this).autocomplete('instance');
            if (event.key === 'Enter' && !(widget && widget.menu.active)) {
                event.preventDefault();
                $('#pm-add-form').trigger('submit');
            }
        });
        $(document).on('submit', '#pm-customer-form', (event) => event.preventDefault());
        $(document).on('keydown', '#sales-register #customer', function (event) {
            const widget = $(this).autocomplete('instance');
            if (event.key === 'Enter' && !(widget && widget.menu.active)) {
                event.preventDefault();
                selectMember(this.value);
            }
        });
        document.addEventListener('customer-display:member', takeDisplayMember);
        document.addEventListener('customer-display:scan', (event) => {
            event.preventDefault();
            queueItem(event.detail.text);
        });
        $(document).on('submit', '#pm-member-form', (event) => {
            event.preventDefault();
            if (!state.busy) {
                send('sales/selectMember', {mobile: $('#pm-member-mobile').val(), name: $('#pm-member-name').val(), enroll: '1'});
            }
        });
        $(document).on('shown.bs.modal', '#pm-member', () => $('#pm-member-name').trigger('focus'));
        $(document).on('click', '#sales-register [data-pm-method]', function () {
            selectMethod(this.dataset.pmMethod);
            $('#amount_tendered').trigger('focus').trigger('select');
        });
        $(document).on('click', '#sales-register [data-pm-digit]', function () {
            keypad(this.dataset.pmDigit);
        });
        $(document).on('click', '#sales-register [data-pm-quick]', function () {
            $('#amount_tendered').val(this.dataset.pmQuick);
            state.amountFresh = true;
            updateChange();
        });
        $(document).on('input', '#sales-register #amount_tendered', () => {
            state.amountFresh = false;
            updateChange();
        });
        $(document).on('focus', '#sales-register #amount_tendered', function () {
            this.select();
        });
        $(document).on('submit', '#pm-payment-form', (event) => {
            event.preventDefault();
            submitPayment();
        });
        $(document).on('input', '#sales-register #comment', function () {
            saveComment(this.value);
        });
        $(document).on('input', '#sales-register #sales_invoice_number', function () {
            $.post(url('sales/setInvoiceNumber'), {sales_invoice_number: this.value});
        });
        $(document).on('change', '#sales-register #sales_print_after_sale', function () {
            $.post(url('sales/setPrintAfterSale'), {sales_print_after_sale: this.checked});
        });
        $(document).on('change', '#sales-register #email_receipt', function () {
            $.post(url('sales/setEmailReceipt'), {email_receipt: this.checked});
        });
        $(document).on('change', '#sales-register #price_work_orders', function () {
            $.post(url('sales/setPriceWorkOrders'), {price_work_orders: this.checked});
        });
        $(document).on('focus', SELECT_ON_FOCUS, function () {
            this.select();
        });
        $(document).on('mousedown', SELECT_ON_FOCUS, function () {
            if (document.activeElement !== this) {
                this.dataset.pmSelectOnRelease = '1';
            }
        });
        $(document).on('mouseup', SELECT_ON_FOCUS, function (event) {
            if (this.dataset.pmSelectOnRelease === '1') {
                delete this.dataset.pmSelectOnRelease;
                event.preventDefault();
                this.select();
            }
        });
        $(document).on('submit', '#pm-line-form', submitLineEditor);
        $(document).on('submit', '#pm-bill-discount-form', (event) => {
            event.preventDefault();
            const data = {bill_discount_value: $('#pm-bill-discount-value').val(), bill_discount_type: $('#pm-bill-discount-type').val()};
            $('#pm-bill-discount').modal('hide');
            send('sales/applyBillDiscount', data);
        });
        $(document).on('click', '#editor-confirm', confirmItemEditor);
        $(document).on('keydown', '#sale-item-editor', (event) => {
            if (event.key === 'Enter') {
                event.preventDefault();
                confirmItemEditor();
            }
        });
        $(document).on('shown.bs.modal', '#sale-item-editor', () => $('#editor-name').trigger('focus').trigger('select'));
        $(document).on('hidden.bs.modal', '.pm-modal', () => setTimeout(drainQueue, 0));
        const refocus = () => setTimeout(() => {
            if (!isEditable(document.activeElement)) {
                focusSearch();
            }
        }, 0);
        $(document).on('hidden.bs.modal', refocus);
        $(document).on('hidden.bs.dropdown', '#sales-register', refocus);
        $(document).on('keydown', handleShortcut);
    }

    function mount(element) {
        root = element;
        cfg = JSON.parse(element.querySelector('.pm-config').textContent);
        cfg.lang = cfg.lang || {};
        document.documentElement.classList.toggle('pm-layout-scanner', cfg.layout === 'scanner');
        $('body > .pm-modal').remove();
        $(element).find('.pm-modal').appendTo(document.body);
        state.busy = false;
        setScreen(state.screen, false);
        showFlash();
        initItemSearch();
        initCustomerSearch();
        initDialogs();
        initCatalog();
        markLines();
        initCheckout();
        setTimeout(drainQueue, 0);
        if (state.screen === 'checkout') {
            const amount = document.getElementById('amount_tendered');
            if (amount && !amount.disabled && !coarsePointer()) {
                amount.focus();
            }
        } else {
            focusSearch();
        }
    }

    window.posModern = {mount: mount};

    $(() => {
        const element = document.getElementById('sales-register');
        if (element && element.classList.contains('pm')) {
            document.documentElement.classList.add('pm-page', 'app-fill');
            bindDocument();
            mount(element);
        }
    });
})(jQuery);
