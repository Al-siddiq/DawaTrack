import { changeHold } from './count-sheets.js';
import { apiRequest } from '../api/http-client.js';
import { db, unlock, refreshTrust } from './offline-trust.js';
import { operationSender } from './operation-sender.js';
import { localWork } from './local-work.js';

async function logo(brand, signal) {
    if (!brand.logo) return;
    if (!/^\/brand-assets\/[a-f0-9-]{36}\?v=[a-f0-9]{64}$/.test(brand.logo)) throw Error('Check your shop logo.');
    const response = await fetch(brand.logo, { redirect: 'error', credentials: 'omit', signal });
    const blob = await response.blob();
    if (!response.ok || !['image/png', 'image/jpeg'].includes(blob.type) || blob.size > 2097152) {
        throw Error('Check your shop logo and try again.');
    }
    const digest = await crypto.subtle.digest('SHA-256', await blob.arrayBuffer());
    const hash = Array.from(new Uint8Array(digest), n => n.toString(16).padStart(2, '0')).join('');
    if (!brand.logo.endsWith('?v=' + hash)) throw Error('Refresh the shop logo online.');
    brand.image = await new Promise((resolve, reject) => {
        const reader = new FileReader();
        reader.onload = () => resolve(reader.result);
        reader.onerror = () => reject(Error('Could not save the shop logo.'));
        reader.readAsDataURL(blob);
    });
}

export async function download(scope, pin, signal, notice, sendOnly = false, test = false, hold = '', recover = false) {
    const row = await db().profiles.where('scope').equals(scope).first();
    if (!row) throw Error('Set your offline PIN first.');
    const session = await unlock(row.id, pin);
    const work = localWork(session, () => !signal.aborted && !document.hidden);
    const transition = () => changeHold({ ...session, work }, hold, async (path, body) =>
        (await apiRequest('/api/v1/shop/sync/' + path, { method:'POST', body:JSON.stringify(body), signal, cache:'no-store' })).data);
    if (hold === 'release') return transition();
    const send = operationSender(work, signal, notice, false);
    if (recover) notice('Checking saved records. No sales will be sent.');
    const review = recover ? await send.recover() : await send(true);
    if (sendOnly || review) return review;
    if (test) {
        // Never infer a test installation from a URL or local setting.
        const { data } = await apiRequest('/api/v1/shop/sync/status', { cache: 'no-store', signal });
        const saved = await work.prepared();
        if (!data.expense_pilot || !data.markers.includes(row.marker) || data.view !== row.view ||
            !saved || saved.readOnly || saved.pendingAck) {
            throw Error('Refresh your test shop records first.');
        }
        const draft = await work.saveDraft([{ type: 'money.expense', payload: {
            channel: 'TRANSFER', amount: '1.00', description: 'WP6 isolated verification',
        } }]);
        const slip = await work.confirm(draft);
        notice('Saved on this phone. Waiting to send.');
        await send();
        const result = await work.receipt(slip.reference);
        if (!result) throw Error('Check the saved record before trying again.');
        return result.state !== 'ACCEPTED';
    }
    let restarted = false, applied = false;
    for (let step = 1; ; step++) {
        const request = await work.nextDownload();
        const ack = request.action === 'acknowledge';
        notice(ack ? 'Confirming your saved records…' : 'Downloading shop records… ' + step);
        const body = { provision_id: row.id, marker: session.grant.marker, token: request.token };
        let data;
        try {
            const reply = await apiRequest('/api/v1/shop/sync/' + request.action, {
                method: 'POST', body: JSON.stringify(body), signal, cache: 'no-store',
            });
            data = reply.data;
        } catch (error) {
            if (['DOWNLOAD_CHANGED', 'GENERATION_CHANGED', 'PROVISION_CHANGED', 'DEVICE_PROOF_REQUIRED',
                'BLOCKED', 'CLOSED', 'PERMISSION_DENIED', 'RESOURCE_NOT_FOUND'].includes(error.code)) {
                await work.applyDownload(request, null);
                if (error.code === 'GENERATION_CHANGED') await work.pause(null);
                if (error.code === 'DOWNLOAD_CHANGED' && !restarted) {
                    restarted = true;
                    continue;
                }
                await refreshTrust().catch(() => {});
            }
            if (ack && !error.status) throw Error('Records saved. Connect and refresh again to confirm.');
            throw error;
        }
        if (data.complete) {
            const prior = await work.prepared().catch(() => null);
            if (prior?.branding.logo && prior.branding.logo === data.branding.logo && prior.branding.image) {
                data.branding.image = prior.branding.image;
            } else {
                await logo(data.branding, signal);
            }
        }
        await work.applyDownload(request, data);
        if (ack && applied) {
            window.dispatchEvent(new Event('dt:records-refreshed'));
            await send.report(true);
            if (hold === 'pause') await transition();
            return review;
        }
        if (data.complete) applied = true;
    }
}
