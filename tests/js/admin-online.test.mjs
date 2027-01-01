// Whether the server can be reached (resources/js/admin-online.js): the browser's word is checked with a request, a
// single miss is not enough, and a lost line is asked after until it answers.
// `node --test tests/js/admin-online.test.mjs`.
import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import { afterEach, mock, test } from 'node:test';
import { JSDOM } from 'jsdom';

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://a.test/admin', pretendToBeVisual: true });
globalThis.window = dom.window;
globalThis.document = dom.window.document;
globalThis.CustomEvent = dom.window.CustomEvent;
let hidden = false;
Object.defineProperty(document, 'hidden', { get: () => hidden, configurable: true });
Object.defineProperty(window.navigator, 'onLine', { get: () => false, configurable: true });
Object.defineProperty(globalThis, 'navigator', { value: window.navigator, configurable: true });

let asked = [];
let up = true;
globalThis.fetch = async (url, init) => {
    asked.push(init);
    if (!up) {
        throw new TypeError('Failed to fetch');
    }

    return { ok: false, status: 404 };
};
const heard = [];
['bs-net-off', 'bs-net-on'].forEach((type) => window.addEventListener(type, () => heard.push(type)));

const { AGAIN_MS, askNet, netOff, netReached, SURE_MS } = await import('../../resources/js/admin-online.js');
const atStart = { asked: asked.length, off: netOff() };

const settle = async () => {
    for (let i = 0; i < 12; i++) {
        await Promise.resolve();
    }
};
const say = (type, on = window) => on.dispatchEvent(new window.Event(type));
function clock(t) {
    window.setTimeout = (...args) => setTimeout(...args);
    window.clearTimeout = (id) => clearTimeout(id);
    mock.timers.enable({ apis: ['setTimeout'] });
    t.after(() => mock.timers.reset());

    return async (ms) => {
        mock.timers.tick(ms);
        await settle();
    };
}
async function lose(after) {
    up = false;
    say('offline');
    await settle();
    await after(SURE_MS);
    assert.equal(netOff(), true);
    up = true;
    asked = [];
}
afterEach(() => {
    up = true;
    hidden = false;
    netReached();
    asked = [];
    heard.length = 0;
});

test('a page opened while the browser says offline asks the server, and believes its answer', async () => {
    await settle();
    assert.deepEqual(atStart, { asked: 1, off: false });
    assert.equal(window.bsNetOff(), false);
    assert.deepEqual(heard, []);
});

test('asking carries no cookie and no saved answer, and «not found» is an answer', async () => {
    assert.equal(await askNet(), true);
    const { method, credentials, cache } = asked[0];
    assert.deepEqual({ method, credentials, cache }, { method: 'HEAD', credentials: 'omit', cache: 'no-store' });
});

test('one miss is not enough: a second question follows before anything is said', async (t) => {
    const after = clock(t);
    up = false;
    say('offline');
    await settle();
    assert.deepEqual([asked.length, netOff()], [1, false]);
    up = true;
    await after(SURE_MS);
    assert.deepEqual([asked.length, netOff(), heard], [2, false, []]);
});

test('the browser\'s word during the check does not start it over', async (t) => {
    const after = clock(t);
    up = false;
    const question = askNet();
    await settle();
    await after(SURE_MS - 1);
    say('offline');
    await after(1);
    assert.deepEqual([await question, asked.length, netOff()], [false, 2, true]);
});

test('a lost line is asked after less and less often, and comes back by itself without a word from the browser', async (t) => {
    const after = clock(t);
    up = false;
    say('offline');
    await settle();
    await after(SURE_MS);
    assert.deepEqual([netOff(), heard], [true, ['bs-net-off']]);
    for (const ms of [...AGAIN_MS, AGAIN_MS.at(-1)]) {
        const before = asked.length;
        await after(ms - 1);
        assert.equal(asked.length, before);
        await after(1);
        assert.equal(asked.length, before + 1);
    }
    up = true;
    await after(AGAIN_MS.at(-1));
    assert.deepEqual([netOff(), heard], [false, ['bs-net-off', 'bs-net-on']]);
    const done = asked.length;
    await after(120_000);
    assert.equal(asked.length, done, 'nothing more is asked once the line is back');
});

test('coming back to the page asks at once while the line is lost, and never otherwise', async (t) => {
    const after = clock(t);
    say('visibilitychange', document);
    say('online');
    say('livewire:navigated', document);
    assert.equal(asked.length, 0);
    await lose(after);
    hidden = true;
    say('visibilitychange', document);
    assert.equal(asked.length, 0);
    hidden = false;
    say('visibilitychange', document);
    await settle();
    assert.deepEqual([asked.length, netOff()], [1, false]);
    await lose(after);
    say('livewire:navigated', document);
    await settle();
    assert.equal(netOff(), false, 'another page opened by the menu came from the server');
});

test('asking by hand does not put off the question the wait asks by itself', async (t) => {
    const after = clock(t);
    await lose(after);
    up = false;
    await askNet();
    await askNet();
    up = true;
    await after(AGAIN_MS[0]);
    assert.equal(netOff(), false);
});

test('nothing else in the admin goes by the browser\'s word, and every view waits for the two events by their names', () => {
    const root = new URL('../../', import.meta.url);
    const files = [['resources/js/', /^(admin|media)-.*\.js$/], ['app/Modules/Admin/resources/views/', /\.blade\.php$/]]
        .flatMap(([dir, of]) => readdirSync(new URL(dir, root), { recursive: true }).filter((f) => of.test(f)).map((f) => dir + f))
        .filter((f) => f !== 'resources/js/admin-online.js');
    assert.ok(files.length > 200);
    for (const f of files) {
        const text = readFileSync(new URL(f, root), 'utf8');
        assert.doesNotMatch(text, /navigator\.onLine|x-on:o(n|ff)line\b|@o(n|ff)line\b|wire:offline/, f);
        // the lock only sends its waiting request sooner on the browser's `online`; it tells nobody anything by it
        const hints = f === 'resources/js/admin-screen-lock.js' ? ['online'] : [];
        assert.deepEqual([...text.matchAll(/(?:addEventListener\(|\[\s*window\s*,)\s*['"`](o(?:n|ff)line)['"`]|['"`](o(?:n|ff)line)['"`]\s*,\s*(?:\(|async|function|\w+\s*=>)|\.on(o(?:n|ff)line)\b/g)].map((m) => m[1] ?? m[2] ?? m[3]), hints, f);
        for (const [name] of text.matchAll(/bs-net-\w+/g)) {
            assert.ok(['bs-net-on', 'bs-net-off'].includes(name), `${f}: ${name}`);
        }
    }
});

test('an answer heard elsewhere wins over a question still on its way', async (t) => {
    const after = clock(t);
    up = false;
    const question = askNet();
    await settle();
    netReached();
    await after(SURE_MS);
    assert.equal(await question, null);
    assert.equal(netOff(), false);
});
