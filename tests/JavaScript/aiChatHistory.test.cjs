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
