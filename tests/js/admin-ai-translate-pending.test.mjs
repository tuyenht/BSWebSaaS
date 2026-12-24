// The editors' «Dịch sang N ngôn ngữ» run (partials/ai-lang-bar.blade.php's x-data) and which languages it marks
// «Đang dịch…» on the language bar (board 07, KM.busy): `aiPending` holds the languages whose part is queued or
// running, and drops each when its part is done, failed or cancelled. The REAL x-data literal is read from the
// Blade view and run against a fake $wire. `node --test tests/js/admin-ai-translate-pending.test.mjs`.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const view = readFileSync(new URL('../../app/Modules/Admin/resources/views/partials/ai-lang-bar.blade.php', import.meta.url), 'utf8');
const start = view.indexOf('x-data="{\n         aiBusy');
const end = view.indexOf('}" @endif>', start);
assert.ok(start > 0 && end > start, 'the run\'s x-data literal is in the editor view');
const literal = view.slice(start + 'x-data="'.length, end + 1).replace(/\{\{\s*Js::from\([\s\S]*?\)\s*\}\},\n/, '{{BAR}},\n')
    .replace(/\{\{\s*\\Illuminate\\Support\\Js::from\(__\('admin\.close'\)\)\s*\}\}/, '"Close"');
const make = (many) => {
    const bar = JSON.stringify({ targets: ['en', 'ja'], names: { en: 'Tiếng Anh', ja: 'Tiếng Nhật' }, label: 'Dịch', many, job: { startOne: 'START :lang', startMany: 'START :count', failed: 'FAILED', unitOne: 'u', unitMany: 'u', cancelNone: 'CANCEL NONE', cancelSome: 'CANCEL :done :words', doneMany: 'DONE :count :words :left' } });
    return (wire, said) => new Function('$wire', '$dispatch', `return ${literal.replace('{{BAR}}', bar)}`)(wire, (name, detail) => said.push([name, detail]));
};

/** Every message a run sent, as the page got it: each test names all of them, so one it does not expect fails it. */
const plain = (text) => ['bs-toast', { text }];
const error = (text) => ['bs-toast', { text, icon: 'error', stay: true, close: 'Close' }];

const deferred = () => { let resolve; const promise = new Promise((r) => (resolve = r)); return { promise, resolve }; };
const tick = () => new Promise((r) => setTimeout(r, 0));

function run({ many = true, parts = 2, plan = null, partOf }) {
    const calls = [];
    const wire = {
        aiTranslatePlan: async () => plan ?? { ok: true, words: 10, codes: ['en', 'ja'], parts },
        aiTranslatePart: (code) => { calls.push(code); return partOf(code); },
        aiTranslate: (code) => { calls.push(code); return partOf(code); },
        aiTranslateShow: async () => {},
    };
    const said = [];
    const c = make(many)(wire, said);

    return { c, calls, said };
}

test('starts empty: no language is busy before a run', () => {
    const { c, said } = run({ partOf: async () => ({ ok: true, words: 1, left: 1 }) });
    assert.deepEqual(c.aiPending, []);
    assert.deepEqual(said, []);
});

test('every language of the run is busy while its part is queued or running, and drops when its part is done', async () => {
    const gate = { en: deferred(), ja: deferred() };
    const { c, said } = run({ parts: 1, partOf: (code) => gate[code].promise });
    const done = c.aiStart();
    await tick();
    assert.deepEqual(c.aiPending, ['en', 'ja'], 'queued and running parts are both busy');
    gate.en.resolve({ ok: true, words: 5, left: 90 });
    await tick(); await tick();
    assert.deepEqual(c.aiPending, ['ja'], 'en is done: only ja is still busy');
    gate.ja.resolve({ ok: true, words: 5, left: 85 });
    await done;
    assert.deepEqual(c.aiPending, []);
    assert.equal(c.aiBusy, false);
    assert.deepEqual(said, [plain('START 2'), plain('DONE 2 10 85')]);
});

test('a failed part drops itself and the parts that were never sent, but not one still running', async () => {
    const gate = { en: deferred(), ja: deferred() };
    const { c, calls, said } = run({ parts: 2, partOf: (code) => gate[code].promise });
    const done = c.aiStart();
    await tick();
    gate.en.resolve({ ok: false, message: 'busy' });
    await tick(); await tick();
    assert.deepEqual(c.aiPending, ['ja'], 'ja is still running, en failed');
    gate.ja.resolve({ ok: true, words: 5, left: 1 });
    await done;
    assert.deepEqual(c.aiPending, []);
    assert.deepEqual(calls, ['en', 'ja']);
    assert.deepEqual(said, [plain('START 2'), error('busy')], 'the fault is told once, and no success after it');

    const one = run({ parts: 1, partOf: async () => ({ ok: false, message: 'down' }) });
    await one.c.aiStart();
    assert.deepEqual(one.calls, ['en'], 'ja was never sent');
    assert.deepEqual(one.c.aiPending, [], 'and it is not left busy');
    assert.deepEqual(one.said, [plain('START 2'), error('down')]);
});

test('a cancelled run: the part in flight finishes, the ones never sent stop being busy', async () => {
    const gate = { en: deferred() };
    const { c, calls, said } = run({ parts: 1, partOf: (code) => gate[code].promise });
    const done = c.aiStart();
    await tick();
    c.aiStop = true;
    gate.en.resolve({ ok: true, words: 5, left: 9 });
    await tick(); await tick();
    assert.deepEqual(c.aiPending, [], 'ja will never be sent');
    await done;
    assert.deepEqual(calls, ['en']);
    assert.deepEqual(c.aiPending, []);
    assert.deepEqual(said, [plain('START 2'), plain('CANCEL 1 5')]);
});

test('a run of one language marks that language busy until it is done, and a refused plan marks none', async () => {
    const gate = deferred();
    const { c, said } = run({ many: false, plan: { ok: true, words: 3, codes: ['en'], parts: 1 }, partOf: () => gate.promise });
    const done = c.aiStart();
    await tick();
    assert.deepEqual(c.aiPending, ['en']);
    gate.resolve({ ok: true });
    await done;
    assert.deepEqual(c.aiPending, []);
    assert.deepEqual(said, [plain('START Tiếng Anh')]);

    const refused = run({ plan: { ok: false, message: 'no words left' }, partOf: async () => ({ ok: true }) });
    await refused.c.aiStart();
    assert.deepEqual(refused.c.aiPending, []);
    assert.deepEqual(refused.said, [error('no words left')]);
});
