// What a dialog gives the focus back to (resources/js/admin-opener.js). `node --test tests/js/admin-opener.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { emptyFrame, focusBack, focusTaker, openerKeeper } from '../../resources/js/admin-opener.js';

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

/** A page with a dialog on it, whose trap ends as x-trap does: in the microtasks after the close, with a timer of its own. */
function closing() {
    const doc = { body: el() };
    const thing = (inside, box = null) => {
        const e = el(inside);
        e.focus = () => (doc.activeElement = e);
        e.closest = () => box;

        return e;
    };
    const control = thing();
    const root = el([control]);
    const opener = thing();
    doc.activeElement = control;
    let trapped = true;
    const focus = opener.focus;
    opener.focus = () => (trapped ? control.focus() : focus());
    const back = focusBack(doc);

    return {
        doc,
        opener,
        control,
        thing,
        async close(had = doc.body, meanwhile = () => {}) {
            back(root, () => opener);
            queueMicrotask(() => {
                trapped = false;
                setTimeout(() => had !== doc.body && had.focus());
                setTimeout(meanwhile);
            });
            // one timer after another: a machine that stalls runs a single longer one before the second of the two
            for (let i = 0; i < 5; i++) {
                await new Promise((done) => setTimeout(done, 1));
            }

            return doc.activeElement;
        },
    };
}

test('the opener has the focus after the trap let go, not the control the trap gives it back to', async () => {
    const one = closing();
    assert.equal(await one.close(), one.opener);
    const two = closing();
    assert.equal(await two.close(two.control), two.opener);
});

test('the focus fallen to the page goes to the opener', async () => {
    const p = closing();
    assert.equal(await p.close(p.doc.body, () => (p.doc.activeElement = p.doc.body)), p.opener);
});

test('what took the focus outside the dialog meanwhile keeps it', async () => {
    const p = closing();
    const row = p.thing();
    assert.equal(await p.close(p.doc.body, () => row.focus()), row);
    const q = closing();
    const next = q.thing([], el());
    assert.equal(await q.close(q.doc.body, () => next.focus()), next);
});

test('the first control of the dialog under it does not keep the focus from the opener inside that dialog', async () => {
    const p = closing();
    const first = p.thing([], el([p.opener]));
    assert.equal(await p.close(p.doc.body, () => first.focus()), p.opener);
});

test('an opener gone from the page takes nothing', async () => {
    const p = closing();
    p.opener.isConnected = false;
    assert.equal(await p.close(p.doc.body, () => (p.doc.activeElement = p.doc.body)), p.doc.body);
});

test('nothing is focused on the page wire:navigate put in place of the dialog’s own', async () => {
    const p = closing();
    const next = el();
    assert.equal(await p.close(p.doc.body, () => (p.doc.body = p.doc.activeElement = next)), next);
});

// a page whose frame has the focus; `slow` is Firefox: the first focus() called here only takes it from the frame
function framed(slow) {
    const inner = { held: true, hasFocus: () => inner.held };
    const frame = { tagName: 'IFRAME', contentDocument: inner };
    const doc = { activeElement: frame, hasFocus: () => true };
    const calls = [];
    const control = {
        focus(options) {
            calls.push(options);
            if (!slow || !inner.held) {
                doc.activeElement = control;
            }
            inner.held = false;
        },
    };

    return { doc, frame, inner, control, calls };
}

test('a control takes the focus from a frame’s page, also where the first call only takes it away from there', () => {
    for (const slow of [true, false]) {
        const p = framed(slow);
        focusTaker(p.doc)(p.control, { preventScroll: true });
        assert.equal(p.doc.activeElement, p.control);
        assert.deepEqual(p.calls, Array(slow ? 2 : 1).fill({ preventScroll: true }), 'asked again only when the first call was lost');
    }
    assert.doesNotThrow(() => focusTaker(framed(true).doc)(null));
});

test('a frame is empty only when its page could be asked and holds no focus while this window has it', () => {
    const p = framed(true);
    assert.equal(emptyFrame(p.doc), null, 'its page has the focus');
    p.inner.held = false;
    assert.equal(emptyFrame(p.doc), p.frame);
    p.doc.hasFocus = () => false;
    assert.equal(emptyFrame(p.doc), null, 'the member is in another window');
    p.doc.hasFocus = () => true;
    p.frame.contentDocument = null;
    assert.equal(emptyFrame(p.doc), null, 'the page of another site');
    p.doc.activeElement = null;
    assert.equal(emptyFrame(p.doc), null);
});
