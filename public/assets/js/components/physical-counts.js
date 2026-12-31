import { apiRequest } from '../api/http-client.js';
import { db, unlock, onLock } from '../shared/offline-trust.js';
import { countBook, showCounts } from '../shared/count-sheets.js';

const { h, ref, onUnmounted } = window.Vue;

export const PhysicalCounts = {
    props: { profileScope: String, scope: String, id: String, disabled: Boolean },
    setup(props) {
        const message = ref(''), busy = ref(false), host = ref(null), form = ref(null);
        let stop, timer;
        function clear() {
            stop?.abort();
            clearTimeout(timer);
            host.value?.replaceChildren();
            form.value?.reset();
            busy.value = false;
            message.value = '';
        }
        function reset() {
            clearTimeout(timer);
            timer = setTimeout(clear, 300000);
        }
        const off = onLock(clear);
        document.addEventListener('visibilitychange', clear);
        window.addEventListener('pagehide', clear);
        onUnmounted(() => {
            off();
            clear();
            document.removeEventListener('visibilitychange', clear);
            window.removeEventListener('pagehide', clear);
        });
        async function enter(event) {
            event.preventDefault();
            if (busy.value || props.disabled) return;
            const pin = form.value.elements.countPin.value;
            clear();
            reset();
            stop = new AbortController();
            const { signal } = stop;
            const current = () => !signal.aborted && !document.hidden;
            busy.value = true;
            try {
                const row = await db().profiles.where('scope').equals(props.profileScope).first();
                if (!row) throw Error('Set your offline PIN in Shop devices first.');
                const session = await unlock(row.id,pin);
                const book = countBook(session,current);
                const post = async (path,body) => (await apiRequest('/api/v1/shop/sync/' + path, {
                    method: 'POST', body: JSON.stringify(body), signal, cache: 'no-store',
                })).data;
                if (event.submitter?.value === 'download') {
                    const data = await post('count-sheet', { id: props.id, scope: props.scope,
                        provision_id: row.id, marker: session.grant.marker });
                    if (data.id !== props.id || data.scope !== props.scope) throw Error('Open this check again.');
                    await book.install(data);
                }
                const panel = document.createElement('div');
                await showCounts(panel,book,props.id ? (path,body) => {
                    if (body.id !== props.id || !current()) throw Error('Open the matching check first.');
                    return post(path,body);
                } : null, props.id);
                if (current()) {
                    host.value.replaceChildren(panel);
                    message.value = 'Only counts saved on this phone appear here. Send them before confirming online.';
                }
            } catch (error) {
                if (current()) message.value = error.status || error.name === 'Error' ? error.message :
                    'Check the PIN, available space and internet connection.';
            } finally { if (current()) busy.value = false; }
        }
        return () => h('section', { class: 'physical-counts d-print-none', onKeydown: reset, onPointerdown: reset }, [
            h('h3','Counts on this phone'),
            props.id && h('p','Mark this phone ready first. Download the list, then save what you count. You can reopen the app without internet.'),
            h('form', { ref: form, onSubmit: enter }, [
                h('label',['Your offline PIN', h('input',{ name:'countPin', type:'password', autocomplete:'off',
                    inputmode:'numeric', required:true, pattern:'[0-9]{6,12}' })]),
                ...[...(props.id ? ['download'] : []),'open'].map(value => h('button',{ class:'ui-button',type:'submit',
                    value, disabled: props.disabled || busy.value }, value === 'download' ? 'Download count list' : 'Open saved counts')),
            ]),
            h('p',{ role:'status' },message.value),
            h('div',{ ref:host }),
            message.value && h('button',{ class:'ui-button',type:'button',onClick:clear },'Lock saved counts'),
        ]);
    },
};
