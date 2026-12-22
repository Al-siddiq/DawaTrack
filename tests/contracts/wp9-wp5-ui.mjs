import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';

const read = path => readFileSync(new URL('../../' + path, import.meta.url), 'utf8');
for (const file of ['admin/app.js', 'admin/platform-access-panel.js', 'api/phase-one.js']) {
    assert.equal(read('resources/js/' + file), read('public/assets/js/' + file));
}
assert.match(read('resources/js/admin/app.js'), /can\("platform.tenants"\) && h\(PlatformAccessPanel/);
const routes = read('app/Config/Routes.php').split('\n').filter(line =>
    /PlatformOperationsController::(accessReview|revokeDevice|tenantLifecycle|shopLifecycle)/.test(line));
assert.equal(routes.length, 4);
for (const route of routes) assert.match(route, /platformAdmin:platform.tenants/);

const panel = read('resources/js/admin/platform-access-panel.js');
let mount, approved = false, lost = false;
const calls = [];
const row = {
    tenant_public_id: 'business', shop_public_id: 'shop', tenant_status: 'ACTIVE', shop_status: 'ACTIVE',
    version: 'review', history: [], history_page: 1, inventory: { pagination: { page: 1 }, devices: [
        { public_id: 'device', display_name: 'Shop phone', status: 'ACTIVE', updated_at: 'first' },
    ] },
};
const env = {
    window: { Vue: { h: (tag, props, children) => children ?? props,
        ref: value => ({ value }), onMounted: fn => { mount = fn; }, onUnmounted() {} } },
    action: (label, click, disabled) => ({ label, click, disabled }),
    field: (id, label, value, update) => ({ label, update }),
    facts: () => null, note: value => value, feedback: (error, notice) => [error, notice],
    managementLabel: value => value, message: failure => failure.message,
    phaseOneApi: {
        accessReview: async () => ({ data: row }),
        revokeDevice: async (...args) => { calls.push(args); if (lost) throw { status: 0 }; },
        tenantAction: async (...args) => { calls.push(args); },
    },
};
const { PlatformAccessPanel, availableActions, impact } = runInNewContext(
    panel.slice(panel.indexOf('const { h')).replaceAll('export ', '') +
    '\n({ PlatformAccessPanel, availableActions, impact })', env);
for (const status of ['CLOSED', 'ONBOARDING']) {
    assert.equal(availableActions({ ...row, tenant_status: status }).length, 0);
}
assert.match(impact('tenant.close', row), /cannot reopen/);
assert.match(impact('shop.reactivate', { ...row, tenant_status: 'SUSPENDED' }), /stays paused/);
const props = {
    tenant: { public_id: 'business', status: 'ACTIVE' }, shop: { public_id: 'shop', name: 'Shop', status: 'ACTIVE' },
    confirmAction: async options => { assert.match(options.message, /Operator reason/); return approved; },
    refreshDetail: async () => {},
};
const render = PlatformAccessPanel.setup(props);
await mount();
const items = () => render().flat(Infinity);
const find = label => items().find(item => item?.label === label);
find('Revoke device').click();
assert.ok(find('Review change').disabled);
find('Why is this change needed?').update('Operator reason');
await find('Review change').click();
assert.equal(calls.length, 0);
approved = true;
props.disabled = true;
await find('Review change').click();
assert.equal(calls.length, 0);
props.disabled = false;
lost = true;
await find('Review change').click();
assert.equal(calls.length, 1);
assert.equal(calls[0][1], 'device');
assert.equal(calls[0][2].expected_updated_at, 'first');
assert.equal(calls[0][2].confirmed, true);
assert.ok(items().some(item => typeof item === 'string' && item.includes('check the saved status')));
assert.equal(find('Revoke device'), undefined);
await find('Reload account and devices').click();
find('Pause business account').click();
find('Why is this change needed?').update('Operator reason');
await find('Review change').click();
assert.equal(calls[1][1], 'suspend');
assert.equal(calls[1][2].version, 'review');
console.log('PASS: permissions, asset parity, confirmation, offline, lost reply, reload and lifecycle.');
