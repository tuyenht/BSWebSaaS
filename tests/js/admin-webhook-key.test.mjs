// The webhook's signing key in the browser (resources/js/admin-webhook-key.js): asked for when it is wanted,
// gone again afterwards. `node --test tests/js/admin-webhook-key.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

const KEY = `${'a1'.repeat(30)}9c41`;
const MASK = '•••• •••• •••• 9c41';
const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://a.test/admin/settings/integrations' });
globalThis.window = dom.window;
globalThis.document = dom.window.document;
dom.window.ClipboardItem = class { constructor(data) { this.data = data; } };
let make = null;
dom.window.Alpine = { data: (name, factory) => { make = factory; } };
await import('../../resources/js/admin-webhook-key.js');

const tick = () => new Promise((resolve) => { setTimeout(resolve); });

// The part on a page: `calls` holds each request waiting for its answer; `refuse` names the clipboard calls refused.
function part({ refuse = [] } = {}) {
    const calls = [];
    const pasted = [];
    let intercept = null;
    const watch = {};
    let stopped = false;
    const send = (name) => () => {
        const hooks = {};
        const action = { name, params: [] };
        intercept({ action, onError: (f) => { hooks.error = f; }, onFailure: (f) => { hooks.failure = f; } });
        return new Promise((resolve, reject) => {
            calls.push({
                name,
                answer: (value) => { wire.__instance.effects = { returns: [value] }; resolve(value); },
                offline: () => { hooks.failure({}); reject(new Error('offline')); },
                error: (status, headers = {}) => {
                    let kept = false;
                    hooks.error({ response: { status, headers: { get: (h) => headers[h] ?? null } }, preventDefault: () => { kept = true; } });
                    reject(new Error(String(status)));
                    return kept;
                },
            });
        });
    };
    const wire = {
        webhookKeyEnd: '9c41',
        __instance: { effects: {} },
        $intercept: (f) => { intercept = f; return () => { stopped = true; }; },
        showWebhookKey: send('showWebhookKey'),
        copyWebhookKey: send('copyWebhookKey'),
        renewWebhookKey: send('renewWebhookKey'),
    };
    Object.defineProperty(globalThis, 'navigator', { configurable: true, value: { clipboard: {
        write: async ([item]) => {
            if (refuse.includes('write')) { throw new Error('refused'); }
            pasted.push(await (await item.data['text/plain']).text());
        },
        writeText: async (text) => {
            if (refuse.includes('writeText')) { throw new Error('refused'); }
            pasted.push(text);
        },
    } } });
    const el = (tag) => document.body.appendChild(document.createElement(tag));
    const it = make({ masked: '•••• •••• •••• ', maskedSay: 'cuối :end', fullSay: 'đầy đủ', news: { copied: 'đã chép', renewed: 'đã làm mới', manual: 'chép tay' }, question: { title: '?', ok: 'ok', danger: true } });
    Object.assign(it, {
        $wire: wire,
        $refs: { code: el('code'), say: el('span'), show: el('button'), copy: el('button'), renew: el('button') },
        $watch: (name, f) => { watch[name] = f; },
        $nextTick: (f) => { it.$refs.code.textContent = it.text(); f(); },
    });
    it.init();

    return { it, calls, pasted, wire, fold: () => watch.open(null), end: (now) => { wire.webhookKeyEnd = now; watch['$wire.webhookKeyEnd'](now); }, act: (name, params = []) => intercept({ action: { name, params }, onError() {}, onFailure() {} }), stopped: () => stopped };
}

async function shown(options) {
    const p = part(options);
    p.it.show();
    p.calls[0].answer({ key: KEY });
    await tick();
    p.it.$refs.code.textContent = p.it.text();
    assert.equal(p.it.text(), KEY);

    return p;
}

test('«Hiện» asks once, shows the key and leaves none of it on the Livewire part; «Ẩn» masks it', async () => {
    const p = part();
    assert.equal(p.it.text(), MASK);
    p.it.show();
    p.it.show();
    p.it.copy();
    assert.equal(p.calls.length, 1);
    p.calls[0].answer({ key: KEY });
    await tick();
    assert.equal(p.it.text(), KEY);
    assert.equal(p.it.say(), 'đầy đủ');
    assert.equal(p.wire.__instance.effects.returns, undefined);
    p.it.clear();
    assert.equal(p.it.text(), MASK);
    assert.equal(p.it.say(), 'cuối 9c41');
});

test('leaving the page, folding the group, a save and the webhook’s own switch take the key out at once', async () => {
    const ways = [
        () => document.dispatchEvent(new dom.window.Event('livewire:navigating')),
        () => dom.window.dispatchEvent(new dom.window.Event('pagehide')),
        (p) => p.fold(),
        (p) => p.act('save'),
        (p) => p.act('toggle', ['webhook']),
        (p) => p.it.destroy(),
    ];
    for (const way of ways) {
        const p = await shown();
        way(p);
        assert.equal(p.it.key, '');
        assert.equal(p.it.$refs.code.textContent, MASK, 'written before the next update');
    }
    const p = await shown();
    p.act('toggle', ['ga4']);
    assert.equal(p.it.key, KEY);
});

test('another key ends what was said about the old one; the reminder of a renewal stays', async () => {
    const p = part();
    p.it.copy();
    p.calls[0].answer({ key: KEY });
    await tick();
    assert.equal(p.it.said, 'copied');
    p.act('save');
    assert.equal(p.it.said, 'copied', 'a save of something else keeps the key');
    p.end('2be7');
    assert.equal(p.it.said, '');
    p.it.show();
    p.calls[1].offline();
    await tick();
    p.end('77aa');
    assert.equal(p.it.problem, ''); assert.equal(p.it.failed, '');
    assert.equal(p.it.said, '');
    p.it.renew();
    p.end('0f0f');
    p.calls[2].answer({ renewed: true });
    await tick();
    p.act('save');
    assert.equal(p.it.said, 'renewed');
    // nobody answered the renewal; a later answer of the page brings the new end
    p.it.renew();
    p.calls[3].offline();
    await tick();
    p.act('save');
    assert.equal(p.it.problem, 'unsure', 'still not known');
    p.end('1c1c');
    assert.equal(p.it.problem, '');
    assert.equal(p.it.said, 'renewed');
});

test('«Ẩn» while the key is being copied hides it and lets the copy finish', async () => {
    const p = await shown();
    p.it.copy();
    p.it.mask();
    assert.equal(p.it.key, '');
    p.calls[1].answer({ key: KEY });
    await tick();
    assert.deepEqual(p.pasted, [KEY]);
    assert.equal(p.it.said, 'copied');
    assert.equal(p.it.key, '');
    assert.equal(p.it.busy, '');
});

test('an answer that comes after the group was folded or the part went away is dropped', async () => {
    for (const way of [(p) => p.fold(), (p) => p.it.destroy()]) {
        for (const kind of ['show', 'copy']) {
            const p = part();
            p.it[kind]();
            way(p);
            p.calls[0].answer({ key: KEY });
            await tick();
            assert.equal(p.it.key, '');
            assert.equal(p.it.said, '');
            assert.deepEqual(p.pasted, []);
            assert.equal(p.wire.__instance.effects.returns, undefined);
        }
    }
});

test('«Chép» writes the key and keeps it masked, with the plain write as the second way', async () => {
    for (const refuse of [[], ['write']]) {
        const p = part({ refuse });
        p.it.copy();
        p.calls[0].answer({ key: KEY });
        await tick();
        assert.deepEqual(p.pasted, [KEY]);
        assert.equal(p.it.said, 'copied'); assert.equal(p.it.news(), 'đã chép');
        assert.equal(p.it.key, '');
        assert.equal(p.it.busy, '');
    }
});

test('a browser that refuses to copy: a shown key is selected, a masked one stays masked', async () => {
    const p = await shown({ refuse: ['write', 'writeText'] });
    p.it.copy();
    p.calls[1].answer({ key: KEY });
    await tick();
    assert.equal(p.it.said, 'manual'); assert.equal(p.it.news(), 'chép tay');
    assert.equal(p.it.key, KEY);
    assert.equal(dom.window.getSelection().toString(), KEY);
    const q = part({ refuse: ['write', 'writeText'] });
    q.it.copy();
    q.calls[0].answer({ key: KEY });
    await tick();
    assert.equal(q.it.key, '');
    assert.equal(q.it.said, '');
    assert.equal(q.it.problem, 'refused');
    assert.equal(q.it.busy, '');
});

test('a key another member has replaced is masked, and a refusal of the page masks it too', async () => {
    const p = await shown();
    p.it.copy();
    p.end('2be7');
    p.calls[1].answer({ key: 'b2'.repeat(30) + '2be7' });
    await tick();
    assert.equal(p.it.key, '');
    assert.equal(p.it.said, 'copied');
    const q = await shown();
    q.it.copy();
    q.calls[1].error(403);
    await tick();
    assert.equal(q.it.key, '');
    assert.equal(q.it.busy, '');
});

test('a lost or refused call says so once under the key, and «Thử lại» repeats that action', async () => {
    const p = part();
    p.it.copy();
    p.calls[0].offline();
    await tick();
    assert.equal(p.it.problem, 'lost');
    p.it.again();
    assert.equal(p.calls[1].name, 'copyWebhookKey');
    assert.equal(document.activeElement, p.it.$refs.copy);
    assert.equal(p.it.problem, '');
    assert.equal(p.calls[1].error(500), true);
    await tick();
    assert.equal(p.it.problem, 'lost');
    p.it.again();
    p.calls[2].error(429);
    await tick();
    assert.equal(p.it.problem, 'wait');
    p.it.again();
    p.calls[3].answer({ problem: 'none' });
    await tick();
    assert.equal(p.it.problem, 'none');
    p.it.show();
    assert.equal(p.calls[4].error(403, { 'X-Bs-Site-Closed': 'owner' }), false, 'left to the page’s own box');
    await tick();
    assert.equal(p.it.problem, '');
    assert.equal(p.it.busy, '');
    p.it.show();
    assert.equal(p.calls[5].error(403), false, 'a right taken away is no lost connection');
    await tick();
    assert.equal(p.it.problem, '');
    // a renewal may have been done although its answer never came
    p.it.renew();
    p.calls[6].offline();
    await tick();
    assert.equal(p.it.problem, 'unsure');
    p.it.again();
    assert.equal(p.calls[7].name, 'renewWebhookKey');
    assert.equal(p.calls[7].error(200), true, 'an answer that is none');
    await tick();
    assert.equal(p.it.problem, 'unsure');
});

test('a renewal asks first, masks the old key and shows only the new end', async () => {
    const p = await shown();
    p.it.question();
    assert.equal(p.it.ask.danger, true);
    p.it.keep();
    assert.equal(p.it.ask, null);
    assert.equal(p.calls.length, 1);
    p.it.question();
    assert.equal(p.calls.length, 1);
    p.it.renew();
    assert.equal(p.it.ask, null);
    assert.equal(p.it.key, '');
    p.fold(); // the key changes all the same, so the notice still comes
    p.wire.webhookKeyEnd = '2be7';
    p.calls[1].answer({ renewed: true });
    await tick();
    assert.equal(p.it.said, 'renewed'); assert.equal(p.it.news(), 'đã làm mới');
    assert.equal(p.it.text(), '•••• •••• •••• 2be7');
});
