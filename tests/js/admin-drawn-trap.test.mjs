// `x-trap="$drawn(open)"` (resources/js/admin-drawn-trap.js): the trap's value turns true once the box is
// drawn. `node --test tests/js/admin-drawn-trap.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { drawnMagic, register } from '../../resources/js/admin-drawn-trap.js';

// frames asked for and cancelled, and every read and write of the reactive state
function page(t) {
    let next = 0;
    const frames = new Map();
    const touched = [];
    const timers = new Map();
    let now = 1000;
    const kept = ['requestAnimationFrame', 'cancelAnimationFrame', 'setTimeout', 'clearTimeout', 'performance'].map((k) => [k, globalThis[k]]);
    t.after(() => kept.forEach(([k, v]) => {
        globalThis[k] = v;
    }));
    globalThis.requestAnimationFrame = (f) => {
        frames.set(++next, f);

        return next;
    };
    globalThis.cancelAnimationFrame = (n) => frames.delete(n);
    globalThis.setTimeout = (f, ms) => {
        timers.set(++next, { f, at: now + ms });

        return next;
    };
    globalThis.clearTimeout = (n) => timers.delete(n);
    Object.defineProperty(globalThis, 'performance', { configurable: true, writable: true, value: { now: () => now } });
    const magic = drawnMagic({
        reactive: (o) => new Proxy(o, {
            get: (on, k) => (touched.push('read'), on[k]),
            set: (on, k, v) => (touched.push('write'), (on[k] = v), true),
        }),
    });

    return {
        touched,
        waiting: () => frames.size,
        timers: () => timers.size,
        pass(ms) {
            now += ms;
            [...timers].filter(([, due]) => due.at <= now).forEach(([n, due]) => {
                timers.delete(n);
                due.f();
            });
        },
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
    p.pass(25);
    assert.equal(box.ask(false), false);
    assert.equal(p.timers(), 0);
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
    p.pass(25);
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

// open, two frames, and told true to x-trap
function open(box, p) {
    box.ask(true);
    p.frame();
    p.frame();
    assert.equal(box.ask(true), true);
}

test('a morph\'s copy, which is not on the page, gets the value itself', (t) => {
    const p = page(t);
    const copy = p.element();
    copy.el.isConnected = false;
    assert.equal(copy.ask(true), true);
    assert.equal(copy.ask(0), false);
    assert.equal(p.waiting(), 0);
});

test('closed before x-trap has started, it stays true until it has, then turns false', (t) => {
    const p = page(t);
    const box = p.element();
    open(box, p);
    p.pass(10);
    assert.equal(box.ask(false), true);
    p.pass(14);
    assert.equal(box.ask(false), true, 'asked again meanwhile: still waiting, with one timer');
    assert.equal(p.timers(), 1);
    p.touched.length = 0;
    p.pass(1);
    assert.deepEqual(p.touched, ['write']);
    assert.equal(box.ask(false), false);
    assert.equal(p.timers(), 0);
});

test('closed before x-trap has started at the second opening too', (t) => {
    const p = page(t);
    const box = p.element();
    open(box, p);
    p.pass(25);
    assert.equal(box.ask(false), false);
    p.pass(500);
    open(box, p);
    p.pass(10);
    assert.equal(box.ask(false), true, 'counted from this opening, not from the first');
    p.pass(15);
    assert.equal(box.ask(false), false);
});

test('opened again inside that wait, it stays true', (t) => {
    const p = page(t);
    const box = p.element();
    open(box, p);
    box.ask(false);
    assert.equal(box.ask(true), true);
    assert.equal(p.timers(), 0);
    p.pass(30);
    assert.equal(box.ask(true), true);
});

test('the wait goes with the element', (t) => {
    const p = page(t);
    const box = p.element();
    open(box, p);
    box.ask(false);
    box.remove();
    assert.equal(p.timers(), 0);
});

test('registered at once where Alpine already runs, else when it starts', () => {
    const names = [];
    const Alpine = { magic: (name) => names.push(name) };
    register({ Alpine }, { addEventListener: () => assert.fail('nothing left to wait for') });
    assert.deepEqual(names, ['drawn']);

    let start;
    const win = {};
    register(win, { addEventListener: (event, f) => (event === 'alpine:init' ? (start = f) : null) });
    win.Alpine = Alpine;
    start();
    assert.deepEqual(names, ['drawn', 'drawn']);
});
