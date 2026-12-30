// Fixed-point facts only. No browser floating-point arithmetic for money or stock.
const rules = {
    'sale.complete': ['sale.view', 'sale.record'],
    'customer.credit_create': ['customer.view', 'customer.manage'],
    'debt.collect': ['customer.view', 'debt.view', 'debt.payment.record'],
    'intake.receive': ['inventory.intake'],
    'stock.remove': ['inventory.adjust'],
    'money.expense': ['financial.view', 'financial.record'],
    'money.withdraw': ['financial.view', 'financial.record'],
    'money.introduce': ['financial.view', 'financial.record'],
};

export function requireFact(condition) {
    if (!condition) throw Error('Check the details and your access before saving.');
}

export function units(text, scale, positive = false) {
    const pattern = new RegExp('^(0|[1-9][0-9]{0,' + (18 - scale) + '})\\.[0-9]{' + scale + '}$');
    requireFact(typeof text === 'string' && pattern.test(text));
    const value = BigInt(text.replace('.', ''));
    requireFact(!positive || value > 0n);
    return value;
}

export function decimal(value, scale) {
    const digits = (value < 0n ? -value : value).toString().padStart(scale + 1, '0');
    requireFact(digits.length <= 19);
    return (value < 0n ? '-' : '') + digits.slice(0, -scale) + '.' + digits.slice(-scale);
}

export function permitted(type, rights, guards) {
    const allowed = Object.hasOwn(rules, type) && rules[type].every(code => rights.permissions.includes(code));
    if (!allowed || (['money.withdraw', 'money.introduce'].includes(type) && !rights.owner)) return false;
    if (guards.stock && ['sale.complete', 'intake.receive', 'stock.remove'].includes(type)) return false;
    if (guards.cash && !['intake.receive', 'stock.remove'].includes(type)) return false;
    return true;
}

// Store the smallest projection possible. Never put costs or contact details in effects.
export function effects(command) {
    const { type, payload: p } = command;
    const result = [];
    function add(kind, id, amount, scale) {
        requireFact(typeof id === 'string' && id.length > 0);
        if (amount) result.push({ kind, id, delta: decimal(amount, scale) });
    }
    if (type === 'customer.credit_create') {
        requireFact(p.display_name?.trim() && p.linked_sale_operation_id);
        result.push({ kind: 'customer', id: command.resource_id, name: p.display_name });
    } else if (type === 'sale.complete' || type === 'intake.receive') {
        const sale = type === 'sale.complete';
        requireFact(Array.isArray(p.items) && p.items.length && (sale || p.intake_kind === 'RECEIPT'));
        let total = 0n;
        for (const line of p.items) {
            const quantity = units(line.quantity, 4, true);
            add('stock', line.product_public_id, sale ? -quantity : quantity, 4);
            if (sale) total += (quantity * units(line.unit_selling_price, 2) + 5000n) / 10000n;
            else units(line.unit_cost, 6);
        }
        if (sale) {
            decimal(total, 2);
            const cash = units(p.cash_amount, 2), transfer = units(p.transfer_amount, 2);
            const credit = total - cash - transfer;
            requireFact(credit >= 0n && (!credit || p.customer_public_id) && (!p.due_date || credit));
            add('money', 'CASH', cash, 2);
            add('money', 'TRANSFER', transfer, 2);
            if (credit) {
                add('debt', p.customer_public_id, credit, 2);
                result.push({ kind: 'bill', id: command.operation_id, delta: decimal(credit, 2), origin: true });
            }
        }
    } else if (type === 'stock.remove') {
        requireFact(['DAMAGED', 'EXPIRED', 'OWNER_WITHDRAWAL'].includes(p.movement_type) && p.reason?.trim());
        add('stock', p.product_public_id, -units(p.quantity, 4, true), 4);
    } else {
        requireFact(['CASH', 'TRANSFER'].includes(p.channel));
        const amount = units(p.amount, 2, true);
        if (type === 'debt.collect') {
            requireFact(['OLDEST_FIRST', 'EXPLICIT'].includes(p.allocation_mode));
            let applied = 0n;
            const seen = new Set();
            for (const bill of p.reviewed_bills) {
                requireFact(Boolean(bill.sale_operation_id) !== Boolean(bill.receivable_public_id));
                const id = bill.sale_operation_id || bill.receivable_public_id;
                requireFact(!seen.has(id));
                seen.add(id);
                const part = units(bill.applied_amount, 2);
                applied += part;
                add('bill', id, -part, 2);
            }
            requireFact(applied === amount);
            add('debt', p.customer_public_id, -amount, 2);
        } else {
            requireFact(['money.expense', 'money.withdraw', 'money.introduce'].includes(type) && p.description?.trim());
        }
        add('money', p.channel, ['money.expense', 'money.withdraw'].includes(type) ? -amount : amount, 2);
    }
    return result;
}
