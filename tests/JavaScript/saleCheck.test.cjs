const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const context = {window: {}};
vm.runInNewContext(fs.readFileSync('public/js/sale_check.js', 'utf8'), context);
const createSaleCheck = context.window.createSaleCheck;

function setup(answer) {
    const data = new Map();
    const storage = {
        getItem: (key) => data.get(key) ?? null,
        setItem: (key, value) => data.set(key, value),
        removeItem: (key) => data.delete(key),
    };
    const asked = [];
    const shown = [];
    const ask = async (uuid) => {
        asked.push(uuid);
        if (answer instanceof Error) {
            throw answer;
        }
        return answer;
    };
    return {data, asked, shown, check: createSaleCheck(storage, 'k', ask, (value) => shown.push(value))};
}

const form = (action, uuid) => ({action, elements: {namedItem: () => (uuid === null ? null : {value: uuid})}});
const COMPLETE = 'https://shop.example/sales/complete';

test('shows a sale that was saved, once', async () => {
    const t = setup({saved: true, message: 'POS 5'});
    t.check.submitting(form(COMPLETE, 'a'));
    await t.check.check('b');
    await t.check.check('b');
    assert.deepEqual(t.asked, ['a']);
    assert.equal(t.shown.length, 1);
});

test('says nothing when the sale was not saved', async () => {
    const t = setup({saved: false});
    t.check.submitting(form(COMPLETE, 'a'));
    await t.check.check('b');
    assert.equal(t.shown.length, 0);
    assert.equal(t.data.size, 0);
});

test('does not ask while the same sale is still open', async () => {
    const t = setup({saved: true});
    t.check.submitting(form(COMPLETE, 'a'));
    await t.check.check('a');
    assert.deepEqual(t.asked, []);
    assert.equal(t.data.size, 0);
});

test('keeps the ID while the server cannot be reached', async () => {
    const t = setup(new Error('offline'));
    t.check.submitting(form(COMPLETE, 'a'));
    await t.check.check('b');
    assert.equal(t.data.get('k'), 'a');
    assert.equal(t.shown.length, 0);
});

test('ignores other forms', async () => {
    const t = setup({saved: true});
    t.check.submitting(form('https://shop.example/sales/cancel', 'a'));
    t.check.submitting(form(COMPLETE, null));
    await t.check.check('b');
    assert.deepEqual(t.asked, []);
});

test('works without storage', async () => {
    const check = createSaleCheck(null, 'k', async () => ({saved: true}), () => assert.fail());
    check.submitting(form(COMPLETE, 'a'));
    await check.check('b');
});
