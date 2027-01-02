import { connectionLabel } from './connectivity.js';
const names = {
    'sale.complete': 'Sale', 'customer.credit_create': 'New customer', 'debt.collect': 'Debt payment',
    'intake.receive': 'Delivery', 'stock.remove': 'Stock removed', 'money.expense': 'Expense',
    'money.withdraw': 'Money taken out', 'money.introduce': 'Money added',
};
const outcomes = {
    DISMISS: 'Checked and closed without posting.',
    MATCH: 'Matched to an existing payment. No new money recorded.',
    CORRECT: 'The owner recorded a separate sale. Refresh the shop records.',
};
const states = {
    WAITING: 'Saved on this phone. Sign in and send when connected.',
    SENDING: 'Sending. Wait for confirmation.',
    PAUSED: 'Sending paused. Check your account online before trying again.',
    UNCERTAIN: 'Reply missing. Check and send the same record. Do not enter it again.',
    BLOCKED: 'An earlier record failed. Ask the owner to check it first.',
};
export const recordName = type => names[type] ?? 'Shop record';
export function nextStep(card) {
    if (card.decision) return outcomes[card.decision];
    if (states[card.state]) return states[card.state];
    switch (card.code) {
        case 'SALE_PRICE_PERMISSION_REQUIRED': return 'The price changed. Ask the owner to check this sale.';
        case 'DEBT_REVIEW_STALE':
        case 'DEBT_AMOUNT_EXCEEDS_BALANCE': return 'This bill may already be paid. Check the money received.';
        case 'DEPENDENCY_FAILED': return states.BLOCKED;
        case 'TIMING_REVIEW': return 'The time or access could not be confirmed. Ask the owner to check it.';
        case 'PRODUCT_UNIT_CHANGED':
        case 'PRODUCT_CHANGED':
        case 'PRODUCT_INACTIVE':
        case 'PRODUCT_NOT_FOUND': return 'Check the product and its unit with the owner.';
        case 'STOCK_CONTROL_ACTIVE':
        case 'CASH_CONTROL_ACTIVE': return 'A shop count was open. Ask the owner to check the record.';
        case 'OPENING_CASH_REQUIRED': return 'Ask the owner to check opening cash.';
        case 'CUSTOMER_NOT_FOUND':
        case 'CUSTOMER_INACTIVE': return 'Ask the owner to check the customer.';
        case 'VALIDATION_FAILED': return 'The details were refused. Show the reference to the owner.';
        default: return 'The record could not be posted. Ask the owner to check this reference.';
    }
}

export function watchStatus(root, work, signal, retry) {
    let generation = 0;
    const summary = document.createElement('div');
    const notice = document.createElement('p');
    notice.setAttribute('role', 'status');
    root.append(summary, notice);
    async function render() {
        const attempt = ++generation;
        let data;
        try { data = await work.activity(); }
        catch {
            if (!signal.aborted && attempt === generation) summary.textContent = 'Refresh your records and check access online.';
            return;
        }
        if (signal.aborted || attempt !== generation) return;
        const fragment = document.createDocumentFragment();
        const line = (text, tag = 'p', parent = fragment) => {
            const el = document.createElement(tag);
            el.textContent = text;
            parent.append(el);
            return el;
        };
        line('Your records on this phone', 'h2');
        line(connectionLabel() + ' · Last refresh ' + new Date(data.asOf).toLocaleString());
        if (data.partial) line('Download incomplete. These are earlier records.');
        if (data.ack) line('Waiting for the server to confirm the download.');
        if (data.expired) line('View only. Check your access online.');
        if (data.hidden) line('Some records cannot be shown with your current access.');
        if (data.other) line('An earlier record needs its original user. Lock this profile and let them sign in.');
        const attention = data.cards.filter(card => !card.decision && ['NEEDS_ATTENTION','REJECTED','BLOCKED'].includes(card.state));
        line('Waiting for confirmation · ' + data.waiting + ' · Need checking · ' + attention.length);
        if (data.refreshing) line(data.refreshing + ' confirmed. Refresh to include them in your saved records.');
        for (const [key, value] of data.totals) {
            line('Pending change only · ' + ({ CASH: 'Cash', TRANSFER: 'Transfer', DEBT: 'Debt' })[key] + ' ₦' + value);
        }
        if (data.waiting && !retry) line('Go online and open Shop devices to check and send saved records.');
        for (const card of data.cards.slice().reverse()) {
            const item = line('', 'article');
            item.className = 'ui-card';
            const status = card.decision ? 'Checked' : card.state === 'REJECTED' ? 'Rejected' :
                card.code === 'DEPENDENCY_FAILED' || card.state === 'BLOCKED' ? 'Blocked' :
                card.state === 'NEEDS_ATTENTION' ? 'Needs checking' : 'Pending';
            line(recordName(card.type) + ' · ' + status, 'h3', item);
            line(nextStep(card), 'p', item);
            line(card.time + ' UTC · ' + card.id, 'small', item);
        }
        summary.replaceChildren(fragment);
    }
    if (retry) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'ui-button';
        button.textContent = 'Check and send saved records';
        button.onclick = async () => {
            button.disabled = true;
            notice.textContent = 'Checking your saved records…';
            try { await retry(true); notice.textContent = 'Check the results above. Refresh shop records after sending.'; }
            catch (e) { notice.textContent = e.message; }
            finally { button.disabled = false; await render(); }
        };
        root.prepend(button);
    }
    for (const event of ['dt:operation-saved','dt:sync-status','dt:connection-status']) window.addEventListener(event, render, { signal });
    signal.addEventListener('abort', () => root.replaceChildren(), { once: true });
    return render();
}
