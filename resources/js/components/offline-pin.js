import { apiRequest } from '../api/http-client.js';
import { storageStatus } from '../shared/local-work.js';
import { download } from '../shared/download.js';
import { setup, onLock } from '../shared/offline-trust.js';

const { h, ref, onUnmounted } = window.Vue;

export const OfflinePin = {
    props: { scope: String, disabled: Boolean },
    setup(props) {
        const busy = ref(false), message = ref('');
        let controller;
        const cancel = () => controller?.abort();
        const hide = () => { if (document.hidden) cancel(); };
        const off = onLock(cancel);
        document.addEventListener('visibilitychange', hide);
        onUnmounted(() => {
            cancel();
            off();
            document.removeEventListener('visibilitychange', hide);
        });
        async function refresh(event) {
            event.preventDefault();
            if (busy.value || props.disabled) return;
            const form = event.target;
            const code = form.elements.downloadPin.value;
            form.reset();
            busy.value = true;
            controller = new AbortController();
            message.value = 'Checking your PIN…';
            try {
                await download(props.scope, code, controller.signal, text => { message.value = text; });
                message.value = 'Shop records saved. Open the app without internet to view them. Sales still need internet.';
            } catch (error) {
                message.value = error.name === 'Error' || error.status ? error.message :
                    'Download stopped. Keep your saved data. Connect and try again.';
            } finally {
                controller = null;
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
                message.value = 'Your PIN is saved. You still need internet to record sales.' +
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
            h('p', 'Use your own PIN on this phone. Access lasts up to 72 hours or until the shop plan ends. Sales still need internet.'),
            h('form', { onSubmit: save }, [
                h('fieldset', { disabled: props.disabled || busy.value }, [
                    field('Short name shown on this phone', 'alias', { maxlength: 24, autocomplete: 'off' }),
                    field('Your account password', 'password', { type: 'password', autocomplete: 'current-password' }),
                    field('New PIN (6 to 12 digits)', 'pin', digits),
                    field('Repeat PIN', 'repeat', digits),
                    h('button', { type: 'submit', class: 'ui-button' }, 'Save my PIN'),
                ]),
                h('form', { onSubmit: refresh }, [
                h('fieldset', { disabled: props.disabled || busy.value }, [
                    h('legend', { class: 'fs-6' }, 'Save or refresh records on this phone'),
                    field('Your offline PIN', 'downloadPin', digits),
                    h('button', { type: 'submit', class: 'ui-button' }, 'Download or refresh records'),
                ]),
            ]),
            h('p', { role: 'status' }, message.value),
            ]),
        ]);
    },
};
