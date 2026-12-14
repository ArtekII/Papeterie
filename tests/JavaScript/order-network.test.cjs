'use strict';
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { runInNewContext } = require('node:vm');
const { test } = require('node:test');
const source = readFileSync(require('node:path').join(__dirname, '../../public/js/order-network.js'), 'utf8');

function environment({ online = true, storage = new Map(), fetcher } = {}) {
    const events = new Map(), windowEvents = new Map(), formEvents = new Map();
    const nodes = new Map();
    for (const id of ['order-network-status', 'order-network-message', 'order-retry', 'order-reload', 'order-connectivity']) {
        nodes.set(id, { hidden: true, disabled: false, textContent: '', addEventListener(type, fn) { this[type] = fn; } });
    }
    const field = (name, value, type = 'hidden') => ({ name, value, type, disabled: false });
    const elements = [field('request_key', 'a'.repeat(64)), field('csrf_token', 'secret-csrf'), field('client_id', '1', 'select-one'), field('lines[0][product_id]', '2', 'select-one'), field('lines[0][quantity]', '3', 'number'), field('action', 'save', 'submit'), nodes.get('order-retry')];
    elements.namedItem = name => elements.find(item => item.name === name);
    const form = { elements, dataset: { networkOrder: '3' }, action: 'http://localhost/commandes',
        addEventListener(type, fn) { formEvents.set(type, fn); },
        dispatchEvent(event) { events.set(event.type, (events.get(event.type) || 0) + 1); },
        setAttribute() {}, removeAttribute() {} };
    const calls = [], redirects = [];
    const navigator = { onLine: online };
    const window = { fetch: true, AbortController, addEventListener(type, fn) { windowEvents.set(type, fn); } };
    const context = { document: { querySelector: () => form, getElementById: id => nodes.get(id), addEventListener: (type, fn) => events.set(type, fn) }, window, navigator,
        sessionStorage: { getItem: key => storage.get(key), setItem: (key, value) => storage.set(key, value), removeItem: key => storage.delete(key) },
        location: { href: 'http://localhost/commandes/nouvelle', origin: 'http://localhost', assign: url => redirects.push(url), reload() {} },
        fetch: async (url, options) => { calls.push(options); return fetcher ? fetcher(url, options) : response(200, { ok: true, redirect: '/commandes/9' }); },
        FormData: class { constructor() { this.data = elements.filter(item => item.name && !item.disabled && item.type !== 'submit').map(item => [item.name, item.value]); } entries() { return this.data.values(); } },
        URLSearchParams, URL, Event, AbortController, setTimeout, clearTimeout,
    };
    runInNewContext(source, context);
    events.get('DOMContentLoaded')();
    const tick = () => new Promise(resolve => setImmediate(resolve));
    return { calls, redirects, storage, elements, nodes, events, navigator,
        async submit() { formEvents.get('submit')({ submitter: { value: 'save' }, preventDefault() {} }); await tick(); },
        async retry() { await nodes.get('order-retry').click(); },
        async goOnline() { navigator.onLine = true; windowEvents.get('online')(); await tick(); } };
}
function response(status, data) { return { status, ok: status >= 200 && status < 300, redirected: false, headers: { get: () => 'application/json' }, json: async () => data }; }

test('offline preserves non-secret pending data; online does not automatically submit', async () => {
    const env = environment({ online: false });
    assert.equal(env.nodes.get('order-connectivity').hidden, false);
    await env.submit();
    assert.equal(env.nodes.get('order-connectivity').hidden, true);
    assert.equal(env.calls.length, 0);
    assert.equal(env.nodes.get('order-retry').hidden, false);
    assert.doesNotMatch([...env.storage.values()].join(''), /csrf|secret/);
    await env.goOnline();
    assert.equal(env.nodes.get('order-connectivity').hidden, true);
    assert.equal(env.calls.length, 0);
    await env.retry();
    assert.equal(env.calls.length, 1);
    assert.equal(env.redirects[0], 'http://localhost/commandes/9');
    assert.equal(env.storage.size, 0);
    assert.equal(env.events.get('draft:clear'), 1);
});

test('lost response retries original key and quantities with current CSRF token', async () => {
    let first = true;
    const env = environment({ fetcher: () => { if (first) { first = false; throw new TypeError('network'); } return response(200, { ok: true, redirect: '/commandes/9' }); } });
    await env.submit();
    const original = env.calls[0].body;
    env.elements.namedItem('lines[0][quantity]').value = '999';
    env.elements.namedItem('csrf_token').value = 'fresh-csrf';
    await env.retry();
    assert.equal(env.calls[1].body.get('request_key'), original.get('request_key'));
    assert.equal(env.calls[1].body.get('lines[0][quantity]'), '3');
    assert.equal(env.calls[1].body.get('csrf_token'), 'fresh-csrf');
});

test('pending attempt survives reload without automatic submission', async () => {
    const env = environment({ online: false });
    await env.submit();
    const reloaded = environment({ storage: env.storage });
    assert.equal(reloaded.calls.length, 0);
    assert.equal(reloaded.elements.namedItem('client_id').disabled, true);
    await reloaded.retry();
    assert.equal(reloaded.calls[0].body.get('lines[0][quantity]'), '3');
});

test('validation failure unlocks the form for correction and retains the draft', async () => {
    const env = environment({ fetcher: () => response(422, { ok: false, errors: ['Quantité invalide.'] }) });
    await env.submit();
    assert.equal(env.elements.namedItem('client_id').disabled, false);
    assert.equal(env.storage.size, 0);
    assert.equal(env.nodes.get('order-network-message').textContent, 'Quantité invalide.');
    assert.equal(env.events.get('draft:clear'), undefined);
});

test('HTTP permission failure is distinguished from a network outage', async () => {
    const env = environment({ fetcher: () => response(403, {}) });
    await env.submit();
    assert.match(env.nodes.get('order-network-message').textContent, /session ou vos droits/);
    assert.equal(env.storage.size, 1);
});

test('server error retains request for safe retry; conflict blocks retry', async () => {
    for (const status of [500, 409]) {
        const env = environment({ fetcher: () => response(status, { ok: false }) });
        await env.submit();
        assert.equal(env.storage.size, 1);
        assert.equal(env.nodes.get('order-retry').hidden, status === 409);
        assert.equal(env.redirects.length, 0);
    }
});
