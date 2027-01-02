// Passkeys in the browser (resources/js/admin-passkey.js) without a browser: base64url both ways, the
// options parsed with and without the browser's JSON helpers, the answer's JSON, how a prompt that
// ended is read, what the browser says of the passkey it made, the signals that do nothing where the browser lacks them, and the account card's
// part and the sign-in step's part (unsupported flag, answers handed to Livewire, an aborted prompt dropped,
// fresh options opened from the click, the offer after a code).
// `node --test tests/js/admin-passkey.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';

globalThis.window = {};
const m = await import('../../resources/js/admin-passkey.js');

const bytes = (...b) => new Uint8Array(b).buffer;
const err = (name) => Object.assign(new Error(name), { name });

function browser({ create, get, PKC = {} } = {}) {
    return {
        PublicKeyCredential: PKC,
        navigator: { credentials: { create: create ?? (async () => null), get: get ?? (async () => null) } },
    };
}

const OPTIONS = JSON.stringify({
    rp: { id: 'a.test', name: 'a.test' },
    user: { id: 'AQID', name: 'ha@a.test', displayName: 'Hà' },
    challenge: '-_8',
    pubKeyCredParams: [{ type: 'public-key', alg: -7 }],
    excludeCredentials: [{ type: 'public-key', id: 'BAU' }],
});

test('base64url round-trips without padding, with - and _', () => {
    assert.equal(m.toB64url(bytes(0xfb, 0xff)), '-_8');
    assert.deepEqual([...new Uint8Array(m.fromB64url('-_8'))], [0xfb, 0xff]);
    assert.equal(m.toB64url(new Uint8Array([1, 2, 3])), 'AQID');
});

test('tells a browser without WebAuthn', () => {
    assert.equal(m.supported({}), false);
    assert.equal(m.supported({ PublicKeyCredential: {}, navigator: {} }), false);
    assert.equal(m.supported(browser()), true);
});

test('parses creation options by hand when the browser has no JSON helper', () => {
    const o = m.creationOptions(OPTIONS, {});
    assert.deepEqual([...new Uint8Array(o.challenge)], [0xfb, 0xff]);
    assert.deepEqual([...new Uint8Array(o.user.id)], [1, 2, 3]);
    assert.deepEqual([...new Uint8Array(o.excludeCredentials[0].id)], [4, 5]);
    assert.equal(o.rp.id, 'a.test');
});

test('uses the browser\'s own parser when it has one', () => {
    const seen = [];
    const PKC = { parseCreationOptionsFromJSON: (o) => (seen.push(o), 'native'), parseRequestOptionsFromJSON: () => 'native-get' };
    assert.equal(m.creationOptions(OPTIONS, PKC), 'native');
    assert.equal(seen[0].challenge, '-_8');
    assert.equal(m.requestOptions('{"challenge":"AQID"}', PKC), 'native-get');
    assert.deepEqual([...new Uint8Array(m.requestOptions('{"challenge":"AQID","allowCredentials":[{"type":"public-key","id":"BAU"}]}', {}).allowCredentials[0].id)], [4, 5]);
});

test('writes the answer as JSON: toJSON() when there, else base64url fields by hand', () => {
    assert.equal(m.credentialJson({ toJSON: () => ({ id: 'x' }) }), '{"id":"x"}');
    const made = JSON.parse(m.credentialJson({
        id: 'AQID', rawId: bytes(1, 2, 3), type: 'public-key', authenticatorAttachment: 'platform',
        getClientExtensionResults: () => ({}),
        response: { clientDataJSON: bytes(9), attestationObject: bytes(8), getTransports: () => ['internal'] },
    }));
    assert.deepEqual(made, {
        id: 'AQID', rawId: 'AQID', type: 'public-key', authenticatorAttachment: 'platform', clientExtensionResults: {},
        response: { clientDataJSON: 'CQ', attestationObject: 'CA', transports: ['internal'] },
    });
    const proved = JSON.parse(m.credentialJson({
        id: 'AQID', rawId: bytes(1, 2, 3), type: 'public-key',
        response: { clientDataJSON: bytes(9), authenticatorData: bytes(7), signature: bytes(6), userHandle: bytes(5) },
    }));
    assert.deepEqual(proved.response, { clientDataJSON: 'CQ', authenticatorData: 'Bw', signature: 'Bg', userHandle: 'BQ' });
});

test('reads a closed or timed-out prompt as cancel, a device that has a key as exists', () => {
    assert.equal(m.errorKind(err('NotAllowedError')), 'cancel');
    assert.equal(m.errorKind(err('AbortError')), 'cancel');
    assert.equal(m.errorKind(err('InvalidStateError')), 'exists');
    assert.equal(m.errorKind(err('SecurityError')), 'failed');
    assert.equal(m.errorKind(undefined), 'failed');
});

test('creates and proves through navigator.credentials, passing the abort signal', async () => {
    const calls = [];
    const cred = { toJSON: () => ({ id: 'k' }) };
    const w = browser({
        create: async (arg) => (calls.push(['create', arg]), cred),
        get: async (arg) => (calls.push(['get', arg]), cred),
    });
    const signal = new AbortController().signal;
    assert.deepEqual(await m.createPasskey(OPTIONS, { signal, w }), { ok: true, response: '{"id":"k"}', discoverable: null });
    assert.deepEqual(await m.getPasskey('{"challenge":"AQID"}', { w }), { ok: true, response: '{"id":"k"}' });
    assert.equal(calls[0][1].signal, signal);
    assert.equal(calls[0][1].publicKey.rp.id, 'a.test');
    assert.equal(calls[1][0], 'get');
});

test('tells whether the browser says the passkey made is discoverable: yes, no, or nothing', async () => {
    const made = (results) => browser({ create: async () => ({ toJSON: () => ({ id: 'k' }), getClientExtensionResults: results }) });
    const said = async (results) => (await m.createPasskey(OPTIONS, { w: made(results) })).discoverable;
    assert.equal(await said(() => ({ credProps: { rk: true } })), true);
    assert.equal(await said(() => ({ credProps: { rk: false } })), false);
    for (const results of [undefined, () => undefined, () => ({}), () => ({ credProps: {} }), () => ({ credProps: null }),
        () => ({ credProps: { rk: 'true' } }), () => ({ credProps: { rk: 1 } }), () => { throw err('TypeError'); }]) {
        assert.equal(await said(results), null);
    }
    assert.equal(m.creationOptions('{"challenge":"AQID","user":{"id":"AQID"},"extensions":{"credProps":true}}', {}).extensions.credProps, true);
});

test('says why a prompt gave no passkey', async () => {
    const fails = (name) => browser({ create: async () => { throw err(name); } });
    assert.deepEqual(await m.createPasskey(OPTIONS, { w: fails('NotAllowedError') }), { ok: false, error: 'cancel' });
    assert.deepEqual(await m.createPasskey(OPTIONS, { w: fails('InvalidStateError') }), { ok: false, error: 'exists' });
    assert.deepEqual(await m.createPasskey(OPTIONS, { w: {} }), { ok: false, error: 'unsupported' });
    assert.deepEqual(await m.createPasskey('not json', { w: browser() }), { ok: false, error: 'failed' });
});

test('signals only where the browser has the call, never throwing', async () => {
    const accepted = { rpId: 'a.test', userId: 'AQID', allAcceptedCredentialIds: ['BAU'] };
    assert.equal(await m.signalAllAccepted(accepted, {}), false);
    assert.equal(await m.signalUnknown({ rpId: 'a.test', credentialId: 'BAU' }, { PublicKeyCredential: {} }), false);
    const seen = [];
    const PKC = {
        signalAllAcceptedCredentials: async (a) => seen.push(a),
        signalUnknownCredential: async () => { throw err('SecurityError'); },
    };
    assert.equal(await m.signalAllAccepted(accepted, { PublicKeyCredential: PKC }), true);
    assert.deepEqual(seen, [accepted]);
    assert.equal(await m.signalUnknown({ rpId: 'a.test', credentialId: 'BAU' }, { PublicKeyCredential: PKC }), false);
});

function part(w) {
    const sent = [];
    Object.assign(globalThis, { PublicKeyCredential: w.PublicKeyCredential });
    Object.defineProperty(globalThis, 'navigator', { value: w.navigator, configurable: true, writable: true });
    const p = m.bsPasskey();
    p.$wire = {
        pkUnsupported: false,
        $set: (k, v) => sent.push(['$set', k, v]),
        passkeyCreated: (...a) => sent.push(['created', ...a]),
        passkeyFailed: (r) => sent.push(['failed', r]),
    };
    return { p, sent };
}

test('the card says once that the browser makes no passkeys, and opens no prompt by itself', () => {
    let opened = 0;
    const { p, sent } = part({ PublicKeyCredential: undefined, navigator: {} });
    p.init();
    assert.deepEqual(sent, [['$set', 'pkUnsupported', true]]);
    const ok = part(browser({ create: async () => (opened++, null) }));
    ok.p.init();
    assert.deepEqual(ok.sent, []);
    assert.equal(opened, 0);
});

test('the card hands the answer back, and drops the answer of a prompt it aborted', async () => {
    const { p, sent } = part(browser({ create: async () => ({ toJSON: () => ({ id: 'k' }), getClientExtensionResults: () => ({ credProps: { rk: true } }) }) }));
    await p.create(OPTIONS);
    assert.deepEqual(sent, [['created', '{"id":"k"}', true]]);

    const failing = part(browser({ create: async () => { throw err('SecurityError'); } }));
    await failing.p.create(OPTIONS);
    assert.deepEqual(failing.sent, [['failed', 'failed']]);

    const closed = part(browser({ create: async () => { throw err('NotAllowedError'); } }));
    await closed.p.create(OPTIONS);
    assert.deepEqual(closed.sent, [['failed', 'cancel']]);

    let release;
    const slow = part(browser({ create: (arg) => new Promise((resolve, reject) => {
        release = resolve;
        arg.signal.addEventListener('abort', () => reject(err('AbortError')));
    }) }));
    const running = slow.p.create(OPTIONS);
    slow.p.abort();
    await running;
    assert.deepEqual(slow.sent, []);
    assert.equal(typeof release, 'function');
});

// ── the sign-in step's part (bsPasskeyStep) ─────────────────────────────────────────────

const REQUEST = JSON.stringify({ challenge: '-_8', rpId: 'a.test', allowCredentials: [{ type: 'public-key', id: 'BAU' }] });

function stepPart(w, wire = {}) {
    const sent = [];
    const watched = {};
    Object.assign(globalThis, { PublicKeyCredential: w.PublicKeyCredential });
    Object.defineProperty(globalThis, 'navigator', { value: w.navigator, configurable: true, writable: true });
    const p = m.bsPasskeyStep();
    p.$wire = {
        pkSupported: true,
        pkMsg: '',
        pkOptions: REQUEST,
        offerOptions: OPTIONS,
        $set: (k, v) => sent.push(['$set', k, v]),
        $watch: (k, fn) => { watched[k] = fn; },
        $refresh: () => sent.push(['refresh']),
        passkeyBegin: () => sent.push(['begin']),
        passkeyStart: () => sent.push(['start']),
        passkeyAnswer: (r) => sent.push(['answer', r]),
        passkeyFailed: (r) => sent.push(['failed', r]),
        offerBegin: () => sent.push(['offerBegin']),
        offerCreate: () => sent.push(['offerCreate']),
        offerCreated: (...a) => sent.push(['offerCreated', ...a]),
        offerFailed: (r) => sent.push(['offerFailed', r]),
        ...wire,
    };
    return { p, sent, watched };
}

test('a click opens the prompt at once with fresh options, else asks the server', () => {
    assert.equal(m.startMode({ busy: true, locked: false, options: REQUEST, age: 0 }), 'none');
    assert.equal(m.startMode({ busy: false, locked: false, options: REQUEST, age: 1000 }), 'prompt');
    assert.equal(m.startMode({ busy: false, locked: true, options: REQUEST, age: 0 }), 'server');
    assert.equal(m.startMode({ busy: false, locked: false, options: '', age: 0 }), 'server');
    assert.equal(m.startMode({ busy: false, locked: false, options: REQUEST, age: m.FRESH_MS + 1 }), 'server');
});

test('the step says once that the browser has no passkeys, and opens no prompt by itself', () => {
    let opened = 0;
    const none = stepPart({ PublicKeyCredential: undefined, navigator: {} });
    none.p.init();
    assert.deepEqual(none.sent, [['$set', 'pkSupported', false]]);

    const ok = stepPart(browser({ get: async () => (opened++, null) }));
    ok.p.init();
    assert.deepEqual(ok.sent, []);
    assert.equal(opened, 0);
    assert.deepEqual(Object.keys(ok.watched).sort(), ['offerOptions', 'pkOptions']);
});

test('the passkey button proves the passkey and hands the answer back', async () => {
    const asked = [];
    const { p, sent } = stepPart(browser({ get: async (arg) => (asked.push(arg), { toJSON: () => ({ id: 'BAU' }) }) }));
    p.init();
    p.start();
    await new Promise((r) => setTimeout(r, 0));
    assert.deepEqual(sent, [['begin'], ['answer', '{"id":"BAU"}']]);
    assert.equal(asked.length, 1);
    assert.ok(asked[0].signal);
});

test('the passkey button asks the server when locked or the options are old, and opens nothing itself', () => {
    let opened = 0;
    const locked = stepPart(browser({ get: async () => (opened++, null) }), { pkMsg: 'locked' });
    locked.p.init();
    locked.p.start();
    assert.deepEqual(locked.sent, [['start']]);

    const old = stepPart(browser({ get: async () => (opened++, null) }));
    old.p.init();
    old.p.at = Date.now() - m.FRESH_MS - 1;
    old.p.start();
    assert.deepEqual(old.sent, [['start']]);
    assert.equal(opened, 0);
});

test('a closed prompt, or a browser without passkeys, is said to the server', async () => {
    const closed = stepPart(browser({ get: async () => { throw err('NotAllowedError'); } }));
    await closed.p.get(REQUEST);
    assert.deepEqual(closed.sent, [['failed', 'cancel']]);

    const none = stepPart({ PublicKeyCredential: undefined, navigator: {} });
    await none.p.get(REQUEST);
    assert.deepEqual(none.sent, [['failed', 'unsupported']]);
});

test('«Hủy, nhập mã thay thế» aborts the prompt and its answer is dropped', async () => {
    const { p, sent } = stepPart(browser({ get: (arg) => new Promise((resolve, reject) => {
        arg.signal.addEventListener('abort', () => reject(err('AbortError')));
    }) }));
    const running = p.get(REQUEST);
    assert.ok(p.ctl);
    p.abort();
    await running;
    assert.deepEqual(sent, []);
    assert.equal(p.ctl, null);
});

test('a second click while a prompt is open does nothing', () => {
    const { p, sent } = stepPart(browser({ get: () => new Promise(() => {}) }));
    p.init();
    p.start();
    p.start();
    assert.deepEqual(sent, [['begin']]);
    p.abort();
});

test('the offer makes the passkey from the options at hand, else goes on through the server', async () => {
    const made = stepPart(browser({ create: async () => ({ toJSON: () => ({ id: 'new' }), getClientExtensionResults: () => ({ credProps: { rk: false } }) }) }));
    made.p.init();
    made.p.offer();
    await new Promise((r) => setTimeout(r, 0));
    assert.deepEqual(made.sent, [['offerBegin'], ['offerCreated', '{"id":"new"}', false]]);

    const failed = stepPart(browser({ create: async () => { throw err('NotAllowedError'); } }));
    failed.p.init();
    failed.p.offer();
    await new Promise((r) => setTimeout(r, 0));
    assert.deepEqual(failed.sent, [['offerBegin'], ['offerFailed', 'cancel']]);

    const unable = stepPart(browser({ create: async () => { throw err('SecurityError'); } }));
    unable.p.init();
    unable.p.offer();
    await new Promise((r) => setTimeout(r, 0));
    assert.deepEqual(unable.sent, [['offerBegin'], ['offerFailed', 'failed']]);

    const spent = stepPart(browser(), { offerOptions: '' });
    spent.p.offer();
    assert.deepEqual(spent.sent, [['offerCreate']]);
});

test('a passkey the device made but nobody can write down goes to the server as an empty answer', async () => {
    // a password manager's stand-in object: toJSON() throws, and the fields to build it from are missing
    const broken = { toJSON: () => { throw err('TypeError'); }, response: {} };
    const w = browser({ create: async () => broken, get: async () => broken });
    assert.deepEqual(await m.createPasskey(OPTIONS, { w }), { ok: true, response: '{}', discoverable: null });
    assert.deepEqual(await m.getPasskey('{"challenge":"AQID"}', { w }), { ok: false, error: 'failed' });
    const silent = browser({ create: async () => ({ toJSON: () => undefined }) });
    assert.equal((await m.createPasskey(OPTIONS, { w: silent })).response, '{}');

    const offered = stepPart(w);
    offered.p.init();
    offered.p.offer();
    await new Promise((r) => setTimeout(r, 0));
    assert.deepEqual(offered.sent, [['offerBegin'], ['offerCreated', '{}', null]]);
});

test('a sign-in answer nobody can write down is a failed prompt, never an empty answer to check', async () => {
    for (const toJSON of [() => undefined, () => { throw err('TypeError'); }]) {
        const result = await m.getPasskey(REQUEST, { w: browser({ get: async () => ({ toJSON, response: {} }) }) });
        assert.deepEqual(result, { ok: false, error: 'failed' });
    }
});

test('the step forgets an unknown passkey only where the browser can, and redraws once a lock is over', async () => {
    const seen = [];
    const { p, sent } = stepPart(browser({ PKC: { signalUnknownCredential: async (a) => seen.push(a) } }));
    p.unknown({ rpId: 'a.test', credentialId: 'BAU' });
    await new Promise((r) => setTimeout(r, 0));
    assert.deepEqual(seen, [{ rpId: 'a.test', credentialId: 'BAU' }]);

    const timers = [];
    const realSet = globalThis.setTimeout;
    const realClear = globalThis.clearTimeout;
    globalThis.setTimeout = (fn, ms) => (timers.push([fn, ms]), timers.length);
    globalThis.clearTimeout = () => {};
    try {
        p.relock(30);
    } finally {
        globalThis.setTimeout = realSet;
        globalThis.clearTimeout = realClear;
    }
    assert.equal(timers.length, 1);
    assert.equal(timers[0][1], 30_500);
    timers[0][0]();
    assert.deepEqual(sent, [['refresh']]);
});
