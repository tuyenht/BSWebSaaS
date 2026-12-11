// The media library's folder column (resources/js/admin-media-folders.js): the inner block's highest height
// and whether it sticks, measured from where it stands in the view; a folder's ⋯ menu placed below its
// button, else above, else pulled into the view; scrolling the list closes an open menu.
// `node --test tests/js/admin-media-folders.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

const dom = new JSDOM('<!doctype html><html><body></body></html>', { pretendToBeVisual: true });
const { window } = dom;
globalThis.window = window;
globalThis.document = window.document;
globalThis.getComputedStyle = window.getComputedStyle.bind(window);
globalThis.requestAnimationFrame = window.requestAnimationFrame.bind(window);
globalThis.cancelAnimationFrame = window.cancelAnimationFrame.bind(window);
const { viewOf, fit, menuSpot, mediaFolders } = await import('../../resources/js/admin-media-folders.js');
const doc = window.document;

// jsdom lays nothing out: each element gets the box a scene gives it
const box = (el, top, height, extra = {}) => {
    el.getBoundingClientRect = () => ({ top, bottom: top + height, left: 0, right: 240, height, width: 240, ...extra });
    Object.defineProperty(el, 'offsetHeight', { configurable: true, value: height });
};
window.innerHeight = 800;

function column(html = '') {
    doc.body.innerHTML = `<div id="surface"><nav id="nav" data-fc><span id="part" hidden></span><div data-fc-in id="in" style="top:16px"><div data-fc-list id="list">${html}</div></div></nav></div>`;
    const nav = doc.getElementById('nav');
    // drawn (jsdom draws nothing, so offsetParent is null unless a scene says otherwise)
    Object.defineProperty(nav, 'offsetParent', { configurable: true, value: doc.body });

    return { nav, part: doc.getElementById('part'), block: doc.getElementById('in'), list: doc.getElementById('list') };
}

// the part as Alpine runs it: `this` also reaches the column's own x-data (fcMax, stk)
const startPart = (root) => Object.assign({ fcMax: null, stk: '0', $root: root }, mediaFolders());

test('the view is the window when no box around the column scrolls', () => {
    const { nav } = column();
    const view = viewOf(nav);
    assert.equal(view.top, 0);
    assert.equal(view.bottom, 800);
    assert.equal(view.scroller, window);
});

test('the view is the nearest scrolling box around the column', () => {
    const { nav } = column();
    const surface = doc.getElementById('surface');
    surface.style.overflowY = 'auto';
    box(surface, 64, 600);
    Object.defineProperty(surface, 'clientHeight', { configurable: true, value: 600 });
    const view = viewOf(nav);
    assert.deepEqual([view.top, view.bottom, view.scroller], [64, 664, surface]);
});

test('the block is no taller than the room from where it stands to the foot of the view, less 16', () => {
    const { block } = column();
    // the page at its top: the block stands 200px down, so it gets 800 - 200 - 16
    box(block, 200, 900);
    assert.deepEqual(fit(block, { top: 0, bottom: 800 }), { max: 584, stick: false });
    // scrolled until it reached its sticky top (16): the room grows to 800 - 16 - 16, and a block that fits sticks
    box(block, -40, 700);
    assert.deepEqual(fit(block, { top: 0, bottom: 800 }), { max: 768, stick: true });
});

test('a menu goes below its button, else above it, else as low as it fits', () => {
    const parent = { top: 100, right: 300 };
    // room below
    assert.deepEqual(menuSpot({ top: 200, bottom: 240, right: 280 }, parent, 150, 108, 792), { top: 146, right: 20 });
    // no room below, room above
    assert.deepEqual(menuSpot({ top: 700, bottom: 740, right: 300 }, parent, 150, 108, 792), { top: 444, right: 0 });
    // room on neither side: pulled into the view
    assert.deepEqual(menuSpot({ top: 200, bottom: 240, right: 300 }, parent, 700, 108, 792), { top: 8, right: 0 });
});

test('the part keeps fcMax and stk from its measure, and does not stick before it', () => {
    const { part: root, block } = column();
    box(block, 120, 400);
    const part = startPart(root);
    assert.equal(part.stk, '0');
    assert.equal(part.fcMax, null);
    part.measure();
    assert.equal(part.fcMax, 800 - 120 - 16);
    assert.equal(part.stk, '1');
    part.destroy();
});

test('scrolling the list closes an open ⋯ menu, without moving the focus', () => {
    const { nav } = column('<div class="list-more" id="m1"></div><div class="list-more" id="m2"></div>');
    const state = { m1: { open: true, closed: null }, m2: { open: false, closed: null } };
    window.Alpine = {
        $data: (el) => ({
            get open() { return state[el.id].open; },
            close(back) { state[el.id].open = false; state[el.id].closed = back; },
        }),
    };
    const part = startPart(nav.querySelector('#part'));
    part.closeMenu();
    assert.deepEqual(state, { m1: { open: false, closed: false }, m2: { open: false, closed: null } });
    delete window.Alpine;
});

test('while the column is not drawn (phones), measure reads nothing and follows no scroll', () => {
    const { nav, part: root, block } = column();
    Object.defineProperty(nav, 'offsetParent', { configurable: true, value: null });
    let read = 0;
    block.getBoundingClientRect = () => {
        read += 1;

        return { top: 0, bottom: 0, left: 0, right: 0, height: 0, width: 0 };
    };
    const added = [];
    const add = window.addEventListener;
    window.addEventListener = (type, fn, opts) => {
        added.push(type);
        add.call(window, type, fn, opts);
    };
    const part = startPart(root);
    part.measure();
    window.addEventListener = add;
    assert.equal(read, 0);
    assert.equal(part.fcMax, null);
    assert.equal(part.stk, '0');
    assert.deepEqual(added, []);
});

test('destroy lets go of the resize and scroll listeners and the ResizeObserver', () => {
    const { nav, part: root, block, list } = column('<div class="list-more" id="m1"></div>');
    box(block, 120, 400);
    const live = new Map();
    const track = (target, name) => {
        const add = target.addEventListener;
        const remove = target.removeEventListener;
        target.addEventListener = (type, fn, opts) => {
            live.set(`${name}:${type}`, fn);
            add.call(target, type, fn, opts);
        };
        target.removeEventListener = (type, fn, opts) => {
            if (live.get(`${name}:${type}`) === fn) {
                live.delete(`${name}:${type}`);
            }
            remove.call(target, type, fn, opts);
        };

        return () => {
            target.addEventListener = add;
            target.removeEventListener = remove;
        };
    };
    const untrack = [track(window, 'window'), track(nav, 'column')];
    const observers = [];
    window.ResizeObserver = class {
        constructor(fn) {
            this.fn = fn;
            this.seen = [];
            this.off = false;
            observers.push(this);
        }

        observe(el) {
            this.seen.push(el);
        }

        disconnect() {
            this.off = true;
        }
    };
    let closed = 0;
    window.Alpine = { $data: () => ({ open: true, close: () => { closed += 1; } }) };

    const part = startPart(root);
    part.init();
    part.measure(); // the column is drawn: it now follows the window's scroll
    assert.deepEqual([...live.keys()].sort(), ['column:click', 'column:scroll', 'window:resize', 'window:scroll']);
    assert.equal(observers.length, 1);
    assert.deepEqual(observers[0].seen, [nav]);
    // the list's scroll reaches the part through the column
    list.dispatchEvent(new window.Event('scroll'));
    assert.equal(closed, 1);

    part.destroy();
    assert.deepEqual([...live.keys()], []);
    assert.equal(observers[0].off, true);
    list.dispatchEvent(new window.Event('scroll'));
    assert.equal(closed, 1);

    untrack.forEach((undo) => undo());
    delete window.ResizeObserver;
    delete window.Alpine;
});
