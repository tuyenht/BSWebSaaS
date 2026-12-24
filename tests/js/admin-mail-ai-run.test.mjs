// «Dịch N mẫu còn thiếu» of «Mẫu thư» (email-templates.blade.php, the root's x-data): one part after another, and
// what the member is told at the end: a message for a clean or stopped run, the panel for what was not saved. The REAL x-data literal is read from the Blade view and run against a fake
// $wire. `node --test tests/js/admin-mail-ai-run.test.mjs`.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const view = readFileSync(new URL('../../app/Modules/Admin/resources/views/livewire/email-templates.blade.php', import.meta.url), 'utf8');
const start = view.indexOf('x-data="{\n    aiBusy');
const end = view.indexOf('\n}">', start);
assert.ok(start > 0 && end > start, 'the run\'s x-data literal is in the view');
const texts = {
    failed: 'FAILED', lost: 'LOST', done: 'DONE :count :words :left', unsaved: 'UNSAVED', busy: 'BUSY', run: 'RUN :done/:total',
    stopped: 'STOPPED :done :words', stoppedNone: 'STOPPED NONE', stoppedHalf: 'HALF :name (:langs) :words', stoppedMore: 'MORE :done :name (:langs) :words',
    resDone: 'SAVED :count :words', resMissing: 'MISSING :count', resLost: 'CUT :count',
};
const raw = view.slice(start + 'x-data="'.length, end + 2);
const literal = raw.replace(/\{\{\s*\\Illuminate\\Support\\Js::from\([\s\S]*?\)\s*\}\}/, JSON.stringify(texts))
    .replace(/\{\{\s*\\Illuminate\\Support\\Js::from\(__\('admin\.close'\)\)\s*\}\}/, '"Close"')
    .replace(/\{\{--[\s\S]*?--\}\}/g, '');
assert.notEqual(literal, raw, 'the texts are filled in');

test('the view gives a sentence of its own to an answer that never came', () => {
    assert.match(raw, /'failed' => __\('entries\.ai\.err_failed'\)/);
    assert.match(raw, /'lost' => __\('admin\.mt_ai_no_reply'\)/);
});

const jobs = [{ key: 'contact', lang: 'en' }, { key: 'contact', lang: 'ja' }, { key: 'team_invite', lang: 'en' }];
const names = { contact: 'Contact', team_invite: 'Invitation' };
const langs = { en: 'English', ja: 'Japanese' };
const planOf = (list) => async () => ({ ok: true, message: '', jobs: list, words: 9, names, langs });
const saved = (words = 5, left = 90) => ({ ok: true, stop: false, message: '', words, left });
const refused = (message, stop = false) => ({ ok: false, stop, message, words: 0, left: null });

function build({ plan = planOf(jobs), part, document = { activeElement: null, body: {} }, root = { querySelector: () => null } }) {
    const calls = [];
    const toasts = [];
    const shown = [];
    const wire = {
        lang: 'vi',
        editing: null,
        aiPlan: plan,
        aiPart: (key, lang) => { calls.push(`${key}/${lang}`); return part(key, lang); },
        aiShow: async (lang) => { shown.push(lang); },
        $refresh: async () => {},
    };
    const c = new Function('$wire', '$root', '$dispatch', '$nextTick', 'document', 'window', `return ${literal}`)(
        wire, root, (name, detail) => toasts.push(detail), (then) => then(), document, {},
    );

    return { c, calls, shown, toasts };
}

/** A whole run: what it said, in the message or in the panel, never both. */
async function run(options) {
    const { c, calls, shown, toasts } = build(options);
    options.watch?.(c);
    await c.aiRun(null, null);
    assert.equal(c.aiBusy, false);
    assert.equal(toasts.length + (c.aiRes ? 1 : 0), 1, 'the outcome is told once');

    return { c, calls, shown, toast: toasts[0], panel: c.aiRes };
}

test('a run whose parts are all written says how many templates and words', async () => {
    const { calls, toast } = await run({ part: async () => saved(600, 2000) });
    assert.deepEqual(calls, ['contact/en', 'contact/ja', 'team_invite/en']);
    assert.equal(toast.text, 'DONE 2 1.800 2.000');
    assert.equal(toast.icon, undefined, 'a clean run is no error');
    assert.equal(toast.stay, true, 'it says the mails use the translation at once, so it stays until closed');
    assert.equal(toast.close, 'Close');
});

test('a run counts templates, one in several languages once, when its last part is settled', async () => {
    const seen = [];
    let c;
    await run({
        watch: (it) => { c = it; assert.equal(c.aiRunText(), 'BUSY', 'no count before the plan is known'); },
        part: async (key, lang) => { seen.push(c.aiRunText()); return lang === 'ja' ? refused('REFUSED') : saved(); },
    });
    assert.deepEqual(seen, ['RUN 0/2', 'RUN 0/2', 'RUN 1/2']);
    assert.equal(c.aiDone, 2);
});

test('a part whose answer never came ends the run without saying that nothing was charged', async () => {
    const { calls, shown, panel } = await run({
        part: async (key, lang) => {
            if (lang === 'ja') throw new Error('the connection dropped');
            return saved();
        },
    });
    assert.deepEqual(calls, ['contact/en', 'contact/ja'], 'nothing more is sent');
    assert.equal(shown.length, 1, 'what was written is drawn again');
    assert.deepEqual(panel, { kind: 'err', title: 'CUT 1', lines: ['LOST'] });
});

test('a connection lost on the first part names no count, and keeps the earlier refusals', async () => {
    const first = await run({ part: async () => { throw new Error('the connection dropped'); } });
    assert.deepEqual(first.panel, { kind: 'err', title: '', lines: ['LOST'] });
    const later = await run({ part: async (key, lang) => { if (lang === 'ja') throw new Error('dropped'); return refused('REFUSED'); } });
    assert.deepEqual(later.panel, { kind: 'err', title: '', lines: ['REFUSED', 'LOST'] });
});

test('a plan whose answer never came charged nothing, and says so', async () => {
    const { calls, toast } = await run({ plan: async () => { throw new Error('the connection dropped'); }, part: async () => null });
    assert.deepEqual(calls, []);
    assert.equal(toast.text, 'FAILED');
    assert.equal(toast.icon, 'error');
});

test('a part that was refused is named and the next one still runs, until one says to stop', async () => {
    const { calls, panel } = await run({
        part: async (key, lang) => (lang === 'ja' ? refused('REFUSED') : key === 'team_invite' ? refused('STOP', true) : saved()),
    });
    assert.deepEqual(calls, ['contact/en', 'contact/ja', 'team_invite/en']);
    assert.deepEqual(panel, { kind: 'warn', title: 'SAVED 1 5 MISSING 2', lines: ['REFUSED', 'Invitation: STOP'] });
});

test('an answer that ends the run names every template left without a translation, the ones never sent too', async () => {
    const { calls, panel } = await run({ part: async () => refused('STOP', true) });
    assert.deepEqual(calls, ['contact/en']);
    assert.deepEqual(panel, { kind: 'warn', title: 'MISSING 2', lines: ['Contact, Invitation: STOP'] });
});

test('the panel stays until it is closed or another run starts', async () => {
    const { c } = await run({ part: async () => refused('REFUSED') });
    assert.ok(c.aiRes);
    c.aiClose();
    assert.equal(c.aiRes, null);
    await c.aiRun(null, null);
    assert.ok(c.aiRes);
    const again = c.aiRun(null, null);
    assert.equal(c.aiRes, null, 'a new run takes the old result away');
    await again;
});

/** Stops while part number `at` (from 1) is in flight; that part still answers. */
async function stopAt(at, part = async () => saved(600, 2000), list = jobs) {
    let c;
    let n = 0;
    return run({
        plan: planOf(list),
        watch: (it) => { c = it; },
        part: async (key, lang) => { if (++n === at) c.aiStop = true; return part(key, lang); },
    });
}

test('a stop lets the part in flight finish, sends no further one, and tells what was kept and charged', async () => {
    const list = [...jobs, { key: 'welcome', lang: 'en' }];
    const { calls, shown, toast } = await stopAt(3, undefined, list);
    assert.deepEqual(calls, ['contact/en', 'contact/ja', 'team_invite/en']);
    assert.equal(shown.length, 1, 'what was written is drawn again');
    assert.equal(toast.text, 'STOPPED 2 1.800', 'the words are the answers\' own');
    assert.equal(toast.icon, undefined);
    assert.equal(toast.stay, true);
});

test('a stop in the middle of a template says which of its languages was kept, never that it is done', async () => {
    const half = await stopAt(1);
    assert.deepEqual(half.calls, ['contact/en']);
    assert.equal(half.toast.text, 'HALF Contact (English) 600');

    const more = await stopAt(2, undefined, [{ key: 'team_invite', lang: 'en' }, ...jobs.slice(0, 2)]);
    assert.equal(more.toast.text, 'MORE 1 Contact (English) 1.200');
});

test('a stop before anything was saved says that nothing was charged', async () => {
    const asking = build({ part: async () => saved() });
    const going = asking.c.aiRun(null, null);
    asking.c.aiStop = true;
    await going;
    assert.deepEqual(asking.calls, [], 'stopped while the plan was asked: no part is sent');
    assert.equal(asking.toasts[0].text, 'STOPPED NONE');

    const { panel } = await stopAt(1, async () => refused('REFUSED'));
    assert.deepEqual(panel, { kind: 'warn', title: 'STOPPED NONE MISSING 1', lines: ['REFUSED'] });
});

test('a stop pressed during the last part is a finished run', async () => {
    const { toast } = await stopAt(3);
    assert.equal(toast.text, 'DONE 2 1.800 2.000');
});

test('a second press while a run goes on starts nothing', async () => {
    const { c, calls, toasts } = build({ part: async () => saved() });
    await Promise.all([c.aiRun(null, null), c.aiRun(null, null)]);
    assert.equal(calls.length, 3);
    assert.equal(toasts.length, 1);
});

test('the keyboard follows the button to «Dừng» and back, and is left alone elsewhere on the page', async () => {
    const focused = [];
    const drawn = () => new Promise((then) => setTimeout(then));
    const root = { querySelector: (selector) => (selector === '[data-mt-editor]' ? null : { focus: () => focused.push(selector) }) };
    const own = build({ part: async () => saved(), root, document: { activeElement: { closest: () => ({}) }, body: {} } });
    await own.c.aiRun(null, null);
    await drawn();
    assert.deepEqual(focused.splice(0), ['[data-mt-ai-stop]', '[data-mt-ai]']);
    const other = build({ part: async () => saved(), root, document: { activeElement: { closest: () => null }, body: {} } });
    await other.c.aiRun(null, null);
    await drawn();
    assert.deepEqual(focused, []);
});
