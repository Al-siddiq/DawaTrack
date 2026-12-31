import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { effects, permitted } from '../../resources/js/shared/working-balances.js';
import { number } from '../../resources/js/shared/trading.js';

const read = path => readFileSync(new URL('../../' + path, import.meta.url), 'utf8');
for (const file of ['shared/movements.js', 'shared/trading.js', 'shared/local-work.js', 'components/local-trading.js',
    'components/intakes-panel.js', 'components/products-panel.js', 'components/financial-movements-panel.js']) {
    assert.equal(read('resources/js/' + file), read('public/assets/js/' + file));
}
assert.ok(read('public/service-worker.js').includes('/assets/js/shared/movements.js'));

const staff = { owner: false, permissions: ['inventory.view', 'inventory.intake', 'inventory.adjust', 'financial.view', 'financial.record'] };
const owner = { ...staff, owner: true };
const stock = { product_public_id: 'rice', observed_unit: 'bag', quantity: number('0.0001', 4) };
assert.throws(() => number('1.00001', 4));
assert.throws(() => number('25.101'));
assert.equal(number('9007199254740993.01'), '9007199254740993.01');
const intake = { type: 'intake.receive', payload: { intake_kind: 'RECEIPT',
    items: [{ ...stock, unit_cost: number('123.456789', 6) }, { ...stock, quantity: '2.0000', unit_cost: '0.000000' }] } };
assert.deepEqual(effects(intake), [
    { kind: 'stock', id: 'rice', delta: '0.0001' }, { kind: 'stock', id: 'rice', delta: '2.0000' },
]);
assert.throws(() => effects({ ...intake, payload: { ...intake.payload, intake_kind: 'OPENING' } }));
assert.equal(permitted('intake.receive', owner, { stock: true }), false);
assert.equal(permitted('stock.remove', staff, { cash: true }), true);
assert.equal(permitted('stock.remove', owner, { stock: true }), false);
for (const movement_type of ['DAMAGED', 'EXPIRED', 'OWNER_WITHDRAWAL', 'MISSING_LOSS', 'CORRECTION']) {
    const command = { type: 'stock.remove', payload: { ...stock, movement_type, reason: 'Test' } };
    if (['MISSING_LOSS', 'CORRECTION'].includes(movement_type)) assert.throws(() => effects(command));
    else assert.deepEqual(effects(command), [{ kind: 'stock', id: 'rice', delta: '-0.0001' }]);
}
for (const type of ['money.expense', 'money.withdraw', 'money.introduce']) {
    assert.equal(permitted(type, staff, {}), type === 'money.expense');
    assert.equal(permitted(type, owner, {}), true);
    assert.equal(permitted(type, owner, { cash: true }), false);
    for (const channel of ['CASH', 'TRANSFER']) {
        assert.deepEqual(effects({ type, payload: { channel, amount: '25.10', description: 'Test' } }),
            [{ kind: 'money', id: channel, delta: type === 'money.introduce' ? '25.10' : '-25.10' }]);
    }
}
console.log('PASS WP8 exact inputs, permissions, controls, effects, redaction and assets.');
