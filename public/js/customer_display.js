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
    const MEMBER_IDLE_MS = 30000;
    const MEMBER_ANSWER_MS = 10000;
    const SCAN_GAP_MS = 1000;
    const root = document.getElementById('customer-display');
    const cfg = JSON.parse(document.getElementById('cd-config').textContent);
    const byId = (id) => document.getElementById(id);
    let seenSale = null;
    let thanksTimer = null;
    let request = null;
    let again = false;
    const channel = 'BroadcastChannel' in window ? new BroadcastChannel(CHANNEL) : null;
    const member = {number: '', step: 'type', id: null, idleTimer: null, answerTimer: null};

    function setPhase(phase) {
        root.setAttribute('data-phase', phase);
        if (phase !== 'sale') {
            closeMember();
        }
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

        byId('cd-member-open').hidden = !state.member_entry || channel === null;
        if (!state.member_entry) {
            closeMember();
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

    function memberTitle() {
        return {type: cfg.lang.memberTitle, wait: cfg.lang.memberWait, ask: cfg.lang.memberAsk, join: cfg.lang.memberNew.replace('{0}', member.number)}[member.step];
    }

    function drawMember() {
        const typing = member.step === 'type' || member.step === 'ask';
        byId('cd-member-message').textContent = memberTitle();
        byId('cd-member-number').textContent = member.number.replace(/^(\d{3})(\d{1,3})?(\d+)?$/, (all, a, b, c) => [a, b, c].filter(Boolean).join(' '));
        byId('cd-member-keys').hidden = member.step === 'join';
        byId('cd-member-keys').querySelectorAll('[data-digit], [data-member="delete"]').forEach((key) => {
            key.disabled = !typing;
        });
        byId('cd-member-join').hidden = member.step !== 'join';
        byId('cd-member-change').hidden = member.step !== 'join';
        byId('cd-member-find').hidden = member.step === 'join';
        byId('cd-member-find').disabled = !typing || !/^07\d{8}$/.test(member.number);
    }

    function setMember(step, number = member.number) {
        member.step = step;
        member.number = number;
        clearTimeout(member.idleTimer);
        member.idleTimer = setTimeout(closeMember, MEMBER_IDLE_MS);
        drawMember();
    }

    function openMember() {
        byId('cd-member').hidden = false;
        root.classList.add('is-member');
        setMember('type', '');
    }

    function closeMember() {
        clearTimeout(member.idleTimer);
        clearTimeout(member.answerTimer);
        member.id = null;
        member.number = '';
        byId('cd-member').hidden = true;
        root.classList.remove('is-member');
    }

    // The register puts the member on the sale, one request after another with the cashier's own.
    function askRegister(join) {
        member.id = String(Date.now()) + Math.random();
        setMember('wait');
        clearTimeout(member.answerTimer);
        member.answerTimer = setTimeout(() => memberAnswer({id: member.id, status: 'busy'}), MEMBER_ANSWER_MS);
        channel.postMessage({type: 'member', id: member.id, mobile: member.number, join: join});
    }

    function memberAnswer(answer) {
        if (answer.id !== member.id || member.id === null) {
            return;
        }
        clearTimeout(member.answerTimer);
        member.id = null;
        if (answer.status === 'found') {
            closeMember();
            refresh();
        } else {
            setMember(answer.status === 'unknown' ? 'join' : 'ask');
        }
    }

    function initMember() {
        if (channel === null) {
            return;
        }
        byId('cd-member-open').addEventListener('click', openMember);
        byId('cd-member').addEventListener('click', (event) => {
            const key = event.target.closest('button');
            if (key === null) {
                return;
            }
            if (key.dataset.digit !== undefined) {
                setMember('type', (member.number + key.dataset.digit).slice(0, 10));
                return;
            }
            switch (key.dataset.member) {
                case 'close':
                    closeMember();
                    break;
                case 'delete':
                    setMember('type', member.number.slice(0, -1));
                    break;
                case 'change':
                    setMember('type');
                    break;
                case 'find':
                    askRegister(false);
                    break;
                case 'join':
                    askRegister(true);
                    break;
            }
        });
    }

    // A tap here takes the keyboard from the register, and the barcode reader types where the keyboard is.
    // Give it back when the register is on another monitor, and pass on whatever was scanned here meanwhile.
    function guardScans() {
        let typed = '';
        let last = 0;
        document.addEventListener('click', () => {
            if (window.screen.isExtended && window.opener && !window.opener.closed) {
                window.opener.focus();
            }
        });
        document.addEventListener('keydown', (event) => {
            if (channel === null || event.ctrlKey || event.altKey || event.metaKey || (event.key.length !== 1 && event.key !== 'Enter')) {
                return;
            }
            event.preventDefault();
            if (event.timeStamp - last > SCAN_GAP_MS) {
                typed = '';
            }
            last = event.timeStamp;
            if (event.key !== 'Enter') {
                typed += event.key;
            } else if (typed.trim() !== '') {
                channel.postMessage({type: 'scan', text: typed.trim()});
                typed = '';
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
        const wake = (event) => {
            // A customer tapping the screen is not looking for the button, which would cover the total.
            if (event && event.pointerType === 'touch') {
                return;
            }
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

    if (channel !== null) {
        channel.addEventListener('message', (event) => {
            if (event.data === 'hello') {
                // A register asking whether to open a display: this one is open.
                channel.postMessage('here');
            } else if (event.data === 'changed') {
                refresh();
            } else if (event.data && event.data.type === 'member-answer') {
                memberAnswer(event.data);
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
    initMember();
    guardScans();
    initFullscreen();
    refresh();
})();
