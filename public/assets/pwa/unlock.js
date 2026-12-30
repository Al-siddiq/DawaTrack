import { localWork } from '/assets/js/shared/local-work.js';
import { profiles, unlock, readOnly, onLock, refreshTrust, lockOthers } from '/assets/js/shared/offline-trust.js';

const form = document.querySelector('form');
const state = document.querySelector('#state');
const account = document.querySelector('select');
const pin = document.querySelector('input');
const close = document.querySelector('button[type="button"]');
let session, generation = 0, lastActivity;

function lock() {
    generation++;
    session = null;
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
window.addEventListener('online', () => {
    lock();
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
async function show() {
    const active = session;
    if (!active) return;
    if (idle() || document.hidden) return lock();
    try {
        const expired = await readOnly(active.grant);
        if (session !== active) return;
        state.textContent = expired ? 'View only. Connect to the internet to check your access.' :
            'Your PIN is correct. Connect to the internet to open your shop records.';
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
        // Bind to this unlock only. No live Shop actions until data preparation and transport exist.
        session.work = localWork(result, () => session === result && !document.hidden && !idle());
        lastActivity = performance.now();
        form.hidden = true;
        close.hidden = false;
        document.querySelector('h1').textContent = 'Profile unlocked';
        await show();
    } catch (error) {
        if (attempt === generation) state.textContent = error.name === 'Error' ? error.message : 'Please sign in online to check access.';
    } finally {
        form.querySelector('button').disabled = false;
    }
};

try {
    if (navigator.onLine) refreshTrust().catch(() => {});
    for (const row of await profiles()) {
        if (!row.blocked) account.add(new Option(row.label, row.id));
    }
    if (account.options.length) lock();
} catch {
    state.textContent = 'Connect to the internet to check this device. Keep your saved data.';
}
