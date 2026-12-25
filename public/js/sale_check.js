/*
 * Answers "was it saved?" after the connection dropped while a sale was being completed. The sale's ID is remembered
 * when Complete is pressed and forgotten when the receipt opens (partial/print_receipt.php). If the register opens
 * with an ID still remembered, the server is asked about it.
 */
(function (window) {
    'use strict';

    function createSaleCheck(storage, key, ask, show) {
        function read() {
            try {
                return storage.getItem(key);
            } catch (error) {
                return null;
            }
        }

        function forget() {
            try {
                storage.removeItem(key);
            } catch (error) {
                // Without storage there was nothing to forget.
            }
        }

        return {
            submitting(form) {
                const input = form.elements.namedItem('sale_uuid');
                if (!input || !/sales\/complete$/.test(form.action)) {
                    return;
                }
                try {
                    storage.setItem(key, input.value);
                } catch (error) {
                    // A browser without storage only loses this check. The server still refuses to save a sale twice.
                }
            },

            async check(openSale) {
                const pending = read();
                if (pending === null) {
                    return;
                }
                if (pending === openSale) {
                    // The cart is still open, so the sale was not saved.
                    forget();
                    return;
                }
                let answer;
                try {
                    answer = await ask(pending);
                } catch (error) {
                    return; // Still offline: ask again the next time the register opens.
                }
                forget();
                if (answer.saved) {
                    show(answer);
                }
            },
        };
    }

    function showNotice(settings, answer) {
        const notice = document.createElement('div');
        notice.className = 'alert alert-warning';
        notice.id = 'sale-check-notice';
        notice.setAttribute('role', 'alert');
        notice.style.cssText = 'position:fixed;top:12px;left:50%;transform:translateX(-50%);z-index:2000;max-width:92vw;margin:0;display:flex;gap:12px;align-items:center;font-size:15px;box-shadow:0 4px 16px rgba(0,0,0,.25)';

        const text = document.createElement('span');
        text.textContent = answer.message;
        notice.appendChild(text);

        if (answer.receipt) {
            const link = document.createElement('a');
            link.className = 'btn btn-primary btn-sm';
            link.href = answer.receipt;
            link.textContent = settings.open;
            notice.appendChild(link);
        }

        const close = document.createElement('button');
        close.type = 'button';
        close.className = 'btn btn-default btn-sm';
        close.textContent = settings.close;
        close.addEventListener('click', () => notice.remove());
        notice.appendChild(close);

        document.body.appendChild(notice);
    }

    window.createSaleCheck = createSaleCheck;

    window.startSaleCheck = function (settings) {
        const ask = async (uuid) => {
            const response = await fetch(settings.status + '/' + encodeURIComponent(uuid), {headers: {'X-Requested-With': 'XMLHttpRequest'}});
            if (!response.ok) {
                throw new Error('status ' + response.status);
            }
            return response.json();
        };
        let storage = null;
        try {
            storage = window.localStorage;
        } catch (error) {
            // Storage is blocked; every use below is guarded.
        }

        window.saleCheck = createSaleCheck(storage, settings.key, ask, (answer) => showNotice(settings, answer));
        // Through jQuery, because the traditional register submits its form with it and that raises no native event.
        window.jQuery(document).on('submit', 'form', (event) => window.saleCheck.submitting(event.target));
        window.saleCheck.check(document.querySelector('input[name="sale_uuid"]')?.value ?? null);
    };
})(window);
