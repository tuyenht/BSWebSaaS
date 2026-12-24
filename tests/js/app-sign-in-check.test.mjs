// resources/js/app.js starts the background bot check of the sign-in page: on a full load, and when a link inside the
// admin ends there without one. `node --test tests/js/app-sign-in-check.test.mjs`.
import assert from 'node:assert/strict';
import { registerHooks } from 'node:module';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

// app.js pulls every admin part in: here page-check.js only notes the field it was given, the others are nothing
registerHooks({
    resolve: (name, context, next) => (context.parentURL?.endsWith('/resources/js/app.js')
        ? { url: `data:text/javascript,${name === './page-check.js' ? 'export const signIn = (field) => globalThis.started.push(field);' : ''}`, shortCircuit: true }
        : next(name, context)),
});

const settle = () => new Promise((r) => setTimeout(r, 5));

test('the check starts once per field, also on a sign-in page opened in place of another', async () => {
    const { window } = new JSDOM('<!doctype html><body><input data-bs-check="/_check/login"></body>', { url: 'https://a.test/admin' });
    const { document } = window;
    Object.assign(globalThis, { window, document, localStorage: window.localStorage, started: [] });
    const arrive = () => document.dispatchEvent(new window.Event('livewire:navigated'));
    const field = () => document.querySelector('[data-bs-check]');

    await import('../../resources/js/app.js');
    arrive(); // Livewire says so on the first load too
    await settle();
    const first = field();
    assert.deepEqual(globalThis.started, [first]);

    document.body.innerHTML = '<p>Bài viết</p>';
    arrive();
    document.body.innerHTML = '<input data-bs-check="/_check/login">';
    arrive();
    await settle();
    assert.deepEqual(globalThis.started, [first, field()]);
});
