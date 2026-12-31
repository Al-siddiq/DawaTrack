import { apiRequest } from '../api/http-client.js';
import { nextStep, recordName } from '../shared/sync-status.js';
import { onLock } from '../shared/offline-trust.js';

const { h, ref, onUnmounted, nextTick } = window.Vue;
const root = '/api/v1/shop/sync/';
export const ExceptionReview = {
    props: { readOnly: Boolean },
    setup(props) {
        const rows = ref([]), page = ref(1), more = ref(false), busy = ref(false);
        const notice = ref(''), heading = ref(null);
        let controller;
        function clear() {
            controller?.abort();
            rows.value = [];
            more.value = false;
            busy.value = false;
            notice.value = '';
        }
        const off = onLock(clear);
        const hide = () => { if (document.hidden) clear(); };
        document.addEventListener('visibilitychange', hide);
        onUnmounted(() => { off(); clear(); document.removeEventListener('visibilitychange', hide); });

        async function load(n, decision) {
            if (busy.value || document.hidden || (decision && props.readOnly)) return;
            clear();
            controller = new AbortController();
            const { signal } = controller;
            busy.value = true;
            let saved = '';
            try {
                if (decision) {
                    const { data } = await apiRequest(root + 'resolve', {
                        method: 'POST', body: JSON.stringify(decision), signal, cache: 'no-store',
                    });
                    saved = 'Decision saved. Reference ' + data.decision_id + (data.result_id ? ' · Record ' + data.result_id : '') + '. ';
                }
                const { data } = await apiRequest(root + 'exceptions?page=' + n, { signal, cache: 'no-store' });
                if (signal.aborted) return;
                rows.value = data.items;
                page.value = n;
                more.value = data.more;
                notice.value = saved + (data.items.length ? 'Check the records below.' : 'No more records to check on this page.');
            } catch (error) {
                if (!signal.aborted) notice.value = saved + (error.status ? error.message :
                    'We could not check the result. Reload the list before doing anything else.');
            } finally {
                if (!signal.aborted) {
                    busy.value = false;
                    await nextTick();
                    heading.value?.focus();
                }
            }
        }
        const button = (label, click) => h('button', { type: 'button', class: 'ui-button', disabled: busy.value, onClick: click }, label);
        function card(item) {
            const choice = item.choice || '';
            const descriptions = {
                DISMISS: 'Close this case without changing money, debt or stock.',
                CORRECT: 'Save a new sale at the recorded prices. This changes stock and records the cash, transfers and any debt. Check that this sale was never posted.',
                MATCH: 'Link the existing payment. No money will be added. Check the customer, bill and payment before continuing.',
            };
            return h('article', { key: item.id, class: 'ui-card mb-3' }, [
                h('h3', recordName(item.type) + ' · ' + (item.state === 'REJECTED' ? 'Rejected' : 'Needs checking')),
                h('p', nextStep(item)), h('p', item.device + ' · ' + item.time + ' UTC'),
                h('p', 'Original reference ' + item.id),
                ...(item.lines ?? []).map(line => h('p', line.name + ' · ' + line.quantity + ' ' + line.unit +
                    ' · Recorded ₦' + line.price + (line.current ? ' · Now ₦' + line.current : ' · Unavailable'))),
                item.customer && h('p', 'Customer · ' + item.customer),
                item.credit && h('p', 'Debt ₦' + item.credit + (item.due ? ' · Due ' + item.due : '')),
                item.lines && h('p', 'Cash ₦' + item.cash + ' · Transfer ₦' + item.transfer),
                item.payment && h('p', (item.payment.channel === 'CASH' ? 'Cash' : 'Transfer') + ' ₦' +
                    item.payment.amount + ' · Bills ' + item.payment.bills.join(', ')),
                props.readOnly ? h('p', 'View only') : h('form', { onSubmit: event => {
                    event.preventDefault();
                    const reason = item.reason?.trim();
                    if (!choice || !reason || !item.checked) return;
                    const body = { id: item.id, decision: choice, reason };
                    if (choice === 'CORRECT') body.review = item.review;
                    if (choice === 'MATCH') body.target = item.target.trim();
                    load(1, body);
                } }, [
                    h('label', ['What did you find?', h('select', { class: 'form-select', required: true, value: choice,
                        onChange: e => { item.choice = e.target.value; item.checked = false; } }, [
                        h('option', { value: '' }, 'Choose an action'),
                        item.payment && h('option', { value: 'MATCH' }, 'Match an existing payment'),
                        item.review && h('option', { value: 'CORRECT' }, 'Record the sale at its original price'),
                        h('option', { value: 'DISMISS' }, 'Close without posting'),
                    ])]),
                    choice === 'MATCH' && h('label', ['Payment reference', h('input', { class: 'form-control',
                        value: item.target, required: true, maxlength: 36, onInput: e => { item.target = e.target.value; item.checked = false; } })]),
                    choice && h('label', ['Why are you choosing this action?', h('textarea', {
                        class: 'form-control', value: item.reason, maxlength: 500, required: true,
                        onInput: e => { item.reason = e.target.value; item.checked = false; },
                    })]),
                    choice && h('label', [h('input', { type: 'checkbox', required: true, checked: !!item.checked,
                        onChange: e => { item.checked = e.target.checked; } }), ' ' + descriptions[choice]]),
                    choice && h('button', { class: 'ui-button', type: 'submit', disabled: busy.value || !item.checked ||
                        !item.reason?.trim() || (choice === 'MATCH' && !item.target?.trim()) }, 'Confirm decision'),
                ]),
            ]);
        }
        return () => h('section', { class: 'sync-review', 'aria-busy': busy.value }, [
            h('h2', { ref: heading, tabindex: -1 }, 'Records needing your decision'),
            h('p', 'Only records sent to the shop appear here. Other phones may still have unsent work.'),
            button('Check records for review', () => load(1)),
            h('p', { role: 'status' }, busy.value ? 'Checking records…' : notice.value),
            ...rows.value.map(card),
            page.value > 1 && button('Previous records', () => load(page.value - 1)),
            more.value && button('Next records', () => load(page.value + 1)),
        ]);
    },
};
