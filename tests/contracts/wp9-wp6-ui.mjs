import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';

const read = path => readFileSync(new URL('../../' + path, import.meta.url), 'utf8');
for (const file of ['admin/app.js', 'components/audit-panel.js', 'api/phase-one.js']) {
    assert.equal(read('resources/js/' + file), read('public/assets/js/' + file));
}
const source = read('resources/js/components/audit-panel.js');
const routes = read('app/Config/Routes.php').split('\n').filter(line => line.includes('platform/audit-events'));
assert.equal(routes.length, 5);
for (const route of routes) {
    assert.ok(route.includes(route.includes('support/') ? "platformAdmin:platform.audit_support'" : "platformAdmin:platform.audit'"));
}
assert.doesNotMatch(source, /localStorage|sessionStorage|indexedDB/);
const state = { now: 1000, timer: null, exits: [] };
const scope = {
    tenant_public_id: 'tenant', shop_public_id: 'shop', access_id: 'entry',
    purpose: 'AUDIT_DIAGNOSTIC_READ', remaining_seconds: 30,
};
const environment = {
    Date: { now: () => state.now },
    setInterval: callback => { state.timer = callback; return 1; },
    clearInterval: () => { state.timer = null; },
    phaseOneApi: {
        exitSupport: async id => { state.exits.push(id); },
        platformAudit: async () => ({ data: { events: [] } }),
    },
    URLSearchParams, message: error => error.message,
    window: { Vue: { ref: value => ({ value }), reactive: value => value, onMounted() {}, onUnmounted() {} } },
};
const code = source.slice(source.indexOf('const { ref'), source.indexOf('    function filterForm()'))
    .replace('export const AuditPanel', 'const AuditPanel');
const component = runInNewContext(code + `
    return { bind, support, view, events, selected, filters, error, nextCursor, exitSupport, openDetail };
  }
};
AuditPanel.setup({mode:"platform", canPlatform:true, canSupport:true, tenants:[]});`, environment);
function start() {
    component.view.value = 'support';
    Object.assign(component.support, { tenant_public_id: 'tenant', shop_public_id: 'shop', reason: 'private' });
    assert.equal(component.bind(scope, state.now), true);
    component.events.value = [{ public_id: 'event' }];
    component.filters.actor = 'operator';
}
start();
state.now += 15000;
component.bind(scope, state.now);
state.now += 15001;
state.timer();
assert.equal(component.support.access_id, '');
assert.equal(component.support.reason, '');
assert.equal(component.filters.actor, '');
assert.equal(component.events.value.length, 0);
start();
let finish;
environment.phaseOneApi.supportAuditDetail = () => new Promise(resolve => { finish = resolve; });
const pending = component.openDetail({ public_id: 'event' });
await component.exitSupport();
finish({ data: { support: scope, event: { public_id: 'late' } } });
await pending;
assert.deepEqual(state.exits, ['entry']);
assert.equal(component.selected.value, null);
assert.equal(component.view.value, 'normal');
start();
assert.equal(component.bind({ ...scope, shop_public_id: 'other' }, state.now), false);
assert.equal(component.events.value.length, 0);
console.log('PASS: expiry, no extension, exit, late reply, scope mismatch, route permissions and asset parity.');
