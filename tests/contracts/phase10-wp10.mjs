import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const read = path => readFileSync(new URL('../../' + path, import.meta.url), 'utf8');
for (const path of ['js/shared/count-sheets.js','js/shared/offline-trust.js','js/shared/download.js',
    'js/shared/local-work.js','js/components/cash-controls-panel.js','js/components/physical-counts.js',
    'js/components/offline-pin.js','pwa/unlock.js','pwa/locked.html']) {
    assert.equal(read('resources/' + path), read('public/assets/' + path));
}
assert.ok(read('public/service-worker.js').includes('/assets/js/shared/count-sheets.js'));
const sql = read('docs/database/sql/phase-10/20261231_110000_count_holds.sql').trim().slice(0,-1);
assert.ok(read('app/Database/Migrations/2026-12-31-110000_AddCountHolds.php').includes(sql));

// Exercise real encryption and count rules with a small store adapter. Browser tests cover Dexie transactions.
const records = new Map();
const device = crypto.randomUUID(), profile = crypto.randomUUID(), item = crypto.randomUUID();
let hold = { device, cycle: 'first' };
const now = Date.now();
globalThis.BroadcastChannel = undefined;
globalThis.location = { origin:'https://test.example' };
globalThis.window = globalThis;
globalThis.Dexie = class {
    static waitFor(value) { return value; }
    version() { return { stores() { return { upgrade() {} }; } }; }
    on() {}
    transaction(...args) { return args.at(-1)(); }
    profiles = { get:async () => ({ marker:'test', server:now, anchor:now, last:now }), update:async () => {} };
    recovery = { where:() => ({ equals:() => ({ count:async () => 0 }) }) };
    countHolds = { get:async () => hold };
    countSheets = {
        get:async ([,key]) => records.get(key),
        put:async row => records.set(row.revision,row),
        where:() => ({ equals:() => ({ toArray:async () => Array.from(records.values()) }) }),
    };
};
const { countBook } = await import('../../resources/js/shared/count-sheets.js');
const grant = { id:profile,device,marker:'test',rights:{permissions:['reconciliation.count']},
    until:new Date(now + 3600000).toISOString().slice(0,-1).replace('T',' ') };
const key = await crypto.subtle.generateKey({ name:'AES-GCM',length:256 },false,['encrypt','decrypt']);
const book = countBook({ grant,key },()=>true);
const data = { profile, device, id:crypto.randomUUID(), generation:crypto.randomUUID(), scope:'FULL',
    cutoff:'2026-12-31 00:00:00', revision:'a'.repeat(64), items:[{ id:item,name:'Rice',unit:'bag',expected_quantity:'500' }] };
await assert.rejects(book.install({ ...data,device:crypto.randomUUID() }));
await book.install(data);
const first = (await book.list())[0];
assert.deepEqual(first.items,[{ id:item,name:'Rice',unit:'bag' }]);
await assert.rejects(book.save(first,{ cash:'1.123' }));
await assert.rejects(book.save(first,{ [item]:'12.34567' }));
await assert.rejects(book.save(first,{ [crypto.randomUUID()]:'1' }));
await book.save(first,{ cash:'0',[item]:'12.0001' });
await assert.rejects(book.save(first,{ cash:'900' }));
assert.deepEqual(Object.keys(records.get(data.revision)),['profile','revision','box']);
await book.install(data);
const saved = (await book.list())[0];
assert.equal(saved.values.cash,'0');
await assert.rejects(book.upload(saved,async () => { throw Object.assign(Error(),{status:409}); }));
assert.equal((await book.list())[0].writable,false);
await book.install({ ...data,revision:'b'.repeat(64) });
assert.equal((await book.list()).length,2);
hold = { cycle:'next' };
assert.equal((await book.list()).length,0);
hold = null;
assert.ok((await book.list()).every(copy => !copy.writable));
assert.equal((await book.list()).find(copy => copy.revision === data.revision).values[item],'12.0001');
console.log('PASS physical count identity, storage, revisions, preservation, hold cycles and asset parity.');
