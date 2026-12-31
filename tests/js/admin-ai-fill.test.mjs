// «Dịch» of an editor that keeps every language in one form (resources/js/admin-ai-fill.js) inside the media
// drawer's part (admin-media-drawer.js): which languages a run takes, what the button says, that only empty
// boxes are filled and only in the form, what is read-only meanwhile, and the «AI vừa dịch» state until saved.
// `node --test tests/js/admin-ai-fill.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

const { window } = new JSDOM('<!doctype html><html><body></body></html>');
globalThis.window = window;
globalThis.document = window.document;
const { aiWords } = await import('../../resources/js/admin-ai-fill.js');
const { mediaDrawer } = await import('../../resources/js/admin-media-drawer.js');
const doc = window.document;

const w = {
    toMany: 'to :count', toOne: 'to :lang', busy: 'busy', off: 'off', failed: 'failed', quota: ':left left', quotaOut: 'none left', quotaTip: ':left for :count',
    need: 'need source', full: 'all filled', short: 'needs :words of :left', tip: ':words for :count, :rest after', done: 'did :count for :words', locked: 'locked', close: 'close',
};
const words = { full: 'full', empty: 'empty', miss: 'miss', ai: 'ai', lineFull: ':name full', lineEmpty: ':name empty', lineAi: ':name by AI', lineSource: 'source' };
const names = { vi: 'Tiếng Việt', en: 'English', ja: '日本語' };
const toasts = [];
doc.addEventListener('bs-toast', (e) => toasts.push(e.detail));
const working = [];
window.addEventListener('bs-ai-fill', (e) => working.push(e.detail));

/** The drawer's part over real fields; `answer(code, after, calls)` is the server. */
function drawer(values, answer, ai = {}) {
    toasts.length = 0;
    working.length = 0;
    doc.body.innerHTML = '<div id="d">' + Object.keys(names).map((c) => `<textarea data-lang="${c}" data-ai-box="alt" data-ai-lang="${c}" data-orig=""></textarea><input data-ai-box="title" data-ai-lang="${c}" data-orig="">`).join('') + '</div>';
    const root = doc.getElementById('d');
    const calls = [];
    window.Livewire = { find: () => ({ aiFill: (item, code, after) => { calls.push([item, code, after]); return Promise.resolve().then(() => answer(code, after, calls)); } }) };
    const part = Object.assign(mediaDrawer({ source: 'vi', names, few: true, near: 100, w: words, ai: { item: 'U1', main: 'alt', on: true, locked: false, left: 1000, w, ...ai } }), {
        $root: root, $wire: { $id: 'x' }, $nextTick: (f) => f(), $refs: {},
    });
    root.addEventListener('input', () => part.scan());
    const box = (code, key) => part.aiBoxes(code)[key];
    Object.entries(values).forEach(([code, v]) => Object.entries(v).forEach(([key, text]) => { box(code, key).value = text; }));
    part.init();

    return { part, calls, box };
}
const gives = (code) => ({ ok: true, message: '', lines: [], words: 5, left: 900, texts: { alt: `${code} alt`, title: `${code} title` } });
const source = { vi: { alt: 'Máy phay CNC', title: 'VMC' } };

test('words are counted as the server counts them', () => {
    assert.equal(aiWords(['Máy phay CNC']), 3);
    assert.equal(aiWords(['Máy phay — CNC', '—']), 4);
    assert.equal(aiWords(['フライス盤 VMC']), 6);
    assert.equal(aiWords(['เครื่องกัด']), 3);
    assert.equal(aiWords(['a'.repeat(50)]), 4);
    assert.equal(aiWords([]), 0);
});

test('from the source language a run takes every language without a description, one after another', async () => {
    const { part, calls, box } = drawer({ ...source, en: { alt: 'Mill' } }, gives);
    assert.equal(part.aiLabel(), 'to 2');
    assert.deepEqual(part.aiTargets(), ['ja']);
    assert.equal(part.aiTip(), '4 for 1, 996 after');
    await part.aiRun();
    assert.deepEqual(calls, [['U1', 'ja', []]]);
    assert.equal(box('ja', 'alt').value, 'ja alt');
    assert.equal(box('en', 'alt').value, 'Mill');
    assert.equal(box('en', 'title').value, '');
    assert.deepEqual(toasts, [{ text: 'did 1 for 5' }]);
    assert.equal(part.aiLeft, 900);
    assert.deepEqual(working, [true, false]);
});

test('each call names the languages still to come, so the server can refuse the whole run first', async () => {
    const { part, calls } = drawer(source, gives);
    await part.aiRun();
    assert.deepEqual(calls.map((c) => c.slice(1)), [['en', ['ja']], ['ja', []]]);
    assert.equal(toasts[0].text, 'did 2 for 10');
});

test('while it runs the source and the languages to come are read-only, and a second press does nothing', async () => {
    let go;
    const { part, calls } = drawer(source, () => new Promise((r) => { go = r; }));
    const run = part.aiRun();
    await new Promise((r) => setTimeout(r, 0));
    assert.deepEqual(['vi', 'en', 'ja'].map((c) => part.aiHeld(c)), [true, true, true]);
    assert.equal(part.dot('en'), 'busy');
    await part.aiRun();
    assert.equal(calls.length, 1);
    go(gives('en'));
    await new Promise((r) => setTimeout(r, 0));
    assert.deepEqual(['vi', 'en', 'ja'].map((c) => part.aiHeld(c)), [true, false, true]);
    go(gives('ja'));
    await run;
    assert.deepEqual(['vi', 'en', 'ja'].map((c) => part.aiHeld(c)), [false, false, false]);
});

test('a box that holds words is never overwritten', async () => {
    const { part, box } = drawer({ ...source, en: { title: 'Mine' } }, gives);
    part.lang = 'en';
    assert.equal(part.aiLabel(), 'to English');
    await part.aiRun();
    assert.deepEqual([box('en', 'alt').value, box('en', 'title').value], ['en alt', 'Mine']);
});

test('a language is «AI vừa dịch» until its description is changed or saved', async () => {
    const { part, box } = drawer(source, gives);
    part.lang = 'en';
    await part.aiRun();
    assert.deepEqual([part.dot('en'), part.tone(), part.line()], ['ai', 'ai', 'English by AI']);
    box('en', 'alt').value = 'edited';
    part.scan();
    assert.deepEqual([part.dot('en'), part.tone(), part.line()], ['full', 'full', 'English full']);
    box('en', 'alt').value = 'en alt';
    part.scan();
    assert.equal(part.dot('en'), 'ai');
    part.saved({ detail: { ok: false, lang: '' } });
    assert.equal(part.dot('en'), 'ai');
    part.saved({ detail: { ok: true, lang: '' } });
    assert.equal(part.dot('en'), 'full');
});

test('off, it says why and asks nothing: no source, nothing empty, not enough words, not switched on', async () => {
    for (const [values, ai, lang, why] of [
        [{}, {}, 'vi', 'need source'],
        [{ ...source, en: { alt: 'x' }, ja: { alt: 'y' } }, {}, 'vi', 'all filled'],
        [{ ...source, en: { alt: 'x' } }, {}, 'en', 'all filled'],
        [source, { left: 7 }, 'vi', 'needs 8 of 7'],
        [source, { left: 0 }, 'vi', 'needs 8 of 0'],
        [source, { on: false }, 'vi', 'off'],
    ]) {
        const { part, calls } = drawer(values, gives, ai);
        part.lang = lang;
        assert.equal(part.aiWhy(), why);
        assert.equal(part.aiTip(), why);
        await part.aiRun();
        assert.deepEqual([calls.length, toasts], [0, [{ text: why }]]);
    }
    assert.equal(drawer(source, gives, { left: 0 }).part.aiQuota(), 'none left');
    assert.equal(drawer(source, gives, { left: 1400 }).part.aiQuotaTip(), '1.400 for 100');
});

test('the bought words said to be left go down only once the month\'s own are used up', async () => {
    const { part } = drawer({ ...source, en: { alt: 'Mill' } }, gives, { left: 1400, lots: 1200, w: { ...w, quotaTip: ':left with :lots for :count' } });
    assert.equal(part.aiQuotaTip(), '1.400 with 1.200 for 100');
    await part.aiRun(); // 900 left: fewer than were bought
    assert.equal(part.aiQuotaTip(), '900 with 900 for 64');
});

test('a refusal or a lost request stops the run, keeps what is done, and stays on the screen', async () => {
    for (const [bad, said] of [[() => ({ ok: false, message: 'refused', texts: {} }), 'refused'], [() => { throw new Error('500'); }, 'failed']]) {
        const { part, calls, box } = drawer(source, (code) => (code === 'en' ? gives(code) : bad()));
        await part.aiRun();
        assert.equal(calls.length, 2);
        assert.equal(box('en', 'alt').value, 'en alt');
        assert.equal(box('ja', 'alt').value, '');
        assert.deepEqual(toasts, [{ text: 'did 1 for 5 ' + said, icon: 'error', stay: true, close: 'close' }]);
        assert.equal(part.aiBusy, false);
        assert.equal(part.aiHeld('ja'), false);
    }
});

test('what the server says about a language stays until it is read', async () => {
    const { part } = drawer(source, (code) => ({ ...gives(code), lines: code === 'en' ? ['one was cut'] : [] }));
    await part.aiRun();
    assert.deepEqual(toasts, [{ text: 'did 2 for 10 one was cut', stay: true, close: 'close' }]);
});

test('a language somebody filled meanwhile is said and passed over; the next ones are still asked', async () => {
    const { part, calls, box } = drawer(source, (code) => (code === 'en' ? { ok: false, tone: 'warn', message: 'en has words', texts: {} } : gives(code)));
    await part.aiRun();
    assert.deepEqual(calls.map((c) => c[1]), ['en', 'ja']);
    assert.equal(box('ja', 'alt').value, 'ja alt');
    assert.deepEqual(toasts, [{ text: 'did 1 for 5 en has words', stay: true, close: 'close' }]);
});

test('while the person is asked whether to leave, no further language is asked; staying goes on, leaving ends the run', async () => {
    const wait = () => new Promise((r) => setTimeout(r, 0));
    const question = (detail) => window.dispatchEvent(new window.CustomEvent('bs-unsaved-question', { detail }));
    let go;
    const start = async () => {
        const d = drawer(source, () => new Promise((r) => { go = r; }));
        const run = d.part.aiRun();
        await wait();
        question('ask');
        go(gives('en'));
        await wait();
        // what was already asked still lands in the form, so a save takes it along
        assert.deepEqual([d.calls.length, d.box('en', 'alt').value, d.part.aiBusy], [1, 'en alt', true]);

        return { ...d, run };
    };

    const stays = await start();
    question('stay');
    await wait();
    assert.equal(stays.calls.length, 2);
    go(gives('ja'));
    await stays.run;
    assert.deepEqual(toasts, [{ text: 'did 2 for 10' }]);

    const leaves = await start();
    question('leave');
    await leaves.run;
    assert.deepEqual([leaves.calls.length, toasts.length, leaves.part.aiBusy, leaves.part.aiHeld('ja')], [1, 0, false, false]);
    // the form is still there (the way out failed): a new run works
    const again = leaves.part.aiRun();
    await wait();
    go(gives('ja'));
    await again;
    assert.equal(leaves.box('ja', 'alt').value, 'ja alt');

    const gone = await start();
    gone.part.destroy();
    await gone.run;
    assert.deepEqual([gone.calls.length, toasts.length], [1, 0]);
});

test('a run in which every language was filled by others is not said as done', async () => {
    const { part } = drawer(source, (code) => ({ ok: false, tone: 'warn', message: code + ' has words', texts: {} }));
    await part.aiRun();
    assert.deepEqual(toasts, [{ text: 'en has words ja has words', icon: 'error', stay: true, close: 'close' }]);
});

test('closing the drawer stops the run: nothing more is asked or said', async () => {
    let go;
    const { part, calls, box } = drawer(source, () => new Promise((r) => { go = r; }));
    const run = part.aiRun();
    await new Promise((r) => setTimeout(r, 0));
    part.destroy();
    go(gives('en'));
    await run;
    assert.deepEqual([calls.length, box('en', 'alt').value, toasts.length], [1, '', 0]);
});

test('the drawer works without «Dịch»', () => {
    const { part } = drawer({ ...source, en: { alt: 'x' } }, gives);
    const plain = Object.assign(mediaDrawer({ source: 'vi', names, few: true, near: 100, w: words, ai: null }), { $root: part.$root, $wire: part.$wire, $nextTick: (f) => f(), $refs: {} });
    plain.init();
    assert.deepEqual([plain.dot('en'), plain.dot('ja'), plain.aiHeld('en')], ['full', 'empty', false]);
});

test('the locked button says why with the lock mark, until the message is closed', () => {
    const { part } = drawer(source, gives, { locked: true, lockMark: '<i>lock</i>' });
    part.aiLocked();
    assert.deepEqual(toasts, [{ text: 'locked', icon: '<i>lock</i>', stay: true, close: 'close' }]);
});
