const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const context = { window: {} };
vm.runInNewContext(fs.readFileSync('public/js/ai_chat_history.js', 'utf8'), context);
const createHistory = context.window.createAiChatHistory;
const day = 24 * 60 * 60 * 1000;

function storage() {
    const data = new Map();
    return {
        getItem: (key) => data.get(key) ?? null,
        setItem: (key, value) => data.set(key, value),
        removeItem: (key) => data.delete(key)
    };
}

test('retains history across instances and isolates employee keys', () => {
    const store = storage();
    const first = createHistory(store, 'user-1', () => day);
    first.add('Hello', 'Hi');
    assert.equal(createHistory(store, 'user-1', () => day).read()[0].reply, 'Hi');
    assert.equal(createHistory(store, 'user-2', () => day).read().length, 0);
});

test('removes exchanges exactly 24 hours old', () => {
    const store = storage();
    let now = day;
    const history = createHistory(store, 'user', () => now);
    history.add('Old', 'Response');
    now += day - 1;
    assert.equal(history.read().length, 1);
    now += 1;
    assert.equal(history.read().length, 0);
    assert.equal(store.getItem('user'), null);
});

test('limits saved exchanges and clears the stored conversation', () => {
    const store = storage();
    const history = createHistory(store, 'user', () => day);
    for (let i = 0; i < 55; i++) history.add(String(i), 'Response');
    assert.equal(history.read().length, 50);
    assert.equal(history.read()[0].user, '5');
    history.clear();
    assert.equal(store.getItem('user'), null);
});

test('keeps the current conversation in memory when storage is unavailable', () => {
    const blocked = { getItem() { throw new Error('blocked'); } };
    const history = createHistory(blocked, 'user', () => day);
    history.add('Hello', 'Hi');
    assert.equal(history.read()[0].reply, 'Hi');
});

test('preserves separate chats, migrates old history, and expires each exchange', () => {
    const store = storage();
    let now = day;
    store.setItem('user', JSON.stringify([{ time: now, user: 'Legacy', reply: 'Answer' }]));
    const history = createHistory(store, 'user', () => now);
    assert.equal(history.read()[0].user, 'Legacy');
    const legacyId = history.active();
    history.newChat();
    assert.equal(history.read().length, 0);
    now += 1000;
    history.add('Second', 'Reply');
    const secondId = history.active();
    assert.equal(history.list().length, 2);
    history.select(legacyId);
    assert.equal(history.read()[0].user, 'Legacy');
    now = day * 2;
    assert.equal(history.list().length, 1);
    history.select(secondId);
    assert.equal(history.read()[0].user, 'Second');
    history.clear();
    assert.equal(history.list().length, 0);
});

test('renames a conversation and retains navigation hints', () => {
    const store = storage();
    const history = createHistory(store, 'user', () => day);
    history.add('Receipt question', 'Answer', ['Open Sales.']);
    history.rename('Receipts');
    const restored = createHistory(store, 'user', () => day);
    assert.equal(restored.list()[0].title, 'Receipts');
    assert.equal(restored.read()[0].navigation[0], 'Open Sales.');
});

test('stores the figures behind an answer with the names for its codes', () => {
    const store = storage();
    const history = createHistory(store, 'user', () => day);
    history.add('Top customer?', 'CUST-12 bought most.', [], 7, [], [{ title: 'Customers', rows: [['Jane', '210']] }], { 'CUST-12': 'Jane' });
    history.add('How?', 'Answer');
    const [figures, help] = createHistory(store, 'user', () => day).read();
    assert.equal(figures.reply, 'CUST-12 bought most.');
    assert.equal(figures.figures[0].rows[0][1], '210');
    assert.equal(figures.names['CUST-12'], 'Jane');
    assert.equal('figures' in help, false);
});

test('stores request feedback and related screen references', () => {
    const store = storage();
    const history = createHistory(store, 'user', () => day);
    history.add('How?', 'Answer', [], 42, [{ label: 'Sales', url: '/sales' }]);
    history.rate(42, -1);
    const entry = createHistory(store, 'user', () => day).read()[0];
    assert.equal(entry.rating, -1);
    assert.equal(entry.references[0].url, '/sales');
});
