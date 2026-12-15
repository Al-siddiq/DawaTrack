import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';

const read = path => readFileSync(new URL('../../' + path, import.meta.url), 'utf8');
for (const module of ['admin/app.js', 'api/phase-one.js', 'components/owner-panel.js']) {
    assert.equal(read('resources/js/' + module), read('public/assets/js/' + module));
}
const admin = read('resources/js/admin/app.js');
const methods = admin.slice(admin.indexOf('function accessText('), admin.indexOf('async function lifecycle('));
assert.ok(methods.includes('async function subscriptionAction('));
const calls = [];
const form = { operation: 'UPGRADE', plan_code: 'GROWTH', start_mode: 'NOW', reason: 'Requested by Owner' };
const context = {
    tenant: { public_id: 'business', shop_name: 'Test Shop' },
    can: permission => permission === 'platform.subscriptions',
    blocked: { value: false }, page: { value: 'plans' },
    operationForm: () => form, operationForms: { business: form },
    error: { value: '' }, notice: { value: '' }, operationsGeneration: 1,
    operationsPagination: { value: { page: 1 } }, planDetails: {},
    run: async work => work(),
    phaseOneApi: {
        previewSubscription: async (id, values) => {
            calls.push('preview');
            assert.equal(id, 'business');
            assert.equal(values.confirmed, undefined);
            return { data: { plan: 'Growth', review: 'snapshot', access_now: 'READ_ONLY', access_at_start: 'FULL',
                amount: '10000.00', currency: 'NGN', active_staff: 2, limit: 5, ends_at: '2030-01-01' } };
        },
        subscriptionAction: async (id, values) => {
            calls.push('save');
            assert.equal(values.review, 'snapshot');
            assert.equal(values.confirmed, true);
        },
    },
    confirmation: { ask: async ({ message }) => {
        calls.push('confirm');
        assert.match(message, /NGN 10000.00/);
        assert.match(message, /2 of 5/);
        assert.match(message, /View saved records only/);
        return false;
    } },
    loadOperations: async () => calls.push('refresh'),
};
const exercise = () => runInNewContext(methods + '\nsubscriptionAction(tenant)', context);
await exercise();
assert.deepEqual(calls.splice(0), ['preview', 'confirm']);
context.confirmation.ask = async () => { form.reason = 'Changed during confirmation'; return true; };
await exercise();
assert.deepEqual(calls.splice(0), ['preview']);
context.confirmation.ask = async () => true;
await exercise();
assert.deepEqual(calls.splice(0), ['preview', 'save', 'refresh']);
context.blocked.value = true;
await exercise();
assert.equal(calls.length, 0);
context.blocked.value = false;
context.can = () => false;
await exercise();
assert.equal(calls.length, 0);
console.log('PASS: WP3 preview, cancellation, changed input, confirmation, offline and permission guards, asset parity.');
