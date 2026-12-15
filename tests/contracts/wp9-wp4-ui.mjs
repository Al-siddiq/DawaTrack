import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';

const read = path => readFileSync(new URL('../../' + path, import.meta.url), 'utf8');
for (const module of ['admin/app.js', 'api/phase-one.js', 'components/owner-panel.js']) {
    assert.equal(read('resources/js/' + module), read('public/assets/js/' + module));
}
const challenge = text => text.slice(text.indexOf('async function issueChallenge'), text.indexOf('async function loadPage', text.indexOf('async function issueChallenge')));
assert.equal(challenge(read('resources/js/shop/app.js')), challenge(read('public/assets/js/shop/app.js')));
const admin = read('resources/js/admin/app.js');
const start = admin.indexOf('async function domainAction');
const method = admin.slice(start, admin.indexOf('\n    }', start) + 6);
const calls = [];
const context = {
    can: () => true, blocked: { value: false }, domainReason: { test: 'Reviewed' },
    domain: { public_id: 'test', hostname: 'custom.example', review: 'snapshot',
        is_primary: true, is_active: true, fallback_hostname: 'platform.example' },
    domainPage: { value: { page: 2 } }, run: work => work(),
    loadDomains: async page => calls.push(page),
    confirmation: { ask: options => { assert.match(options.message, /Restore platform\.example/); return false; } },
    phaseOneApi: { domainAction: (...args) => calls.push(args) },
};
const exercise = () => runInNewContext(method + '\ndomainAction(domain, "tls", false)', context);
await exercise();
assert.equal(calls.length, 0);
context.confirmation.ask = () => true;
await exercise();
assert.deepEqual(JSON.parse(JSON.stringify(calls)), [
    ['test', 'tls', { reason: 'Reviewed', review: 'snapshot', confirmed: true, ready: false }], 2,
]);
context.domainReason.test = 'Reviewed';
context.phaseOneApi.domainAction = () => { throw new Error('Lost reply'); };
await assert.rejects(exercise(), /Lost reply/);
assert.equal(calls.length, 3);
