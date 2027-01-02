import { apiRequest } from '../api/http-client.js';
import { storageStatus } from '../shared/local-work.js';
import { download } from '../shared/download.js';
import { db, setup, onLock } from '../shared/offline-trust.js';

const { h, ref, onUnmounted } = window.Vue;

export const OfflinePin = {
    props: { scope: String, disabled: Boolean, canCheck: Boolean },
    setup(props) {
        const busy = ref(false), message = ref('');
        let controller, timeout;
        const pending = ref(false), pilot = ref(false);
        async function checkPending() {
            const row = await db().profiles.where('scope').equals(props.scope).first();
            if (!row) return;
            pilot.value = row.expensePilot === true && !row.blocked;
            const rows = await db().outbox.where('profile').equals(row.id).toArray();
            const outcomes = await db().deliveries.bulkGet(rows.map(item => item.id));
            pending.value = outcomes.some(item => !item?.terminal);
        }
        checkPending().catch(() => {});
        const cancel = () => {
            clearTimeout(timeout);
            controller?.abort();
        };
        const clear = () => {
            cancel();
            message.value = '';
        };
        const hide = () => { if (document.hidden) clear(); };
        const off = onLock(clear);
        document.addEventListener('visibilitychange', hide);
        window.addEventListener('pagehide', cancel);
        onUnmounted(() => {
            cancel();
            window.removeEventListener('pagehide', cancel);
            off();
            document.removeEventListener('visibilitychange', hide);
        });
        async function refresh(event) {
            event.preventDefault();
            const hold = ['pause','release'].includes(event.submitter?.value) ? event.submitter.value : '';
            const sendOnly = event.submitter?.value === 'send';
            const test = event.submitter?.value === 'test' && pilot.value;
            if (busy.value || (props.disabled && !(props.canCheck && sendOnly))) return;
            if (test && !window.confirm('Test shop only. Record one ₦1.00 transfer expense in the test database?')) return;
            const form = event.target;
            const code = form.elements.downloadPin.value;
            form.reset();
            busy.value = true;
            cancel();
            controller = new AbortController();
            timeout = setTimeout(cancel, 300000);
            message.value = 'Checking your PIN…';
            try {
                const review = await download(props.scope, code, controller.signal, text => { message.value = text; }, sendOnly, test, hold, event.submitter?.value === 'recover');
                if (controller.signal.aborted) return;
                message.value = review ? 'A saved record needs checking. Keep it on this phone.' :
                    hold === 'pause' ? 'This phone is paused. Open the check online and mark it ready.' :
                    hold === 'release' ? 'The pause has ended. Each person must refresh before using saved records.' :
                    test ? 'The test expense was accepted. Check the test shop records.' :
                    sendOnly ? 'No more records are waiting to send.' :
                    'Shop records saved. Open the app when you cannot reach the shop to check what you can do.';
            } catch (error) {
                if (controller.signal.aborted) {
                    message.value = document.hidden ? '' : 'Check stopped. Keep your saved records and try again.';
                    return;
                }
                message.value = error.name === 'Error' || error.status ? error.message :
                    'Download stopped. Keep your saved data. Connect and try again.';
            } finally {
                checkPending().catch(() => {});
                busy.value = false;
            }
        }
        async function save(event) {
            event.preventDefault();
            if (busy.value || props.disabled) return;
            const form = event.target;
            const { alias, password, pin, repeat } = form.elements;
            if (pin.value !== repeat.value) {
                message.value = 'Enter the same PIN twice.';
                return;
            }
            busy.value = true;
            message.value = 'Checking your account…';
            try {
                const storage = storageStatus(true);
                const work = setup(props.scope, alias.value, password.value, pin.value, async (id, secret) => {
                    const result = await apiRequest('/api/v1/shop/sync/' + (id ? 'renew' : 'provision'), {
                        method: 'POST', body: JSON.stringify({ password: secret, provision_id: id }),
                    });
                    return result.data;
                });
                form.reset();
                await work;
                const { persistent } = await storage;
                message.value = 'Your PIN is saved. Download your shop records while online.' +
                    (persistent ? '' : ' This browser may remove saved data if space runs low.');
            } catch (error) {
                message.value = (error.name === 'Error' || (error.code && error.status)) ? error.message :
                    'Could not confirm your PIN. Check this device online. Do not clear your saved data.';
            } finally { busy.value = false; }
        }
        const field = (label, name, options) => h('label', { class: 'd-block mb-2' }, [
            label, h('input', { class: 'form-control', required: true, name, ...options }),
        ]);
        const digits = { type: 'password', inputmode: 'numeric', pattern: '[0-9]{6,12}', autocomplete: 'new-password' };
        return () => h('details', { class: 'ui-card' }, [
            h('summary', 'Offline PIN and shop records'),
            h('p', 'Use your own PIN on this phone. Access lasts up to 72 hours or until the shop plan ends. Only test shops can save sales offline.'),
            h('form', { onSubmit: save }, [
                h('fieldset', { disabled: props.disabled || busy.value }, [
                    field('Short name shown on this phone', 'alias', { maxlength: 24, autocomplete: 'off' }),
                    field('Your account password', 'password', { type: 'password', autocomplete: 'current-password' }),
                    field('New PIN (6 to 12 digits)', 'pin', digits),
                    field('Repeat PIN', 'repeat', digits),
                    h('button', { type: 'submit', class: 'ui-button' }, 'Save my PIN'),
                ]),
            ]),
            h('form', { onSubmit: refresh }, [
                h('fieldset', { disabled: busy.value || (props.disabled && !props.canCheck) }, [
                    h('legend', { class: 'fs-6' }, 'Save or refresh records on this phone'),
                    field('Your offline PIN', 'downloadPin', digits),
                    h('button', { type: 'submit', disabled: props.disabled, class: 'ui-button' }, 'Download or refresh records'),
                    h('button',{ type:'submit', value:'recover', class:'ui-button', disabled:props.disabled }, 'Check saved work'),
                    h('p','Use this after a recovery. We check saved records without sending sales. Keep this phone until everyone has checked.'),
                    h('p','Before a count, send every person’s saved work. Pause this phone to hide saved shop records and stop new offline sales for everyone here. A failed check may leave it paused.'),
                    h('button',{type:'submit',value:'pause',class:'ui-button',disabled:props.disabled},'Refresh and pause for a count'),
                    h('button',{type:'submit',value:'release',class:'ui-button',disabled:props.disabled},'Check online and end the pause'),
                    pilot.value && !pending.value && !props.disabled && h('button', {
                        type: 'submit', value: 'test', class: 'ui-button',
                    }, 'Test shop only — record ₦1.00 transfer expense'),
                    pending.value && h('button', { type: 'submit', value: 'send', class: 'ui-button' }, 'Check and send saved records'),
                ]),
            ]),
            h('p', { role: 'status' }, message.value),
        ]);
    },
};
