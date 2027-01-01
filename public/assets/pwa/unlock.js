import { startConnectivity, canSync } from '/assets/js/shared/connectivity.js';
import { countBook, showCounts } from '/assets/js/shared/count-sheets.js';
import { db } from '/assets/js/shared/offline-trust.js';
const counts = document.querySelector('#counts');
import { watchStatus } from '/assets/js/shared/sync-status.js';
import { movements } from '/assets/js/shared/movements.js';
const movementPanel = document.querySelector('#movements');
import { trading } from '/assets/js/shared/trading.js';
const trade = document.querySelector('#trading');
const hint = document.querySelector('.hint');
import { localWork } from '/assets/js/shared/local-work.js';
import { profiles, unlock, readOnly, onLock, refreshTrust, lockOthers } from '/assets/js/shared/offline-trust.js';

const form = document.querySelector('form');
const state = document.querySelector('#state');
const account = document.querySelector('select');
const pin = document.querySelector('input');
const close = document.querySelector('button[type="button"]');
const panel = document.querySelector('#records');
const kind = document.querySelector('#kind');
const list = panel.querySelector('ul');
const more = document.querySelector('#more');
const icon = document.querySelector('header img');
const originalIcon = icon.src;
let session, generation = 0, lastActivity;

function lock() {
    generation++;
    session?.status?.abort();
    counts.replaceChildren();
    movementPanel.replaceChildren();
    movementPanel.hidden = true;
    trade.replaceChildren();
    trade.hidden = true;
    hint.hidden = false;
    session = null;
    icon.src = originalIcon;
    panel.hidden = true;
    list.replaceChildren();
    kind.replaceChildren();
    pin.value = '';
    close.hidden = true;
    form.hidden = !account.options.length;
    state.textContent = 'Select your name and enter your PIN.';
    document.querySelector('h1').textContent = 'Your shop is locked';
}

onLock(lock);
lockOthers();
close.onclick = lock;
account.onchange = lock;
window.addEventListener('pagehide', lock);
document.addEventListener('visibilitychange', () => { if (document.hidden) lock(); });
const reconnect = document.querySelector('main > a');
window.addEventListener('dt:connection-status', () => {
    reconnect.textContent = canSync() ? 'Connection is back. Open your shop' : 'Try again online';
});
window.addEventListener('dt:backend-ready', () => {
    lock();
    if (!account.options.length) state.textContent = 'Open your shop to sign in.';
    refreshTrust().catch(() => {});
});

function idle() {
    return performance.now() - lastActivity >= 300000;
}
for (const event of ['pointerdown', 'keydown']) {
    document.addEventListener(event, () => {
        if (session && idle()) lock();
        lastActivity = performance.now();
    });
}
async function browse(append) {
    const active = session;
    if (!active) return;
    const revision = ++active.view;
    const selection = kind.value;
    more.hidden = true;
    if (!append) list.replaceChildren();
    try {
        const { items } = await active.work.records(selection, append ? active.after : '');
        const fragment = document.createDocumentFragment();
        for (const item of items) {
            const li = document.createElement('li');
            if (selection === 'product') {
                const stock = await active.work.balance('stock', item.id);
                li.textContent = item.name + ' · ₦' + item.price + ' per ' + item.unit +
                    (stock.working === null ? '' : ' · ' + stock.working + ' in stock');
            } else if (selection === 'customer') {
                li.textContent = item.name + (item.status === 'INACTIVE' ? ' (inactive)' : '');
            } else {
                const buyer = await active.work.balance('customer', item.customer);
                li.textContent = (buyer.customer?.name ?? 'Customer') + ' · ₦' + (await active.work.balance('bill', item.id)).working +
                    ' owed' + (item.due_date ? ' · Due ' + item.due_date : '');
            }
            fragment.append(li);
        }
        if (session !== active || active.view !== revision) return;
        if (!items.length && !append) list.textContent = 'No records saved here.';
        list.append(fragment);
        active.after = items.at(-1)?.id;
        more.hidden = items.length < 50;
    } catch { if (session === active) lock(); }
}
kind.onchange = () => browse(false);
more.onclick = () => browse(true);

async function show() {
    const active = session;
    if (!active) return;
    if (idle() || document.hidden) return lock();
    try {
        const expired = await readOnly(active.grant);
        if (active.counting) {
            if (expired && !active.expired) lock();
            return;
        }
        if (await db().countHolds.get(active.grant.device)) return lock();
        const saved = active.saved;
        if (session !== active) return;
        if (saved) {
            if (expired && (!trade.hidden || !movementPanel.hidden)) return lock();
            state.textContent = (trade.hidden && movementPanel.hidden ? 'View only. Saved ' : 'Saved ') + new Date(saved.asOf).toLocaleString() +
                '. Records may have changed.' + (saved.pendingAck ? ' Connect to confirm the download.' : '') +
                (expired ? ' Check your access online.' : '');
            return;
        }
        state.textContent = expired ? 'View only. Connect to DawaTrack to check your access.' :
            'Your PIN is correct. Connect to DawaTrack to open your shop records.';
    } catch { lock(); }
}
setInterval(show, 5000);

form.onsubmit = async event => {
    event.preventDefault();
    const attempt = ++generation;
    const value = pin.value;
    pin.value = '';
    form.querySelector('button').disabled = true;
    try {
        const result = await unlock(account.value, value);
        if (attempt !== generation || document.hidden) return;
        session = result;
        // Bind every selector to this unlock only.
        session.work = localWork(result, () => session === result && !document.hidden && !idle());
        lastActivity = performance.now();
        form.hidden = true;
        close.hidden = false;
        document.querySelector('h1').textContent = 'Profile unlocked';
        if (await db().countHolds.get(result.grant.device)) {
            result.counting = true;
            result.expired = await readOnly(result.grant);
            if (session !== result) return;
            state.textContent = 'Shop records are paused. Go to Shop devices online to end the pause after counting.';
            hint.hidden = true;
            if (result.grant.rights.permissions.includes('reconciliation.count')) {
                const host = document.createElement('div');
                await showCounts(host,countBook(result, () => session === result && !document.hidden && !idle()));
                if (session === result) counts.replaceChildren(host);
            }
            return;
        }
        const saved = await result.work.prepared();
        if (session !== result) return;
        if (saved && navigator.serviceWorker?.controller && location.pathname === '/') {
            result.saved = saved;
            result.view = 0;
            document.querySelector('h1').textContent = saved.branding.name;
            if (saved.branding.image) icon.src = saved.branding.image;
            for (const [key, label] of Object.entries({ product: 'Products', customer: 'Customers', bill: 'Unpaid bills' })) {
                if (saved.kinds.includes(key)) kind.add(new Option(label, key));
            }
            panel.hidden = !kind.options.length;
            if (!panel.hidden) await browse(false);
            if (session !== result) return;
            result.status = new AbortController();
            await watchStatus(document.querySelector('#activity'), result.work, result.status.signal);
            if (saved.movements && !saved.readOnly && !saved.pendingAck && session === result) {
                const host = document.createElement('div');
                movementPanel.replaceChildren(host);
                movementPanel.hidden = false;
                hint.hidden = true;
                await movements(host, result, () => panel.hidden ? null : browse(false));
            }
            if (saved.trading && !saved.readOnly && !saved.pendingAck && session === result) {
                const host = document.createElement('div');
                trade.replaceChildren(host);
                trade.hidden = false;
                hint.hidden = true;
                await trading(host, result, () => panel.hidden ? null : browse(false));
            }
        }
        await show();
    } catch (error) {
        if (session && attempt === generation) lock();
        else if (attempt === generation) state.textContent = error.name === 'Error' ? error.message : 'Please sign in online to check access.';
    } finally {
        form.querySelector('button').disabled = false;
    }
};

try {
    startConnectivity({ locked: true });
    for (const row of await profiles()) {
        if (!row.blocked) account.add(new Option(row.label, row.id));
    }
    if (account.options.length) lock();
} catch {
    state.textContent = 'Connect to DawaTrack to check this device. Keep your saved data.';
}
