import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { nextStep, watchStatus } from '../../resources/js/shared/sync-status.js';

const read = path => readFileSync(new URL('../../' + path, import.meta.url), 'utf8');
for (const path of ['js/shared/sync-status.js', 'js/shared/local-work.js', 'js/shared/operation-sender.js',
    'js/shared/download.js', 'js/components/exception-review.js', 'js/components/devices-panel.js',
    'js/admin/platform-access-panel.js', 'pwa/unlock.js', 'pwa/locked.html', 'pwa/locked.css']) {
    assert.equal(read('resources/' + path), read('public/assets/' + path));
}
assert.ok(read('public/service-worker.js').includes('/assets/js/shared/sync-status.js'));
assert.match(nextStep({ state: 'UNCERTAIN' }), /Do not enter it again/);
assert.match(nextStep({ code: 'DEBT_REVIEW_STALE' }), /already be paid/);
assert.match(nextStep({ code: 'SALE_PRICE_PERMISSION_REQUIRED' }), /owner/);
assert.match(nextStep({ decision: 'MATCH' }), /No new money/);

class Node {
    children = [];
    textContent = '';
    append(...items) { this.children.push(...items); }
    prepend(item) { this.children.unshift(item); }
    replaceChildren(...items) { this.children = items; }
    setAttribute() {}
    text() { return [this.textContent, ...this.children.map(child => child.text())].join(' '); }
}
globalThis.document = { createElement: () => new Node(), createDocumentFragment: () => new Node() };
globalThis.window = new EventTarget();
if (!globalThis.navigator) globalThis.navigator = { onLine: false };
const root = new Node(), controller = new AbortController();
const work = { activity: async () => ({
    asOf: '2026-12-31T00:00:00Z', ack: true, partial: true, other: true, waiting: 1, refreshing: 2,
    totals: [['CASH','5.00']], cards: [
        { state: 'BLOCKED' }, { state: 'REJECTED' }, { decision: 'DISMISS' }, { state: 'UNCERTAIN' },
    ],
}) };
let attempts = 0;
await watchStatus(root, work, controller.signal, manual => { assert.equal(manual, true); attempts++; });
for (const message of ['incomplete', 'confirm the download', 'original user', 'Pending change only · Cash ₦5.00',
    'Rejected', 'Blocked', 'Need checking · 2', 'closed without posting', '2 confirmed']) assert.ok(root.text().includes(message));
assert.doesNotMatch(root.text(), /up to date/i);
await root.children[0].onclick();
assert.equal(attempts, 1);
controller.abort();
assert.equal(root.text(), '');
console.log('WP9 status, original retry, lock cleanup and asset parity passed.');
