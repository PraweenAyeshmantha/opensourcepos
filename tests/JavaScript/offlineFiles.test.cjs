const test = require('node:test');
const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const fs = require('node:fs');

const DIRECTORY = 'public/js/offline/';
const LIBRARY = 'app/Libraries/OfflinePriceList.php';

test('OfflinePriceList::FILES_VERSION names the current files', () => {
    const hash = crypto.createHash('sha256');
    fs.readdirSync(DIRECTORY).sort().forEach((name) => hash.update(name + '\n' + fs.readFileSync(DIRECTORY + name, 'utf8').replace(/\r\n/g, '\n')));
    const expected = hash.digest('hex').slice(0, 12);
    const version = /FILES_VERSION = '([^']*)'/.exec(fs.readFileSync(LIBRARY, 'utf8'))[1];
    assert.equal(version, expected, 'A file in ' + DIRECTORY + ' changed. Set FILES_VERSION in ' + LIBRARY + ' to ' + expected);
});

test('the worker keeps every file the offline page uses', () => {
    const worker = fs.readFileSync(DIRECTORY + 'worker.js', 'utf8');
    const page = fs.readFileSync(DIRECTORY + 'screen.html', 'utf8');
    const used = Array.from(page.matchAll(/(?:src|href)="js\/offline\/([^"]+)"/g), (match) => match[1]);
    assert.ok(used.length >= 4);
    used.concat('screen.html').forEach((name) => assert.ok(worker.includes("'" + name + "'"), name));
});
