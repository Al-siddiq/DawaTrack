// One monitor per document. Browser signals request a check, never a state change.
// A freshly served workspace can start its normal requests immediately. The
// cached locked screen starts disconnected and never sends business records.
const delays = [5000, 10000, 20000, 30000, 60000];
let started = false, reachable = true, serviceIssue = false, failures = 0, timer, probe;
export const checkingConnection = () => Boolean(probe);
export const canSync = () => reachable && !serviceIssue;
export const backendOnline = () => reachable;
export const connectionLabel = () => probe ? 'Checking connection…' :
    serviceIssue ? 'DawaTrack replied but could not finish the check. Try again shortly.' :
    reachable ? 'Connected to DawaTrack' : 'Offline';

function schedule() {
    clearTimeout(timer);
    if (!started || document.hidden) return;
    const delay = reachable ? 60000 : delays[Math.min(failures - 1, delays.length - 1)];
    timer = setTimeout(checkBackend, delay);
}

function publish(next, issue = false) {
    const wasReady = canSync();
    serviceIssue = issue;
    const changed = reachable !== next;
    reachable = next;
    failures = next ? 0 : failures + 1;
    schedule();
    if (changed) window.dispatchEvent(new Event(next ? 'dt:connected' : 'dt:disconnected'));
    if (!wasReady && canSync()) window.dispatchEvent(new Event('dt:backend-ready'));
    window.dispatchEvent(new Event('dt:connection-status'));
}

// A fresh API reply takes precedence over an older, slower probe. Business
// errors remain the caller's responsibility. Never replay a request here.
export function observeReply(response, payload) {
    if (!started) return;
    if (response.redirected) {
        checkBackend();
        return;
    }
    const valid = payload?.success === true && Object.hasOwn(payload, 'data');
    const refused = payload?.success === false && typeof payload.error?.code === 'string';
    if (!valid && !refused) {
        if (response.ok) checkBackend();
        return;
    }
    // A refusal proves reachability but cannot unlock a paused sender.
    if (!response.ok && !reachable) {
        publish(true, true);
        checkBackend();
        return;
    }
    const wasChecking = Boolean(probe);
    if (probe) {
        probe.controller.abort();
        probe = null;
    }
    if (!reachable || (serviceIssue && valid && response.ok)) publish(true);
    else {
        schedule();
        if (wasChecking) window.dispatchEvent(new Event('dt:connection-status'));
    }
}

export function checkBackend() {
    if (!started || document.hidden) return Promise.resolve(canSync());
    if (probe) return probe.result;
    clearTimeout(timer);
    const controller = new AbortController();
    const current = { controller };
    probe = current;
    current.result = Promise.resolve().then(async () => {
        const timeout = setTimeout(() => controller.abort(), 5000);
        let ok = false, issue = false;
        try {
            const response = await fetch('/api/v1/health/live', {
                cache: 'no-store', credentials: 'omit', redirect: 'error',
                headers: { Accept: 'application/json' }, signal: controller.signal,
            });
            const body = await response.json().catch(() => null);
            // An HTTP error means a server replied, but cannot wake sync.
            // A successful HTML page (for example a portal) is not our API.
            issue = response.status >= 400;
            ok = issue || (response.ok && body?.success === true && body.data?.status === 'ok');
        } catch {
            // Only this bounded, read-only check can declare a loss.
        } finally {
            clearTimeout(timeout);
        }
        if (probe === current) {
            probe = null;
            publish(ok, issue);
        }
        return canSync();
    });
    window.dispatchEvent(new Event('dt:connection-status'));
    return current.result;
}

export function startConnectivity({ locked = false } = {}) {
    if (started) return;
    started = true;
    reachable = !locked;
    for (const name of ['online', 'offline', 'focus']) window.addEventListener(name, checkBackend);
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) {
            checkBackend();
            return;
        }
        clearTimeout(timer);
        probe?.controller.abort();
        probe = null;
    });
    checkBackend();
}
