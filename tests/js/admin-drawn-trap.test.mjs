// `x-trap="$drawn(open)"` (resources/js/admin-drawn-trap.js): the trap's value turns true once the box is
// drawn. `node --test tests/js/admin-drawn-trap.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { drawnMagic } from '../../resources/js/admin-drawn-trap.js';

// frames asked for and cancelled, and every read and write of the reactive state
function page(t) {
    let next = 0;
    const frames = new Map();
    const touched = [];
    const kept = ['requestAnimationFrame', 'cancelAnimationFrame'].map((k) => [k, globalThis[k]]);
    t.after(() => kept.forEach(([k, v]) => {
        globalThis[k] = v;
    }));
    globalThis.requestAnimationFrame = (f) => {
        frames.set(++next, f);

        return next;
    };
    globalThis.cancelAnimationFrame = (n) => frames.delete(n);
    const magic = drawnMagic({
        reactive: (o) => new Proxy(o, {
            get: (on, k) => (touched.push('read'), on[k]),
            set: (on, k, v) => (touched.push('write'), (on[k] = v), true),
        }),
    });

    return {
        touched,
        waiting: () => frames.size,
        frame() {
            const due = [...frames];
            frames.clear();
            due.forEach(([, f]) => f());
        },
        element() {
            const el = { isConnected: true };
            const cleanups = [];

            return {
                el,
                // Alpine asks for the magic anew each time the expression runs
                ask: (value) => magic(el, { cleanup: (f) => cleanups.push(f) })(value),
                remove() {
                    el.isConnected = false;
                    cleanups.splice(0).forEach((f) => f());
                },
            };
        },
    };
}

test('true only two frames after the value turned true, false at once', (t) => {
    const p = page(t);
    const box = p.element();
    assert.equal(box.ask(false), false);
    assert.equal(box.ask(true), false);
    p.frame();
    assert.equal(box.ask(true), false, 'one frame: the box may not be drawn yet');
    p.frame();
    assert.equal(box.ask(true), true);
    assert.equal(box.ask(false), false);
    assert.equal(box.ask(true), false, 'opened again: it waits again');
});

test('closed before the frames came, it stays false', (t) => {
    const p = page(t);
    const box = p.element();
    box.ask(true);
    p.frame();
    box.ask(false);
    assert.equal(p.waiting(), 0);
    p.frame();
    p.frame();
    assert.equal(box.ask(false), false);
});

test('an element taken off the page asks for no more frames', (t) => {
    const p = page(t);
    const box = p.element();
    box.ask(true);
    box.remove();
    assert.equal(p.waiting(), 0);
});

test('each element waits for its own box', (t) => {
    const p = page(t);
    const first = p.element();
    const second = p.element();
    first.ask(true);
    p.frame();
    second.ask(true);
    p.frame();
    assert.equal(first.ask(true), true);
    assert.equal(second.ask(true), false);
    second.ask(false);
    assert.equal(first.ask(true), true);
});

test('the asking effect never reads and writes the same state, so it does not run itself again', (t) => {
    const p = page(t);
    const box = p.element();
    p.touched.length = 0;
    box.ask(true);
    assert.deepEqual(p.touched, ['read']);
    p.touched.length = 0;
    box.ask(false);
    assert.deepEqual(p.touched, ['write']);
});
