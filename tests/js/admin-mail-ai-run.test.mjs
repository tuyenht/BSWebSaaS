// «Dịch N mẫu còn thiếu» of «Mẫu thư» (email-templates.blade.php, the root's x-data): one part after another, and
// what the member is told at the end. The REAL x-data literal is read from the Blade view and run against a fake
// $wire. `node --test tests/js/admin-mail-ai-run.test.mjs`.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const view = readFileSync(new URL('../../app/Modules/Admin/resources/views/livewire/email-templates.blade.php', import.meta.url), 'utf8');
const start = view.indexOf('x-data="{\n    aiBusy');
const end = view.indexOf('\n}">', start);
assert.ok(start > 0 && end > start, 'the run\'s x-data literal is in the view');
const texts = { failed: 'FAILED', lost: 'LOST', done: 'DONE :count :words :left', unsaved: 'UNSAVED' };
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

async function run({ plan = async () => ({ ok: true, message: '', jobs, words: 9 }), part }) {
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
    const root = { querySelector: () => null };
    const c = new Function('$wire', '$root', '$dispatch', '$nextTick', 'document', 'window', `return ${literal}`)(
        wire, root, (name, detail) => toasts.push(detail), (then) => then(), { activeElement: null, body: {} }, {},
    );
    await c.aiRun(null, null);
    assert.equal(c.aiBusy, false);
    assert.equal(toasts.length, 1);

    return { calls, shown, toast: toasts[0] };
}

test('a run whose parts are all written says how many templates and words', async () => {
    const { calls, toast } = await run({ part: async () => ({ ok: true, message: '', words: 600, left: 2000 }) });
    assert.deepEqual(calls, ['contact/en', 'contact/ja', 'team_invite/en']);
    assert.equal(toast.text, 'DONE 2 1.800 2.000');
    assert.equal(toast.icon, undefined, 'a clean run is no error');
    assert.equal(toast.stay, true, 'it says the mails use the translation at once, so it stays until closed');
    assert.equal(toast.close, 'Close');
});

test('a part whose answer never came ends the run without saying that nothing was charged', async () => {
    const { calls, shown, toast } = await run({
        part: async (key, lang) => {
            if (lang === 'ja') throw new Error('the connection dropped');
            return { ok: true, message: '', words: 5, left: 90 };
        },
    });
    assert.deepEqual(calls, ['contact/en', 'contact/ja'], 'nothing more is sent');
    assert.equal(shown.length, 1, 'what was written is drawn again');
    assert.equal(toast.text, 'DONE 1 5 90 LOST');
    assert.equal(toast.stay, true);
});

test('a plan whose answer never came charged nothing, and says so', async () => {
    const { calls, toast } = await run({ plan: async () => { throw new Error('the connection dropped'); }, part: async () => null });
    assert.deepEqual(calls, []);
    assert.equal(toast.text, 'FAILED');
});

test('a part that was refused is named and the next one still runs, until one says to stop', async () => {
    const { calls, toast } = await run({
        part: async (key, lang) => (lang === 'ja' ? { ok: false, stop: false, message: 'REFUSED', words: 0, left: null }
            : key === 'team_invite' ? { ok: false, stop: true, message: 'STOP', words: 0, left: null } : { ok: true, message: '', words: 5, left: 90 }),
    });
    assert.deepEqual(calls, ['contact/en', 'contact/ja', 'team_invite/en']);
    assert.equal(toast.text, 'DONE 1 5 90 REFUSED STOP');
});
