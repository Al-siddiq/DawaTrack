import { checkBackend, observeReply } from './connectivity.js';

// Additive upgrades only. Preserve grants by version for recovery.
const utf8 = new TextEncoder();
const clock = value => Date.parse(value.replace(' ', 'T') + 'Z');
const channel = typeof BroadcastChannel === 'function' ? new BroadcastChannel('dt-profile-lock') : null;
let database;
export function db() {
    if (!database) {
        database = new window.Dexie('DawaTrackTrust');
        database.version(1).stores({ profiles: 'id,scope', grants: '[id+version]' });
        database.version(2).stores({
            coverage: 'profile',
            base: '[profile+kind+id],profile',
            drafts: '[profile+id],profile',
            counters: 'device',
            outbox: 'id,&[device+sequence],profile',
            overlay: 'id,profile',
        });
        database.version(3).stores({
            downloads: 'profile',
            pages: '[profile+group+index],[profile+group],profile',
        });
        database.version(4).stores({ leaders: 'device', deliveries: 'id' });
        database.version(5).stores({ countHolds: 'device', countSheets: '[profile+revision],profile' });
        database.version(6).stores({ recovery: 'profile,device' }).upgrade(checkUpgrade);
        database.on('versionchange', () => {
            lockOthers();
            database.close();
            updateNotice();
        });
        database.on('blocked', updateNotice);
    }
    return database;
}

function updateNotice() {
    const notice = document.createElement('p');
    notice.setAttribute('role', 'alert');
    notice.textContent = 'Finish your work. Close all shop tabs and open the app again. Keep your saved records.';
    document.body.prepend(notice);
}

// Runs under IndexedDB's exclusive version-change transaction. No keys are needed.
async function checkUpgrade(tx) {
    const check = ok => {
        if (!ok) throw Error('Update stopped. Close all shop tabs. Wait a minute and open again. Keep saved records.');
    };
    const rows = await tx.table('outbox').toArray();
    const byId = new Map(rows.map(row => [row.id, row]));
    const last = new Map();
    const references = new Set();
    for (const row of await tx.table('leaders').toArray()) check(row.until <= Date.now());
    rows.sort((a,b) => BigInt(a.sequence) < BigInt(b.sequence) ? -1 : 1);
    for (const row of rows) {
        const prior = last.get(row.device);
        check(row.box?.cipher && row.box.iv && BigInt(row.sequence) > 0n &&
            (!prior || BigInt(prior) + 1n === BigInt(row.sequence)));
        last.set(row.device, row.sequence);
    }
    for (const [device, sequence] of last) check((await tx.table('counters').get(device))?.last === sequence);
    for (const row of await tx.table('deliveries').toArray()) {
        check(byId.has(row.id) && (row.terminal ? row.box?.cipher : row.uncertain));
    }
    for (const row of await tx.table('drafts').toArray()) {
        check(row.box?.cipher && row.revision > 0);
        if (!row.slip) continue;
        check(row.slip.reference === row.slip.operations.at(-1));
        for (const id of row.slip.operations) {
            check(byId.get(id)?.profile === row.profile && !references.has(id));
            references.add(id);
        }
    }
    check(references.size === rows.length);
    await tx.table('profiles').toCollection().modify({ verifyUpgrade:true });
}

export const lockOthers = () => channel?.postMessage('lock');
export function onLock(callback) {
    channel?.addEventListener('message', callback);
    return () => channel?.removeEventListener('message', callback);
}

async function pinKey(pin, salt) {
    const material = await crypto.subtle.importKey('raw', utf8.encode(pin), 'PBKDF2', false, ['deriveKey']);
    return crypto.subtle.deriveKey({ name: 'PBKDF2', hash: 'SHA-256', salt, iterations: 600000 },
        material, { name: 'AES-GCM', length: 256 }, false, ['encrypt', 'decrypt']);
}

function dataKey(bytes) {
    return crypto.subtle.importKey('raw', bytes, 'AES-GCM', false, ['encrypt', 'decrypt']);
}

export async function seal(key, bytes, binding) {
    const iv = crypto.getRandomValues(new Uint8Array(12));
    const cipher = await crypto.subtle.encrypt({ name: 'AES-GCM', iv, additionalData: utf8.encode(binding) }, key, bytes);
    return { iv, cipher };
}

export function open(key, box, binding) {
    return crypto.subtle.decrypt({ name: 'AES-GCM', iv: box.iv, additionalData: utf8.encode(binding) }, key, box.cipher);
}

export async function profiles() {
    return db().profiles.toArray();
}

export async function setup(scope, label, password, pin, request) {
    if (!/^\d{6,12}$/.test(pin) || !scope || !label.trim() || !crypto.subtle) {
        throw Error('Use a short name and a PIN with 6 to 12 digits.');
    }
    const prior = await db().profiles.where('scope').equals(scope).first();
    if ((await profiles()).some(row => row.scope !== scope && row.label === label.trim())) {
        throw Error('Choose another short name for this phone.');
    }
    const started = Date.now();
    const response = await request(prior?.id, password);
    const { profile_key, ...grant } = response;
    const { id, marker, version, server_time } = grant;
    if (prior && (prior.id !== id || (prior.device && prior.device !== grant.device))) {
        throw Error('This phone has other saved records. Ask the shop owner to check them first.');
    }
    const raw = Uint8Array.from(atob(profile_key), ch => ch.charCodeAt(0));
    const key = await dataKey(raw);
    const binding = location.origin + '/' + id + '/' + scope;
    const check = await db().profiles.get(id);
    if (check) {
        // Never replace the key for outstanding local work after server key rotation.
        await open(key, check.check, binding);
    }
    const salt = crypto.getRandomValues(new Uint8Array(16));
    const wrapped = await seal(await pinKey(pin, salt), raw, binding);
    raw.fill(0);
    const proof = await seal(key, utf8.encode(JSON.stringify(grant)), binding + '/' + version);
    const row = { id, scope, device: grant.device, label: label.trim(), marker, version, salt, wrapped,
        check: await seal(key, utf8.encode('profile'), binding),
        attempts: 0, anchor: started, last: Date.now(), server: clock(server_time) };
    const store = db();
    await store.transaction('rw', store.profiles, store.grants, async () => {
        const latest = await store.profiles.get(id);
        if (latest && BigInt(latest.version) >= BigInt(version)) throw Error('Refresh your offline settings.');
        await store.grants.add({ id, version, proof });
        await store.profiles.put({ ...row, generation:latest?.generation, verifyUpgrade:true });
    });
    lockOthers();
}

export async function unlock(id, pin) {
    const store = db();
    // Reserve before doing asynchronous work. Reload or another tab cannot bypass the limit.
    const row = await store.transaction('rw', store.profiles, async () => {
        const current = await store.profiles.get(id);
        if (!current || current.blocked || current.attempts >= 5) {
            throw Error('Sign in online and set your PIN again under Shop devices.');
        }
        current.attempts++;
        await store.profiles.put(current);
        return current;
    });
    const binding = location.origin + '/' + id + '/' + row.scope;
    let key;
    try {
        key = await dataKey(await open(await pinKey(pin, row.salt), row.wrapped, binding));
    } catch {
        throw Error(row.attempts >= 5 ? 'Sign in online and set your PIN again under Shop devices.' :
            'Check your PIN. Attempts left: ' + (5 - row.attempts));
    }
    const saved = await store.grants.get([id, row.version]);
    const grant = JSON.parse(new TextDecoder().decode(await open(key, saved.proof, binding + '/' + row.version)));
    if (grant.marker !== row.marker || grant.id !== id) throw Error('Check access online.');
    await store.transaction('rw', store.profiles, async () => {
        const latest = await store.profiles.get(id);
        if (latest.blocked || latest.marker !== row.marker || latest.attempts !== row.attempts) {
            throw Error('Access changed. Try again.');
        }
        await store.profiles.update(id, { attempts: 0 });
    });
    lockOthers();
    return { key, grant };
}

export async function readOnly(grant) {
    const store = db();
    return store.transaction('rw', store.profiles, async () => {
        const row = await store.profiles.get(grant.id);
        if (!row || row.blocked || row.marker !== grant.marker) throw Error('Check access online.');
        const now = Date.now();
        const uncertain = row.uncertain || now < row.last || now < row.anchor;
        await store.profiles.update(row.id, { last: Math.max(now, row.last), uncertain });
        const estimated = row.server + now - row.anchor;
        const deadline = Math.min(clock(grant.until), row.limit ?? Infinity);
        return uncertain || !Number.isFinite(estimated) || !Number.isFinite(deadline) || estimated >= deadline;
    });
}

// A status check can shorten access or lock a profile. It never renews authority.
export async function refreshTrust() {
    if (!window.Dexie) return;
    const before = await profiles();
    if (!before.length) return;
    const start = Date.now();
    let response, result;
    try {
        response = await fetch('/api/v1/shop/sync/status', {
            headers: { Accept: 'application/json' }, cache: 'no-store', redirect: 'error',
            signal: AbortSignal.timeout?.(10000),
        });
        result = await response.json();
        observeReply(response, result);
    } catch (error) {
        checkBackend();
        throw error;
    }
    const deny = ['BLOCKED', 'CLOSED', 'RESOURCE_NOT_FOUND', 'DEVICE_PROOF_REQUIRED'].includes(result.error?.code);
    if (!deny && (!response.ok || !result.success)) return;
    const store = db();
    let changed = false;
    await store.transaction('rw', store.profiles, store.countHolds, store.recovery, async () => {
        if (!deny && result.data.device && Array.isArray(result.data.counting)) {
            const device = result.data.device;
            const held = await store.countHolds.get(device);
            if (result.data.count_active || held) {
                const counting = result.data.counting;
                if (JSON.stringify(held?.counting) !== JSON.stringify(counting)) changed = true;
                await store.countHolds.put({ device, cycle:held?.cycle ?? crypto.randomUUID(),
                    nonce:held?.nonce ?? crypto.randomUUID(), counting });
            }
        }
        for (const old of before) {
            const row = await store.profiles.get(old.id);
            if (!row || row.marker !== old.marker || row.blocked) continue;
            if (deny || !result.data.markers.includes(row.marker)) {
                await store.profiles.update(row.id, { blocked: true });
                changed = true;
            } else {
                const data = result.data;
                if (row.generation && data.generation && row.generation !== data.generation && row.device === data.device) {
                    await store.recovery.put({ profile:row.id, device:row.device, target:data.generation });
                    changed = true;
                }
                const stale = row.view && data.view && row.view !== data.view;
                if (stale) changed = true;
                await store.profiles.update(row.id, {
                    expensePilot: data.expense_pilot === true,
                    refreshRequired: Boolean(row.refreshRequired || stale),
                    server: clock(data.server_time), anchor: start, last: Date.now(),
                    limit: Math.min(row.limit ?? Infinity, data.ends_at ? clock(data.ends_at) : 0),
                });
            }
        }
    });
    if (changed) lockOthers();
}
