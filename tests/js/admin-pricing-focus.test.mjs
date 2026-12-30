// «Giá & bán hàng»: where the focus goes when a press is answered and its control is gone or was turned off.
// Runs the listener the Blade file carries with the shared opener helpers, on a small page.
// `node --test tests/js/admin-pricing-focus.test.mjs`.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';
import { focusBack, openerKeeper } from '../../resources/js/admin-opener.js';

const view = readFileSync(new URL('../../app/Modules/Admin/resources/views/livewire/platform/pricing/index.blade.php', import.meta.url), 'utf8');
const listener = view.match(/x-on:gb-focus\.window="([^"]+)"/)?.[1];

function page() {
    const { window } = new JSDOM('<button id="press">press</button><button id="other">other</button><h2 id="to" tabindex="-1">to</h2>');
    const document = window.document;
    const win = { bsOpener: openerKeeper(document), bsFocusBack: focusBack(document) };
    const press = document.getElementById('press');
    press.focus();

    return {
        document,
        press,
        // a turned-off button loses the focus in a browser; jsdom keeps it, so it is dropped by hand
        drop: () => press.blur(),
        async answer(detail) {
            assert.ok(listener, 'the screen listens for gb-focus');
            new Function('window', 'document', '$event', listener)(win, document, { detail });
            // the helper waits two timers in a row: on a busy machine one timer of ours, however long, may
            // fire between them, so several run one after another
            for (let i = 0; i < 5; i++) await new Promise((done) => setTimeout(done, 4));

            return document.activeElement.id;
        },
    };
}

test('a control that is gone hands the focus to the place named', async () => {
    const p = page();
    p.drop();
    p.press.remove();
    assert.equal(await p.answer({ id: 'to', keep: true }), 'to');
});

test('a control still there after a refused press takes the focus back', async () => {
    const p = page();
    p.drop();
    assert.equal(await p.answer({ id: 'to', keep: true }), 'press');
});

test('a control left turned off, or one the press is done with, is passed over', async () => {
    const off = page();
    off.drop();
    off.press.disabled = true;
    assert.equal(await off.answer({ id: 'to', keep: true }), 'to');

    const done = page();
    done.drop();
    assert.equal(await done.answer({ id: 'to', keep: false }), 'to');
});

test('focus moved elsewhere meanwhile stays', async () => {
    const p = page();
    p.document.getElementById('other').focus();
    assert.equal(await p.answer({ id: 'to', keep: false }), 'other');
});

test('a control turned off that still holds the focus gives it up to the place named', async () => {
    const p = page();
    const blur = p.press.blur.bind(p.press);
    // a browser drops the focus of a turned-off button on blur(); jsdom ignores blur() there
    p.press.blur = () => {
        p.press.disabled = false;
        blur();
        p.press.disabled = true;
    };
    p.press.disabled = true;
    assert.equal(await p.answer({ id: 'to', keep: true }), 'to');
});

test('a press answered in the browser alone names where the focus goes', () => {
    const feats = readFileSync(new URL('../../app/Modules/Admin/resources/views/livewire/platform/pricing/partials/feats.blade.php', import.meta.url), 'utf8');
    for (const source of [view, feats]) assert.match(source, /x-on:click="[^"]*focus\(/);
});

test('the focus moves without scrolling the person away from where they are', async () => {
    const p = page();
    const to = p.document.getElementById('to');
    let asked;
    const focus = to.focus.bind(to);
    to.focus = (options) => {
        asked = options;
        focus();
    };
    p.drop();
    p.press.remove();
    await p.answer({ id: 'to', keep: false });
    assert.equal(asked?.preventScroll, true);
});
