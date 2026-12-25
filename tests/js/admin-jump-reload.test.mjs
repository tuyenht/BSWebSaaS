// A page loaded again keeps its history entry, so a place jumped to before is not jumped to again
// (resources/js/admin-jump.js). In a file of its own: the first load happens once per page.
// `node --test tests/js/admin-jump-reload.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

const url = 'http://site.test/admin/settings#place';
const { window } = new JSDOM('<!doctype html><html><body><div data-jump="place"><button id="sw" role="switch" aria-checked="false" data-jump-on></button></div></body></html>', { url });
globalThis.window = window;
globalThis.document = window.document;
Object.defineProperty(window.HTMLElement.prototype, 'offsetParent', { configurable: true, get: () => window.document.body });
window.HTMLElement.prototype.scrollIntoView = () => {};

test('a reload neither presses nor moves the focus; a link visit after it does', async (t) => {
    window.history.replaceState({ bsJumped: '/admin/settings#place' }, '');
    t.mock.timers.enable({ apis: ['setTimeout'] });
    await import('../../resources/js/admin-jump.js');
    let presses = 0;
    window.document.getElementById('sw').addEventListener('click', () => presses++);
    const visited = async () => {
        window.document.dispatchEvent(new window.Event('livewire:navigated'));
        await new Promise((ok) => setImmediate(ok));
        for (let i = 0; i < 4; i++) {
            t.mock.timers.tick(60);
        }
    };
    await visited();
    assert.equal(presses, 0);
    assert.equal(window.document.activeElement, window.document.body);
    // a link to the address already open: the entry stays, and its state with it
    window.document.dispatchEvent(new window.CustomEvent('livewire:navigate', { detail: { history: false } }));
    await visited();
    assert.equal(presses, 1);
});
