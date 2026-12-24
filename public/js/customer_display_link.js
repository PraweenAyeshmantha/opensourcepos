/*
 * Register side of the customer display, loaded on sales pages by partial/app_shell.php while the display is on.
 * Adds "Customer display" to the top bar and tells an open display window when the sale may have changed. Only a
 * "changed" signal crosses between the windows; the display reads the sale from the server in the same session.
 * With "Open it with the register" on, it asks over the same channel whether a display answers and opens one if not.
 */
(function() {
    'use strict';

    const CHANNEL = 'cloudpos-customer-display';
    const WINDOW_NAME = 'cloudpos-customer-display';
    const ASK_MS = 700;
    const script = document.currentScript;
    const url = script.dataset.url;
    const fullscreen = script.dataset.fullscreen === '1';
    const channel = 'BroadcastChannel' in window ? new BroadcastChannel(CHANNEL) : null;
    const ping = () => {
        if (channel !== null) {
            channel.postMessage('changed');
        }
    };

    // Chrome and Edge can place the window on the other monitor once the cashier allows window management.
    async function features() {
        try {
            if ('getScreenDetails' in window) {
                const details = await window.getScreenDetails();
                const other = details.screens.find((screen) => screen !== details.currentScreen);
                if (other) {
                    return 'popup,left=' + other.availLeft + ',top=' + other.availTop + ',width=' + other.availWidth + ',height=' + other.availHeight
                        // Browsers that can open a window straight into full screen do so on the other monitor only.
                        + (fullscreen ? ',fullscreen' : '');
                }
            }
        } catch (error) {
            // Refused or unsupported: open it maximized on this screen; the cashier drags it across once.
        }
        const screen = window.screen;
        return 'popup,left=' + (screen.availLeft || 0) + ',top=' + (screen.availTop || 0) + ',width=' + screen.availWidth + ',height=' + screen.availHeight;
    }

    async function openWindow() {
        const opened = window.open(url, WINDOW_NAME, await features());
        if (opened) {
            // Hand the keyboard back to the register where the browser allows it.
            window.focus();
        }
        return opened;
    }

    async function open(event) {
        event.preventDefault();
        if (!await openWindow()) {
            window.alert(script.dataset.blocked);
        }
    }

    // An open display answers "here"; no answer in ASK_MS means none is open in this browser.
    function displayIsOpen() {
        return new Promise((resolve) => {
            const heard = (event) => {
                if (event.data === 'here') {
                    finish(true);
                }
            };
            const timer = setTimeout(() => finish(false), ASK_MS);
            function finish(open) {
                clearTimeout(timer);
                channel.removeEventListener('message', heard);
                resolve(open);
            }
            channel.addEventListener('message', heard);
            channel.postMessage('hello');
        });
    }

    // Browsers block a window opened without a click unless pop-ups are allowed for the site; then the cashier's
    // first click or tap in the register opens it. Not on a key press: a barcode scan would type into the new window.
    async function autoOpen() {
        if (channel === null || await displayIsOpen() || await openWindow()) {
            return;
        }
        const first = (event) => {
            document.removeEventListener('pointerdown', first, true);
            if (!event.target.closest('#customer-display-link')) {
                openWindow();
            }
        };
        document.addEventListener('pointerdown', first, true);
    }

    function addLink() {
        const right = document.querySelector('.wrapper > .topbar .navbar-right');
        if (right === null || document.getElementById('customer-display-link')) {
            return;
        }
        const link = document.createElement('a');
        link.id = 'customer-display-link';
        link.href = url;
        link.title = script.dataset.hint;
        link.textContent = script.dataset.label;
        link.addEventListener('click', open);
        const separator = document.createElement('span');
        separator.innerHTML = '&nbsp;|&nbsp;';
        right.prepend(link, separator);
    }

    function watchRequests() {
        if (!window.jQuery) {
            return;
        }
        window.jQuery(document).ajaxComplete((event, xhr, settings) => {
            // Searches and catalog pages are GETs; everything that changes the sale is posted.
            const path = new URL(settings.url || '', window.location.href).pathname;
            if (String(settings.type || 'GET').toUpperCase() !== 'GET' && /\/sales(\/|$)/.test(path)) {
                ping();
            }
        });
    }

    addLink();
    watchRequests();
    ping();
    if (script.dataset.autoOpen === '1') {
        autoOpen();
    }
    window.addEventListener('pageshow', (event) => {
        if (event.persisted) {
            ping();
        }
    });
})();
