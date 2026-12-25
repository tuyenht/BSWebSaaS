// The strip above the page and post editor's form (resources/js/admin-edit-presence-strip.js) under a fake
// clock, with the real beats: who is there, who saved, when the form's comparison is asked and when it is
// not, and that nothing is written twice. `node --test tests/js/admin-edit-presence-strip.test.mjs`.
import assert from 'node:assert/strict';
import { afterEach, beforeEach, mock, test } from 'node:test';
import { JSDOM } from 'jsdom';

const dom = new JSDOM('<!doctype html><html><head><meta name="csrf-token" content="tok-1"></head><body></body></html>', { url: 'https://a.test/admin/content/e1/edit' });
globalThis.window = dom.window;
globalThis.document = dom.window.document;
globalThis.FormData = dom.window.FormData;
Object.defineProperty(globalThis, 'navigator', { value: dom.window.navigator, configurable: true });
Object.defineProperty(document, 'visibilityState', { get: () => 'visible', configurable: true });

const { clock, editPresenceStrip, fill } = await import('../../resources/js/admin-edit-presence-strip.js');
const { BEAT_MS } = await import('../../resources/js/admin-edit-presence.js');

const WORDS = {
    here: ':name đang sửa bài này (từ :time)',
    hereOneMore: ':name và :n người khác (một) đang sửa bài này (từ :time)',
    hereMore: ':name và :n người khác đang sửa bài này (từ :time)',
    hereSub: 'trao đổi với :name trước khi lưu.',
    saved: ':name vừa lưu bài này lúc :time',
    savedSub: 'không ghi đè bản của :name.',
    savedAnon: 'Bài này vừa được lưu ở nơi khác lúc :time',
    savedAnonSub: 'không ghi đè bản vừa lưu.',
};
const HOA = { name: 'Lê Hoa', since: '2026-12-24T10:42:00+07:00' };
const MINH = { name: 'Trần Minh', since: '2026-12-24T10:50:00+07:00' };
const HERE = 'Lê Hoa đang sửa bài này (từ 10:42)';
const SAVED = 'Lê Hoa vừa lưu bài này lúc 10:45';

let answer;    // what the server answers to a beat: { status, others, mark }
let sent;
let goodbyes;
let asks;      // calls of $wire.savedByAnother
let verdict;   // its answer
let messages;  // Livewire's message listeners
let strips;

beforeEach(() => {
    mock.timers.enable({ apis: ['setTimeout', 'Date'], now: 1_800_000_000_000 });
    [sent, goodbyes, asks, messages, strips] = [0, 0, 0, [], []];
    answer = { others: [], mark: 'm0' };
    verdict = async () => ({ name: 'Lê Hoa', time: '10:45' });
    globalThis.fetch = async () => {
        sent += 1;
        const { status = 200, others, mark } = answer;
        return { ok: status === 200, status, json: async () => ({ others, mark }) };
    };
    navigator.sendBeacon = () => (goodbyes += 1);
    window.Livewire = {
        interceptMessage(listener) {
            messages.push(listener);
            return () => messages.splice(messages.indexOf(listener), 1);
        },
    };
});
afterEach(() => {
    strips.forEach((strip) => strip.destroy());
    mock.timers.reset();
});

const settle = () => new Promise((resolve) => setImmediate(resolve));

/** An opened strip; `writes` counts every time a word of it really changes, as Alpine's x-text would write it. */
async function open() {
    const strip = editPresenceStrip({ beatUrl: '/b', leaveUrl: '/l', ulid: '01E1', words: WORDS });
    let onMark = () => {};
    let mark = 'm0';
    const said = { head: '', sub: '' };
    strip.writes = 0;
    for (const key of ['head', 'sub']) {
        Object.defineProperty(strip, key, {
            get: () => said[key],
            set(value) {
                strip.writes += value === said[key] ? 0 : 1;
                said[key] = value;
            },
        });
    }
    strip.$wire = {
        $id: 'c1',
        get storedMark() { return mark; },
        set storedMark(value) { mark = value; onMark(); },
        savedByAnother: () => { asks += 1; return verdict(); },
    };
    strip.$watch = (path, callback) => {
        assert.equal(path, '$wire.storedMark');
        onMark = callback;
    };
    strips.push(strip);
    strip.init();
    await settle();
    return strip;
}
async function beat(next = {}) {
    answer = { ...answer, ...next };
    const before = sent;
    mock.timers.tick(BEAT_MS);
    assert.equal(sent, before + 1);
    await settle();
}
/** A request of a component on its way; the returned function ends it. */
function request(id = 'c1') {
    const ends = [];
    const message = { component: { id } };
    messages.forEach((listener) => listener({ message, onError: () => {}, onFinish: (end) => ends.push(end) }));
    return () => ends.forEach((end) => end());
}
/** Whether Livewire opens the answer over the page when a request with these messages of the form fails, as its error() does. */
function boxOpens(status, ...calls) {
    const failed = [];
    const together = { messages: new Set() };
    for (const names of calls) {
        const message = { component: { id: 'c1' }, actions: new Set(names.map((name) => ({ name }))), request: together };
        together.messages.add(message);
        messages.forEach((listener) => listener({ message, onError: (callback) => failed.push(callback), onFinish: () => {} }));
    }
    let open = true;
    failed.forEach((callback) => callback({ response: { status }, body: '', preventDefault: () => (open = false) }));
    return open;
}

test('names who is there, follows a change, and goes when they are gone', async () => {
    answer.others = [HOA, MINH];
    const strip = await open();
    assert.equal(strip.head, 'Lê Hoa và 1 người khác (một) đang sửa bài này (từ 10:42)', 'the first who came');
    assert.equal(strip.sub, 'trao đổi với Lê Hoa trước khi lưu.');

    await beat({ others: [MINH] });
    assert.equal(strip.head, 'Trần Minh đang sửa bài này (từ 10:50)');
    await beat({ others: [] });
    assert.deepEqual([strip.head, strip.sub], ['', '']);
    assert.equal(asks, 0, 'nothing was stored: nothing to ask');
});

test('counts the others beside the first who came, one apart from several', async () => {
    const HA = { name: 'Vũ Hà', since: '2026-12-24T10:55:00+07:00' };
    answer.others = [HOA, MINH, HA];
    const strip = await open();
    assert.equal(strip.head, 'Lê Hoa và 2 người khác đang sửa bài này (từ 10:42)');
    assert.equal(strip.sub, 'trao đổi với Lê Hoa trước khi lưu.', 'the board keeps the line below');

    await beat({ others: [MINH, HA] });
    assert.equal(strip.head, 'Trần Minh và 1 người khác (một) đang sửa bài này (từ 10:50)');
    await beat({ others: [HOA] });
    assert.equal(strip.head, HERE);
});

test('opens no error page over the form for a question nobody pressed, and leaves every other one', async () => {
    await open();
    assert.equal(boxOpens(500, ['savedByAnother']), false);
    assert.equal(boxOpens(503, ['savedByAnother']), false);
    assert.equal(boxOpens(419, ['savedByAnother']), true, 'an expired page is said');
    assert.equal(boxOpens(500, ['save']), true, 'the person\'s own click');
    assert.equal(boxOpens(500, ['savedByAnother', 'save']), true, 'their click sent in the same message');
    assert.equal(boxOpens(500, ['savedByAnother'], ['save']), true, 'or in the same request');
});

test('writes nothing when a beat changes nothing, so nothing is read out again', async () => {
    answer.others = [HOA];
    const strip = await open();
    assert.equal(strip.writes, 2);
    await beat({ others: [{ ...HOA }] });
    await beat({ mark: 'm1' });
    assert.equal(strip.head, SAVED);
    const after = strip.writes;
    await beat();
    await beat({ others: [] });
    assert.equal(strip.writes, after);
});

test('says who saved over who is there, and asks once per changed mark', async () => {
    const strip = await open();
    await beat({ others: [HOA], mark: 'm1' });
    assert.equal(asks, 1);
    assert.deepEqual([strip.head, strip.sub], [SAVED, 'không ghi đè bản của Lê Hoa.']);
    await beat();
    await beat({ others: [] });
    assert.equal(asks, 1);
    assert.equal(strip.head, SAVED, 'it stays after they left');

    verdict = async () => ({ name: null, time: '10:47' });
    await beat({ mark: 'm2' });
    assert.equal(asks, 2);
    assert.deepEqual([strip.head, strip.sub], ['Bài này vừa được lưu ở nơi khác lúc 10:47', 'không ghi đè bản vừa lưu.']);
});

test('a save that landed between the form being loaded and its first beat is seen by that beat', async () => {
    answer.mark = 'm1';
    const strip = await open();
    await settle();
    assert.equal(asks, 1);
    assert.equal(strip.head, SAVED);
});

test('says nothing of a write the save would not ask about', async () => {
    verdict = async () => null;
    const strip = await open();
    await beat({ others: [HOA], mark: 'm1' });
    assert.equal(asks, 1);
    assert.equal(strip.head, HERE);
    await beat();
    assert.equal(asks, 1);
});

test('asks nothing while a request of this form is on its way, and its own save takes the words away', async () => {
    const strip = await open();
    await beat({ mark: 'm1' });
    assert.equal(strip.head, SAVED);

    const end = request();
    await beat({ mark: 'm2' });
    assert.equal(asks, 1);
    strip.$wire.storedMark = 'm2'; // stored by this tab
    end();
    assert.equal(strip.head, '');
    await beat();
    assert.equal(asks, 1, 'its own save is no reason to ask');

    request('another component');
    await beat({ mark: 'm3' });
    assert.equal(asks, 2, 'another component on the page holds nothing up');
});

test('looks again at the next beat when a request that stored nothing was in the way', async () => {
    const strip = await open();
    const end = request();
    await beat({ mark: 'm1' });
    assert.equal(asks, 0);
    end();
    await beat();
    assert.equal(asks, 1);
    assert.equal(strip.head, SAVED);
});

test('drops an answer about a version this form has saved over meanwhile', async () => {
    const strip = await open();
    let reply;
    verdict = () => new Promise((resolve) => (reply = resolve));
    await beat({ mark: 'm1' });
    strip.$wire.storedMark = 'm2';
    reply({ name: 'Lê Hoa', time: '10:45' });
    await settle();
    assert.equal(strip.head, '');
});

test('keeps the answer about the newest mark when an older one comes late', async () => {
    const strip = await open();
    const replies = [];
    verdict = () => new Promise((resolve) => replies.push(resolve));
    await beat({ mark: 'm1' });
    await beat({ mark: 'm2' });
    replies[1]({ name: 'Trần Minh', time: '10:47' });
    await settle();
    replies[0]({ name: 'Lê Hoa', time: '10:45' });
    await settle();
    assert.equal(strip.head, 'Trần Minh vừa lưu bài này lúc 10:47');
});

test('asks again after a lost connection or a fault of the server, and not after a refusal', async () => {
    const strip = await open();
    verdict = () => Promise.reject({ status: null });
    await beat({ mark: 'm1' });
    verdict = () => Promise.reject({ status: 503 });
    await beat();
    await beat();
    assert.equal(asks, 3);
    verdict = () => Promise.reject({ status: 403 });
    await beat();
    await beat();
    assert.equal(asks, 4);
    assert.equal(strip.head, '');
});

test('says nothing once the beat is refused', async () => {
    const strip = await open();
    await beat({ others: [HOA], mark: 'm1' });
    assert.equal(strip.head, SAVED);
    await beat({ status: 404 });
    assert.equal(strip.head, '');
});

test('stops with the editor: a goodbye, no more beats, no more listening, a late answer dropped', async () => {
    const strip = await open();
    let reply;
    verdict = () => new Promise((resolve) => (reply = resolve));
    await beat({ mark: 'm1' });
    strip.destroy();
    const last = sent;
    reply({ name: 'Lê Hoa', time: '10:45' });
    mock.timers.tick(4 * BEAT_MS);
    await settle();
    assert.deepEqual([goodbyes, sent, messages.length, strip.head], [1, last, 0, '']);
});

test('on a product: beats as a product, says who is there, and never reads a mark the form has not', async () => {
    const strip = editPresenceStrip({ kind: 'product', beatUrl: '/b', leaveUrl: '/l', ulid: '01P1', words: WORDS });
    // a property $wire does not have would be a call to the server
    strip.$wire = new Proxy({ $id: 'p1' }, {
        get(target, key) {
            assert.ok(key in target, `the strip read $wire.${String(key)}`);
            return target[key];
        },
    });
    strip.$watch = (path) => assert.fail(`watched ${path}`);
    let kind = null;
    globalThis.fetch = async (url, { body }) => {
        kind = body.get('kind');
        sent += 1;
        return { ok: true, status: 200, json: async () => ({ others: [HOA] }) };
    };
    strips.push(strip);
    strip.init();
    await settle();
    assert.deepEqual([kind, strip.head, asks], ['product', HERE, 0]);
});

test('fills a name in as it is, whatever it holds', () => {
    assert.equal(fill(':name (:time)', { name: '$& :time <b>', time: '10:42' }), '$& :time <b> (10:42)');
    assert.equal(fill(':name + :n (:time)', { name: ':n :time', n: '2', time: '10:42' }), ':n :time + 2 (10:42)');
    assert.equal(clock('2026-12-24T10:42:00+07:00'), '10:42');
});
