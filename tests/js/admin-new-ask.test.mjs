// The page of a further website asks again by itself (partials/ask.blade.php's x-data): never twice at once, never
// while it is hidden, and no more than `most` times when that is given. The REAL x-data literal is read from the
// Blade view and run against a fake $wire. `node --test tests/js/admin-new-ask.test.mjs`.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { mock, test } from 'node:test';

const view = readFileSync(new URL('../../app/Modules/Admin/resources/views/livewire/websites/partials/ask.blade.php', import.meta.url), 'utf8');
const start = view.indexOf('x-data="{');
const end = view.indexOf('}" x-on:visibilitychange');
assert.ok(start > 0 && end > start, 'the x-data literal is in the view');

function asker(t, every, most) {
    const literal = view.slice(start + 'x-data="'.length, end + 1)
        .replaceAll('{{ $every }}', String(every)).replace("{{ $most ?? 'Infinity' }}", String(most ?? 'Infinity'));
    assert.ok(! literal.includes('{{'));
    mock.timers.enable({ apis: ['setInterval', 'Date'] });
    t.after(() => mock.timers.reset());
    const page = { hidden: false, asked: 0 };
    const it = new Function('document', 'window', `return ${literal}`)(page, { bsNetOff: () => page.lost === true });
    it.$wire = { look: () => { page.asked++; return page.answers ?? Promise.resolve(); } };
    it.init();

    return { page, wait: async (ms) => { for (let gone = 0; gone < ms; gone += 500) { mock.timers.tick(500); await null; await null; } } };
}

test('asks no more than it may', async (t) => {
    const { page, wait } = asker(t, 30000, 3);
    await wait(65000);
    assert.equal(page.asked, 2);
    await wait(300000);
    assert.equal(page.asked, 3);
});

test('asks once until the answer is there', async (t) => {
    const { page, wait } = asker(t, 2500);
    let answer;
    page.answers = new Promise((yes) => { answer = yes; });
    await wait(20000);
    assert.equal(page.asked, 1);
    answer();
    await wait(5000);
    assert.ok(page.asked > 1);
});

test('asks on without a limit when none is given, and not while the page is hidden', async (t) => {
    const { page, wait } = asker(t, 2500);
    await wait(100000);
    const asked = page.asked;
    assert.ok(asked > 25, `asked ${asked} times`);
    page.hidden = true;
    await wait(20000);
    assert.equal(page.asked, asked);
    [page.hidden, page.lost] = [false, true];
    await wait(20000);
    assert.equal(page.asked, asked, 'nor while the line is lost');
});
