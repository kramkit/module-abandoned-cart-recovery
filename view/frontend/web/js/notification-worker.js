'use strict';

function campaignLink(value, action) {
    try {
        const url = new URL(value);
        const suffix = '/cartrecovery/campaign/' + action;
        if (url.protocol === 'https:' && url.origin === self.location.origin && !url.username && !url.password &&
            url.pathname.replace(/\/$/, '').endsWith(suffix) && /^[a-f0-9]{128}$/.test(url.searchParams.get('token'))) {
            return url.href;
        }
    } catch (error) {
        return null;
    }
    return null;
}

self.addEventListener('push', function (event) {
    let message;
    try {
        message = event.data.json();
    } catch (error) {
        return;
    }
    if (!message || typeof message.title !== 'string' || typeof message.body !== 'string') {
        return;
    }
    const options = {body: message.body};
    if (message.purpose === 'campaign') {
        const cart = campaignLink(message.return_url, 'resume');
        const unsubscribe = campaignLink(message.unsubscribe_url, 'unsubscribe');
        if (!cart || !unsubscribe) {
            return;
        }
        options.data = {cart: cart, unsubscribe: unsubscribe};
        if (message.unsubscribe_label && typeof Notification !== 'undefined' && Notification.maxActions > 0) {
            options.actions = [{action: 'unsubscribe', title: message.unsubscribe_label}];
        }
    } else if (message.purpose !== 'verification' || !/^[A-F0-9]{10}$/.test(message.code)) {
        return;
    }
    event.waitUntil(self.registration.showNotification(message.title, options));
});

self.addEventListener('notificationclick', function (event) {
    const data = event.notification.data;
    event.notification.close();
    if (!data) {
        return;
    }
    const link = event.action === 'unsubscribe'
        ? campaignLink(data.unsubscribe, 'unsubscribe')
        : campaignLink(data.cart, 'resume');
    if (link) {
        event.waitUntil(self.clients.openWindow(link));
    }
});
