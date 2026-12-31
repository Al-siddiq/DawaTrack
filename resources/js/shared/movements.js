import { field, number } from './trading.js';
import { decimal, units } from './working-balances.js';

const titles = {
    'intake.receive': 'Receive stock',
    'stock.remove': 'Remove stock',
    'money.expense': 'Record shop expense',
    'money.withdraw': 'Owner takes money out',
    'money.introduce': 'Owner adds money',
};
const reasons = { DAMAGED: 'Damaged', EXPIRED: 'Expired', OWNER_WITHDRAWAL: 'Owner took stock' };
const channelName = channel => channel === 'CASH' ? 'Cash' : 'Transfer';
const sign = type => type === 'money.introduce' ? '+' : '−';

function positive(input, scale) {
    const value = number(input.value, scale);
    units(value, scale, true);
    return value;
}

function optional(input, key) {
    return input.value.trim() ? { [key]: input.value.trim() } : {};
}

// Use the same local confirmation in the signed-in dialog and the locked shell.
export async function movements(root, session, refresh = () => {}, mode = '') {
    const { work } = session;
    const { types, rows } = await work.movementHistory();
    const enabled = types.filter(type => !mode || type === mode || (mode === 'money' && type.startsWith('money.')));
    const products = new Map();
    if (enabled.some(type => !type.startsWith('money.'))) {
        let after = '';
        for (;;) {
            const { items } = await work.records('product', after);
            for (const item of items) products.set(item.id, item);
            if (items.length < 50) break;
            after = items.at(-1).id;
        }
    }
    const box = document.createElement('div');
    const error = document.createElement('p');
    error.setAttribute('role', 'alert');
    const reset = () => { box.replaceChildren(); error.textContent = ''; };
    const say = (text, tag = 'p') => {
        const el = document.createElement(tag);
        el.textContent = text;
        box.append(el);
        return el;
    };
    const button = (text, run) => {
        const el = say(text, 'button');
        el.type = 'button';
        el.className = 'ui-button me-2 mb-2';
        el.onclick = async () => {
            if (box.inert) return;
            box.inert = true;
            error.textContent = '';
            try { await run(); }
            catch (e) { error.textContent = e.name === 'Error' ? e.message : 'Check saved records before trying again.'; }
            finally { box.inert = false; }
        };
    };
    const textField = (title, max, value) => {
        const input = field(box, title, 'text', value);
        input.maxLength = max;
        return input;
    };
    const reload = () => movements(root, session, refresh, mode);
    const lineLabel = line => (products.get(line.product_public_id)?.name ?? line.product_public_id) +
        ' · ' + line.quantity + ' ' + line.observed_unit;
    const productField = id => field(box, 'Product', [...products.values()].map(p =>
        [p.id, p.name + ' · ' + p.unit + ' · ' + p.id.slice(-6)]), id);
    function stockLine(pick, qty) {
        const item = products.get(pick.value);
        return { product_public_id: item.id, observed_unit: item.unit, quantity: positive(qty, 4),
            ...(item.version ? { observed_version: item.version } : {}) };
    }

    function review(type, payload, lines, edit) {
        reset();
        say('Check before saving', 'h2');
        say(titles[type]);
        for (const line of lines) say(line);
        let draft;
        button('Change details', edit);
        button('Confirm and save', async () => {
            draft ??= await work.saveDraft([{ type, payload }]);
            const slip = await work.confirm(draft);
            reset();
            say('Saved on this phone. Check the result before entering another record.');
            say('Local reference ' + slip.reference);
            button('View saved activity', reload);
            await refresh();
        });
    }

    function receive(p = {}) {
        reset();
        say(titles['intake.receive'], 'h2');
        const reference = textField('Delivery reference (optional)', 100, p.reference);
        const notes = textField('Notes (optional)', 1000, p.notes);
        const items = [...(p.items ?? [])];
        const list = say('', 'div');
        function draw() {
            list.replaceChildren();
            items.forEach((line, index) => {
                const remove = document.createElement('button');
                remove.type = 'button';
                remove.textContent = 'Remove ' + lineLabel(line);
                remove.onclick = () => { items.splice(index, 1); draw(); };
                list.append(remove);
            });
        }
        draw();
        const product = productField();
        const qty = field(box, 'Quantity received', 'decimal', '1');
        const cost = field(box, 'Cost per unit ₦', 'decimal');
        button('Add delivery item', () => {
            if (items.length >= 200) throw Error('Save up to 200 items in one delivery.');
            const line = { ...stockLine(product, qty), unit_cost: number(cost.value, 6) };
            decimal((units(line.quantity, 4) * units(line.unit_cost, 6) + 50000000n) / 100000000n, 2);
            items.push(line);
            cost.value = '';
            qty.value = '1';
            draw();
        });
        button('Review delivery', () => {
            if (!items.length || cost.value) throw Error('Add the delivery item before reviewing.');
            const payload = { intake_kind: 'RECEIPT', items, ...optional(reference, 'reference'), ...optional(notes, 'notes') };
            review('intake.receive', payload, [payload.reference, payload.notes,
                ...items.map(line => lineLabel(line) + ' at ₦' + line.unit_cost + ' each'),
                'Stock will increase. This does not record a payment.'].filter(Boolean), () => receive(payload));
        });
        button('Cancel', reload);
    }

    function remove(p = {}) {
        reset();
        say('Remove stock', 'h2');
        const product = productField(p.product_public_id);
        const qty = field(box, 'Quantity removed', 'decimal', p.quantity ?? '1');
        const kind = field(box, 'What happened?', Object.entries(reasons), p.movement_type);
        const reason = textField('Reason', 500, p.reason);
        button('Review removal', () => {
            if (!reason.value.trim()) throw Error('Explain why stock was removed.');
            const payload = { ...stockLine(product, qty), movement_type: kind.value, reason: reason.value.trim() };
            review('stock.remove', payload, [lineLabel(payload), reasons[kind.value], payload.reason,
                'Stock will decrease. The money balance will stay the same.'], () => remove(payload));
        });
        button('Cancel', reload);
    }

    function money(type, p = {}) {
        reset();
        say(titles[type], 'h2');
        const channel = field(box, 'Cash or transfer', [['CASH', 'Cash'], ['TRANSFER', 'Transfer']], p.channel);
        const amount = field(box, 'Amount ₦', 'decimal', p.amount);
        const reason = textField('What was the money for?', 300, p.description);
        const ref = textField('Reference (optional)', 120, p.external_reference);
        button('Review money record', () => {
            if (!reason.value.trim()) throw Error('Explain what the money was for.');
            const payload = { channel: channel.value, amount: positive(amount, 2), description: reason.value.trim(),
                ...optional(ref, 'external_reference') };
            review(type, payload, [channelName(payload.channel) + ' ' + sign(type) + '₦' + payload.amount,
                payload.description, payload.external_reference, payload.channel === 'TRANSFER'
                    ? 'Cash in the shop stays the same. Check the transfer with your bank.'
                    : 'This changes the cash in the shop.'].filter(Boolean), () => money(type, payload));
        });
        button('Cancel', reload);
    }

    if (!enabled.length) {
        root.textContent = mode ? 'No actions available. Check your access online.' : '';
        return;
    }
    say('Test shop · Stock and money', 'h2');
    say('Check and send saved records under Shop devices. Do not enter them twice.');
    for (const type of enabled) {
        if (type.startsWith('money.')) button(titles[type], () => money(type));
        else if (products.size) button(titles[type], type === 'intake.receive' ? receive : remove);
        else say('No saved products. Refresh your records online.');
    }
    button('Refresh saved activity', reload);
    for (const row of rows) {
        if (!enabled.includes(row.type)) continue;
        say((row.reason ? reasons[row.reason] : titles[row.type]) + ' · ' + row.time + ' UTC', 'h3');
        for (const line of row.stock) say(lineLabel(line));
        if (row.channel) say(channelName(row.channel) + ' ' + sign(row.type) + '₦' + row.amount);
        say('Local reference ' + row.id);
        say(row.decision ? 'Checked by the owner.' : !row.state ? 'Waiting for confirmation' : row.state === 'ACCEPTED'
            ? 'Confirmed · ' + row.reference : 'Needs checking online. Keep this record.');
    }
    root.replaceChildren(box, error);
}
