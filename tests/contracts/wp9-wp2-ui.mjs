import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';

const read = path => readFileSync(new URL('../../' + path, import.meta.url), 'utf8');
const admin = read('resources/js/admin/app.js');
assert.equal(admin, read('public/assets/js/admin/app.js'));

const context = {
    can: () => true, review: { value: null },
    result: { invitation_expires_at: 'previous expiry', sessions_revoked: false },
    step: {}, error: {}, notice: {}, form: {},
    run: async work => { await work(); },
    phaseOneApi: {
        onboard: async () => ({ data: { invitation_delivery_status: 'FAILED' } }),
        ownerReassign: async () => ({ data: { membership_status: "INVITED", new_owner_access_delivery_status: 'FAILED' } }),
        platformTenant: async () => ({ data: {} }),
    },
    tenantDetail: { value: { tenant: { public_id: 'test' }, primary_owner: { membership_status: 'ACTIVE' } } },
    ownerActionForm: { target_name: "", reason: 'Test transfer', target_email: 'owner@example.invalid' },
    confirmation: { ask: async () => true },
};

async function exercise(name, next) {
    const start = admin.indexOf('async function ' + name + '(');
    const end = admin.indexOf(next, start);
    assert.ok(start >= 0 && end > start);
    await runInNewContext(admin.slice(start, end) + '\n' + name + '()', context);
}

context.phaseOneApi.checkOnboarding = async () => ({ data: { ready: false, tenant_public_id: 'saved' } });
await exercise('reviewOnboarding', 'async function onboard');
assert.equal(context.review.value.tenant_public_id, 'saved');
await exercise('onboard', 'async function domainAction');
assert.equal(context.step.value, 2);
context.phaseOneApi.checkOnboarding = async () => ({ data: { ready: true } });
await exercise('reviewOnboarding', 'async function onboard');
await exercise('onboard', 'async function domainAction');
assert.equal(context.step.value, 3);
assert.deepEqual(Object.keys(context.result), ['invitation_delivery_status']);
await exercise('ownerReassignAction', 'function tenantDetailView');
assert.match(context.error.value, /current Owner still has access/);
assert.equal(context.ownerActionForm.target_email, 'owner@example.invalid');
assert.doesNotMatch(admin, /Ownership was transferred|Confirm Owner transfer/);
assert.match(admin, /Owner must set a new password/);
