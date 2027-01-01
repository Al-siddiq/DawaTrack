import { db, open, seal, readOnly } from './offline-trust.js';
import { decimal, effects, permitted, requireFact, units } from './working-balances.js';

const encoder = new TextEncoder();
const decoder = new TextDecoder();
const uuid = () => crypto.randomUUID();
const uuidV4 = id => typeof id === 'string' && /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/.test(id);
const maxSequence = 18446744073709551615n;
const views = { product: 'inventory.view', stock: 'inventory.view', debt: 'debt.view', bill: 'debt.view', customer: 'customer.view', money: 'financial.view' };

export async function storageStatus(request = false) {
    const storage = navigator.storage;
    let persistent = false, remaining = null;
    try {
        persistent = Boolean(await storage?.persisted?.());
        if (!persistent && request) persistent = Boolean(await storage?.persist?.());
        const estimate = await storage?.estimate?.();
        if (Number.isFinite(estimate?.quota) && Number.isFinite(estimate.usage)) {
            remaining = Math.max(0, estimate.quota - estimate.usage);
        }
    } catch { /* Unsupported storage estimates do not prove a write succeeded or failed. */ }
    return { persistent, remaining };
}

// One instance per unlocked session. Never place a key or repository on window.
export function localWork(session, current) {
    const { key, grant } = session;
    const { id: profile, device, rights } = grant;
    const store = db();
    const has = code => rights.permissions.includes(code);
    const binding = parts => JSON.stringify([location.origin, profile, device, ...parts]);
    const pack = (value, ...parts) => Dexie.waitFor(seal(key, encoder.encode(JSON.stringify(value)), binding(parts)));
    const unpack = async (row, ...parts) => JSON.parse(decoder.decode(
        await Dexie.waitFor(open(key, row.box, binding(parts)))));
    function active() {
        if (!current()) throw Error('Unlock your profile again.');
    }

    async function capacity() {
        const space = await storageStatus();
        if (space.remaining === 0) throw Error('This record was not saved. Free space outside the shop app.');
    }

    const transaction = (tables, writing, work) => run(tables, writing, work, false);
    const exchange = (tables, writing, work, checking) => run(tables, writing, work, true, checking);
    const recoveryMessage = 'Keep your records. Sign in online and choose Check saved work.';
    let recovery;
    async function verifyUpgrade() {
        if (!(await store.profiles.get(profile))?.verifyUpgrade) return;
        await store.transaction('rw', store.profiles, store.outbox, store.drafts, store.deliveries, store.grants, async () => {
            for (const draft of await store.drafts.where('profile').equals(profile).toArray()) {
                const data = await unpack(draft, 'draft', draft.id, draft.revision);
                requireFact(data.items.length > 0 && (!draft.slip || data.items.length === draft.slip.operations.length));
            }
            for (const row of await store.outbox.where('profile').equals(profile).toArray()) {
                const cmd = await unpack(row, 'command', row.id, row.sequence);
                requireFact(uuidV4(row.id) && cmd.operation_id === row.id && cmd.client_sequence === row.sequence &&
                    row.device === device && cmd.device_id === device && cmd.provision_id === profile &&
                    cmd.protocol === 1 && cmd.version === 1 && supported(cmd.type) &&
                    await store.grants.get([profile, cmd.provision_version]));
                for (const id of cmd.depends_on) {
                    const parent = await store.outbox.get(id);
                    requireFact(parent?.profile === profile && parent.device === device && BigInt(parent.sequence) < BigInt(row.sequence));
                }
                const saved = await store.deliveries.get(row.id);
                if (saved?.terminal) requireFact((await unpack(saved, 'receipt', row.id)).operation_id === row.id);
            }
            await store.profiles.update(profile, { verifyUpgrade:false });
        });
    }

    async function pause(target) {
        await store.transaction('rw', store.recovery, store.profiles, store.coverage, async () => {
            for (const row of await store.profiles.toArray()) {
                if (row.id === profile || (row.device === device && row.generation !== target && await store.coverage.get(row.id))) {
                    await store.recovery.put({ profile:row.id, device, target });
                }
            }
        });
    }

    // Canonical fixed ASCII keys, string decimals and small integers, as in OperationEnvelope.
    async function fingerprint(command) {
        const sorted = item => Array.isArray(item) ? item.map(sorted) : item && typeof item === 'object'
            ? Object.fromEntries(Object.keys(item).sort().map(key => [key, sorted(item[key])])) : item;
        const bytes = encoder.encode(JSON.stringify(sorted(command)));
        const digest = await crypto.subtle.digest('SHA-256', bytes);
        return Array.from(new Uint8Array(digest), n => n.toString(16).padStart(2, '0')).join('');
    }

    async function negotiate(post, manualRecovery = false) {
        active();
        const scope = { provision_id:profile, marker:grant.marker };
        const caps = await post('check-work', scope);
        if (caps.device !== device || !uuidV4(caps.generation) || !caps.app?.includes(11) ||
            !caps.schema?.includes(6) || !caps.protocol?.includes(1) || !caps.commands?.includes(1)) {
            throw Error('Update the shop app before sending. Keep your saved records.');
        }
        requireFact(/^(0|[1-9]\d*)$/.test(caps.last) && /^[1-9]\d*$/.test(caps.minimum));
        const target = caps.generation;
        const check = await exchange([store.counters, store.outbox, store.deliveries], false, async base => {
            const last = (await store.counters.get(device))?.last ?? '0';
            const rows = await store.outbox.where('[device+sequence]').between(
                [device,Dexie.minKey], [device,Dexie.maxKey]).toArray();
            const states = await store.deliveries.bulkGet(rows.map(row => row.id));
            let revoked = false;
            for (const [i, row] of rows.entries()) {
                if (row.profile !== profile || states[i]?.terminal) continue;
                const command = await unpack(row, 'command', row.id, row.sequence);
                if (BigInt(command.provision_version) < BigInt(caps.minimum)) {
                    revoked = true;
                    break;
                }
            }
            const mismatch = revoked || !caps.continuous || BigInt(last) < BigInt(caps.last) ||
                BigInt(last) - BigInt(caps.last) > BigInt(rows.length) ||
                rows.some((row,i) => states[i]?.terminal && BigInt(row.sequence) > BigInt(caps.last));
            return { last, mismatch, generation:base?.generation, held:await store.recovery.get(profile) };
        }, true);
        if (!check.held && !check.mismatch && (!check.generation || check.generation === target)) {
            if (manualRecovery) throw Error('No recovery check is needed. Use Download or refresh records.');
            return caps;
        }
        await pause(target);
        if (!manualRecovery) throw Error(recoveryMessage);
        const rows = await exchange([store.outbox, store.leaders, store.downloads, store.pages], true, async base => {
            if ((await store.leaders.get(device))?.until > Date.now()) throw Error('Wait a minute and check again.');
            await clearStage();
            if (base) await store.coverage.put({ profile, box:await pack({ ...base, suspended:true }, 'coverage') });
            const list = [];
            for (const row of await store.outbox.where('profile').equals(profile).toArray()) {
                list.push(await unpack(row, 'command', row.id, row.sequence));
            }
            return list;
        }, true);
        const matches = new Map(), unknown = [];
        for (let i = 0; i < rows.length; i += 50) {
            const batch = rows.slice(i, i+50);
            const records = await Promise.all(batch.map(async cmd => ({ id:cmd.operation_id, hash:await fingerprint(cmd) })));
            const reply = await post('check-work', { ...scope, records });
            requireFact(reply.device === device && reply.generation === target && reply.last === caps.last &&
                reply.continuous === caps.continuous && reply.results.length === batch.length);
            batch.forEach((cmd,j) => {
                const result = reply.results[j];
                requireFact(result.operation_id === cmd.operation_id);
                if (result.sequence !== cmd.client_sequence || !['ACCEPTED','REJECTED','NEEDS_ATTENTION'].includes(result.state) ||
                    (result.state === 'ACCEPTED' && result.resource_id !== cmd.resource_id)) unknown.push(cmd.operation_id);
                else matches.set(cmd.operation_id, result);
            });
        }
        if (!caps.continuous) {
            throw Error('The owner must check these records. Do not enter them again. ' +
                (unknown.length ? unknown.join(', ') : 'The record numbers do not match.'));
        }
        recovery = { target, matches, last:caps.last, unknown };
    }

    async function run(tables, writing, work, transport, checking = false) {
        active();
        await verifyUpgrade();
        if (writing) {
            // Keep a clock rollback recorded even when the business transaction aborts.
            if (await readOnly(grant)) throw Error('Connect to check your access before saving.');
            await capacity();
        }
        try {
            return await store.transaction('rw', [store.profiles, store.coverage, store.countHolds, store.recovery, ...tables], async () => {
                if (!checking && await store.recovery.where('device').equals(device).count()) {
                    const held = await store.recovery.get(profile);
                    if (!transport || !recovery || held?.target !== recovery.target) {
                        throw Error(held ? recoveryMessage : 'Ask the other people on this phone to check saved work first.');
                    }
                }
                if (!transport && await store.countHolds.get(device)) {
                    throw Error('Shop records are paused on this phone. Check the count online.');
                }
                const expired = await readOnly(grant);
                if (writing && expired) throw Error('Connect to check your access before saving.');
                const head = await store.coverage.get(profile);
                const base = head ? await unpack(head, 'coverage') : null;
                if (base && (await store.profiles.get(profile)).refreshRequired) base.suspended = true;
                const result = await work(base, expired);
                if (writing && await readOnly(grant)) throw Error('Check your access online.');
                active();
                return result;
            });
        } catch (error) {
            if (error.name === 'QuotaExceededError' || error.inner?.name === 'QuotaExceededError') {
                throw Error('This record was not saved. Keep this page open and free space outside the shop app.');
            }
            throw error;
        }
    }
    function ready(base) {
        requireFact(base && !base.suspended && base.marker === grant.marker && uuidV4(base.generation));
    }
    function allow(kind, base) {
        ready(base);
        requireFact(Object.hasOwn(views, kind) && has(views[kind]));
        requireFact(['product', 'stock'].includes(kind) ? !base.stock : !base.cash);
        if (kind === 'debt' || kind === 'bill') requireFact(has('customer.view'));
    }

    // Internal handoff for a complete, scoped snapshot only. WP5 owns its network source.
    async function replaceBase(snapshot) {
        const input = structuredClone(snapshot);
        await capacity();
        return transaction([store.base, store.outbox, store.overlay, store.counters], false, base => install(input, base));
    }

    async function install(input, previous) {
        requireFact(input.complete === true && input.profile === profile && input.device === device &&
            input.marker === grant.marker && uuidV4(input.generation) && typeof input.stock === 'boolean' &&
            typeof input.cash === 'boolean' && typeof input.cursor === 'string' && /^(0|[1-9]\d*)$/.test(input.cursor) &&
            BigInt(input.cursor) <= maxSequence && Number.isFinite(Date.parse(input.asOf)) &&
            Array.isArray(input.covered) && input.covered.every(uuidV4));
        const excluded = input.excluded ?? [];
        requireFact(Array.isArray(excluded) && excluded.every(uuidV4));
        const { generation, marker, cursor, asOf, stock, cash, covered } = input;
        if (previous && !recovery) {
            requireFact(previous.generation === generation && BigInt(previous.cursor) <= BigInt(cursor));
        }
        const counter = await store.counters.get(device);
        requireFact(typeof input.lastSequence === 'string' && /^(0|[1-9]\d*)$/.test(input.lastSequence));
        const floor = BigInt(input.lastSequence);
        requireFact(floor <= maxSequence);
        if (!counter || BigInt(counter.last) < floor) await store.counters.put({ device, last: floor.toString() });
        const meta = { generation, marker, cursor, asOf, stock, cash,
            covered: [...new Set([...(previous?.covered ?? []), ...covered])],
            excluded: [...new Set([...(previous?.excluded ?? []), ...excluded])] };
        if (!input.token || input.full) {
            await store.base.where('profile').equals(profile).delete();
        } else {
            const kinds = { products: ['product', 'stock'], customers: ['customer'], bills: ['bill', 'debt'] };
            for (const kind of ['branding', ...Object.keys(input.groups).flatMap(group => kinds[group])]) {
                await store.base.where('[profile+kind+id]').between(
                    [profile, kind, Dexie.minKey], [profile, kind, Dexie.maxKey]).delete();
            }
        }
        if (input.token) {
            meta.decisions = recovery ? {} : previous?.decisions ?? {};
            if (recovery) {
                for (const [id, result] of recovery.matches) {
                    if (result.decision) meta.decisions[id] = result.decision;
                }
            }
            meta.reviews = input.reviews === true;
            meta.trading = input.trading === true;
            meta.movements = input.movements === true;
            meta.token = input.token;
            meta.ack = true;
            await store.base.add({ profile, kind: 'branding', id: profile,
                box: await pack(input.branding, 'base', 'branding', profile) });
        }
        for await (const row of input.rows) {
            const { kind, id } = row;
            allow(kind, meta);
            requireFact(kind === 'money' ? ['CASH', 'TRANSFER'].includes(id) : uuidV4(id));
            let value;
            if (kind === 'product') {
                requireFact(typeof row.name === 'string' && typeof row.unit === 'string');
                value = { name: row.name, unit: row.unit, price: decimal(units(row.price, 2), 2), version: row.version };
            } else if (kind === 'customer') {
                requireFact(typeof row.name === 'string');
                value = { name: row.name };
                if (row.status) value.status = row.status;
                if (has('customer.private')) Object.assign(value, { phone: row.phone, notes: row.notes });
            } else {
                const scale = kind === 'stock' ? 4 : 2;
                value = { amount: decimal(signed(row.amount, scale), scale) };
                if (kind === 'bill') Object.assign(value, { customer: row.customer, due_date: row.due_date,
                    original_amount: row.original_amount, collected_amount: row.collected_amount, adjustment_delta: row.adjustment_delta });
            }
            await store.base.add({ profile, kind, id, box: await pack(value, 'base', kind, id) });
        }
        meta.count = await store.base.where('profile').equals(profile).count();
        await store.coverage.put({ profile, box: await pack(meta, 'coverage') });
        await rebuildInside(meta);
    }

    // Each response consumes exactly the continuation that requested it, including across tabs.
    async function progress(base) {
        const row = await store.downloads.get(profile);
        const stage = row ? await unpack(row, 'download') : null;
        const valid = base?.marker === grant.marker && !base.suspended &&
            await store.base.where('profile').equals(profile).count() === base.count;
        if (valid && base.ack) return { action: 'acknowledge', token: base.token };
        if (stage?.marker === grant.marker && (stage.full || valid)) return stage;
        if (valid && base.token) return { action: 'pull', token: base.token, groups: {} };
        return { action: 'bootstrap', token: null, groups: {}, full: true };
    }

    const nextDownload = () => exchange([store.downloads, store.base], false, async (base, expired) => {
        requireFact(!expired);
        const { action, token } = await progress(base);
        return { action, token };
    });

    async function clearStage() {
        await store.pages.where('profile').equals(profile).delete();
        await store.downloads.delete(profile);
    }

    async function applyDownload(request, page) {
        const unknown = await exchange([store.downloads, store.pages, store.deliveries, store.base, store.outbox, store.overlay, store.counters],
            true, async base => {
                const previous = await progress(base);
                requireFact(request.action === previous.action && request.token === previous.token);
                if (page === null) {
                    await clearStage();
                    if (base) await store.coverage.put({ profile, box: await pack({ ...base, suspended: true }, 'coverage') });
                    return;
                }
                if (request.action === 'acknowledge') {
                    requireFact(page.acknowledged === base.cursor);
                    if (recovery) {
                        requireFact(base.generation === recovery.target);
                        await store.recovery.delete(profile);
                    }
                    await store.profiles.update(profile,{ pendingAck:false });
                    await store.coverage.put({ profile, box: await pack({ ...base, ack: false }, 'coverage') });
                    return;
                }
                requireFact(page.marker === grant.marker && page.profile === profile && page.device === device &&
                    uuidV4(page.generation) && typeof page.token === 'string' && page.token.length > 0 &&
                    typeof page.complete === 'boolean' && Array.isArray(page.rows) && page.rows.length <= 50 &&
                    typeof page.cash === 'boolean' && typeof page.stock === 'boolean');
                if (recovery ? recovery.target !== page.generation : base && base.generation !== page.generation) {
                    return { changed:page.generation };
                }
                if (request.action === 'bootstrap') await clearStage();
                const { groups, full = false } = previous;
                if (!page.complete) {
                    if (page.group !== null) {
                        const group = page.group;
                        requireFact(['products', 'customers', 'bills'].includes(group));
                        if (page.reset) {
                            await store.pages.where('[profile+group]').equals([profile, group]).delete();
                            groups[group] = 0;
                        }
                        requireFact(Number.isSafeInteger(groups[group]));
                        const index = groups[group]++;
                        await store.pages.add({ profile, group, index,
                            box: await pack(page.rows, 'page', grant.marker, group, index) });
                    }
                    const stage = { action: 'pull', marker: grant.marker, token: page.token, groups, full };
                    await store.downloads.put({ profile, box: await pack(stage, 'download') });
                    return;
                }

                requireFact(page.group === null && page.branding?.name && page.rows.length === 0);
                if (full) {
                    if (has('inventory.view') && !page.stock) requireFact(groups.products);
                    if (has('customer.view') && !page.cash) {
                        requireFact(groups.customers);
                        if (has('debt.view')) requireFact(groups.bills);
                    }
                } else {
                    ready(base);
                    requireFact(base.stock === page.stock && base.cash === page.cash);
                }
                if (recovery) {
                    if (recovery.unknown.length || ((await store.counters.get(device))?.last ?? '0') !== recovery.last) {
                        // Keep staged pages and the prior encrypted base. Never install an ambiguous projection.
                        return recovery.unknown.join(', ') || 'The record numbers do not match.';
                    }
                    requireFact(full && recovery.last === page.lastSequence);
                    for (const [id, result] of recovery.matches) {
                        const prior = await store.deliveries.get(id);
                        if (prior?.terminal) {
                            const original = await unpack(prior, 'receipt', id);
                            requireFact(original.state === result.state && original.resource_id === result.resource_id);
                        } else {
                            await store.deliveries.put({ id, terminal:true, box:await pack(result, 'receipt', id) });
                        }
                    }
                }
                const effects = await correlations(page, base);
                requireFact(typeof page.view === 'string' && page.view.length === 64);
                if ((page.stock || page.cash) && !await store.countHolds.get(device)) {
                    await store.countHolds.put({ device, nonce: uuid(), cycle: uuid() });
                }
                await store.profiles.update(profile, { device, generation:page.generation, pendingAck:true, view: page.view, reviews: page.reviews === true, trading: page.trading === true, movements: page.movements === true, refreshRequired: false });
                await install({ ...page, full, groups, ...effects, rows: stagedRows(groups) }, base);
                await clearStage();
            });
        if (unknown?.changed) {
            await pause(unknown.changed);
            throw Error(recoveryMessage);
        }
        if (unknown) throw Error('The owner must check these records. Do not enter them again. ' + unknown);
    }

    // Decrypt one page at a time. Only per-customer debt totals span bill pages.
    async function* stagedRows(groups) {
        const totals = new Map();
        for (const [group, count] of Object.entries(groups)) {
            for (let index = 0; index < count; index++) {
                const chunk = await store.pages.get([profile, group, index]);
                const rows = await unpack(chunk, 'page', grant.marker, group, index);
                for (const row of rows) {
                    if (group === 'products') {
                        yield { ...row, kind: 'product' };
                        if (row.quantity !== null) yield { kind: 'stock', id: row.id, amount: row.quantity };
                    } else if (group === 'customers') {
                        yield { ...row, kind: 'customer' };
                    } else {
                        requireFact(uuidV4(row.customer));
                        totals.set(row.customer, (totals.get(row.customer) ?? 0n) + units(row.amount, 2, true));
                        yield { ...row, kind: 'bill' };
                    }
                }
            }
        }
        for (const [id, amount] of totals) yield { kind: 'debt', id, amount: decimal(amount, 2) };
    }

    // Freeze all profiles and inspect every user's sequence in the same transaction as local confirmation.
    async function pauseForCount(nonce) {
        return exchange([store.counters, store.outbox, store.deliveries, store.downloads], true, async base => {
            ready(base);
            const users = await store.profiles.filter(row => row.device === device || row.id === profile).toArray();
            const partial = await store.downloads.bulkGet(users.map(row => row.id));
            if (base.ack || users.some(row => row.pendingAck) || partial.some(Boolean)) {
                throw Error('Finish each person’s download on this phone first.');
            }
            const rows = await store.outbox.where('[device+sequence]').between(
                [device, Dexie.minKey], [device, Dexie.maxKey]).toArray();
            const states = await store.deliveries.bulkGet(rows.map(row => row.id));
            if (states.some(state => !state?.terminal)) throw Error('Ask everyone on this phone to send their saved records first.');
            const sequence = (await store.counters.get(device)).last;
            const previous = await store.countHolds.get(device);
            await store.countHolds.put({ ...previous, device, nonce, cycle: previous?.cycle ?? nonce });
            return { cursor: base.cursor, generation: base.generation, sequence, pending: 0 };
        });
    }

    async function prepared() {
        return transaction([store.base], false, async (base, expired) => {
            if (!base?.token || base.marker !== grant.marker || base.suspended) return null;
            ready(base);
            requireFact(await store.base.where('profile').equals(profile).count() === base.count);
            const brand = await store.base.get([profile, 'branding', profile]);
            const kinds = [];
            if (!base.stock && has('inventory.view')) kinds.push('product');
            if (!base.cash && has('customer.view')) {
                kinds.push('customer');
                if (has('debt.view')) kinds.push('bill');
            }
            return { kinds, reviews: base.reviews, trading: base.trading, movements: base.movements, branding: await unpack(brand, 'base', 'branding', profile), readOnly: expired,
                asOf: base.asOf, pendingAck: base.ack };
        });
    }

    async function records(kind, after = '') {
        return transaction([store.base], false, async (base, expired) => {
            allow(kind, base);
            requireFact(['product', 'customer', 'bill'].includes(kind));
            const rows = await store.base.where('[profile+kind+id]').between(
                [profile, kind, after], [profile, kind, Dexie.maxKey], false, false).limit(50).toArray();
            const items = [];
            for (const row of rows) items.push({ id: row.id, ...await unpack(row, 'base', kind, row.id) });
            return { items, asOf: base.asOf, stale: true, readOnly: expired };
        });
    }

    function validate(entry, base) {
        ready(base);
        const p = entry.payload;
        requireFact(permitted(entry.type, rights, base));
        if (entry.type === 'customer.credit_create') requireFact(permitted('sale.complete', rights, base));
        if (entry.type === 'debt.collect' && p.allocation_mode === 'EXPLICIT') requireFact(has('debt.payment.allocate'));
        if (entry.type === 'sale.complete') {
            for (const item of p.items) {
                units(item.observed_price, 2);
                requireFact(item.unit_selling_price === item.observed_price || has('sale.price_override'));
            }
        }
        if (entry.type === 'customer.credit_create' && ('notes' in p || 'phone' in p)) requireFact(has('customer.private'));
    }

    async function saveDraft(entries, previous = null) {
        const items = structuredClone(entries);
        const id = previous?.id ?? uuid();
        const revision = previous?.revision ?? 0;
        requireFact(uuidV4(id) && Array.isArray(items) && items.length > 0);
        return transaction([store.drafts], true, async base => {
            for (const entry of items) validate(entry, base);
            const prior = await store.drafts.get([profile, id]);
            if (prior) await draftItems(prior);
            requireFact(!prior?.slip && (prior?.revision ?? 0) === revision);
            const next = revision + 1;
            await store.drafts.put({ profile, id, revision: next, box: await pack({ items, rights }, 'draft', id, next) });
            return { id, revision: next };
        });
    }

    async function draftItems(draft) {
        const { items, rights: original } = await unpack(draft, 'draft', draft.id, draft.revision);
        requireFact(original.owner === rights.owner && original.permissions.every(has));
        return items;
    }

    async function readDraft({ id, revision }) {
        return transaction([store.drafts], false, async (base, expired) => {
            const draft = await store.drafts.get([profile, id]);
            requireFact(draft && draft.revision === revision && !draft.slip);
            const entries = await draftItems(draft);
            for (const entry of entries) validate(entry, base);
            return { entries, asOf: base.asOf, stale: true, readOnly: expired };
        });
    }

    async function writeEffects(command, deltas) {
        const id = command.operation_id;
        await store.overlay.add({ profile, id, box: await pack(deltas, 'effect', id) });
    }

    async function confirm({ id, revision }) {
        const result = await transaction([store.drafts, store.counters, store.outbox, store.overlay, store.grants, store.base], true, async base => {
            ready(base);
            const draft = await store.drafts.get([profile, id]);
            requireFact(draft && draft.revision === revision);
            const entries = await draftItems(draft);
            for (const entry of entries) validate(entry, base);
            if (draft.slip) {
                requireFact(draft.slip.operations.every(op => !base.excluded.includes(op)));
                return { ...draft.slip, pending: !base.covered.includes(draft.slip.reference) };
            }
            const pair = entries[0].type === 'customer.credit_create';
            requireFact(pair ? entries.length === 2 && entries[1].type === 'sale.complete' : entries.length === 1);
            requireFact(await store.grants.get([profile, grant.version]));
            const counter = await store.counters.get(device);
            requireFact(counter);
            let last = BigInt(counter.last);
            const ids = entries.map(uuid), resources = entries.map(uuid);
            const now = new Date();
            for (const [i, entry] of entries.entries()) {
                const payload = entry.payload;
                const deps = new Set(entry.depends_on ?? []);
                if (pair && i === 0) payload.linked_sale_operation_id = ids[1];
                if (pair && i === 1) {
                    payload.customer_public_id = resources[0];
                    deps.add(ids[0]);
                }
                if (entry.type === 'sale.complete') {
                    payload.items.forEach((line, index) => Object.assign(line, { public_id: uuid(), line_number: index + 1 }));
                }
                if (base.token && movementTypes.includes(entry.type) && entry.type !== 'money.expense') {
                    requireFact(base.movements && !base.ack);
                }
                if (entry.type === 'intake.receive') {
                    payload.items.forEach((line, index) => { line.line_number = index + 1; });
                }
                if (entry.type === 'debt.collect') {
                    for (const bill of payload.reviewed_bills) {
                        if (bill.sale_operation_id) deps.add(bill.sale_operation_id);
                        if (!base.trading) continue;
                        // A second tab may have taken a payment after this preview.
                        const ref = bill.sale_operation_id ?? bill.receivable_public_id;
                        const current = await balanceInside(base, false, 'bill', ref);
                        if (current.working !== bill.outstanding_amount ||
                            units(bill.applied_amount, 2, true) > units(current.working, 2)) {
                            throw Error('This bill has changed. Check the balance again.');
                        }
                    }
                }
                requireFact(deps.size <= 200);
                for (const dep of deps) {
                    const prior = await store.outbox.get(dep);
                    requireFact(uuidV4(dep) && prior?.profile === profile && prior.device === device &&
                        (base.covered.includes(dep) || await store.overlay.get(dep)));
                }
                requireFact(++last <= maxSequence);
                const command = {
                    protocol: 1, version: 1, type: entry.type, payload,
                    operation_id: ids[i], resource_id: resources[i], depends_on: [...deps].sort(),
                    generation: base.generation, device_id: device, provision_id: profile,
                    provision_version: grant.version, client_sequence: last.toString(),
                    client_occurred_at: now.toISOString().replace('T', ' ').replace('Z', '000'),
                    device_local_offset_minutes: -now.getTimezoneOffset(),
                };
                const deltas = effects(command);
                if (pair && i === 1) requireFact(deltas.some(delta => delta.kind === 'debt'));
                await store.outbox.add({ id: ids[i], device, profile, sequence: command.client_sequence,
                    box: await pack(command, 'command', ids[i], command.client_sequence) });
                await writeEffects(command, deltas);
            }
            await store.counters.put({ device, last: last.toString() });
            const slip = { reference: ids.at(-1), operations: ids, pending: true };
            await store.drafts.update([profile, id], { slip });
            return slip;
        });
        window.dispatchEvent(new Event('dt:operation-saved'));
        return result;
    }

    // Leadership is short-lived. A lost tab leaves the next owner an outcome lookup, never a new ID.
    const movementTypes = ['intake.receive', 'stock.remove', 'money.expense', 'money.withdraw', 'money.introduce'];
    const supported = type => [...movementTypes, 'sale.complete', 'customer.credit_create', 'debt.collect'].includes(type);
    const dispatchTables = [store.outbox, store.leaders, store.deliveries, store.grants];
    async function claim(owner, manual, caps) {
        if (recovery) throw Error(recoveryMessage);
        return exchange(dispatchTables, false, async base => {
            const now = Date.now();
            const lease = await store.leaders.get(device);
            if (lease && lease.until > now && lease.until <= now + 30000) return { stop: 'busy' };
            const rows = await store.outbox.where('[device+sequence]').between(
                [device, Dexie.minKey], [device, Dexie.maxKey]).toArray();
            rows.sort((a, b) => BigInt(a.sequence) < BigInt(b.sequence) ? -1 : 1);
            for (const row of rows) {
                const saved = await store.deliveries.get(row.id);
                if (saved?.terminal) continue;
                if (row.profile !== profile) return { stop: 'other' };
                // A changed control view suspends reads. Only the original grant and
                // immutable command may travel to the server for a fresh decision.
                requireFact(base && (!base.suspended || base.marker === grant.marker));
                const command = await unpack(row, 'command', row.id, row.sequence);
                requireFact(command.operation_id === row.id && command.device_id === device &&
                    command.generation === base.generation && command.provision_id === profile);
                if (caps) {
                    const enabled = command.type === 'money.expense' ? caps.expense :
                        movementTypes.includes(command.type) ? caps.movements : caps.trading;
                    if (caps.generation !== command.generation || !enabled) return { stop:'unsupported' };
                }
                if (!supported(command.type) || command.version !== 1 || command.protocol !== 1) {
                    return { stop: 'unsupported' };
                }
                if (saved?.next > now) return { stop: 'wait' };
                if (saved?.paused && !manual) return { stop: 'paused' };
                for (const id of command.depends_on) {
                    const prior = await store.outbox.get(id);
                    if (prior?.profile !== profile || prior.device !== device || BigInt(prior.sequence) >= BigInt(row.sequence)
                        || !(await store.deliveries.get(id))?.terminal) return { stop: 'gap' };
                }
                const original = await store.grants.get([profile, command.provision_version]);
                const identity = await store.profiles.get(profile);
                const aad = [location.origin, profile, identity.scope, command.provision_version].join('/');
                const proof = JSON.parse(decoder.decode(await Dexie.waitFor(open(key, original.proof, aad))));
                requireFact(proof.id === profile && proof.version === command.provision_version && proof.evidence);
                const lookup = Boolean(saved?.uncertain);
                await store.leaders.put({ device, owner, id: row.id, until: now + 30000 });
                await store.deliveries.put({ id: row.id, uncertain: true, attempts: saved?.attempts ?? 0 });
                const body = { command, grant_evidence: proof.evidence };
                if (command.type === 'customer.credit_create') {
                    const sale = await store.outbox.get(command.payload.linked_sale_operation_id);
                    requireFact(sale?.profile === profile && sale.device === device);
                    body.linked_sale = await unpack(sale, 'command', sale.id, sale.sequence);
                }
                return { lookup, body };
            }
            return { stop: 'empty' };
        });
    }

    async function finish(owner, command, result, failure) {
        return exchange([...dispatchTables, store.overlay], false, async base => {
            const id = command.operation_id;
            const lease = await store.leaders.get(device);
            requireFact(lease?.owner === owner && lease.id === id);
            const saved = await store.deliveries.get(id);
            if (failure) {
                const attempts = saved.attempts + 1;
                const delay = Math.min(300000, 2000 * (2 ** Math.min(9, attempts - 1)));
                const jitter = Math.floor(delay * (0.5 + Math.random() / 2));
                await store.deliveries.put({ id, attempts, uncertain: true, paused: failure.pause,
                    next: Date.now() + Math.max(failure.after, failure.pause ? 0 : jitter) });
            } else {
                requireFact(result.operation_id === id && ['ACCEPTED', 'REJECTED', 'NEEDS_ATTENTION'].includes(result.state));
                if (result.state === 'ACCEPTED') {
                    requireFact(result.resource_id === command.resource_id && /^[1-9]\d*$/.test(result.change_sequence));
                    if (command.type === 'intake.receive') requireFact(uuidV4(result.stock_intake_public_id));
                    if (command.type === 'stock.remove') requireFact(uuidV4(result.stock_movement_public_id));
                } else if (base && !base.suspended && base.marker === grant.marker) {
                    base.excluded = [...new Set([...base.excluded, id])];
                    await store.coverage.put({ profile, box: await pack(base, 'coverage') });
                    await rebuildInside(base);
                } else {
                    await store.overlay.delete(id);
                }
                await store.deliveries.put({ id, terminal: true, box: await pack(result, 'receipt', id) });
            }
            await store.leaders.delete(device);
        });
    }

    const statusTables = [store.outbox, store.deliveries, store.overlay, store.leaders, store.downloads];
    async function activity() {
        return transaction(statusTables, false, async (base, expired) => {
            ready(base);
            const rows = await store.outbox.where('[device+sequence]').between(
                [device, Dexie.minKey], [device, Dexie.maxKey]).toArray();
            rows.sort((a,b) => BigInt(a.sequence) < BigInt(b.sequence) ? -1 : 1);
            const leader = await store.leaders.get(device);
            const totals = new Map(), cards = [];
            let first, waiting = 0, refreshing = 0, hidden = false;
            for (const row of rows) {
                const delivery = await store.deliveries.get(row.id);
                if (!delivery?.terminal) first ??= row.profile;
                if (row.profile !== profile || base.covered.includes(row.id)) continue;
                const command = await unpack(row, 'command', row.id, row.sequence);
                if (!permitted(command.type, rights, base)) {
                    hidden = true;
                    continue;
                }
                const card = { id: row.id, type: command.type, time: command.client_occurred_at };
                if (delivery?.terminal) {
                    const result = await unpack(delivery, 'receipt', row.id);
                    if (result.state === 'ACCEPTED') { refreshing++; continue; }
                    cards.push({ ...card, state: result.state, code: result.code, decision: base.decisions?.[row.id] });
                    continue;
                }
                waiting++;
                const effect = await store.overlay.get(row.id);
                const sending = leader?.id === row.id && leader.until > Date.now();
                cards.push({ ...card, state: !effect ? 'BLOCKED' : sending ? 'SENDING' :
                    delivery?.paused ? 'PAUSED' : delivery?.uncertain ? 'UNCERTAIN' : 'WAITING' });
                if (!effect) continue;
                for (const item of await unpack(effect, 'effect', row.id)) {
                    if (item.kind === 'money' && has('financial.view') && !base.cash) {
                        totals.set(item.id, (totals.get(item.id) ?? 0n) + signed(item.delta, 2));
                    }
                    if (item.kind === 'debt' && has('debt.view') && has('customer.view') && !base.cash) {
                        totals.set('DEBT', (totals.get('DEBT') ?? 0n) + signed(item.delta, 2));
                    }
                }
            }
            return { asOf: base.asOf, ack: base.ack, partial: Boolean(await store.downloads.get(profile)), expired,
                cards, waiting, refreshing, hidden, other: waiting > 0 && first !== profile,
                totals: [...totals].map(([key, value]) => [key, decimal(value, 2)]) };
        });
    }

    // Only the authenticated sender reports an installation count. Never show another profile's records.
    async function reportProgress(post) {
        const report = await exchange([store.outbox, store.deliveries], false, async (base, expired) => {
            if (!base?.reviews || expired || base.suspended || base.marker !== grant.marker) return null;
            const rows = await store.outbox.where('[device+sequence]').between(
                [device, Dexie.minKey], [device, Dexie.maxKey]).toArray();
            const states = await store.deliveries.bulkGet(rows.map(row => row.id));
            const pending = states.filter(state => !state?.terminal).length;
            return { pending, provision_id: profile, generation: base.generation, marker: grant.marker,
                ids: base.excluded.filter(id => !base.decisions?.[id]) };
        });
        if (!report) return;
        const { ids, ...facts } = report;
        for (let offset = 0; offset < Math.max(1, ids.length); offset += 100) {
            const batch = ids.slice(offset, offset + 100);
            const { resolved } = await post('progress', { ...facts, ids: batch });
            if (!resolved.length) continue;
            await exchange([], false, async base => {
                ready(base);
                requireFact(base.generation === facts.generation);
                base.decisions ??= {};
                for (const item of resolved) {
                    requireFact(batch.includes(item.operation_id) && ['MATCH','DISMISS','CORRECT'].includes(item.decision));
                    base.decisions[item.operation_id] = item.decision;
                }
                await store.coverage.put({ profile, box: await pack(base, 'coverage') });
            });
        }
    }

    async function receipt(id) {
        return transaction([store.outbox, store.deliveries], false, async base => {
            const rowCommand = await store.outbox.get(id);
            requireFact(rowCommand?.profile === profile);
            validate(await unpack(rowCommand, 'command', id, rowCommand.sequence), base);
            const row = await store.deliveries.get(id);
            return row?.terminal ? unpack(row, 'receipt', id) : null;
        });
    }

    // Return only the projection. Costs, reasons and other free text stay in the encrypted command.
    async function movementHistory() {
        return transaction([store.outbox, store.deliveries], false, async (base, expired) => {
            ready(base);
            requireFact(base.movements && !base.ack && !expired);
            const types = movementTypes.filter(type => permitted(type, rights, base) &&
                (type.startsWith('money.') || has('inventory.view')));
            const rows = [];
            for (const row of await store.outbox.where('profile').equals(profile).toArray()) {
                const command = await unpack(row, 'command', row.id, row.sequence);
                if (!types.includes(command.type)) continue;
                const delivery = await store.deliveries.get(row.id);
                const result = delivery?.terminal ? await unpack(delivery, 'receipt', row.id) : null;
                const { type, payload, client_occurred_at } = command;
                const stock = type === 'intake.receive' ? payload.items : type === 'stock.remove' ? [payload] : [];
                rows.push({ id: row.id, sequence: row.sequence, type, time: client_occurred_at,
                    decision: base.decisions?.[row.id], state: result?.state, reference: result?.stock_intake_public_id ??
                        result?.stock_movement_public_id ?? result?.resource_id,
                    channel: payload.channel, amount: payload.amount, reason: payload.movement_type,
                    stock: stock.map(({ product_public_id, quantity, observed_unit }) =>
                        ({ product_public_id, quantity, observed_unit })) });
            }
            rows.sort((a, b) => BigInt(a.sequence) > BigInt(b.sequence) ? -1 : 1);
            return { types, rows };
        });
    }

    async function tradeHistory() {
        return transaction([store.outbox, store.deliveries, store.drafts], false, async base => {
            ready(base);
            requireFact(base.trading && !base.ack);
            const transactions = [], baskets = [];
            for (const row of await store.outbox.where('profile').equals(profile).toArray()) {
                const cmd = await unpack(row, 'command', row.id, row.sequence);
                if (!['sale.complete', 'debt.collect'].includes(cmd.type) || !permitted(cmd.type, rights, base)) continue;
                const delivery = await store.deliveries.get(row.id);
                const result = delivery?.terminal ? await unpack(delivery, 'receipt', row.id) : null;
                transactions.push({ ...cmd, result, decision: base.decisions?.[row.id], covered: base.covered.includes(row.id) });
            }
            for (const draft of await store.drafts.where('profile').equals(profile).toArray()) {
                if (draft.slip) continue;
                const saved = await unpack(draft, 'draft', draft.id, draft.revision);
                if (saved.items.at(-1).type === 'sale.complete' && saved.rights.permissions.every(has)
                    && saved.items.every(entry => permitted(entry.type, rights, base))) {
                    baskets.push({ id: draft.id, revision: draft.revision });
                }
            }
            transactions.sort((a, b) => BigInt(a.client_sequence) > BigInt(b.client_sequence) ? -1 : 1);
            return { transactions, baskets, can: type => permitted(type, rights, base) };
        });
    }

    async function correlations(page, base) {
        const covered = [], excluded = [];
        for (const row of await store.outbox.where('profile').equals(profile).toArray()) {
            const delivery = await store.deliveries.get(row.id);
            if (!delivery?.terminal) throw Error('Check your unsent records before refreshing.');
            const command = await unpack(row, 'command', row.id, row.sequence);
            const result = await unpack(delivery, 'receipt', row.id);
            requireFact(result.operation_id === row.id && (command.generation === page.generation ||
                recovery?.matches.has(row.id) || base?.covered.includes(row.id) || base?.excluded.includes(row.id)) &&
                supported(command.type));
            if (result.state === 'ACCEPTED') {
                requireFact(result.resource_id === command.resource_id);
                if (command.generation === page.generation && BigInt(result.change_sequence) > BigInt(page.cursor)) {
                    throw Error('A newer record was saved. Refresh your records again.');
                }
                covered.push(row.id);
            } else {
                excluded.push(row.id);
            }
        }
        return { covered, excluded };
    }

    async function rebuildInside(base) {
        ready(base);
        const included = new Set(base.covered);
        const excluded = new Set(base.excluded);
        await store.overlay.where('profile').equals(profile).delete();
        const rows = await store.outbox.where('profile').equals(profile).toArray();
        rows.sort((a, b) => BigInt(a.sequence) < BigInt(b.sequence) ? -1 : 1);
        for (const row of rows) {
            if (included.has(row.id) || excluded.has(row.id)) continue;
            const command = await unpack(row, 'command', row.id, row.sequence);
            requireFact(command.generation === base.generation && command.device_id === device);
            if (command.depends_on.some(id => excluded.has(id))) {
                excluded.add(row.id);
                continue;
            }
            await writeEffects(command, effects(command));
        }
    }

    function signed(text, scale) {
        return text.startsWith('-') ? -units(text.slice(1), scale, true) : units(text, scale);
    }

    async function balance(kind, id) {
        return transaction([store.base, store.overlay], false, (base, expired) => balanceInside(base, expired, kind, id));
    }

    async function balanceInside(base, expired, kind, id) {
        allow(kind, base);
        const row = await store.base.get([profile, kind, id]);
        const value = row ? await unpack(row, 'base', kind, id) : null;
        const refs = [];
        const scale = kind === 'stock' ? 4 : 2;
        let delta = 0n, name, provisional = false;
        for (const effect of await store.overlay.where('profile').equals(profile).toArray()) {
            for (const item of await unpack(effect, 'effect', effect.id)) {
                if (item.id === id && kind === 'debt' && item.kind === 'customer') provisional = true;
                if (item.kind !== kind || item.id !== id) continue;
                if (kind === 'bill' && item.origin) provisional = true;
                if (kind === 'customer') name = item.name;
                else delta += signed(item.delta, scale);
                if (refs.at(-1) !== effect.id) refs.push(effect.id);
            }
        }
        const info = { asOf: base.asOf, stale: true, readOnly: expired, pending: refs };
        if (kind === 'customer') return { ...info, customer: value ?? (name ? { name } : null) };
        const confirmed = value?.amount ?? null;
        return { ...info, confirmed, pendingChange: decimal(delta, scale),
            working: confirmed === null ? (provisional ? decimal(delta, scale) : null) : decimal(signed(confirmed, scale) + delta, scale) };
    }

    return {
        pause, negotiate, pauseForCount, claim, finish, activity, reportProgress, receipt, movementHistory, tradeHistory, saveDraft, readDraft, confirm, balance, replaceBase, nextDownload, applyDownload, prepared, records,
        rebuild: () => transaction([store.overlay, store.outbox], false, rebuildInside),
    };
}
