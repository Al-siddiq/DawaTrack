import { apiRequest } from '../api/http-client.js';
import { storageStatus } from '../shared/local-work.js';
import { setup } from '../shared/offline-trust.js';

const { h, ref } = window.Vue;

export const OfflinePin = {
    props: { scope: String, disabled: Boolean },
    setup(props) {
        const busy = ref(false), message = ref('');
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
            h('summary', 'Set, renew or reset my offline PIN'),
            h('p', 'Use your own PIN on this phone. Access lasts up to 72 hours or until the shop plan ends. Sales still need internet.'),
            h('form', { onSubmit: save }, [
                h('fieldset', { disabled: props.disabled || busy.value }, [
                    field('Short name shown on this phone', 'alias', { maxlength: 24, autocomplete: 'off' }),
                    field('Your account password', 'password', { type: 'password', autocomplete: 'current-password' }),
                    field('New PIN (6 to 12 digits)', 'pin', digits),
                    field('Repeat PIN', 'repeat', digits),
                    h('button', { type: 'submit', class: 'ui-button' }, 'Save my PIN'),
                ]),
                h('p', { role: 'status' }, message.value),
            ]),
        ]);
    },
};
