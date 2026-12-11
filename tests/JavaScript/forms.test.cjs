'use strict';

const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { test } = require('node:test');
const { runInNewContext } = require('node:vm');

// Exercise the real script with a small DOM adapter; no server or browser needed.
function environment() {
    const documentListeners = new Map();
    const windowListeners = new Map();
    class Form {
        constructor(method = 'post', elements = []) {
            this.method = method;
            this.elements = elements;
            this.attributes = new Map();
            this.messages = [];
        }
        getAttribute(name) { return this.attributes.get(name) ?? null; }
        setAttribute(name, value) { this.attributes.set(name, value); }
        removeAttribute(name) { this.attributes.delete(name); }
        appendChild(element) {
            const target = element.tagName === 'P' ? this.messages : this.elements;
            target.push(element);
            element.remove = () => { target.splice(target.indexOf(element), 1); };
        }
    }
    const document = {
        addEventListener: (type, callback) => documentListeners.set(type, callback),
        createElement: tag => ({ tagName: tag.toUpperCase(), type: '', name: '', value: '', disabled: false,
            setAttribute(name, value) { this[name] = value; } }),
    };
    const window = { addEventListener: (type, callback) => windowListeners.set(type, callback) };
    runInNewContext(readFileSync(join(__dirname, '../../public/js/forms.js'), 'utf8'), {
        document, window, HTMLFormElement: Form, queueMicrotask,
    });
    return {
        Form,
        submit(form, submitter = null, cancelled = false) {
            const event = {
                target: form, submitter, defaultPrevented: cancelled,
                preventDefault() { this.defaultPrevented = true; },
            };
            documentListeners.get('submit')(event);
            return event;
        },
        pageshow() { windowListeners.get('pageshow')(); },
    };
}

function button(name = '', value = '') {
    return { type: 'submit', name, value, disabled: false };
}

test('a POST blocks repeats, disables buttons and preserves successful controls', async () => {
    const env = environment();
    const save = button('action', 'save');
    const add = button('action', 'add_line');
    const alreadyDisabled = { ...button(), disabled: true };
    const csrf = { type: 'hidden', name: 'csrf_token', value: 'token', disabled: false };
    const quantity = { type: 'number', name: 'lines[0][quantity]', value: '2', disabled: false };
    const form = new env.Form('post', [save, add, alreadyDisabled, csrf, quantity]);
    assert.equal(env.submit(form, save).defaultPrevented, false);
    await Promise.resolve();
    assert.equal(save.disabled, true);
    assert.equal(add.disabled, true);
    assert.equal(form.getAttribute('aria-busy'), 'true');
    assert.equal(form.messages[0].textContent, 'Envoi en cours…');
    assert.equal(form.messages[0].role, 'status');
    assert.deepEqual(form.elements.filter(element => !element.disabled).map(element => [element.name, element.value]), [
        ['csrf_token', 'token'], ['lines[0][quantity]', '2'], ['action', 'save'],
    ]);
    assert.equal(env.submit(form, save).defaultPrevented, true);
    await Promise.resolve();
    assert.equal(save.disabled, true, 'a cancelled duplicate must not unlock the first request');
    env.pageshow();
    assert.equal(save.disabled, false);
    assert.equal(add.disabled, false);
    assert.equal(alreadyDisabled.disabled, true);
    assert.equal(form.getAttribute('aria-busy'), null);
    assert.equal(form.elements.length, 5);
    assert.equal(form.messages.length, 0);
    assert.equal(env.submit(form, save).defaultPrevented, false);
});

test('add/remove actions keep the clicked name and value', () => {
    for (const [name, value] of [['action', 'add_line'], ['remove_line', '2']]) {
        const env = environment();
        const submitter = button(name, value);
        const form = new env.Form('post', [submitter, button('action', 'save')]);
        env.submit(form, submitter);
        assert.deepEqual(form.elements.filter(element => !element.disabled).map(element => [element.name, element.value]), [[name, value]]);
    }
});

test('GET filters and already cancelled submits remain usable', () => {
    const env = environment();
    const submitter = button();
    const form = new env.Form('get', [submitter]);
    assert.equal(env.submit(form, submitter).defaultPrevented, false);
    assert.equal(env.submit(form, submitter).defaultPrevented, false);
    assert.equal(submitter.disabled, false);
    form.method = 'post';
    env.submit(form, submitter, true);
    assert.equal(submitter.disabled, false);
    assert.equal(form.getAttribute('aria-busy'), null);
});

test('a later cancellation restores the form and removes the copied action', async () => {
    const env = environment();
    const submitter = button('action', 'save');
    const form = new env.Form('post', [submitter]);
    form.setAttribute('aria-busy', 'false');
    const event = env.submit(form, submitter);
    event.preventDefault();
    await Promise.resolve();
    assert.equal(submitter.disabled, false);
    assert.equal(form.elements.length, 1);
    assert.equal(form.getAttribute('aria-busy'), 'false');
    assert.equal(env.submit(form, submitter).defaultPrevented, false);
});

test('keyboard submissions work and another form has its own lock', () => {
    const env = environment();
    const first = new env.Form('post', [button()]);
    const second = new env.Form('post', [button()]);
    assert.equal(env.submit(first).defaultPrevented, false);
    assert.equal(first.elements.length, 1);
    assert.equal(env.submit(second).defaultPrevented, false);
    assert.equal(env.submit(first).defaultPrevented, true);
    env.pageshow();
    assert.equal(first.elements[0].disabled, false);
    assert.equal(second.elements[0].disabled, false);
});
