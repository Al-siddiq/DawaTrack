const guide = document.querySelector('[data-shop-install]');
const button = guide?.querySelector('button');
const status = guide?.querySelector('[role="status"]');
const installed = () => {
    if (guide) guide.hidden = true;
};

if (matchMedia('(display-mode: standalone)').matches || navigator.standalone) installed();

if (button) {
    window.addEventListener('beforeinstallprompt', event => {
        event.preventDefault();
        button.hidden = false;
        button.onclick = async () => {
            button.hidden = true;
            button.onclick = null;
            try {
                await event.prompt();
                if ((await event.userChoice).outcome === 'accepted') installed();
            } catch {
                status.textContent = 'Use your browser menu to add this shop to your home screen.';
            }
        };
    });
    window.addEventListener('appinstalled', installed);
}

function unavailable() {
    if (status) status.textContent = 'We could not prepare the start screen. You can still sign in online. Try again later.';
}

if (window.isSecureContext && 'serviceWorker' in navigator) {
    navigator.serviceWorker.register('/service-worker.js', { scope: '/', updateViaCache: 'none' })
        .then(registration => {
            const worker = registration.installing;
            if (!worker || registration.active) return;
            worker.addEventListener('statechange', () => {
                if (worker.state === 'redundant' && !registration.active) unavailable();
            });
        }).catch(unavailable);
} else {
    unavailable();
}
