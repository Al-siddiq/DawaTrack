import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createHash } from 'node:crypto';
import { backendOnline, canSync, checkBackend, startConnectivity } from '../../resources/js/shared/connectivity.js';
import { apiRequest } from '../../resources/js/api/http-client.js';
import { operationSender } from '../../resources/js/shared/operation-sender.js';

// Isolated process with a virtual clock. Do not wait a minute between assertions.
const timers = new Map();
let next = 0;
globalThis.setTimeout = (fn, ms) => { timers.set(++next, { fn, ms }); return next; };
globalThis.clearTimeout = id => timers.delete(id);
function tick(ms) {
    const pair = [...timers].find(([,timer]) => timer.ms === ms);
    assert.ok(pair, 'Missing scheduled delay ' + ms);
    timers.delete(pair[0]);
    return pair[1].fn();
}
globalThis.window = Object.assign(new EventTarget(), { setTimeout, clearTimeout, location: { assign() {} } });
globalThis.document = Object.assign(new EventTarget(), { hidden: false, querySelector: () => null });
const events = [];
for (const name of ['dt:connected','dt:disconnected','dt:backend-ready']) {
    window.addEventListener(name, () => events.push(name));
}
let mode = 'ok', probes = 0, requests = 0;
const healthy = () => Response.json({ success:true, data:{ status:'ok' } });
const fail = status => Response.json({ success:false, error:{ code:'REFUSED' } }, { status });
const stall = signal => new Promise((_, reject) =>
    signal.addEventListener('abort', () => reject(signal.reason), { once:true }));
globalThis.fetch = async (url, options) => {
    if (url !== '/api/v1/health/live') {
        requests++;
        if (url === '/timeout') return stall(options.signal);
        if (url === '/lost') throw new TypeError('lost response');
        return url === '/ok' ? healthy() : fail(Number(url.slice(1)));
    }
    probes++;
    assert.equal(options.cache, 'no-store');
    assert.equal(options.credentials, 'omit');
    if (mode === 'stall') return stall(options.signal);
    if (mode === 'down') throw new TypeError('unreachable');
    if (mode === 'portal') return new Response('<html>Sign in</html>');
    return mode === 'ok' ? healthy() : fail(mode);
};
startConnectivity();
assert.equal(await checkBackend(), true);
assert.equal(probes, 1);
window.dispatchEvent(new Event('offline'));
window.dispatchEvent(new Event('online'));
await checkBackend();
assert.equal(probes, 2);
assert.deepEqual(events, []);
for (const status of [401,403,422,429,500,503]) {
    await assert.rejects(apiRequest('/' + status), e => e.status === status);
    assert.ok(backendOnline());
}
const caller = new AbortController();
const aborted = apiRequest('/timeout', { signal:caller.signal });
caller.abort();
await assert.rejects(aborted);
assert.equal(probes, 2);
const expired = apiRequest('/timeout');
tick(10000);
await assert.rejects(expired, e => e.code === 'REQUEST_TIMEOUT');
await checkBackend();
assert.equal(probes, 3);
mode = 'stall';
const stale = checkBackend();
await Promise.resolve();
await apiRequest('/ok');
assert.ok(await stale);
const stalled = tick(60000);
await Promise.resolve();
tick(5000);
assert.equal(await stalled, false);
mode = 'down';
for (const delay of [5000,10000,20000,30000,60000,60000]) assert.equal(await tick(delay), false);
assert.deepEqual(events, ['dt:disconnected']);
document.hidden = true;
document.dispatchEvent(new Event('visibilitychange'));
const before = probes;
window.dispatchEvent(new Event('online'));
assert.equal(probes, before);
assert.equal(timers.size, 0);
document.hidden = false;
mode = 'portal';
document.dispatchEvent(new Event('visibilitychange'));
assert.equal(await checkBackend(), false);
mode = 503;
assert.equal(await checkBackend(), false);
assert.ok(backendOnline());
assert.ok(!canSync());
assert.ok(!events.includes('dt:backend-ready'));
mode = 'ok';
await checkBackend();
assert.ok(canSync());
assert.equal(events.at(-1), 'dt:backend-ready');
mode = 'down';
const count = requests;
await assert.rejects(apiRequest('/lost', {method:'POST'}), e => e.code === 'NETWORK_ERROR');
await checkBackend();
assert.equal(requests, count + 1);
assert.ok(!backendOnline());
let negotiations = 0;
const controller = new AbortController();
const sender = operationSender({
    async negotiate() { negotiations++; },
    async claim() { return {stop:'empty'}; },
    async reportProgress() {},
}, controller.signal, () => {});
await assert.rejects(sender(true));
assert.equal(negotiations, 0);
mode = 'ok';
await sender(true);
assert.equal(negotiations, 1); // reconnect and manual wake shared one sender
mode = 'down';
await checkBackend();
mode = 'ok';
await checkBackend();
await new Promise(resolve => setImmediate(resolve));
assert.equal(negotiations, 2);
controller.abort();
assert.equal(requests, count + 1);

const read = file => readFileSync(new URL('../../public/' + file, import.meta.url));
const shell = JSON.parse(read('service-worker.js').toString().split('const SHELL = ')[1].split(';')[0]);
assert.ok(shell['/assets/js/shared/connectivity.js']);
for (const [path, digest] of Object.entries(shell)) {
    assert.equal('sha256-' + createHash('sha256').update(read(path.slice(1))).digest('base64'), digest, path);
}
console.log('PASS connectivity, backoff, timeout, suspension, errors, sender and offline asset integrity');
