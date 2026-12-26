const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const context = {window: {}};
['money.js', 'receipt.js'].forEach((file) => vm.runInNewContext(fs.readFileSync('public/js/offline/' + file, 'utf8'), context));
const {createOfflineMoney, writeOfflineReceipt} = context.window;
const {receipts, numbers} = JSON.parse(fs.readFileSync(process.env.OFFLINE_RECEIPTS_FILE || 'tests/JavaScript/offlineReceipts.json', 'utf8'));

// The same as OfflineReceiptsTest::tidy(). Hard spaces are part of the receipt.
const tidy = (html) => html.replace(/[ \t\r\n]+/g, ' ').replaceAll('> ', '>').replaceAll(' <', '<').trim();

test('every receipt is the one that the normal register prints', () => {
    assert.ok(receipts.length >= 60);
    receipts.forEach(({settings, sale, html}, index) => {
        const money = createOfflineMoney(settings);
        const lines = money.merge(sale.lines);
        const written = writeOfflineReceipt(settings.receipt, money, {...sale, lines, totals: money.totals(lines)}, settings.receipt.logo);
        assert.equal(tidy(written), html, 'receipt ' + index);
    });
});

test('numbers are written like the server writes them', () => {
    const money = createOfflineMoney(receipts[0].settings);
    assert.ok(numbers.length > 200);
    numbers.forEach(({style, about, texts}) => {
        texts.forEach(([number, text]) => assert.equal(money.write(number, style), text, about + ' ' + number));
    });
});

test('nothing in a receipt can become part of the page', () => {
    const {settings, sale} = receipts[0];
    const money = createOfflineMoney(settings);
    const bad = '<img src=x onerror=alert(1)>';
    const show = Object.fromEntries(Object.keys(settings.receipt.show).map((option) => [option, true]));
    const shop = {...settings.receipt, show, company: bad, address: bad, phone: bad, return_policy: bad, font_size: '"' + bad};
    const lines = sale.lines.map((line) => ({...line, hidden: false, name: bad, attributes: bad, description: bad, serial: bad}));
    const html = writeOfflineReceipt(shop, money, {...sale, lines, cashier: bad, time: bad, totals: money.totals(lines)}, 'x"' + bad);
    assert.ok(!html.includes('<img src=x'));
});
