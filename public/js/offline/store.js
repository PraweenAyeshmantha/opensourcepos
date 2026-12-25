/*
 * What this browser keeps for selling offline: who this computer is, the price list, the open cart and the sales
 * that are still to be sent. Used by the offline screen and by the normal pages.
 */
(function (window) {
    'use strict';

    const DATABASE = 'cloudpos-offline';

    function open() {
        return new Promise((resolve, reject) => {
            const request = window.indexedDB.open(DATABASE, 1);
            request.onupgradeneeded = () => {
                request.result.createObjectStore('state');
                request.result.createObjectStore('items', {keyPath: 'id'});
                request.result.createObjectStore('sales', {keyPath: 'id'});
            };
            request.onsuccess = () => {
                // Lets a newer version of this page change the database.
                request.result.onversionchange = () => request.result.close();
                resolve(request.result);
            };
            request.onerror = () => reject(request.error);
        });
    }

    async function openOfflineStore() {
        const database = await open();

        // Resolves only when the browser has written everything to disk.
        function run(stores, mode, work) {
            return new Promise((resolve, reject) => {
                const transaction = database.transaction(stores, mode, {durability: 'strict'});
                let result;
                transaction.oncomplete = () => resolve(result);
                transaction.onabort = () => reject(transaction.error ?? new Error('aborted'));
                work(transaction, (value) => {
                    result = value;
                });
            });
        }

        const get = (key) => run(['state'], 'readonly', (transaction, done) => {
            transaction.objectStore('state').get(key).onsuccess = (event) => done(event.target.result ?? null);
        });
        const set = (key, value) => run(['state'], 'readwrite', (transaction) => {
            const store = transaction.objectStore('state');
            if (value === null) {
                store.delete(key);
            } else {
                store.put(value, key);
            }
        });
        const all = (name) => run([name], 'readonly', (transaction, done) => {
            transaction.objectStore(name).getAll().onsuccess = (event) => done(event.target.result);
        });

        return {
            get,
            set,
            items: () => all('items'),
            sales: async () => (await all('sales')).sort((a, b) => a.sale.made_at - b.sale.made_at || a.sale.number.localeCompare(b.sale.number)),

            // The list and everything that belongs to it change together.
            saveList: (list, items) => run(['state', 'items'], 'readwrite', (transaction) => {
                transaction.objectStore('state').put(list, 'list');
                if (items !== null) {
                    const store = transaction.objectStore('items');
                    store.clear();
                    items.forEach((item) => store.put(item));
                }
            }),

            stopSelling: () => run(['state', 'items'], 'readwrite', (transaction) => {
                transaction.objectStore('state').delete('list');
                transaction.objectStore('items').clear();
            }),

            // The sale, its number, the emptied cart and the lower stock are stored in one step, or not at all.
            saveSale: (entry, code, sold) => run(['state', 'sales', 'items'], 'readwrite', (transaction, done) => {
                const state = transaction.objectStore('state');
                state.get('last_number').onsuccess = (event) => {
                    const number = (event.target.result ?? 0) + 1;
                    entry.sale.number = code + '-' + String(number).padStart(4, '0');
                    state.put(number, 'last_number');
                    state.delete('cart');
                    // The register may still show this sale, so its ID must never be taken over again.
                    state.get('used_ids').onsuccess = (used) => state.put([entry.id, ...(used.target.result ?? [])].slice(0, 200), 'used_ids');
                    transaction.objectStore('sales').add(entry);
                    done(entry);
                };
                const items = transaction.objectStore('items');
                sold.forEach(({id, take}) => {
                    items.get(id).onsuccess = (event) => {
                        const item = event.target.result;
                        if (item && item.stock !== null) {
                            item.stock = take(item.stock);
                            items.put(item);
                        }
                    };
                });
            }),

            // Forgets the sales the server has, and notes why it refused others.
            settle: (received, refused) => run(['sales'], 'readwrite', (transaction) => {
                const store = transaction.objectStore('sales');
                received.forEach((id) => store.delete(id));
                refused.forEach(({id, reason}) => {
                    store.get(id).onsuccess = (event) => {
                        if (event.target.result) {
                            store.put({...event.target.result, refused: reason});
                        }
                    };
                });
            }),
        };
    }

    // A file that an administrator can load under Sales > Offline sales. A computer that was set up again may still
    // hold sales from before; those get a file of their own.
    function saveCopy(sales) {
        new Set(sales.map((entry) => entry.device.code)).forEach((code) => saveFile(code, sales.filter((entry) => entry.device.code === code)));
    }

    function saveFile(code, sales) {
        const link = document.createElement('a');
        const content = JSON.stringify({cloudpos_offline: 1, device: code, sales: sales.map((entry) => entry.sale)});
        link.href = URL.createObjectURL(new Blob([content], {type: 'application/json'}));
        link.download = 'offline-sales-' + code + '-' + new Date().toISOString().slice(0, 10) + '.json';
        link.click();
        setTimeout(() => URL.revokeObjectURL(link.href), 10000);
    }

    window.openOfflineStore = openOfflineStore;
    window.saveOfflineCopy = saveCopy;
})(window);
