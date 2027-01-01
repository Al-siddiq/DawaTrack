import { canSync, checkBackend } from './connectivity.js';
import { apiRequest } from '../api/http-client.js';

const messages = {
    other: 'An earlier record needs its original user. Lock this profile and let them sign in.',
    busy: 'This phone is already sending records. Try again shortly.',
    unsupported: 'Update the app before sending this record.',
    wait: 'Please wait before trying again. Your record is saved on this phone.',
    gap: 'An earlier record needs checking. Keep your saved records.',
    paused: 'Sign in and check the original record before trying again.',
};

// Only an unlocked, authenticated workspace may send. No service worker submission.
export function operationSender(work, signal, notice, automatic = true) {
    const owner = crypto.randomUUID();
    let running;
    const post = async (path, body) => (await apiRequest('/api/v1/shop/sync/' + path, {
        method: 'POST', body: JSON.stringify(body), signal, cache: 'no-store',
    })).data;

    async function requireConnection(manual) {
        if (manual && !signal.aborted && !document.hidden) await checkBackend();
        if (signal.aborted || document.hidden || !canSync()) throw Error('Connect to check your saved records.');
    }

    async function drain(manual) {
        await requireConnection(manual);
        const caps = await work.negotiate(post);
        let attention = false;
        for (;;) {
            if (signal.aborted || document.hidden || !canSync()) throw Error('Connect to check your saved records.');
            const job = await work.claim(owner, manual, caps);
            if (job.stop === 'empty') return attention;
            if (job.stop) throw Error(messages[job.stop]);
            lastReport = 0;
            window.dispatchEvent(new Event('dt:sync-status'));
            const command = job.body.command;
            try {
                let result;
                if (job.lookup) {
                    result = await post('outcome', job.body);
                    if (result?.operation_id !== command.operation_id) throw Error('Check your saved record.');
                }
                if (!job.lookup || result.state === 'UNKNOWN') result = await post('push', job.body);
                await work.finish(owner, command, result);
                attention ||= result.state !== 'ACCEPTED';
            } catch (error) {
                const pause = Boolean(error.status && error.status < 500 && ![408, 429].includes(error.status));
                await work.finish(owner, command, null, { pause, after: error.retryAfter ?? 0 });
                if (['GENERATION_CHANGED','SEQUENCE_GAP','IDENTITY_CONFLICT'].includes(error.code)) {
                    await work.pause(null);
                    throw Error('Keep your records. Sign in online and choose Check saved work.');
                }
                if (error.code === 'COUNT_IN_PROGRESS') throw Error(error.message);
                throw Error(pause ? messages.paused : 'We could not confirm the record. Keep it on this phone. We will check again.');
            }
        }
    }

    let lastReport = 0;
    async function report(force = false) {
        if (signal.aborted || !canSync() || document.hidden || (!force && Date.now() - lastReport < 60000)) return;
        try {
            await work.reportProgress(post);
            lastReport = Date.now();
        } catch {
            if (!signal.aborted) notice('Device progress could not be checked. Keep your saved records.');
        }
        window.dispatchEvent(new Event('dt:sync-status'));
    }

    function send(manual = false) {
        running ??= drain(manual).finally(async () => {
            await report(manual);
            running = null;
            window.dispatchEvent(new Event('dt:sync-status'));
        });
        return running;
    }
    function wake() {
        if (signal.aborted || !canSync() || document.hidden || running) return;
        send().then(review => { if (review) notice('A saved record needs checking.'); })
            .catch(error => { if (!signal.aborted) notice(error.message); });
    }
    if (automatic) for (const event of ['dt:backend-ready', 'focus', 'dt:operation-saved']) window.addEventListener(event, wake, { signal });
    const timer = automatic ? setInterval(wake, 15000) : null;
    signal.addEventListener('abort', () => clearInterval(timer), { once: true });
    send.recover = async () => {
        await requireConnection(true);
        return work.negotiate(post, true);
    };
    send.report = report;
    return send;
}
