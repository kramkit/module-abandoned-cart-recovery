'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const test = require('node:test');

const script = name => fs.readFileSync(path.join(__dirname, '../../view/frontend/web/js/', name + '.js'), 'utf8');
const location = new URL('https://shop.example.com/cartrecovery/channel/index/');
const worker = 'https://shop.example.com/cartrecovery/channel/notifications/site/1/';

function shopper(settings = {}) {
    const actions = [];
    const button = {disabled: true};
    const status = {};
    const data = {endpoint: 'https://fcm.googleapis.com/wp/fixture', keys: {auth: 'example', p256dh: 'key'}};
    const key = new Uint8Array([4, 2, 1]);
    const form = {
        elements: {permission: {checked: false}, destination: {value: ''}},
        dataset: {worker, publicKey: 'BAIB', denied: 'denied', dismissed: 'dismissed', cancelled: 'cancelled', unsupported: 'unsupported', failed: 'failed'},
        querySelector: selector => selector === '[role=status]' ? status : button,
        addEventListener(name, fn) {
            this.send = () => fn({preventDefault() {}});
        },
        submit() {
            actions.push('submit');
        }
    };
    const subscription = {options: {applicationServerKey: settings.old ? [4, 5] : key},
        toJSON: () => data, unsubscribe: async () => {
            actions.push('unsubscribe');
            if (settings.cancelDuringRotation) {
                form.elements.permission.checked = false;
            }
            return true;
        }};
    const pushManager = {
        getSubscription: async () => settings.existing ? subscription : null,
        subscribe: async options => {
            assert.equal(options.userVisibleOnly, true);
            assert.deepEqual([...options.applicationServerKey], [...key]);
            actions.push('subscribe');
            if (settings.cancelDuringSubscribe) {
                form.elements.permission.checked = false;
            }
            return subscription;
        }
    };
    const navigator = {serviceWorker: {
        register: async (url, options) => {
            assert.equal(url, worker);
            assert.equal(options.scope, worker);
            actions.push('register');
            return {active: {state: 'activated'}, pushManager};
        }
    }};
    const Notification = {permission: settings.permission, requestPermission: async () => {
        actions.push('requestPermission');
        if (settings.cancel) {
            form.elements.permission.checked = false;
        }
        return settings.dismiss ? 'default' : settings.denied ? 'denied' : 'granted';
    }};
    const document = {querySelectorAll: () => [form]};
    vm.runInNewContext(script('browser-push'), {
        atob, navigator, document, URL, location, Notification, setTimeout, clearTimeout,
        window: {isSecureContext: !settings.insecure, PushManager: {}, Notification}
    });
    return {button, form, data, actions, status};
}

test('registration needs consent and a user action, then posts a browser subscription once', async () => {
    const {form, data, button, actions} = shopper();
    await form.send();
    assert.deepEqual(actions, []);
    form.elements.permission.checked = true;
    await Promise.all([form.send(), form.send()]);
    assert.deepEqual(actions, ['requestPermission', 'register', 'subscribe', 'submit']);
    assert.deepEqual(JSON.parse(form.elements.destination.value), data);
    assert.equal(button.disabled, true);
});

test('an unsupported browser or denied permission makes no submission', async () => {
    const disabled = shopper({insecure: true});
    assert.equal(disabled.button.disabled, true);
    assert.equal(disabled.status.textContent, 'unsupported');
    const {form, actions, status, button} = shopper({denied: true});
    form.elements.permission.checked = true;
    await form.send();
    assert.deepEqual(actions, ['requestPermission']);
    assert.equal(status.textContent, 'denied');
    assert.equal(button.disabled, false);
});

test('dismissal and withdrawn consent avoid subscription and explain what happened', async () => {
    for (const [settings, outcome] of [[{dismiss: true}, 'dismissed'], [{cancel: true}, 'cancelled']]) {
        const {form, actions, status, button} = shopper(settings);
        form.elements.permission.checked = true;
        await form.send();
        assert.deepEqual(actions, ['requestPermission']);
        assert.equal(status.textContent, outcome);
        assert.equal(button.disabled, false);
    }
});

test('withdrawal while creating or replacing a subscription leaves no new subscription', async () => {
    for (const [settings, expected] of [
        [{cancelDuringSubscribe: true}, ['register', 'subscribe', 'unsubscribe']],
        [{existing: true, old: true, cancelDuringRotation: true}, ['register', 'unsubscribe']]
    ]) {
        const {form, actions, status, button} = shopper({...settings, permission: 'granted'});
        form.elements.permission.checked = true;
        await form.send();
        assert.deepEqual(actions, expected);
        assert.equal(form.elements.destination.value, '');
        assert.equal(status.textContent, 'cancelled');
        assert.equal(button.disabled, false);
    }
});

test('an existing browser grant still requires marketing consent and does not prompt twice', async () => {
    const {form, actions} = shopper({permission: 'granted'});
    await form.send();
    assert.deepEqual(actions, []);
    form.elements.permission.checked = true;
    await form.send();
    assert.deepEqual(actions, ['register', 'subscribe', 'submit']);
});

test('reuse existing subscriptions except after a VAPID key change', async () => {
    for (const old of [false, true]) {
        const {form, actions} = shopper({existing: true, old});
        form.elements.permission.checked = true;
        await form.send();
        assert.deepEqual(actions, ['requestPermission', 'register', ...(old ? ['unsubscribe', 'subscribe'] : []), 'submit']);
    }
});

test('worker displays codes and opens only signed-format HTTPS store links on explicit clicks', async () => {
    const events = {};
    const messages = [];
    const opened = [];
    const self = {location, addEventListener: (name, fn) => { events[name] = fn; },
        clients: {openWindow: async url => opened.push(url)},
        registration: {showNotification: async (title, options) => messages.push({title, ...options})}};
    vm.runInNewContext(script('notification-worker'), {URL, self, Notification: {maxActions: 2}});
    const push = value => events.push({data: {json: () => value}, waitUntil() {}});
    const click = (message, action = '') => events.notificationclick({action, waitUntil() {}, notification: {
        ...message, close() {}
    }});
    const text = {title: 'Notifications', body: 'Review your cart'};
    push({...text, purpose: 'verification', code: 'ABC0123456'});
    click(messages[0]);
    assert.deepEqual(opened, []);
    const link = route => location.origin + '/en/cartrecovery/campaign/' + route + '/?___store=en&token=' + 'a'.repeat(128);
    const campaign = {...text, purpose: 'campaign', return_url: link('resume'), unsubscribe_url: link('unsubscribe'),
        unsubscribe_label: 'Unsubscribe'};
    push(campaign);
    assert.equal(messages[1].actions[0].action, 'unsubscribe');
    click(messages[1]);
    click(messages[1], 'unsubscribe');
    assert.deepEqual(opened, [link('resume'), link('unsubscribe')]);
    for (const url of [link('resume').replace('shop.', 'other.'), 'javascript:void(0)', link('other'), link('resume').slice(0, -1)]) {
        push({...campaign, return_url: url});
        click({data: {cart: url}});
    }
    assert.equal(messages.length, 2);
    assert.equal(opened.length, 2);
});
