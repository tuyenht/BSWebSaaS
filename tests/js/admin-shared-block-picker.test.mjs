// The shared-block list (livewire/entries/partials/shared-block-picker.blade.php's x-data): what a refused
// insert says. The REAL x-data literal is read from the Blade view and run against a fake $wire.
// `node --test tests/js/admin-shared-block-picker.test.mjs`.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const view = readFileSync(new URL('../../app/Modules/Admin/resources/views/livewire/entries/partials/shared-block-picker.blade.php', import.meta.url), 'utf8');
const start = view.indexOf('x-data="{\n        rp: false');
const end = view.indexOf('}" x-init=', start);
assert.ok(start > 0 && end > start, 'the list\'s x-data literal is in the view');
const SAY = { loading: 'LOADING', error: 'ERROR', empty: 'EMPTY', cap: 'CAP', insErr: 'INS', none: 'NONE :q', hits: 'HITS :n', going: 'GOING' };
const literal = view.slice(start + 'x-data="'.length, end + 1)
    .replace(/say: @js\(\[[\s\S]*?\n\s*\]\),/, `say: ${JSON.stringify(SAY)},`)
    .replace(/order: @js\(\$refOrder\), labels: @js\(\$refLabels\), tints: @js\(\$refTints\),/, 'order: [], labels: {}, tints: {},');

function picker(answer) {
    const loads = [];
    const wire = {
        insertSharedBlock: async () => { throw answer; },
        sharedBlockChoices: async () => { loads.push(1); return { ok: true, rows: [{ ulid: 'U', name: 'A', key: 'a', region: 'inline' }], cap: false }; },
    };
    const c = new Function('$wire', `return ${literal}`)(wire);
    c.$nextTick = () => {};
    Object.assign(c, { rp: true, mode: 'list', rows: [{ ulid: 'U', name: 'A', key: 'a', region: 'inline' }] });

    return { c, loads };
}

test('a block refused because the website stopped being open leaves the reason to the frame’s box', async (t) => {
    globalThis.window = { bsClosedRefusal: '<h1>closed</h1>' };
    t.after(() => delete globalThis.window);
    const { c, loads } = picker({ status: 403, body: '<h1>closed</h1>' });
    c.notice = 'INS'; // said of an insert that failed before
    await c.insert({ ulid: 'U' });
    assert.equal(c.insErr, false);
    assert.equal(c.live, 'HITS 1');
    assert.equal(c.rp, true);
    assert.deepEqual([c.busy, c.pick, loads.length], [false, null, 0]);
});

test('any other refusal says the block could not be added, over a list read again', async (t) => {
    globalThis.window = { bsClosedRefusal: undefined };
    globalThis.document = { getElementById: () => null };
    t.after(() => { delete globalThis.window; delete globalThis.document; });
    for (const answer of [{ status: 403, body: '<h1>no right</h1>' }, { status: 403 }, new Error('offline'), undefined]) {
        const { c, loads } = picker(answer);
        await c.insert({ ulid: 'U' });
        assert.equal(c.insErr, true);
        assert.equal(c.live, 'INS HITS 1');
        assert.deepEqual([c.busy, c.pick, loads.length], [false, null, 1]);
    }
});
