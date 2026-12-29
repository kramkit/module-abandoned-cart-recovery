(function () {
    'use strict';

    function decodeKey(value) {
        const base64 = value.replace(/-/g, '+').replace(/_/g, '/');
        return Uint8Array.from(atob(base64.padEnd(Math.ceil(base64.length / 4) * 4, '=')), function (c) {
            return c.charCodeAt(0);
        });
    }

    // The worker is scoped to the notification URL. It never controls the checkout or the account page.
    function waitForActivation(registration) {
        if (registration.active && registration.active.state === 'activated') {
            return Promise.resolve();
        }
        const worker = registration.installing || registration.waiting || registration.active;
        return new Promise(function (resolve, reject) {
            const timer = setTimeout(function () {
                finish(false);
            }, 15000);
            function finish(ok) {
                clearTimeout(timer);
                worker.removeEventListener('statechange', check);
                if (ok) {
                    resolve();
                } else {
                    reject(new Error());
                }
            }
            function check() {
                if (worker.state === 'activated' || worker.state === 'redundant') {
                    finish(worker.state === 'activated');
                }
            }
            worker.addEventListener('statechange', check);
            check();
        });
    }

    async function enroll(form) {
        const url = new URL(form.dataset.worker, location.href);
        if (url.origin !== location.origin || url.protocol !== 'https:') {
            throw new Error();
        }
        const permission = Notification.permission === 'granted' ? 'granted' : await Notification.requestPermission();
        if (permission !== 'granted') {
            return permission === 'denied' ? 'denied' : 'dismissed';
        }
        if (!form.elements.permission.checked) {
            return 'cancelled';
        }
        const key = decodeKey(form.dataset.publicKey);
        const registration = await navigator.serviceWorker.register(url.href, {
            scope: new URL('./', url).href,
            updateViaCache: 'none'
        });
        await waitForActivation(registration);
        const push = registration.pushManager;
        let subscription = await push.getSubscription();
        if (!form.elements.permission.checked) {
            return 'cancelled';
        }
        if (subscription) {
            const existing = new Uint8Array(subscription.options.applicationServerKey);
            if (existing.length !== key.length || !existing.every(function (byte, i) { return byte === key[i]; })) {
                await subscription.unsubscribe();
                subscription = null;
            }
        }
        if (!subscription) {
            if (!form.elements.permission.checked) {
                return 'cancelled';
            }
            subscription = await push.subscribe({userVisibleOnly: true, applicationServerKey: key});
            if (!form.elements.permission.checked) {
                await subscription.unsubscribe();
                return 'cancelled';
            }
        }
        form.elements.destination.value = JSON.stringify(subscription.toJSON());
        form.submit();
        return 'submitted';
    }

    function initialize() {
        document.querySelectorAll('form[data-recovery-push]').forEach(function (form) {
            const button = form.querySelector('button[type=submit]');
            const status = form.querySelector('[role=status]');
            if (!window.isSecureContext || !('serviceWorker' in navigator) ||
                !('PushManager' in window) || !('Notification' in window)) {
                status.textContent = form.dataset.unsupported;
                return;
            }
            button.disabled = false;
            form.addEventListener('submit', async function (event) {
                event.preventDefault();
                if (button.disabled || !form.elements.permission.checked) {
                    return;
                }
                button.disabled = true;
                status.textContent = form.dataset.waiting;
                try {
                    const outcome = await enroll(form);
                    if (outcome === 'submitted') {
                        return;
                    }
                    status.textContent = form.dataset[outcome] || form.dataset.failed;
                } catch (error) {
                    status.textContent = form.dataset.failed;
                }
                button.disabled = false;
            });
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initialize, {once: true});
    } else {
        initialize();
    }
}());
