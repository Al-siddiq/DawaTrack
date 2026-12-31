import { db, open, seal, readOnly, lockOthers } from './offline-trust.js';

const check = valid => {
    if (!valid) throw Error('Check your access and the saved count online. Keep this copy.');
};
const keyOf = (grant, revision) => JSON.stringify([location.origin, grant.device, grant.id, 'physical-count', revision]);

// A local fence is durable before requesting readiness. Only the matching online release can remove it.
export async function changeHold(session, action, post) {
    const { grant, work } = session;
    const { device } = grant;
    const store = db();
    const identity = { provision_id: grant.id, marker: grant.marker };
    const probe = await post('count-hold', { ...identity, action: 'probe' });
    const nonce = crypto.randomUUID();
    let facts = {};
    if (action === 'pause') {
        facts = await work.pauseForCount(nonce);
        check(facts.generation === probe.generation);
    } else {
        check(action === 'release');
        await store.transaction('rw',store.countHolds,async () => {
            const previous = await store.countHolds.get(device);
            await store.countHolds.put({ ...previous, device, nonce, cycle:previous?.cycle ?? nonce });
        });
    }
    lockOthers();
    const result = await post('count-hold', { ...identity, ...probe, ...facts, action });
    check(result.action === action && result.device === device);
    await store.transaction('rw', store.countHolds, store.profiles, async () => {
        check((await store.countHolds.get(device))?.nonce === nonce);
        if (action === 'release') {
            // No pre-count view can be used again until that user has refreshed.
            await store.profiles.filter(row => row.device === device || !row.device).modify({ refreshRequired: true });
            await store.countHolds.delete(device);
        }
    });
    lockOthers();
}

export function countBook(session, current) {
    const { grant, key } = session;
    const { id: profile, device } = grant;
    const store = db();
    function run(write, task) {
        return store.transaction('rw', store.profiles, store.countHolds, store.countSheets, store.recovery, async () => {
            check(!await store.recovery.where('device').equals(device).count());
            check(current() && grant.rights.permissions.includes('reconciliation.count'));
            const held = await store.countHolds.get(device);
            const expired = await readOnly(grant);
            if (write) check(held && !expired);
            const result = await task(Boolean(held && !expired), held?.cycle, held?.counting);
            check(current());
            return result;
        });
    }
    async function decode(row) {
        const bytes = await Dexie.waitFor(open(key, row.box, keyOf(grant, row.revision)));
        const sheet = JSON.parse(new TextDecoder().decode(bytes));
        check(sheet.device === device && sheet.profile === profile && sheet.revision === row.revision);
        return sheet;
    }
    async function put(sheet) {
        const bytes = new TextEncoder().encode(JSON.stringify(sheet));
        const box = await Dexie.waitFor(seal(key, bytes, keyOf(grant, sheet.revision)));
        await store.countSheets.put({ profile, revision: sheet.revision, box });
    }
    async function list() {
        return run(false, async (writable,cycle,counting) => {
            const sheets = [];
            for (const row of await store.countSheets.where('profile').equals(profile).toArray()) {
                const sheet = await decode(row);
                const identity = await store.profiles.get(profile);
                if (identity.generation && sheet.generation !== identity.generation) continue;
                if (cycle && (cycle !== sheet.cycle || counting && !counting.includes(sheet.tag))) continue;
                sheets.push({ ...sheet, writable: writable && !sheet.sent && !sheet.closed && sheet.marker === grant.marker });
            }
            return sheets.sort((a,b) => b.saved - a.saved);
        });
    }
    async function install(data) {
        check(data.profile === profile && data.device === device && /^[a-f0-9]{64}$/.test(data.revision));
        const tag = Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256', new TextEncoder().encode(data.id))),
            byte => byte.toString(16).padStart(2,'0')).join('');
        await run(true, async (_,cycle,counting) => {
            if (counting && !counting.includes(tag)) {
                await store.countHolds.update(device, { counting:[...counting,tag] });
            }
            if (await store.countSheets.get([profile, data.revision])) return;
            // Keep previous observations intact, separately from the current list.
            for (const row of await store.countSheets.where('profile').equals(profile).toArray()) {
                const prior = await decode(row);
                if (prior.id === data.id && !prior.closed) await put({ ...prior, closed: true });
            }
            const { id, scope, generation, cutoff, revision } = data;
            const items = data.items.map(({ id, name, unit }) => ({ id, name, unit }));
            await put({ cycle, tag, id, scope, generation, cutoff, revision, profile, device, items, marker: grant.marker,
                values: {}, edit: 0, saved: Date.now() });
        });
    }
    async function update(copy, patch) {
        await run(true, async (_,cycle,counting) => {
            const sheet = await decode(await store.countSheets.get([profile, copy.revision]));
            check((!counting || counting.includes(sheet.tag)) && sheet.cycle === cycle && !sheet.closed && !sheet.sent && sheet.marker === grant.marker && sheet.edit === copy.edit);
            if (patch.values) {
                for (const [id, value] of Object.entries(patch.values)) {
                    const cash = id === 'cash';
                    check(cash ? sheet.scope !== 'STOCK' : sheet.items.some(item => item.id === id));
                    check(typeof value === 'string' && (cash ? /^(0|[1-9]\d{0,16})(\.\d{1,2})?$/ :
                        /^(0|[1-9]\d{0,14})(\.\d{1,4})?$/).test(value));
                }
            }
            await put({ ...sheet, ...patch, edit: sheet.edit + 1 });
        });
    }
    async function upload(copy, post) {
        const sheet = (await list()).find(item => item.revision === copy.revision);
        check(sheet?.writable && sheet.edit === copy.edit && Object.keys(sheet.values).length);
        // Lock editing before transport. A missing reply must never silently rebase a draft.
        await update(sheet, { closed: true });
        const { scope, id, revision, values } = sheet;
        let result;
        try {
            result = await post('count-upload', { scope, id, revision, values, provision_id: profile, marker: grant.marker });
        } catch (error) {
            // Reopen only the same revision for retry. A changed server revision still fails closed.
            if (!error.status || error.status >= 500 || error.status === 429) {
                await run(true, async () => {
                    const latest = await decode(await store.countSheets.get([profile, revision]));
                    if (latest.edit === sheet.edit + 1) await put({ ...latest, closed: false });
                });
            }
            throw error;
        }
        check(result.id === id && result.revision === revision);
        await run(false, async () => {
            const latest = await decode(await store.countSheets.get([profile, revision]));
            await put({ ...latest, sent: true });
        });
    }
    return { list, install, upload, save: (sheet, values) => update(sheet, { values }) };
}

export async function showCounts(root, book, upload, id) {
    const copies = (await book.list()).filter(sheet => !id || sheet.id === id);
    root.replaceChildren();
    function add(parent, tag, text) {
        const el = document.createElement(tag);
        el.textContent = text;
        parent.append(el);
        return el;
    }
    if (!copies.length) add(root, 'p', 'No count saved here. Open the check online and download its list.');
    for (const sheet of copies) {
        const card = add(root, 'details', '');
        card.open = copies.length === 1;
        add(card, 'summary', ({ FULL: 'Cash and stock', STOCK: 'Stock', CASH: 'Cash' })[sheet.scope] +
            ' · ' + sheet.cutoff + ' UTC · ' + (sheet.sent ? 'Sent' : sheet.writable ? 'Saved on this phone' : 'Keep for review'));
        add(card, 'small', sheet.id);
        const values = { ...sheet.values };
        const rows = [...sheet.items];
        if (sheet.scope !== 'STOCK') rows.unshift({ id: 'cash', name: 'Cash you counted', unit: '₦' });
        const form = add(card, 'form', '');
        const search = add(add(form, 'label', 'Find an item'), 'input', '');
        search.type = 'search';
        const list = add(form, 'div', '');
        const more = add(form, 'button', 'Show more');
        more.type = 'button';
        let limit = 30;
        const message = add(card, 'p', '');
        message.setAttribute('role','status');
        const save = add(form, 'button', 'Save count on this phone');
        save.type = 'submit';
        save.hidden = !sheet.writable;
        const send = add(form, 'button', 'Send saved count');
        send.type = 'button';
        send.hidden = !upload || !sheet.writable;
        send.disabled = !Object.keys(values).length;
        function draw() {
            list.replaceChildren();
            const visible = rows.filter(row => row.name.toLowerCase().includes(search.value.trim().toLowerCase()));
            more.hidden = visible.length <= limit;
            for (const row of visible.slice(0,limit)) {
                const input = add(add(list,'label',row.name + ' · ' + row.unit),'input','');
                input.inputMode = 'decimal';
                input.value = values[row.id] ?? '';
                input.readOnly = !sheet.writable;
                input.oninput = () => {
                    if (input.value.trim()) values[row.id] = input.value.trim();
                    else delete values[row.id];
                    send.disabled = true;
                    message.textContent = 'Changes have not been saved yet.';
                };
            }
        }
        search.oninput = () => { limit = 30; draw(); };
        more.onclick = () => { limit += 30; draw(); };
        draw();
        form.onsubmit = async event => {
            event.preventDefault();
            if (!sheet.writable || save.disabled) return;
            save.disabled = true;
            for (const el of form.elements) el.disabled = true;
            try {
                await book.save(sheet, { ...values });
                await showCounts(root,book,upload,id);
                add(root,'p','Count saved on this phone. Send it online before confirming the count.');
            } catch {
                message.textContent = 'Count not saved. Keep this page open. Check the numbers, space and your access.';
            } finally {
                for (const el of form.elements) el.disabled = false;
                send.disabled = true;
            }
        };
        send.onclick = async () => {
            if (!window.confirm('Send this saved count for checking? You still need to confirm the count online.')) return;
            for (const el of form.elements) el.disabled = true;
            let result;
            try { await book.upload(sheet,upload); result = 'Count sent. Reload the check to see the saved numbers.'; }
            catch { result = 'We could not confirm this count. Compare this copy with the online check before continuing.'; }
            await showCounts(root,book,upload,id);
            add(root,'p',result);
        };
    }
}
