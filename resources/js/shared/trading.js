import { decimal, effects, requireFact, units } from './working-balances.js';

export function field(root, title, options, value = '') {
    const label = document.createElement('label');
    label.className = 'd-block mb-2';
    label.textContent = title;
    const el = document.createElement(Array.isArray(options) ? 'select' : 'input');
    el.className = 'form-control';
    if (Array.isArray(options)) {
        for (const [id, name] of options) el.add(new Option(name, id));
    } else if (options === 'decimal') el.inputMode = options;
    else el.type = options;
    if (value !== '') el.value = value;
    label.append(el);
    root.append(label);
    return el;
}

export function number(text, scale = 2) {
    const [whole, fraction = ''] = text.trim().split('.');
    requireFact(/^\d+(\.\d+)?$/.test(text.trim()));
    const fixed = whole + '.' + fraction.padEnd(scale, '0');
    units(fixed, scale);
    return fixed;
}

function credit(payload) {
    return effects({ type: 'sale.complete', operation_id: 'preview', payload })
        .find(item => item.kind === 'debt')?.delta ?? '0.00';
}

// Same review and single local confirmation in the authenticated workspace and cold start shell.
export async function trading(root, session, refresh = () => {}, mode = '', customerId = '') {
    const { work, saved, grant } = session;
    const has = code => grant.rights.permissions.includes(code);
    const history = await work.tradeHistory();
    const { can, transactions, baskets } = history;
    async function all(kind) {
        const rows = [];
        if (!saved.kinds.includes(kind)) return rows;
        for (;;) {
            const { items } = await work.records(kind, rows.at(-1)?.id);
            rows.push(...items);
            if (items.length < 50) return rows;
        }
    }
    const products = new Map((await all('product')).map(item => [item.id, item]));
    const customers = await all('customer');
    const bills = await all('bill');
    if (can('debt.collect')) {
        for (const cmd of transactions) {
            if (cmd.type !== 'sale.complete' || cmd.covered || (cmd.result && cmd.result.state !== 'ACCEPTED')) continue;
            const amount = credit(cmd.payload);
            if (amount !== '0.00') bills.push({ id: cmd.operation_id, local: true, amount,
                customer: cmd.payload.customer_public_id, due_date: cmd.payload.due_date ?? null,
                adjustment_delta: '0.00', collected_amount: '0.00' });
        }
    }
    const box = document.createElement('div');
    const error = document.createElement('p');
    error.setAttribute('role', 'alert');
    const reset = () => { box.replaceChildren(); error.textContent = ''; };
    function say(text, tag = 'p') {
        const el = document.createElement(tag);
        el.textContent = text;
        box.append(el);
        return el;
    }
    function button(title, run) {
        const el = say(title, 'button');
        el.type = 'button';
        el.className = 'ui-button me-2 mb-2';
        el.onclick = async () => {
            el.disabled = true;
            error.textContent = '';
            try { await run(); }
            catch (e) { error.textContent = e.name === 'Error' ? e.message : 'Check your saved records before trying again.'; }
            finally { el.disabled = false; }
        };
    }
    function details(p) {
        if (p.items) {
            for (const line of p.items) say((products.get(line.product_public_id)?.name ?? line.product_public_id) +
                ' · ' + line.quantity + ' ' + line.observed_unit + ' at ₦' + line.unit_selling_price);
            const owed = credit(p);
            const total = decimal(units(owed, 2) + units(p.cash_amount, 2) + units(p.transfer_amount, 2), 2);
            say('Total ₦' + total + ' · Cash ₦' + p.cash_amount + ' · Transfer ₦' + p.transfer_amount +
                ' · Unpaid ₦' + owed + (p.due_date ? ' · Due ' + p.due_date : ''));
        } else {
            const bill = p.reviewed_bills[0];
            say('Bill ' + (bill.sale_operation_id ?? bill.receivable_public_id));
            say('Owed ₦' + bill.outstanding_amount + ' · Paid ₦' + p.amount + ' by ' +
                (p.channel === 'CASH' ? 'cash' : 'transfer') + ' · Left ₦' +
                decimal(units(bill.outstanding_amount, 2) - units(p.amount, 2), 2));
        }
        if ((p.transfer_amount && p.transfer_amount !== '0.00') || p.channel === 'TRANSFER') {
            say('Check your bank. Recording a transfer does not confirm it arrived.');
        }
    }
    async function slip(cmd) {
        reset();
        const receipt = await work.receipt(cmd.operation_id);
        say(saved.branding.name + (cmd.payload.items ? ' · Sale' : ' · Debt payment'), 'h2');
        say('Local slip ' + cmd.operation_id + ' · ' + cmd.client_occurred_at + ' UTC');
        if (has('customer.view') && cmd.payload.customer_public_id) {
            say((await work.balance('customer', cmd.payload.customer_public_id)).customer?.name ?? cmd.payload.customer_public_id);
        }
        details(cmd.payload);
        say(cmd.decision ? 'Checked by the owner. This original slip was not posted.' : !receipt ? 'Saved on this phone. Waiting for confirmation.' : receipt.state === 'ACCEPTED'
            ? 'Confirmed · ' + receipt.resource_id : 'This record needs checking online. Do not enter it again.');
        button('Print slip', () => window.print());
        button('Back to records', reload);
    }
    async function reload() {
        await refresh();
        await trading(root, session, refresh, mode, customerId);
    }
    function review(entries, name, back, draft = null) {
        const payload = entries.at(-1).payload;
        reset();
        say('Check before saving', 'h2');
        if (name) say(name);
        details(entries.length === 2 ? { ...payload, customer_public_id: 'preview' } : payload);
        say(payload.items ? 'Saving takes these items out of stock and records what you received and what is owed.' :
            'Saving reduces this bill and records the payment.');
        button('Change details', back);
        button('Confirm and save', async () => {
            if (!draft) draft = await work.saveDraft(entries);
            const savedSlip = await work.confirm(draft);
            reset();
            say('Saved on this phone. Keep this reference ' + savedSlip.reference);
            const { transactions } = await work.tradeHistory();
            await slip(transactions.find(row => row.operation_id === savedSlip.reference));
            await refresh();
        });
    }
    function basket(entries = [], draft = null) {
        reset();
        say('New sale', 'h2');
        const p = entries.at(-1)?.payload ?? {};
        const items = [...(p.items ?? [])];
        const lines = say('', 'div');
        const total = say('');
        function draw() {
            lines.replaceChildren();
            let amount = 0n;
            items.forEach((line, index) => {
                amount += (units(line.quantity, 4) * units(line.unit_selling_price, 2) + 5000n) / 10000n;
                const remove = document.createElement('button');
                remove.type = 'button';
                remove.textContent = 'Remove ' + (products.get(line.product_public_id)?.name ?? line.product_public_id)
                    + ' · ' + line.quantity + ' ' + line.observed_unit + ' at ₦' + line.unit_selling_price;
                remove.onclick = () => { items.splice(index, 1); draw(); };
                lines.append(remove);
            });
            total.textContent = 'Total ₦' + decimal(amount, 2);
        }
        draw();
        const product = field(box, 'Product', [...products.values()].map(item => [item.id, item.name + ' · ' + item.unit]));
        const qty = field(box, 'Quantity', 'decimal', '1');
        const price = field(box, 'Price per unit ₦', 'decimal');
        price.readOnly = !has('sale.price_override');
        product.onchange = () => { price.value = products.get(product.value)?.price ?? ''; };
        product.onchange();
        button('Add item', () => {
            const item = products.get(product.value);
            requireFact(item && items.length < 200);
            const quantity = number(qty.value, 4);
            units(quantity, 4, true);
            items.push({ product_public_id: item.id, quantity, unit_selling_price: number(price.value),
                observed_unit: item.unit, observed_price: item.price, observed_version: item.version });
            draw();
        });
        const cash = field(box, 'Cash ₦', 'decimal', p.cash_amount ?? '0');
        const transfer = field(box, 'Transfer ₦', 'decimal', p.transfer_amount ?? '0');
        const choices = [['', 'No customer'], ...customers.filter(c => c.status === 'ACTIVE').map(c => [c.id, c.name + ' · ' + c.id.slice(-8)])];
        if (can('customer.credit_create')) choices.push(['new', 'New customer for unpaid sale']);
        const buyer = field(box, 'Customer', choices, entries.length === 2 ? 'new' : p.customer_public_id);
        const name = field(box, 'New customer name', 'text', entries[0]?.payload.display_name);
        name.maxLength = 160;
        buyer.onchange = () => { name.parentElement.hidden = buyer.value !== 'new'; };
        buyer.onchange();
        const due = field(box, 'Due date if unpaid (optional)', 'date', p.due_date);
        function build() {
            requireFact(items.length && buyer.selectedIndex >= 0);
            const sale = { type: 'sale.complete', payload: { items, cash_amount: number(cash.value),
                transfer_amount: number(transfer.value) } };
            if (due.value) sale.payload.due_date = due.value;
            if (buyer.value === 'new') {
                requireFact(name.value.trim());
                return [{ type: 'customer.credit_create', payload: { display_name: name.value.trim() } }, sale];
            }
            if (buyer.value) sale.payload.customer_public_id = buyer.value;
            return [sale];
        }
        button('Save basket for later', async () => {
            draft = await work.saveDraft(build(), draft);
            await reload();
        });
        button('Review sale', async () => {
            const next = build();
            const payload = next.at(-1).payload;
            const preview = next.length === 2 ? { ...payload, customer_public_id: 'preview' } : payload;
            if (!preview.customer_public_id && credit({ ...preview, customer_public_id: 'preview' }) !== '0.00') {
                throw Error('Choose who owes the unpaid amount.');
            }
            const owed = credit(preview);
            if (next.length === 2 && owed === '0.00') throw Error('Only add a customer here for an unpaid sale.');
            draft = await work.saveDraft(next, draft);
            review(next,
                next.length === 2 ? name.value : buyer.selectedOptions[0].text, () => basket(next, draft), draft);
        });
        button('Back to records', reload);
    }
    async function payments() {
        const open = [];
        for (const bill of bills) {
            if (customerId && bill.customer !== customerId) continue;
            const balance = await work.balance('bill', bill.id);
            if (!balance.working || balance.working === '0.00') continue;
            const buyer = await work.balance('customer', bill.customer);
            if (buyer.customer) open.push({ ...bill, ...balance, name: buyer.customer.name });
        }
        reset();
        say('Debt payment', 'h2');
        const explicit = has('debt.payment.allocate');
        const choices = open.filter(b => explicit || open.filter(other => other.customer === b.customer).length === 1);
        if (!choices.length) say('No single bill available here. Check the customer’s bills online.');
        else {
            const pick = field(box, 'Unpaid bill', choices.map(b => [b.id, b.name + ' · ₦' + b.working + ' · ' + b.id]));
            const channel = field(box, 'Paid by', [['CASH', 'Cash'], ['TRANSFER', 'Transfer']]);
            const amount = field(box, 'Amount ₦', 'decimal');
            button('Review payment', () => {
                const bill = choices.find(b => b.id === pick.value);
                const paid = number(amount.value);
                requireFact(units(paid, 2, true) <= units(bill.working, 2));
                const ref = bill.local ? { sale_operation_id: bill.id } : { receivable_public_id: bill.id };
                const collected = units(bill.collected_amount, 2) + units(bill.amount, 2) - units(bill.working, 2);
                review([{ type: 'debt.collect', depends_on: bill.pending, payload: {
                    customer_public_id: bill.customer, channel: channel.value, amount: paid,
                    allocation_mode: explicit ? 'EXPLICIT' : 'OLDEST_FIRST',
                    allocations: explicit ? [{ ...ref, amount: paid }] : [],
                    reviewed_bills: [{ ...ref, outstanding_amount: bill.working, due_date: bill.due_date,
                        collected_amount: decimal(collected, 2), adjustment_delta: bill.adjustment_delta, applied_amount: paid }],
                } }], bill.name, payments);
            });
        }
        button('Back to records', reload);
    }
    say('Test shop · Saved on this phone', 'h2');
    say('Send and refresh under Shop devices. Never enter a saved record again.');
    if (mode !== 'payment' && can('sale.complete') && products.size) {
        button('New sale', () => basket());
        for (const draft of baskets) button('Resume basket ' + draft.id.slice(-8), async () =>
            basket((await work.readDraft(draft)).entries, draft));
    }
    if (mode !== 'sale' && can('debt.collect')) button('Record debt payment', payments);
    for (const cmd of transactions) {
        if (customerId && cmd.payload.customer_public_id !== customerId) continue;
        button((cmd.payload.items ? 'Sale' : 'Payment') + ' slip · ' + cmd.operation_id.slice(-8) +
            (cmd.decision ? ' · Checked' : cmd.result ? cmd.result.state === 'ACCEPTED' ? ' · Confirmed' : ' · Needs checking' : ' · Pending'), () => slip(cmd));
    }
    root.replaceChildren(box, error);
}
