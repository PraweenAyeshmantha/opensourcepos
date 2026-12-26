const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const context = {window: {}};
vm.runInNewContext(fs.readFileSync('public/js/offline/money.js', 'utf8'), context);
const {createOfflineMoney, readOfflineBarcode} = context.window;
const {carts, barcodes} = JSON.parse(fs.readFileSync('tests/JavaScript/offlineCarts.json', 'utf8'));

const shop = (changes = {}) => createOfflineMoney({
    scale: 4, currency_decimals: 2, cash_decimals: 2, tax_decimals: 2, quantity_decimals: 0, tax_included: false, cash_rounding: 1, cash_rounded: false,
    number: {decimal: '.', group: ',', prefix: 'Rs', suffix: ''}, ...changes,
});
const number = (text) => Number(text).toFixed(6);

test('every cart gives the total that PHP calculated', () => {
    assert.ok(carts.length > 400);
    carts.forEach((cart, index) => {
        const totals = shop(cart.settings).totals(cart.lines);
        const label = 'cart ' + index + ' ' + JSON.stringify(cart.settings);
        assert.equal(number(totals.total), number(cart.total), label);
        assert.equal(number(totals.cash_total), number(cart.cash_total), label);
        assert.equal(totals.payable, cart.payable, label);
        assert.deepEqual(Array.from(totals.taxes, (tax) => number(tax.amount)), cart.taxes.map(number), label);
    });
});

test('every barcode is read like PHP reads it', () => {
    assert.ok(barcodes.length > 10);
    barcodes.forEach((expected) => {
        const read = readOfflineBarcode(expected.barcode, expected.formats);
        assert.equal(read.item, expected.item, expected.barcode);
        assert.equal(Number(read.quantity), Number(expected.quantity), expected.barcode);
        assert.equal(read.price, expected.price, expected.barcode);
    });
});

test('writes and reads amounts the way the shop does', () => {
    const local = shop();
    assert.equal(local.currency('1234567.5'), 'Rs1,234,567.50');
    assert.equal(local.currency('-0.40'), '-Rs0.40');
    assert.equal(local.read('1,250.5'), '1250.50');
    assert.equal(local.read(' 1000 '), '1000.00');
    ['', 'abc', '-5', '1.234', '1e5', '.'].forEach((text) => assert.equal(local.read(text), null, text));

    const german = shop({number: {decimal: ',', group: '.', prefix: '', suffix: ' €'}});
    assert.equal(german.currency('1234.5'), '1.234,50 €');
    assert.equal(german.read('1.234,5'), '1234.50');
});

test('an amount buys whole pieces, and kits multiply their parts', () => {
    assert.equal(Number(shop({quantity_decimals: 3}).pieces('500.00', '320.00')), 1.562);
    assert.equal(shop().pieces('500.00', '1.00'), '500');
    assert.equal(shop().pieces('0.50', '1.00'), '0');
    assert.equal(Number(shop().multiply('0.250', '3')), 0.75);
});

test('an empty cart costs nothing', () => {
    assert.equal(shop().totals([]).payable, '0.00');
});

test('the same item is one line, unless it costs something else or stands alone', () => {
    const line = (changes = {}) => ({item_id: 1, quantity: '1', price: '50.00', discount: '0', discount_type: 0, taxes: [], ...changes});
    const merged = (...lines) => Array.from(shop().merge(lines), (sold) => [sold.item_id, Number(sold.quantity)]);
    const first = line();
    assert.deepEqual(merged(first, line({item_id: 2}), line({quantity: '1.125', price: '50'})), [[1, 2.125], [2, 1]]);
    assert.equal(first.quantity, '1');
    [{price: '40.00'}, {discount: '5'}, {hidden: true}, {single: true}, {separate: true}, {barcode: '20'}].forEach((other) => {
        assert.equal(merged(line(), line(other)).length, 2, JSON.stringify(other));
    });
});
