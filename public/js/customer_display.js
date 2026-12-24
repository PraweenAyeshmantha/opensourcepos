/*
 * Customer display: redraws from sales/customerDisplayState whenever the register says the sale changed
 * (BroadcastChannel from customer_display_link.js), when the window regains focus, and once on load. It answers a
 * register's "hello" with "here", so the register does not open a second display.
 */
(function() {
    'use strict';

    const CHANNEL = 'cloudpos-customer-display';
    const SLIDE_MS = 8000;
    const REST_MS = 6000;
    const root = document.getElementById('customer-display');
    const cfg = JSON.parse(document.getElementById('cd-config').textContent);
    const byId = (id) => document.getElementById(id);
    let seenSale = null;
    let thanksTimer = null;
    let request = null;
    let again = false;

    function setPhase(phase) {
        root.setAttribute('data-phase', phase);
        fitAll();
    }

    // Shrinks an amount until it fits its box on one line, from the size the stylesheet gives it.
    function fit(element) {
        element.style.fontSize = '';
        let size = parseFloat(window.getComputedStyle(element).fontSize);
        while (element.scrollWidth > element.clientWidth && size > 12) {
            size -= 2;
            element.style.fontSize = size + 'px';
        }
    }

    function fitAll() {
        root.querySelectorAll('[data-fit]').forEach((element) => {
            if (element.offsetParent !== null) {
                fit(element);
            }
        });
    }

    function setRow(name, value) {
        const row = root.querySelector('[data-row="' + name + '"]');
        const cell = byId('cd-' + name);
        row.hidden = value === null || value === undefined;
        cell.textContent = row.hidden ? '' : value;
    }

    function line(item, latest) {
        const li = document.createElement('li');
        li.className = 'cd-line' + (item.line === latest ? ' is-latest' : '');
        const name = document.createElement('span');
        name.className = 'cd-line-name';
        name.textContent = item.name;
        const detail = document.createElement('span');
        detail.className = 'cd-line-detail';
        detail.textContent = item.quantity + ' × ' + item.price + (item.discount ? '  −' + item.discount : '');
        const total = document.createElement('span');
        total.className = 'cd-line-total';
        total.textContent = item.total;
        li.append(name, total, detail);
        return li;
    }

    function showSale(state) {
        const list = byId('cd-list');
        list.replaceChildren(...state.items.map((item) => line(item, state.latest)));
        const latest = list.querySelector('.is-latest');
        if (latest) {
            latest.scrollIntoView({block: 'nearest'});
        }

        const customer = byId('cd-customer');
        customer.hidden = !state.customer;
        if (state.customer) {
            customer.textContent = state.customer.name + (state.customer.points !== null ? ' · ' + cfg.lang.points.replace('{0}', state.customer.points) : '');
        }

        const label = byId('cd-total-label');
        label.textContent = state.is_return ? label.dataset.return : label.dataset.sale;
        setRow('subtotal', state.discount || state.tax ? state.subtotal : null);
        setRow('discount', state.discount);
        setRow('tax', state.tax);
        setRow('paid', state.paid);
        setRow('due', state.paid ? state.due : null);
        byId('cd-total').textContent = state.total;
        setPhase('sale');
    }

    function showDone(done) {
        if (seenSale === done.sale) {
            if (thanksTimer === null) {
                setPhase('idle');
            }
            return;
        }
        seenSale = done.sale;
        byId('cd-done-total').textContent = done.total;
        byId('cd-done-paid').textContent = done.paid;
        byId('cd-done-change-box').hidden = done.change === null;
        byId('cd-done-change').textContent = done.change || '';
        setPhase('done');
        clearTimeout(thanksTimer);
        thanksTimer = setTimeout(() => {
            thanksTimer = null;
            if (root.getAttribute('data-phase') === 'done') {
                setPhase('idle');
            }
        }, cfg.thanksSeconds * 1000);
    }

    function render(state) {
        if (state.phase === 'sale') {
            clearTimeout(thanksTimer);
            thanksTimer = null;
            showSale(state);
        } else if (state.phase === 'done' && state.done) {
            showDone(state.done);
        } else if (thanksTimer === null) {
            setPhase('idle');
        }
    }

    // One request at a time; a change announced while one is running asks once more when it ends.
    function refresh() {
        if (request !== null) {
            again = true;
            return;
        }
        request = fetch(cfg.stateUrl, {credentials: 'same-origin', cache: 'no-store', headers: {'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json'}})
            .then((response) => (response.ok ? response.json() : {phase: 'idle'}))
            // Signed out or offline: show the welcome screen rather than a stale cart.
            .catch(() => ({phase: 'idle'}))
            .then(render)
            .finally(() => {
                request = null;
                if (again) {
                    again = false;
                    refresh();
                }
            });
    }

    function startSlides() {
        if (!cfg.images.length) {
            return;
        }
        const slides = byId('cd-slides');
        cfg.images.forEach((src, index) => {
            const img = document.createElement('img');
            img.src = src;
            img.alt = '';
            img.className = 'cd-slide' + (index === 0 ? ' is-shown' : '');
            slides.append(img);
        });
        slides.hidden = false;
        root.classList.add('has-slides');
        if (cfg.images.length < 2) {
            return;
        }
        let current = 0;
        setInterval(() => {
            const all = slides.children;
            all[current].classList.remove('is-shown');
            current = (current + 1) % all.length;
            all[current].classList.add('is-shown');
        }, SLIDE_MS);
    }

    // Browsers only let a script size a window that a script opened, which is how the register opens this one.
    function maximize() {
        try {
            window.moveTo(window.screen.availLeft || 0, window.screen.availTop || 0);
            window.resizeTo(window.screen.availWidth, window.screen.availHeight);
        } catch (error) {
            // Not ours to size: leave it as it is.
        }
    }

    function goFullscreen() {
        if (document.fullscreenElement === null) {
            document.documentElement.requestFullscreen().catch(() => {});
        }
    }

    // Full screen needs a click or tap in this window, so with the setting on the whole screen asks for one,
    // and asks again whenever full screen is left (Esc).
    function initFullscreenSetting(button) {
        root.classList.add('wants-fullscreen');
        button.querySelector('small').textContent = cfg.lang.fullscreenTap;
        const update = () => {
            button.hidden = document.fullscreenElement !== null;
        };
        document.addEventListener('pointerdown', goFullscreen);
        document.addEventListener('keydown', goFullscreen);
        document.addEventListener('fullscreenchange', update);
        goFullscreen();
        update();
    }

    function initFullscreen() {
        const button = byId('cd-fullscreen');
        if (!cfg.fullscreen) {
            maximize();
        }
        if (!document.fullscreenEnabled) {
            return;
        }
        if (cfg.fullscreen) {
            initFullscreenSetting(button);
            return;
        }
        let restTimer = null;
        const wake = () => {
            button.classList.remove('is-resting');
            root.classList.remove('is-resting');
            clearTimeout(restTimer);
            restTimer = setTimeout(() => {
                button.classList.add('is-resting');
                root.classList.add('is-resting');
            }, REST_MS);
        };
        const update = () => {
            button.hidden = document.fullscreenElement !== null;
        };
        document.addEventListener('pointermove', wake);
        document.addEventListener('pointerdown', wake);
        wake();
        button.addEventListener('click', goFullscreen);
        document.addEventListener('fullscreenchange', update);
        update();
    }

    if ('BroadcastChannel' in window) {
        const channel = new BroadcastChannel(CHANNEL);
        channel.addEventListener('message', (event) => {
            if (event.data === 'hello') {
                // A register asking whether to open a display: this one is open.
                channel.postMessage('here');
            } else if (event.data === 'changed') {
                refresh();
            }
        });
    }
    window.addEventListener('focus', refresh);
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) {
            refresh();
        }
    });

    window.addEventListener('resize', fitAll);
    startSlides();
    initFullscreen();
    refresh();
})();
