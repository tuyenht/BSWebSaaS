// What a dialog gives the focus back to (resources/js/admin-opener.js). `node --test tests/js/admin-opener.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { openerKeeper } from '../../resources/js/admin-opener.js';

const el = (inside = []) => {
    const e = { isConnected: true, contains: (o) => o === e || inside.includes(o) };

    return e;
};

function page() {
    const on = {};
    const doc = { body: el(), addEventListener: (type, f) => (on[type] = f) };
    doc.activeElement = doc.body;
    const opener = openerKeeper(doc);
    const dialog = el();

    return {
        doc,
        dialog,
        focus(e) {
            doc.activeElement = e;
            on.focusin({ target: e });
        },
        press: (e) => on.pointerdown({ target: e }),
        // the browser drops the focus of a button that is turned off, and says nothing
        drop: () => (doc.activeElement = doc.body),
        take: (root = dialog) => opener(root),
    };
}

test('the element that has the focus is the opener', () => {
    const p = page();
    const menu = el();
    p.focus(el());
    p.doc.activeElement = menu;
    assert.equal(p.take(), menu);
});

test('a button turned off while it waited is still the opener', () => {
    const p = page();
    const button = el();
    p.focus(button);
    p.drop();
    assert.equal(p.take(), button);
});

test('a press on the button that already has the focus keeps it, on its icon too', () => {
    const p = page();
    const icon = el();
    const button = el([icon]);
    p.focus(button);
    p.press(icon);
    p.drop();
    assert.equal(p.take(), button);
});

test('a press elsewhere forgets it', () => {
    const p = page();
    p.focus(el());
    p.press(el());
    p.drop();
    assert.equal(p.take(), p.doc.body);
});

test('an element gone from the page, or inside the dialog, is not taken', () => {
    const p = page();
    const gone = el();
    p.focus(gone);
    p.drop();
    gone.isConnected = false;
    assert.equal(p.take(), p.doc.body);
    const inside = el();
    p.focus(inside);
    p.drop();
    assert.equal(p.take(el([inside])), p.doc.body);
});
