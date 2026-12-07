// Passkeys in the browser (resources/js/admin-passkey.js) without a browser: base64url both ways, the
// options parsed with and without the browser's JSON helpers, the answer's JSON, how a prompt that
// ended is read, the signals that do nothing where the browser lacks them, and the account card's
// part (unsupported flag, answers handed to Livewire, an aborted prompt dropped).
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
    assert.deepEqual(await m.createPasskey(OPTIONS, { signal, w }), { ok: true, response: '{"id":"k"}' });
    assert.deepEqual(await m.getPasskey('{"challenge":"AQID"}', { w }), { ok: true, response: '{"id":"k"}' });
    assert.equal(calls[0][1].signal, signal);
    assert.equal(calls[0][1].publicKey.rp.id, 'a.test');
    assert.equal(calls[1][0], 'get');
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
        passkeyCreated: (r) => sent.push(['created', r]),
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
    const { p, sent } = part(browser({ create: async () => ({ toJSON: () => ({ id: 'k' }) }) }));
    await p.create(OPTIONS);
    assert.deepEqual(sent, [['created', '{"id":"k"}']]);

    const failing = part(browser({ create: async () => { throw err('SecurityError'); } }));
    await failing.p.create(OPTIONS);
    assert.deepEqual(failing.sent, [['failed', 'cancel']]);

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
