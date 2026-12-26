// The look panel's store (resources/js/app.js) with the head script of partials/theme-boot.blade.php:
// a choice made while a reset is on its way, the contrast the device asked for, a device scheme switch,
// the next page of the menu and an unsaved "follow the device". `node --test tests/js/admin-look-store.test.mjs`.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { registerHooks } from 'node:module';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

// app.js pulls every admin part in: none of them is needed here
registerHooks({
    resolve: (name, context, next) => (context.parentURL?.endsWith('/resources/js/app.js')
        ? { url: 'data:text/javascript,', shortCircuit: true }
        : next(name, context)),
});

const blade = readFileSync(new URL('../../app/Modules/Admin/resources/views/partials/theme-boot.blade.php', import.meta.url), 'utf8')
    .replace(/\{\{--[\s\S]*?--\}\}/g, ''); // Blade's comments never reach the page
const boot = blade.match(/window\.__adminPendingLook = [\s\S]*?(?=<\/script>)/)?.[0];
assert.ok(boot, 'the boot script is in the blade');

const AXES = {
    scheme: { attr: 'data-bs-theme', values: ['light', 'dark'] },
    contrast: { attr: 'data-contrast', values: ['normal', 'high'] },
    text_size: { attr: 'data-text-size', values: ['md', 'lg', 'xl', 'xxl'] },
    layout: { attr: 'data-layout', values: ['vertical', 'horizontal', 'twocolumn'] },
};

const { window } = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://a.test/admin', runScripts: 'outside-only' });
const { document } = window;
const html = document.documentElement;
const stores = {};
Object.assign(globalThis, { window, document, localStorage: window.localStorage });

const media = {};
window.matchMedia = (query) => {
    media[query] ??= {
        matches: false,
        listeners: [],
        addEventListener(type, listener) { this.listeners.push(listener); },
    };
    return media[query];
};
const deviceSays = (query, matches) => {
    const list = window.matchMedia(query);
    list.matches = matches;
    list.listeners.forEach((listener) => listener());
};

// the endpoint: the member's own choices over the website's look
let saved = {};
let seenBySave = [];
const answer = () => ({
    'data-bs-theme': saved.scheme === 'dark' ? 'dark' : 'light',
    ...(saved.scheme === 'auto' ? { 'data-scheme-auto': '' } : {}),
    'data-contrast': saved.contrast ?? 'normal',
    ...(saved.contrast ? {} : { 'data-contrast-auto': '' }),
    'data-text-size': saved.text_size ?? 'lg',
    'data-layout': saved.layout ?? 'vertical',
});
globalThis.fetch = async (url, { method, body }) => {
    const sent = body ? JSON.parse(body) : null;
    if (method === 'POST') {
        seenBySave.push({ size: html.getAttribute('data-text-size'), scheme: html.getAttribute('data-bs-theme') });
        Object.assign(saved, sent);
    } else if (sent?.axis) {
        delete saved[sent.axis];
    } else {
        saved = {};
    }
    const attributes = answer();
    return { ok: true, status: 200, json: async () => ({ attributes }) };
};

window.Alpine = {
    data() {},
    store(name, value) {
        if (value !== undefined) stores[name] = value;
        return stores[name];
    },
};

await import('../../resources/js/app.js');

/** A fresh page: what the server rendered, the head script, then the store. */
function page({ own = {}, pending, deviceDark = false, deviceContrast = false } = {}) {
    saved = { ...own };
    seenBySave = [];
    localStorage.clear();
    if (pending) localStorage.setItem('bs-admin-theme-pending', JSON.stringify(pending));
    for (const { name } of [...html.attributes]) html.removeAttribute(name);
    for (const [name, value] of Object.entries(answer())) html.setAttribute(name, value);
    for (const query of Object.keys(media)) delete media[query];
    window.matchMedia('(prefers-color-scheme: dark)').matches = deviceDark;
    window.matchMedia('(prefers-contrast: more)').matches = deviceContrast;
    window.__adminTheme = { axes: AXES, saveUrl: '/theme', resetUrl: '/theme', ownTextSize: own.text_size !== undefined, siteTextSize: 'lg' };
    window.eval(boot);
    document.dispatchEvent(new window.Event('alpine:init'));
    return stores.adminTheme;
}

const done = async (store) => {
    let last;
    while (last !== store._queue) {
        last = store._queue;
        await last;
    }
};

for (const reset of ['resetTextSize', 'reset']) {
    test(`a size picked before ${reset} is answered stays, on screen and as the member's own`, async () => {
        const store = page({ own: { text_size: 'xl' } });
        store[reset]();
        store.set('text_size', 'xxl');
        await done(store);

        assert.deepEqual(seenBySave.map((s) => s.size), ['xxl'], 'no jump back to the website size');
        assert.equal(html.getAttribute('data-text-size'), 'xxl');
        assert.equal(store.state.text_size, 'xxl');
        assert.equal(store.ownTextSize, true);
        assert.equal(saved.text_size, 'xxl');
    });
}

test('a scheme picked before the whole reset is answered stays on screen', async () => {
    const store = page();
    store.reset();
    store.set('scheme', 'dark');
    await done(store);

    assert.deepEqual(seenBySave.map((s) => s.scheme), ['dark']);
    assert.equal(store.state.scheme, 'dark');
});

test('a size that is saved counts as the member\'s own, also when a reset answered in between', async () => {
    const store = page();
    store.set('text_size', 'xl');
    store.reset();
    store.set('text_size', 'xl'); // the first save settles this same value out of the buffer
    await done(store);

    assert.equal(saved.text_size, 'xl');
    assert.equal(store.ownTextSize, true);
    assert.equal(store.state.text_size, 'xl');
});

test('a reset with nothing picked after it gives the website size back', async () => {
    const store = page({ own: { text_size: 'xl' } });
    store.resetTextSize();
    await done(store);

    assert.equal(store.state.text_size, 'lg');
    assert.equal(store.ownTextSize, false);
});

/** The answers of the server from here on: each in turn is the usual one, or how that request fails. */
const failing = async (turns, run) => {
    const usual = globalThis.fetch;
    globalThis.fetch = (...request) => (turns.shift() ?? usual)(...request);
    try {
        await run();
    } finally {
        globalThis.fetch = usual;
    }
};
const FAILURES = {
    'no network': async () => { throw new TypeError('Failed to fetch'); },
    'a busy server': async () => ({ ok: false, status: 503 }),
    'an expired session': async () => ({ ok: false, status: 419 }),
    'the sign-in page for an answer': async () => ({ ok: true, status: 200, json: async () => JSON.parse('<!doctype html>') }),
};

for (const [how, failure] of Object.entries(FAILURES)) {
    for (const reset of ['resetTextSize', 'reset']) {
        test(`${reset} with ${how} leaves the look as it is and says so, until the next try`, async () => {
            const store = page({ own: { text_size: 'xl' } });
            await failing([failure], async () => {
                store[reset]();
                await done(store);
            });
            assert.deepEqual([store.resetFailed, store.state.text_size, html.dataset.textSize], [true, 'xl', 'xl']);

            store[reset]();
            assert.equal(store.resetFailed, false, 'the message goes with the next try');
            await done(store);
            assert.deepEqual([store.resetFailed, store.state.text_size, store.ownTextSize], [false, 'lg', false]);
        });
    }
}

test('a request that hangs is given up: every one carries a time limit', async () => {
    const store = page({ own: { text_size: 'xl' } });
    const usual = globalThis.fetch;
    const limits = [];
    const watched = (...request) => {
        limits.push(request[1].signal instanceof AbortSignal);
        return usual(...request);
    };
    await failing([watched, watched, watched], async () => {
        store.set('text_size', 'xxl');
        store.resetTextSize();
        store.reset();
        await done(store);
    });
    assert.deepEqual(limits, [true, true, true]);
});

test('of two resets pressed one after the other the last one decides', async () => {
    const store = page({ own: { text_size: 'xl' } });
    await failing([FAILURES['no network']], async () => {
        store.reset();
        store.reset();
        await done(store);
    });
    assert.deepEqual([store.resetFailed, store.state.text_size], [false, 'lg']);
});

test('a choice made while a reset fails is saved, and the next choice takes the message away', async () => {
    const store = page({ own: { text_size: 'xl' } });
    await failing([FAILURES['no network']], async () => {
        store.reset();
        store.set('text_size', 'xxl');
        await done(store);
    });
    assert.deepEqual([store.resetFailed, saved.text_size, store.state.text_size], [true, 'xxl', 'xxl']);

    store.set('layout', 'horizontal');
    assert.equal(store.resetFailed, false);
    await done(store);
});

test('a save on its way when a reset fails is not sent a second time later', async () => {
    const store = page();
    const usual = globalThis.fetch;
    await failing([(...request) => usual(...request), FAILURES['a busy server']], async () => {
        store.set('text_size', 'xxl');
        store.reset();
        await done(store);
    });
    assert.deepEqual([store.resetFailed, saved.text_size, localStorage.getItem('bs-admin-theme-pending')], [true, 'xxl', null]);
});

test('"back to the default" has nothing to do while the size in use is the website\'s', () => {
    assert.equal(page().textSizeDiffers, false, 'no size of their own');
    assert.equal(page({ own: { text_size: 'lg' } }).textSizeDiffers, false, 'their own choice is the website size');
    assert.equal(page({ own: { text_size: 'xl' } }).textSizeDiffers, true);
});

test('it follows the size picked, and a website size changed later', async () => {
    const store = page({ own: { text_size: 'xl' } });
    store.set('text_size', 'lg');
    await done(store);
    assert.equal(store.textSizeDiffers, false);

    document.dispatchEvent(new window.CustomEvent('admin-chrome-changed', { detail: { attributes: answer(), siteTextSize: 'md' } }));
    assert.equal(store.textSizeDiffers, true);
    assert.equal(saved.text_size, 'lg', 'the stored choice stays');
});

/** The next page of the menu, with the two text size facts its head carries. */
function nextPageSaying(site, own) {
    document.head.innerHTML = `<meta name="bs-text-size" data-site="${site}" data-own="${own ? '1' : '0'}">`;
    nextPage();
    document.head.innerHTML = '';
}

test('a website size changed on another page shows or hides "back to the default" without a reload', () => {
    const store = page({ own: { text_size: 'xl' } });
    nextPageSaying('xl', true);
    assert.equal(store.textSizeDiffers, false, 'the website now has the size in use');

    nextPageSaying('md', true);
    assert.equal(store.textSizeDiffers, true, 'the website left it again');

    nextPageSaying('md', false);
    assert.equal(store.textSizeDiffers, false, 'their own size was given back elsewhere');
});

test('what a page says of the text size is read once: Back and a link to a place on it do not repeat it', async () => {
    const store = page();
    document.head.innerHTML = '<meta name="bs-text-size" data-site="lg" data-own="0">';
    document.dispatchEvent(new window.Event('livewire:navigated'));
    assert.equal(document.querySelector('meta[name="bs-text-size"]'), null, 'so the copy kept for Back has none');

    store.set('text_size', 'xl');
    await done(store);
    document.dispatchEvent(new window.Event('livewire:navigated')); // a link to a place on this page
    assert.equal(store.textSizeDiffers, true, 'the choice made since then stands');
});

test('Back to a page left before a choice shows the look of now, and a page from the server its own', async () => {
    const back = (cached, before) => {
        document.dispatchEvent(new window.CustomEvent('livewire:navigate', { detail: { cached } }));
        document.dispatchEvent(new window.Event('livewire:navigating'));
        for (const { name } of [...html.attributes]) html.removeAttribute(name);
        for (const [name, value] of Object.entries(before)) html.setAttribute(name, value);
        document.dispatchEvent(new window.Event('livewire:navigated'));
    };
    const store = page({ deviceDark: true });
    const left = Object.fromEntries([...html.attributes].map((a) => [a.name, a.value]));
    store.set('text_size', 'xl');
    store.set('layout', 'twocolumn');
    store.set('scheme', 'auto');
    store.set('contrast', 'high');
    await done(store);

    back(true, left);
    assert.deepEqual([html.dataset.textSize, html.dataset.layout, html.dataset.contrast], ['xl', 'twocolumn', 'high']);
    assert.deepEqual([html.getAttribute('data-bs-theme'), html.hasAttribute('data-scheme-auto'), html.hasAttribute('data-contrast-auto')], ['dark', true, false]);
    assert.deepEqual([store.state.text_size, store.state.layout, store.state.contrast, store.schemeAuto, store.textSizeDiffers], ['xl', 'twocolumn', 'high', true, true]);

    back(false, { ...left, 'data-text-size': 'xxl' });
    assert.deepEqual([store.state.text_size, store.state.layout], ['xxl', 'vertical'], 'the server is believed');

    // a place on the page already open swaps nothing: nothing is put back later either
    document.dispatchEvent(new window.CustomEvent('livewire:navigate', { detail: { cached: true } }));
    html.setAttribute('data-text-size', 'lg');
    document.dispatchEvent(new window.Event('livewire:navigated'));
    assert.equal(store.state.text_size, 'lg');
});

test('the side menu\'s choices are held only while the horizontal menu is on screen, not for the drawer', () => {
    const store = page();
    const desk = window.matchMedia('(min-width: 64rem)');
    desk.matches = true;
    desk.listeners.forEach((listener) => listener());
    assert.equal(store.sideHeld, false);
    store.set('layout', 'horizontal');
    assert.equal(store.sideHeld, true);
    desk.matches = false;
    desk.listeners.forEach((listener) => listener());
    assert.equal(store.sideHeld, false);
});

test('a size still being saved stays their own on a page that does not know it yet', async () => {
    const store = page();
    store.set('text_size', 'xl');
    nextPageSaying('lg', false); // before the save is answered
    assert.equal(store.textSizeDiffers, true);
    await done(store);
});

test('a reset tells the panel the website size of now', async () => {
    const store = page({ own: { text_size: 'xl' } });
    store.siteTextSize = 'md'; // read before the website changed it
    store.resetTextSize();
    await done(store);

    assert.equal(store.siteTextSize, 'lg');
    assert.equal(store.textSizeDiffers, false);
});

test('picking a size keeps the contrast the device asked for', async () => {
    const store = page({ deviceContrast: true });
    assert.equal(html.getAttribute('data-contrast'), 'high');
    store.set('text_size', 'xl');
    await done(store);

    assert.equal(html.getAttribute('data-contrast'), 'high');
    assert.equal(store.state.contrast, 'high');
});

test('while following the device, its switch reaches the store', async () => {
    const store = page({ own: { scheme: 'auto' } });
    assert.equal(store.state.scheme, 'light');
    deviceSays('(prefers-color-scheme: dark)', true);

    assert.equal(html.getAttribute('data-bs-theme'), 'dark');
    assert.equal(store.state.scheme, 'dark');
});

/** What wire:navigate does: the attributes the server printed for the new page. */
function nextPage() {
    for (const [name, value] of Object.entries(answer())) html.setAttribute(name, value);
    document.dispatchEvent(new window.Event('livewire:navigated'));
}

test('the next page of the menu keeps the scheme and the contrast of the device', () => {
    const store = page({ own: { scheme: 'auto' }, deviceDark: true, deviceContrast: true });
    nextPage();

    assert.equal(html.getAttribute('data-bs-theme'), 'dark');
    assert.equal(html.getAttribute('data-contrast'), 'high');
    assert.equal(store.state.scheme, 'dark');
    assert.equal(store.state.contrast, 'high');
});

for (const [axis, attr, picked] of [
    ['scheme', 'data-bs-theme', 'light'],
    ['contrast', 'data-contrast', 'normal'],
    ['text_size', 'data-text-size', 'xxl'],
]) {
    test(`a ${axis} still being saved stays on the next page of the menu`, async () => {
        const store = page({ own: { scheme: 'auto' }, deviceDark: true, deviceContrast: true });
        store.set(axis, picked);
        nextPage(); // before the save is answered

        assert.equal(html.getAttribute(attr), picked);
        assert.equal(store.state[axis], picked);
        await done(store);
        assert.equal(html.getAttribute(attr), picked);
        assert.equal(store.state[axis], picked);
        assert.equal(saved[axis], picked);
    });
}

test('an unsaved "follow the device" applies before paint, and an unsaved light or dark ends it', async () => {
    let store = page({ pending: { scheme: 'auto' }, deviceDark: true });
    assert.equal(store.schemeAuto, true);
    assert.equal(html.getAttribute('data-bs-theme'), 'dark');
    await done(store);

    store = page({ own: { scheme: 'auto' }, pending: { scheme: 'light' }, deviceDark: true });
    assert.equal(store.schemeAuto, false);
    assert.equal(html.getAttribute('data-bs-theme'), 'light');
    await done(store);
});
