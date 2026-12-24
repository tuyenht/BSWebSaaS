// The sign-in card's passkey button (resources/js/admin-passkey-first.js) without a browser: one request at a
// time (the offer ends before the button's begins), what each end shows, the retry, the bot check's answer.
// `node --test tests/js/admin-passkey-first.test.mjs`.
import assert from 'node:assert/strict';
import { beforeEach, test } from 'node:test';

const wait = () => new Promise((go) => setTimeout(go, 5));
const CRED = { toJSON: () => ({ id: 'AQID' }) };
let log;
let gets;
let field;
let box;

Object.defineProperty(globalThis, 'navigator', { configurable: true, writable: true, value: {} });
globalThis.window = {};
globalThis.document = {
    body: {},
    readyState: 'complete',
    getElementById: () => field,
    querySelector: () => box,
};
const { bsPasskeyFirst } = await import('../../resources/js/admin-passkey-first.js');

beforeEach(() => {
    log = [];
    gets = [];
    box = null;
    globalThis.window = {};
    document.activeElement = document.body;
    field = { value: '', validity: { valid: true }, addEventListener: (type, fn) => (field[type] = fn), removeEventListener: () => {} };
    globalThis.PublicKeyCredential = {
        isConditionalMediationAvailable: async () => true,
        parseRequestOptionsFromJSON: (o) => o,
        signalUnknownCredential: async (d) => log.push(['forget', d.credentialId]),
    };
    // like a browser: a second request beside an open one is refused
    globalThis.navigator = { credentials: {
        create: async () => null,
        get: ({ publicKey, signal, mediation }) => new Promise((resolve, reject) => {
            const kind = mediation ?? 'button';
            assert.ok(!gets.some((g) => g.open), `${kind} began beside an open request`);
            const get = { kind, open: true, challenge: publicKey.challenge };
            const end = (fn) => (value) => { get.open = false; fn(value); };
            get.answer = end(resolve);
            get.fail = (name) => end(reject)(Object.assign(new Error(name), { name }));
            signal.addEventListener('abort', () => setTimeout(() => (log.push(['closed', kind]), get.fail('AbortError'))));
            gets.push(get);
            log.push(['open', kind, publicKey.challenge]);
        }),
    } };
});

/** The part inside its form, with the server's answers. */
function card({ verify = [], options } = {}) {
    let n = 0;
    const el = Object.assign(bsPasskeyFirst(), {
        pk: { on: true, busy: false, want: false, msg: '' },
        $refs: { passkey: { focus: () => log.push(['focus']) } },
        $nextTick: (fn) => fn(),
        $wire: {
            $set: (key, value) => log.push(['set', key, value]),
            passkeyFirstOptions: async (email) => {
                log.push(['options', email]);
                return options?.() ?? { result: 'ready', options: JSON.stringify({ challenge: `c${++n}` }) };
            },
            passkeyFirstVerify: async (json) => (log.push(['verify', json]), verify.shift()),
        },
    });
    return el;
}
const names = () => log.map((l) => l.slice(0, 2).join(' '));

test('offers the passkeys in the e-mail field with no address and no message', async () => {
    const el = card();
    el.init();
    await wait();
    assert.deepEqual(log, [['options', null], ['open', 'conditional', 'c1']]);
    assert.deepEqual(el.pk, { on: true, busy: false, want: false, msg: '' });
});

test('ends the offer before the button\'s request, with the typed address, and begins it again after a cancel', async () => {
    const el = card();
    el.init();
    await wait();
    field.value = ' ha@a.test ';
    log = [];
    el.start();
    assert.equal(el.pk.busy, true);
    await wait();
    assert.deepEqual(log, [['closed', 'conditional'], ['options', 'ha@a.test'], ['open', 'button', 'c2']]);
    log = [];
    gets.at(-1).fail('NotAllowedError');
    await wait();
    assert.deepEqual(el.pk, { on: true, busy: false, want: false, msg: 'cancel' });
    assert.deepEqual(log, [['focus'], ['options', null], ['open', 'conditional', 'c3']]);
});

test('opens the prompt at once with the challenge still unused when no address is typed', async () => {
    const el = card();
    el.init();
    await wait();
    log = [];
    el.start();
    await wait();
    assert.deepEqual(log, [['closed', 'conditional'], ['open', 'button', 'c1']]);
});

test('reads a text that is no address as none', async () => {
    const el = card();
    field.value = 'ha';
    field.validity.valid = false;
    el.start();
    await wait();
    assert.deepEqual(log[0], ['options', null]);
});

test('signs in and stays busy, with no new request', async () => {
    const el = card({ verify: [{ result: 'signed_in' }] });
    el.init();
    await wait();
    gets.at(-1).answer(CRED);
    await wait();
    assert.deepEqual(names(), ['options ', 'open conditional', 'verify {"id":"AQID"}']);
    assert.equal(el.pk.busy, true);
});

test('shows the line of each refusal, and asks for a new challenge every time', async () => {
    const results = ['refused', 'removed_key', 'too_many_tries', 'not_user_verified', 'synced_key', 'needs_password', 'email_unverified', 'bot_check', 'expired'];
    for (const result of results) {
        const el = card({ verify: [{ result, rpId: 'a.test', credentialId: 'K1' }] });
        gets = [];
        log = [];
        el.start();
        await wait();
        gets[0].answer(CRED);
        await wait();
        assert.equal(el.pk.msg, result === 'removed_key' ? 'refused' : result);
        assert.equal(el.pk.busy, false);
        assert.equal(names().includes('forget K1'), result === 'removed_key');
        assert.equal(gets.at(-1).kind, 'conditional');
        assert.equal(gets.at(-1).challenge, 'c2');
    }
});

test('clears the last line when the button is pressed again', async () => {
    const el = card({ verify: [{ result: 'refused' }] });
    el.start();
    await wait();
    gets[0].answer(CRED);
    await wait();
    el.start();
    assert.equal(el.pk.msg, '');
    await wait();
    assert.equal(gets.filter((g) => g.open).length, 1);
    assert.equal(gets.at(-1).kind, 'button');
});

test('tells a used-up ceiling before any prompt, and takes the button away once the switch is off', async () => {
    let result = 'too_many_tries';
    const el = card({ options: () => ({ result }) });
    el.start();
    await wait();
    assert.equal(el.pk.msg, 'too_many_tries');
    result = 'switched_off';
    el.start();
    await wait();
    assert.equal(el.pk.on, false);
    assert.equal(el.pk.msg, '');
    assert.equal(gets.length, 0);
});

test('drops the button\'s try when the password form is sent', async () => {
    const el = card();
    el.start();
    await wait();
    el.stop();
    assert.equal(el.pk.busy, false);
    await wait();
    assert.equal(el.pk.msg, '');
    assert.ok(!names().some((n) => n.startsWith('verify')));
});

test('starts the press that came before the part, and takes the button away without passkeys', async () => {
    const el = card();
    el.pk.want = el.pk.busy = true;
    el.init();
    await wait();
    assert.equal(gets[0].kind, 'button');

    delete globalThis.PublicKeyCredential;
    const none = card();
    log = [];
    none.init();
    assert.equal(none.pk.on, false);
    assert.deepEqual(log, []);
});

test('makes the offer anew at the field once its challenge ran out, not before', async (t) => {
    const el = card();
    el.init();
    await wait();
    field.focus();
    await wait();
    assert.equal(gets.length, 1);
    const now = Date.now();
    t.mock.method(Date, 'now', () => now + 300_000);
    field.focus();
    await wait();
    assert.deepEqual(gets.map((g) => [g.kind, g.open, g.challenge]), [['conditional', false, 'c1'], ['conditional', true, 'c2']]);
});

test('does not ask again by itself when the browser refuses the offer at once', async () => {
    const el = card();
    el.init();
    await wait();
    gets[0].fail('NotAllowedError');
    await wait();
    assert.equal(gets.length, 1);
    assert.equal(el.pk.msg, '');
    field.focus();
    await wait();
    assert.equal(gets.length, 2);
});

test('hands the bot check\'s answer over with the passkey, waiting for it', async () => {
    const input = { value: '' };
    box = { querySelector: () => input };
    globalThis.window = { turnstile: {} };
    const el = card({ verify: [{ result: 'signed_in' }] });
    el.start();
    await wait();
    gets[0].answer(CRED);
    await wait();
    assert.ok(!names().some((n) => n.startsWith('verify')));
    input.value = 'T1';
    await new Promise((go) => setTimeout(go, 250));
    assert.deepEqual(log.slice(-2).map((l) => l.slice(0, 3)), [['set', 'turnstileToken', 'T1'], ['verify', '{"id":"AQID"}']]);
});

test('lets the button be pressed again when a call to the server is lost', async () => {
    const el = card({ options: () => { throw new Error('offline'); } });
    el.start();
    await wait();
    assert.deepEqual(el.pk, { on: true, busy: false, want: false, msg: '' });
});
