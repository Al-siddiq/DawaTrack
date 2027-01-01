import { canSync } from '../shared/connectivity.js';
import { watchStatus } from '../shared/sync-status.js';
import { movements } from '../shared/movements.js';
import { db, unlock, onLock, readOnly } from '../shared/offline-trust.js';
import { localWork } from '../shared/local-work.js';
import { operationSender } from '../shared/operation-sender.js';
import { trading } from '../shared/trading.js';

const { h, ref, onUnmounted } = window.Vue;

// Keep the ordinary form outside the modal and the profile key outside Vue state.
export const LocalTrading = {
    props: { statusOnly: Boolean, movement: String, scope: String, customerId: String },
    setup(props) {
        const enabled = ref(false), dialog = ref(null), host = ref(null), message = ref(''), busy = ref(false);
        let controller, timer;
        const feature = props.statusOnly ? 'reviews' : props.movement ? 'movements' : 'trading';
        const profile = () => db().profiles.where('scope').equals(props.scope).first();
        if (props.scope && (props.statusOnly || navigator.serviceWorker?.controller) && window.Dexie) {
            const checkProfile = () => profile().then(row => {
                enabled.value = Boolean(row?.[feature] && !row.blocked && !row.refreshRequired);
            }).catch(() => { enabled.value = false; });
            checkProfile();
            window.addEventListener('dt:records-refreshed', checkProfile);
            onUnmounted(() => window.removeEventListener('dt:records-refreshed', checkProfile));
        }
        function lock() {
            controller?.abort();
            clearInterval(timer);
            dialog.value?.close();
            host.value?.replaceChildren();
            dialog.value?.querySelector('form')?.reset();
            message.value = '';
            busy.value = false;
        }
        const unsubscribe = onLock(lock);
        onUnmounted(() => { unsubscribe(); lock(); });

        async function enter(event) {
            event.preventDefault();
            if (busy.value) return;
            busy.value = true;
            controller = new AbortController();
            const { signal } = controller;
            const form = event.target, pin = form.elements.localPin.value;
            form.reset();
            const current = () => !signal.aborted && !document.hidden;
            const notice = text => { if (current()) message.value = text; };
            try {
                const row = await profile();
                const session = await unlock(row.id, pin);
                session.work = localWork(session, current);
                session.saved = await session.work.prepared();
                if (!session.saved?.[feature] || !props.statusOnly && (session.saved.readOnly || session.saved.pendingAck)) {
                    throw Error('Refresh your test shop records first.');
                }
                const container = document.createElement('div');
                const send = operationSender(session.work, signal, notice);
                const summary = document.createElement('div');
                summary.className = 'd-print-none';
                if (props.statusOnly) await watchStatus(summary, session.work, signal, send);
                else if (props.movement) await movements(container, session, undefined, props.movement);
                else await trading(container, session, undefined, props.customerId ? 'payment' : 'sale', props.customerId);
                if (!current()) return;
                host.value.replaceChildren(container, summary);
                form.hidden = true;
                notice('Saved records may have changed. Check the slip before entering another transaction.');
                if (!props.statusOnly) await watchStatus(summary, session.work, signal);
                if (canSync()) send().then(review => {
                    if (review) notice('A saved record needs checking.');
                }).catch(error => notice(error.message));
                timer = setInterval(async () => {
                    try {
                        if (await readOnly(session.grant) && !props.statusOnly && current()) lock();
                    } catch { if (current()) lock(); }
                }, 5000);
            } catch (error) {
                notice(error.name === 'Error' ? error.message : 'Check your offline access.');
            } finally {
                if (current()) busy.value = false;
            }
        }
        function open() {
            const modal = dialog.value;
            modal.querySelector('form').hidden = false;
            modal.showModal();
            const events = new AbortController();
            let idle;
            const reset = () => { clearTimeout(idle); idle = setTimeout(lock, 300000); };
            reset();
            for (const name of ['pointerdown', 'keydown']) modal.addEventListener(name, reset, { signal: events.signal });
            document.addEventListener('visibilitychange', lock, { signal: events.signal });
            window.addEventListener('pagehide', lock, { signal: events.signal });
            modal.onclose = () => { clearTimeout(idle); events.abort(); lock(); };
        }
        return () => enabled.value && h('div', [
            h('button', { type: 'button', class: 'ui-button', onClick: open }, props.statusOnly ? 'Check records on this phone' : 'Test shop · Open saved records'),
            h('dialog', { ref: dialog, class: 'local-trading', 'aria-label': props.statusOnly ? 'Saved records' : 'Test shop' }, [
                h('button', { type: 'button', class: 'ui-button', onClick: lock }, 'Lock and close'),
                h('form', { onSubmit: enter }, [
                    h('label', ['Offline PIN', h('input', { type: 'password', inputmode: 'numeric', autocomplete: 'off',
                        name: 'localPin', required: true, pattern: '[0-9]{6,12}', class: 'form-control' })]),
                    h('button', { type: 'submit', disabled: busy.value, class: 'ui-button' }, 'Unlock'),
                ]),
                h('p', { role: 'status' }, message.value),
                h('div', { ref: host }),
            ]),
        ]);
    },
};
