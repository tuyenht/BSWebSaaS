// The background bot check in the page (resources/js/page-check.js), in a DOM without a browser: the answer lands in
// the hidden field, a send never waits for it, and whatever fails leaves only a word for the server's counters. The npm package's own
// worker file also solves a challenge the server issued (tests/Fixtures/botcheck-solved.json, checked by PHP in
// tests/Feature/Shared/BotChallengeTest.php). `node --test tests/js/page-check.test.mjs`.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { registerHooks } from 'node:module';
import { afterEach, test } from 'node:test';
import { JSDOM } from 'jsdom';

// Vite's `?worker` import, as a class the tests set per case
registerHooks({
    resolve: (name, context, next) => (name.endsWith('?worker')
        ? { url: 'data:text/javascript,export default class { constructor() { return new globalThis.Solver(); } }', shortCircuit: true }
        : next(name, context)),
});

// The script's own long waits (a minute for one solving) must not keep this process alive after the last test.
const wait = globalThis.setTimeout;
globalThis.setTimeout = (...args) => wait(...args).unref();
const settle = () => new Promise((r) => { wait(r, 5); });
const challenge = { parameters: { nonce: 'aa' }, signature: 'sig' };
const json = (body, ok = true) => ({ ok, json: async () => body });

let load = 0;
let workers = [];
/** A page with the module (or the lead form's script) loaded; `answer` is what the server's address gives. */
async function page(html, answer, script = 'page-check.js') {
    const dom = new JSDOM(`<!doctype html><body>${html}</body>`, { url: 'https://mau.test/lien-he' });
    const w = dom.window;
    const asked = [];
    workers = [];
    const globals = {
        window: w, document: w.document, Event: w.Event,
        addEventListener: w.addEventListener.bind(w),
        fetch: async (url, options) => { asked.push([url, options]); return answer(options); },
        Solver: class {
            constructor() { workers.push(this); }
            postMessage(m) { this.sent = m; }
            terminate() { this.ended = true; }
        },
    };
    for (const [name, value] of Object.entries(globals)) {
        Object.defineProperty(globalThis, name, { value, configurable: true, writable: true });
    }
    const module = await import(`../../resources/js/${script}?run=${++load}`);
    return { w, doc: w.document, asked, module };
}
const solved = (i = 0) => workers[i].onmessage({ data: { counter: 3, derivedKey: 'ff', time: 12.3 } });
const leadForm = `<form class="lead-form__form" action="https://mau.test/forms/contact"><input type="hidden" name="locale" value="vi">
    <input id="name" name="name"><button type="submit" class="lead-form__submit">Gửi</button></form>`;
const now = Date.now;
afterEach(() => { Date.now = now; });

test('the worker of the npm package solves a challenge of this server', async () => {
    const known = JSON.parse(readFileSync(new URL('../Fixtures/botcheck-solved.json', import.meta.url)));
    const self = {};
    // The solver rests on a timer every 200 ms: a real one, or a slow machine has nothing left to wait for and ends here.
    new Function('self', 'setTimeout', readFileSync(new URL('../../node_modules/altcha/dist/workers/pbkdf2.js', import.meta.url), 'utf8'))(self, wait);
    const answer = await new Promise((done) => {
        self.postMessage = done;
        self.onmessage({ data: { type: 'work', challenge: known.challenge, timeout: 60000 } });
    });
    assert.equal(answer.counter, known.solution.counter);
    assert.equal(answer.derivedKey, known.solution.derivedKey);
});

test('a touched form asks once, says it is solving, then carries the answer', async () => {
    const { doc, asked, module } = await page(leadForm, () => json({ ...challenge, ttl: 300 }));
    const form = doc.querySelector('form');
    module.leadForm(form);
    module.leadForm(form);
    const field = form.elements._check;
    assert.equal(field.type, 'hidden');
    assert.equal(field.value, 'wait');
    await settle();
    assert.deepEqual(asked.map(([url]) => url), ['/_check/contact?form=contact']);
    assert.equal(asked[0][1].credentials, 'omit');
    assert.deepEqual(workers[0].sent.challenge, challenge);
    solved();
    await settle();
    assert.deepEqual(JSON.parse(atob(field.value)), { challenge, solution: { counter: 3, derivedKey: 'ff', time: 12.3 } });
    assert.equal(workers[0].ended, true);
    module.leadForm(form);
    assert.equal(asked.length, 1);
    assert.equal(form.querySelectorAll('[name="_check"]').length, 1);
});

test('a page kept open gets a new answer at the next touch, and keeps the old one until then', async () => {
    const { doc, asked, module } = await page(leadForm, () => json({ ...challenge, ttl: 300 }));
    const form = doc.querySelector('form');
    module.leadForm(form);
    await settle();
    solved();
    await settle();
    const first = form.elements._check.value;
    Date.now = () => now() + 280_000;
    module.leadForm(form);
    await settle();
    assert.equal(asked.length, 2);
    assert.equal(form.elements._check.value, first);
});

for (const [name, answer] of [
    ['is refused', () => json({}, false)],
    ['is blocked', () => { throw new TypeError('blocked'); }],
    ['is no JSON', () => ({ ok: true, json: async () => { throw new SyntaxError(); } })],
]) {
    test(`a check that ${name} says so in the field, and is asked again only after a rest`, async () => {
        const { doc, asked, module } = await page(leadForm, answer);
        const form = doc.querySelector('form');
        await module.leadForm(form);
        await module.leadForm(form);
        assert.equal(form.elements._check.value, 'fail');
        assert.equal(asked.length, 1);
        Date.now = () => now() + 31_000;
        const again = module.leadForm(form);
        assert.equal(form.elements._check.value, 'wait');
        await again;
        assert.equal(asked.length, 2);
        assert.equal(form.elements._check.value, 'fail');
    });
}

test('a worker that cannot run says so in the field', async () => {
    const { doc, module } = await page(leadForm, () => json({ ...challenge, ttl: 300 }));
    const form = doc.querySelector('form');
    const done = module.leadForm(form);
    await settle();
    workers[0].onerror();
    await done;
    assert.equal(form.elements._check.value, 'fail');
    assert.equal(workers[0].ended, true);
});

test('an address that never answers is given up after ten seconds, and tried again later', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout'] });
    const turn = () => new Promise((r) => setImmediate(r));
    const { doc, asked, module } = await page(leadForm, ({ signal } = {}) => new Promise((resolve, reject) => {
        signal?.addEventListener('abort', () => reject(signal.reason));
    }));
    const form = doc.querySelector('form');
    module.leadForm(form);
    t.mock.timers.tick(9_900);
    await turn();
    assert.equal(form.elements._check.value, 'wait');
    t.mock.timers.tick(200);
    await turn();
    assert.equal(form.elements._check.value, 'fail');
    Date.now = () => now() + 31_000;
    module.leadForm(form);
    assert.equal(asked.length, 2);
    assert.equal(form.elements._check.value, 'wait');
});

test('an answer that is over leaves the field at the next touch, before the new one is there', async () => {
    const { doc, asked, module } = await page(leadForm, () => json({ ...challenge, ttl: 300 }));
    const form = doc.querySelector('form');
    module.leadForm(form);
    await settle();
    solved();
    await settle();
    Date.now = () => now() + 301_000;
    module.leadForm(form);
    assert.equal(form.elements._check.value, 'wait');
    await settle();
    solved(1);
    await settle();
    assert.equal(asked.length, 2);
    assert.match(form.elements._check.value, /^[\w+/]{20,}=*$/);
});

test('an answer that runs out while its renewal is on the way, or after the renewal failed, leaves the field', async () => {
    let up = true;
    const { doc, module } = await page(leadForm, () => (up ? json({ ...challenge, ttl: 300 }) : json({}, false)));
    const form = doc.querySelector('form');
    const field = () => form.elements._check.value;
    module.leadForm(form);
    await settle();
    solved();
    await settle();
    const first = field();

    Date.now = () => now() + 290_000;
    module.leadForm(form);
    await settle();
    assert.equal(field(), first);
    Date.now = () => now() + 301_000;
    module.leadForm(form);
    assert.equal(field(), 'wait');
    solved(1);
    await settle();
    const second = field();
    assert.notEqual(second, 'wait');

    up = false; // this one ends at 590 s
    Date.now = () => now() + 580_000;
    await module.leadForm(form);
    assert.equal(field(), second);
    Date.now = () => now() + 591_000;
    await module.leadForm(form);
    assert.equal(field(), 'fail');
});

test('Enter alone, on a page left open, does not send the answer that is over', async () => {
    const { w, doc, module } = await page('<form><input type="hidden" data-bs-check="/_check/login"><input id="email"></form>', () => json({ ...challenge, ttl: 120 }));
    const field = doc.querySelector('[data-bs-check]');
    module.signIn(field);
    await settle();
    solved();
    await settle();
    Date.now = () => now() + 121_000;
    doc.getElementById('email').dispatchEvent(new w.KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));
    assert.equal(field.value, 'wait');
});

test('a sign-in field whose page is gone asks for nothing more', async () => {
    const { w, doc, module, asked } = await page('<form><input type="hidden" data-bs-check="/_check/login"><input id="email"></form>', () => json({ ...challenge, ttl: 120 }));
    module.signIn(doc.querySelector('[data-bs-check]'));
    await settle();
    solved();
    await settle();
    doc.body.innerHTML = '<input id="search">';
    Date.now = () => now() + 121_000;
    doc.getElementById('search').dispatchEvent(new w.KeyboardEvent('keydown', { key: 'a', bubbles: true }));
    assert.equal(asked.length, 1);
});

test('a used answer never leaves the field waiting for nothing', async () => {
    const { doc, module } = await page(leadForm, () => json({ ...challenge, ttl: 300 }));
    const form = doc.querySelector('form');
    module.leadForm(form);
    await settle();
    solved();
    await settle();
    const field = form.elements._check;
    module.spent(field);
    assert.equal(field.value, ''); // nothing is being solved
    const done = module.leadForm(form);
    await settle();
    module.spent(field);
    assert.equal(field.value, 'wait'); // one is
    workers[1].onerror();
    await done;
    assert.equal(field.value, 'fail');
});

test('a lead form given back after a send with no new page drops the answer that went out', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout'] });
    const turn = async () => { for (let i = 0; i < 20; i++) { await new Promise((r) => setImmediate(r)); } };
    const { w, doc, asked } = await page(leadForm.replace('</form>', '<p class="lead-form__live" data-sending="Đang gửi…"></p></form>'),
        () => json({ ...challenge, ttl: 300 }), 'sf-lead-form.js');
    const form = doc.querySelector('form');
    const press = () => form.querySelector('.lead-form__submit').dispatchEvent(new w.KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));
    press();
    await turn();
    solved();
    await turn();
    const sent = form.elements._check.value;
    assert.ok(sent.length > 20);
    form.dispatchEvent(new w.Event('submit', { bubbles: true, cancelable: true }));
    assert.equal(form.elements._check.value, sent); // it goes out with the send
    t.mock.timers.tick(30_000);
    await turn();
    assert.equal(form.elements._check.value, '');
    press();
    await turn();
    assert.equal(asked.length, 2);
    assert.equal(form.elements._check.value, 'wait');
});

test('a page brought back by Back drops the answer its form already sent', async () => {
    const { w, doc, module } = await page(leadForm, () => json({ ...challenge, ttl: 300 }));
    const form = doc.querySelector('form');
    module.leadForm(form);
    await settle();
    solved();
    await settle();
    w.dispatchEvent(Object.assign(new w.Event('pageshow'), { persisted: true }));
    assert.equal(form.elements._check.value, '');
});

test('the lead form goes out at once, while the check hangs or its file is lost', async () => {
    const { w, doc } = await page(leadForm, () => new Promise(() => {}), 'sf-lead-form.js');
    const name = doc.getElementById('name');
    name.dispatchEvent(new w.Event('focusin', { bubbles: true }));
    await settle();
    const e = new w.Event('submit', { bubbles: true, cancelable: true });
    doc.querySelector('form').dispatchEvent(e);
    assert.equal(e.defaultPrevented, false);
    assert.equal(name.value, '');
});

test('the sign-in field tells Livewire each value, and a used answer is replaced', async () => {
    const { w, doc, asked, module } = await page('<form><input type="hidden" data-bs-check="/_check/login"><input id="email"></form>', () => json({ ...challenge, ttl: 120 }));
    const field = doc.querySelector('[data-bs-check]');
    const told = [];
    field.addEventListener('input', () => told.push(field.value));
    module.signIn(field);
    await settle();
    solved();
    await settle();
    assert.equal(asked[0][0], '/_check/login');
    assert.deepEqual(told, ['wait', field.value]);

    w.dispatchEvent(new w.Event('bs-turnstile-reset'));
    assert.equal(field.value, 'wait');
    await settle();
    solved(1);
    await settle();
    assert.equal(asked.length, 2);
    assert.notEqual(atob(field.value), '');
});

test('an answer still being solved when a try is refused was not sent, and is kept', async () => {
    const { w, doc, asked, module } = await page('<input type="hidden" data-bs-check="/_check/login">', () => json({ ...challenge, ttl: 120 }));
    const field = doc.querySelector('[data-bs-check]');
    module.signIn(field);
    await settle();
    w.dispatchEvent(new w.Event('bs-turnstile-reset'));
    solved();
    await settle();
    assert.equal(asked.length, 1);
    assert.notEqual(field.value, 'wait');
});

test('a form that says in its address where it stands asks for the form alone', async () => {
    const { doc, asked, module } = await page(leadForm.replace('/forms/contact"', '/forms/contact?_from=ft"'), () => json({ ...challenge, ttl: 300 }));
    module.leadForm(doc.querySelector('form'));
    assert.deepEqual(asked.map(([url]) => url), ['/_check/contact?form=contact']);
});
