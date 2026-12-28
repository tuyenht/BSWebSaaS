// «Dịch N mẫu còn thiếu» of «Mẫu thư» (email-templates.blade.php, the root's x-data): one part after another, and
// what the member is told at the end: a message for a clean or stopped run, the panel for what was not saved. The REAL x-data literal is read from the Blade view and run against a fake
// $wire. `node --test tests/js/admin-mail-ai-run.test.mjs`.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const view = readFileSync(new URL('../../app/Modules/Admin/resources/views/livewire/email-templates.blade.php', import.meta.url), 'utf8');
const start = view.indexOf('x-data="{\n    aiBusy');
const end = view.indexOf('\n}"', start);
assert.ok(start > 0 && end > start, 'the run\'s x-data literal is in the view');
const texts = {
    failed: 'FAILED', lost: 'LOST', done: 'DONE :count :words :left', unsaved: 'UNSAVED', busy: 'BUSY', run: 'RUN :done/:total',
    stopped: 'STOPPED :done :words', stoppedNone: 'STOPPED NONE', stoppedHalf: 'HALF :name (:langs/:rest) :words', stoppedMore: 'MORE :done :name (:langs/:rest) :words',
    spent: 'SPENT :words', again: 'AGAIN', read: 'READ', stopping: 'STOPPING :done/:total', stoppingSaid: 'WAIT', edRun: 'ED :done/:total', edStopping: 'EDSTOPPING :done/:total', edDone: 'EDDONE :count :words :left',
    resDone: 'SAVED :count :words', resHalf: 'ONLY :name (:langs) :words', resPart: 'HAS :name (:langs)', resMissing: 'MISSING :count', resLost: 'CUT :count', spentLost: 'RECEIVED :words', one: 'TO :lang',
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

function build({ plan = planOf(jobs), part, document = { activeElement: null, body: {} }, root = { querySelector: () => null }, window = {}, editing = null, show = async () => {} }) {
    const calls = [];
    const toasts = [];
    const shown = [];
    const wire = {
        lang: 'vi',
        editing,
        version: 1,
        aiPlan: plan,
        aiPart: (key, lang) => { calls.push(`${key}/${lang}`); return part(key, lang); },
        aiShow: async (lang) => { shown.push(lang); await show(wire); wire.version++; if (lang) wire.lang = lang; },
        $refresh: async () => {},
    };
    const c = new Function('$wire', '$root', '$dispatch', '$nextTick', 'document', 'window', `return ${literal}`)(
        wire, root, (name, detail) => toasts.push(detail), (then) => then(), document, window,
    );

    return { c, calls, shown, toasts, wire };
}

/** The panel or the note as it is read: its sentence and the lines under it. */
const read = (c, out) => out && { kind: out.kind, title: out.title, lines: c.aiLines(out) };

/** A whole run: what it said, in the message or in the panel, never both. */
async function run(options) {
    const { c, calls, shown, toasts } = build(options);
    options.watch?.(c);
    await c.aiRun(null, null);
    assert.equal(c.aiBusy, false);
    assert.equal(toasts.length + (c.aiRes ? 1 : 0), 1, 'the outcome is told once');

    return { c, calls, shown, toast: toasts[0], panel: read(c, c.aiRes) };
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
    assert.deepEqual(panel, { kind: 'err', title: 'HAS Contact (English) RECEIVED 5', lines: ['LOST'] }, 'a template that misses a part is named, not counted as done, and the words are those of the answers that came');
});

test('a connection lost counts the templates that are done, and names the one it left in part', async () => {
    const { panel } = await run({
        plan: planOf([jobs[2], jobs[0], jobs[1]]),
        part: async (key, lang) => { if (lang === 'ja') throw new Error('the connection dropped'); return saved(); },
    });
    assert.deepEqual(panel, { kind: 'err', title: 'CUT 1 HAS Contact (English) RECEIVED 10', lines: ['LOST'] });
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
    assert.deepEqual(panel, { kind: 'warn', title: 'ONLY Contact (English) 5 MISSING 1', lines: ['REFUSED', 'Invitation: STOP'] });
});

test('a template with one language kept and another refused is never counted as done nor as without a translation', async () => {
    const refuseJa = async (key, lang) => (lang === 'ja' ? refused('REFUSED') : saved());
    const whole = await run({ part: refuseJa });
    assert.deepEqual(whole.panel, { kind: 'warn', title: 'SAVED 1 5 ONLY Contact (English) 5', lines: ['REFUSED'] });

    const two = await run({ plan: planOf([...jobs, { key: 'team_invite', lang: 'ja' }]), part: refuseJa });
    assert.deepEqual(two.panel, { kind: 'warn', title: 'ONLY Contact (English) 5 ONLY Invitation (English) 5', lines: ['REFUSED', 'REFUSED'] });

    const stopped = await stopAt(2, refuseJa);
    assert.deepEqual(stopped.calls, ['contact/en', 'contact/ja']);
    assert.deepEqual(stopped.panel, { kind: 'warn', title: 'HALF Contact (English/Japanese) 5', lines: ['REFUSED', 'AGAIN', 'READ'] });
});

test('a template somebody else wrote meanwhile is told by its line, not counted as without a translation', async () => {
    const changed = { ...refused('CHANGED'), changed: true };
    const only = await run({ plan: planOf([jobs[2]]), part: async () => changed });
    assert.deepEqual(only.panel, { kind: 'warn', title: '', lines: ['CHANGED'] });
    const other = await run({ part: async (key) => (key === 'contact' ? changed : refused('REFUSED')) });
    assert.deepEqual(other.panel, { kind: 'warn', title: 'MISSING 1', lines: ['CHANGED', 'CHANGED', 'REFUSED'] });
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
        part: async (key, lang) => { if (++n === at) c.aiStopPress(); return part(key, lang); },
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

test('a stop in the middle of a template says in the panel what it has and lacks, and what to do', async () => {
    const half = await stopAt(1);
    assert.deepEqual(half.calls, ['contact/en']);
    assert.deepEqual(half.panel, { kind: 'warn', title: 'HALF Contact (English/Japanese) 600', lines: ['AGAIN', 'READ'] });

    const more = await stopAt(2, undefined, [{ key: 'team_invite', lang: 'en' }, ...jobs.slice(0, 2)]);
    assert.deepEqual(more.panel, { kind: 'warn', title: 'MORE 1 Contact (English/Japanese) 1.200', lines: ['AGAIN', 'READ'] });
});

test('with several templates in part after a stop, the total is told once, after all of them', async () => {
    const list = [jobs[0], jobs[1], { key: 'team_invite', lang: 'en' }, { key: 'team_invite', lang: 'ja' }];
    const { panel } = await stopAt(3, async (key, lang) => (lang === 'ja' ? refused('REFUSED') : saved()), list);
    assert.deepEqual(panel, { kind: 'warn', title: 'HAS Invitation (English) HALF Contact (English/Japanese) 10', lines: ['REFUSED', 'AGAIN', 'READ'] });
});

test('a template somebody else wrote meanwhile is never said to lack a language, stopped or not', async () => {
    const changed = { ...refused('CHANGED'), changed: true };
    const list = [...jobs.slice(0, 2), jobs[2]];
    const { panel } = await stopAt(2, async (key, lang) => (lang === 'ja' ? changed : saved()), list);
    assert.deepEqual(panel, { kind: 'warn', title: 'HAS Contact (English) SPENT 5', lines: ['CHANGED'] });
});

test('a stop before anything was saved says that nothing was charged', async () => {
    let answer;
    const asking = build({ plan: () => new Promise((then) => { answer = then; }), part: async () => saved() });
    const going = asking.c.aiRun(null, null);
    assert.equal(asking.c.aiRunText(), 'BUSY');
    asking.c.aiStopPress();
    assert.equal(asking.toasts[0].text, 'STOPPED NONE', 'said at the press: nothing was sent');
    assert.equal(asking.c.aiBusy, false);
    answer({ ok: true, message: '', jobs, words: 9, names, langs });
    await going;
    assert.deepEqual(asking.calls, [], 'the plan that comes back sends no part');
    assert.equal(asking.toasts.length, 1);

    const { panel } = await stopAt(1, async () => refused('REFUSED'));
    assert.deepEqual(panel, { kind: 'warn', title: 'STOPPED NONE MISSING 1', lines: ['REFUSED'] });
});

test('while the part in flight is awaited it says it is stopping, and a second press says to wait', async () => {
    const seen = [];
    let c;
    let toasts;
    const it = build({ part: async () => { c.aiStopPress(); seen.push(c.aiStop, c.aiRunText(), toasts.length); c.aiStopPress(); seen.push(toasts.at(-1).text); return saved(); } });
    ({ c, toasts } = it);
    await c.aiRun(null, null);
    assert.deepEqual(seen, [true, 'STOPPING 0/2', 0, 'WAIT']);
    assert.deepEqual(it.calls, ['contact/en']);
});

const one = jobs.slice(0, 2);

test('in the editor of the running template the note counts its languages, then says it was translated', async () => {
    const seen = [];
    let c;
    const it = build({ plan: planOf(one), editing: 'contact', part: async () => { seen.push(c.aiRunText(), c.aiSaid()); return saved(600, 2000); } });
    ({ c } = it);
    await c.aiRun('contact', null);
    assert.deepEqual(seen, ['ED 0/2', 'ED 0/2', 'ED 1/2', 'ED 1/2']);
    assert.deepEqual(read(c, c.aiNow()), { kind: 'ok', title: 'EDDONE 2 1.200 2.000', lines: [] });
    assert.equal(c.aiRes, null, 'the list\'s panel does not open');
    assert.deepEqual(it.toasts, []);
    assert.equal(c.aiSaid(), 'EDDONE 2 1.200 2.000');
});

test('in the editor a failed part and a stop are told in the note, not the panel', async () => {
    const failed = build({ plan: planOf(one), editing: 'contact', part: async (key, lang) => (lang === 'ja' ? refused('REFUSED') : saved()) });
    await failed.c.aiRun('contact', null);
    assert.deepEqual(read(failed.c, failed.c.aiNow()), { kind: 'warn', title: 'ONLY Contact (English) 5', lines: ['REFUSED'] });
    assert.equal(failed.c.aiRes, null);

    let c;
    const stopped = build({ plan: planOf(one), editing: 'contact', part: async () => { c.aiStopPress(); assert.equal(c.aiRunText(), 'EDSTOPPING 0/2'); return saved(); } });
    ({ c } = stopped);
    await c.aiRun('contact', null);
    assert.deepEqual(read(c, c.aiNow()), { kind: 'warn', title: 'HALF Contact (English/Japanese) 5', lines: ['AGAIN', 'READ'] });
    assert.deepEqual(stopped.shown, [null], 'the source stays open: the button there translates what is left');
    assert.equal(c.aiRes, null);
});

/** The editor of `contact`, its run stopped after the English part; `more`: options of the build. */
async function stoppedEditor(more = {}) {
    let c;
    const it = build({ plan: planOf(one), editing: 'contact', part: async () => { c.aiStopPress(); more.during?.(it.wire); return saved(); }, ...more });
    ({ c } = it);
    await c.aiRun('contact', null);
    return it;
}

test('«press Dịch again» is said only where the button on screen translates what is left', async () => {
    // another language opened while the part was on its way: the button there translates that one only
    const tab = await stoppedEditor({ during: (wire) => { wire.lang = 'en'; } });
    assert.deepEqual(tab.c.aiLines(tab.c.aiNow()), ['Contact: TO Japanese', 'READ']);

    // the editor left for another mail, then for the list: neither button is known to translate that template
    const away = await stoppedEditor({ during: (wire) => { wire.editing = 'team_invite'; } });
    assert.equal(away.c.aiNow(), null);
    assert.deepEqual(read(away.c, away.c.aiRes), { kind: 'warn', title: 'HALF Contact (English/Japanese) 5', lines: ['Contact: TO Japanese', 'READ'] });
    away.wire.editing = null;
    assert.deepEqual(away.c.aiLines(away.c.aiRes), ['Contact: TO Japanese', 'READ']);

    // a run of the list: its button translates the rest, the one of a mail opened under the panel does not
    let c;
    const list = build({ part: async () => { c.aiStopPress(); return saved(); } });
    ({ c } = list);
    await c.aiRun(null, null);
    assert.deepEqual(c.aiLines(c.aiRes), ['AGAIN', 'READ']);
    list.wire.editing = 'team_invite';
    assert.deepEqual(c.aiLines(c.aiRes), ['Contact: TO Japanese', 'READ']);
    list.wire.editing = null;
    assert.deepEqual(c.aiLines(c.aiRes), ['AGAIN', 'READ']);
});

test('the note goes when the template is saved, put back, opened again or shown in another language', async () => {
    const it = await stoppedEditor();
    assert.ok(it.c.aiTelling());
    assert.match(it.c.aiSaid(), /^HALF/);
    it.wire.version++;   // each of those takes the server's text again
    assert.equal(it.c.aiNow(), null);
    assert.equal(it.c.aiTelling(), false, 'the note of the open language is drawn again');
    assert.equal(it.c.aiSaid(), '');
    assert.equal(it.c.aiNoteKind(), undefined);
    assert.match(view, /x-show="! aiTelling\(\)" data-mt-lang-note/);
    assert.match(view, /x-show="aiTelling\(\)" x-cloak data-mt-ai-note/);
});

test('the panel stops saying that a language is missing once it was saved, and keeps the reasons of the others', async () => {
    const refusal = (key, lang) => (key === 'team_invite' ? refused('REFUSED') : saved());
    const list = [{ key: 'team_invite', lang: 'en' }, ...one];
    const saves = async (detail, part = async () => saved(), jobList = one, at = 1) => {
        const { c } = await stopAt(at, part, jobList);
        c.aiStored(detail);
        return read(c, c.aiRes);
    };
    assert.equal(await saves({ key: 'contact', lang: 'ja' }), null);
    assert.equal(await saves({ key: 'contact', lang: null }), null, 'put back: its translations are gone');
    assert.equal(await saves({ key: '*', lang: null }), null);
    assert.deepEqual(await saves({ key: 'contact', lang: 'ja' }, refusal, list, 2), { kind: 'warn', title: '', lines: ['REFUSED'] });
    for (const detail of [{ key: 'contact', lang: 'en' }, { key: 'team_invite', lang: 'ja' }]) {
        assert.equal((await saves(detail)).title, 'HALF Contact (English/Japanese) 5', 'still true');
    }
    const { c } = await run({ part: async () => refused('REFUSED') });
    c.aiStored({ key: 'contact', lang: 'en' });
    assert.ok(c.aiRes, 'the panel of refused parts tells what the run did');
    c.aiRes = null;
    c.aiStored({ key: '*', lang: null });
    assert.match(view, /x-on:email-tpl-stored\.window="aiStored\(\$event\.detail\)"/);
});

test('a version saved by hand while the run goes on is not called missing at its end', async () => {
    let c;
    let toasts;
    const during = (detail) => async () => { c.aiStored(detail); c.aiStopPress(); return saved(); };
    const stopped = async (detail) => {
        ({ c, toasts } = build({ plan: planOf(one), part: during(detail) }));
        await c.aiRun(null, null);

        return c.aiRes ? c.aiRes.title : toasts.at(-1).text;
    };
    assert.equal(await stopped({ key: 'contact', lang: 'ja' }), 'HAS Contact (English) SPENT 5');
    assert.equal(await stopped({ key: 'contact', lang: null }), 'HAS Contact (English) SPENT 5');
    assert.equal(await stopped({ key: 'team_invite', lang: 'ja' }), 'HALF Contact (English/Japanese) 5');

    // a refused template that was typed by hand meanwhile has its translation; the next run starts clean
    ({ c, toasts } = build({ plan: planOf([{ key: 'team_invite', lang: 'en' }]), part: async () => { c.aiStored({ key: 'team_invite', lang: 'en' }); return refused('REFUSED'); } }));
    await c.aiRun(null, null);
    assert.deepEqual([c.aiRes.title, c.aiRes.lines], ['', ['REFUSED']]);
    const next = c.aiRun(null, null);
    assert.deepEqual(c.aiMade, []);
    await next;

    // one language typed by hand is a translation, though the other was refused
    ({ c } = build({ plan: planOf(one), part: async (key, lang) => { if (lang === 'en') c.aiStored({ key, lang: 'ja' }); return refused('REFUSED'); } }));
    await c.aiRun(null, null);
    assert.equal(c.aiRes.title, '');

    // saved while the page is drawn at the end: nothing is left to lead to
    ({ c, toasts } = build({ plan: planOf(one), part: async () => { c.aiStopPress(); return saved(); }, show: async () => c.aiStored({ key: 'contact', lang: 'ja' }) }));
    await c.aiRun(null, null);
    assert.equal(c.aiRes, null);
    assert.equal(toasts.at(-1).text, 'HAS Contact (English) SPENT 5');
});

test('«Dừng» once every part is answered changes nothing, and a run is over before another may start', async () => {
    let c;
    let toasts;
    const said = [];
    const press = async () => { c.aiStopPress(); said.push(c.aiBusy, c.aiStop, toasts.length); await c.aiRun(null, null); };
    const last = build({ part: async () => saved(), show: press });
    ({ c, toasts } = last);
    await c.aiRun(null, null);
    assert.deepEqual(said.splice(0), [true, false, 0]);
    assert.equal(last.calls.length, 3, 'no second run');
    assert.deepEqual(toasts.map((toast) => toast.text), ['DONE 2 15 90']);

    const no = build({ plan: async () => ({ ok: false, message: 'NO WORDS', jobs: [] }), part: async () => saved(), show: press });
    ({ c, toasts } = no);
    await c.aiRun(null, null);
    assert.deepEqual(said, [true, false, 0]);
    assert.deepEqual(toasts.map((toast) => toast.text), ['NO WORDS'], 'told once');
    assert.equal(c.aiBusy, false);
});

test('the end of an older run leaves the state, «Dừng» and the outcome of a newer one alone', async () => {
    let c;
    const seen = {};
    const it = build({ part: async () => refused('REFUSED'), show: async () => {
        // a newer run took over while the older one drew what it wrote
        if (! seen.taken) { seen.taken = true; c.aiSeq++; c.aiBusy = true; c.aiRes = null; }
    } });
    ({ c } = it);
    await c.aiRun(null, null);
    assert.equal(c.aiBusy, true);
    assert.equal(c.aiRes, null);
    assert.deepEqual(it.toasts, []);
});

test('a stop credits the finished templates with their own words, and one kept in part with its own', async () => {
    const changed = { ...refused('CHANGED'), changed: true };
    const list = [{ key: 'team_invite', lang: 'en' }, ...one, { key: 'welcome', lang: 'en' }];
    const { panel } = await stopAt(3, async (key, lang) => (lang === 'ja' ? changed : saved(key === 'contact' ? 7 : 5)), list);
    assert.deepEqual(panel, { kind: 'warn', title: 'STOPPED 1 5 ONLY Contact (English) 7', lines: ['CHANGED'] });
});

test('the reminder to read the mails is said once, in every language', async () => {
    for (const code of ['vi', 'en', 'ja', 'zh']) {
        const words = JSON.parse(readFileSync(new URL(`../../lang/${code}.json`, import.meta.url), 'utf8'));
        const { c } = build({ part: async () => saved() });
        c.aiTexts = { ...c.aiTexts, read: words['admin.mt_ai_read'], resDone: words['admin.mt_ai_res_done'], resHalf: words['admin.mt_ai_res_half'], stopped: words['admin.mt_ai_stopped'] };
        for (const how of ['ended', 'stopped']) {
            const said = c.aiTold(how, { team_invite: ['en'], contact: ['en'] }, new Set(['contact']), { team_invite: 5, contact: 7 }, { names, langs, jobs }, new Set(['contact']));
            assert.equal(said.split(words['admin.mt_ai_read']).length, 2, `${code}: ${said}`);
            assert.ok(said.endsWith(words['admin.mt_ai_read']), said);
        }
    }
});

test('a run whose editor was left is told as on the list', async () => {
    let c;
    let wire;
    const it = build({ plan: planOf(one), editing: 'contact', part: async () => { wire.editing = null; assert.equal(c.aiHere(), false); assert.equal(c.aiRunText(), c.aiDone ? 'RUN 1/1' : 'RUN 0/1'); return saved(); } });
    ({ c, wire } = it);
    await c.aiRun('contact', null);
    assert.equal(c.aiNote, null);
    assert.equal(it.toasts[0].text, 'DONE 1 10 90');
});

test('a stop pressed during the last part is a finished run', async () => {
    const { toast } = await stopAt(3);
    assert.equal(toast.text, 'DONE 2 1.800 2.000');
});

test('an unsaved edit in the open template starts nothing and says so as an error', async () => {
    const editor = {};
    const root = { querySelector: (selector) => (selector === '[data-mt-editor]' ? editor : null) };
    let asked = 0;
    const { c, calls, toasts } = build({
        plan: async () => { asked++; return { ok: false, message: 'ASKED', jobs: [] }; },
        part: async () => saved(), root, window: { Alpine: { $data: (el) => ({ dirty: el === editor }) } },
    });
    await c.aiRun('contact', 'en');
    assert.equal(asked, 0);
    assert.deepEqual(calls, []);
    assert.equal(c.aiBusy, false);
    assert.deepEqual(toasts, [{ text: 'UNSAVED', icon: 'error', stay: true, close: 'Close' }]);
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
    // the run began on the list and ends while a template without the button is open
    const bare = { querySelector: (selector) => (['[data-mt-editor]', '[data-mt-ai]'].includes(selector) ? null : { focus: () => focused.push(selector) }) };
    const left = build({ part: async () => saved(), root: bare, document: { activeElement: { closest: (selector) => (selector.includes('[data-mt-ai-run]') ? {} : null) }, body: {} } });
    await left.c.aiRun(null, null);
    await drawn();
    assert.deepEqual(focused.splice(0), ['[data-mt-ai-stop]', '[data-mt-back]']);
    const other = build({ part: async () => saved(), root, document: { activeElement: { closest: () => null }, body: {} } });
    await other.c.aiRun(null, null);
    await drawn();
    assert.deepEqual(focused, []);
});

test('in the editor the keyboard goes to the «Dừng» in the button\'s place', async () => {
    const focused = [];
    const root = { querySelector: (selector) => (selector === '[data-mt-editor]' ? null : { focus: () => focused.push(selector) }) };
    const own = build({ plan: planOf(one), editing: 'contact', part: async () => saved(), root, document: { activeElement: { closest: () => ({}) }, body: {} } });
    await own.c.aiRun('contact', null);
    await new Promise((then) => setTimeout(then));
    assert.deepEqual(focused, ['[data-mt-ai-ed-stop]', '[data-mt-ai]']);
});
