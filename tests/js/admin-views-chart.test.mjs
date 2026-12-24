// «Lượt xem website» (resources/js/admin-views-chart.js): which figures and days fit the width on
// screen, and the «Chọn ngày» box. `node --test tests/js/admin-views-chart.test.mjs`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { bsViewsChart, bsViewsDays, daysShown, figuresFit, keepInside } from '../../resources/js/admin-views-chart.js';

test('every column shows its figure only when the widest fits its column, 34px at most', () => {
    assert.equal(figuresFit([20, 28], 60), true);
    assert.equal(figuresFit([20, 34], 60), false);
    assert.equal(figuresFit([20, 24], 24), false);
});

/** The left edges of `n` day boxes of `width` in a plot, as the stylesheet places them. */
const lefts = (n, plot, gap, width) => {
    const column = (plot - (n - 1) * gap) / n;
    return [Array.from({ length: n }, (_, i) => Math.max(0, Math.min(plot - width, i * (column + gap) + column / 2 - width / 2))), column + gap];
};

test('all seven days are written on a wide card, and fewer that never touch on a narrow one', () => {
    const [wide, widePitch] = lefts(7, 600, 10, 45);
    assert.deepEqual(daysShown(wide, 45, widePitch), [0, 1, 2, 3, 4, 5, 6]);

    for (const [n, plot, gap] of [[7, 194, 4], [30, 194, 1], [90, 700, 1], [12, 260, 4]]) {
        const [at, pitch] = lefts(n, plot, gap, 45);
        const shown = daysShown(at, 45, pitch);
        assert.equal(shown[0], 0);
        assert.equal(shown.at(-1), n - 1);
        shown.slice(1).forEach((i, k) => assert.ok(at[i] - at[shown[k]] >= 51 || shown.length === 2, `${n}: ${shown}`));
    }
    assert.deepEqual(daysShown([80], 45, 1), [0]);
});

test('a figure near an edge of the plot moves inside it, any other stays', () => {
    assert.equal(keepInside(185, 28, 194), -19);
    assert.equal(keepInside(-6, 28, 194), 6);
    assert.equal(keepInside(50, 28, 194), 0);
});

const own = {};
const box = (answer) => Object.assign(bsViewsDays(), {
    $nextTick(run) { run(); },
    $refs: {
        btn: { contains: (el) => el === own, focus() { this.pressed = (this.pressed || 0) + 1; } },
        pop: { dataset: { from: '2026-12-18', to: '2026-12-24', both: 'Chọn đủ', order: 'Đổi lại', lost: 'Mất kết nối', lostIcon: '<svg/>', close: 'Đóng' } },
    },
    $wire: { sent: [], async applyViewsDays(...days) { this.sent.push(days); if (answer instanceof Object) { throw answer; } return answer; } },
});

test('the box opens on the days shown, stays open with the server\'s hint, and closes once the days are applied', async () => {
    const refused = box('Chỉ xem được 90 ngày');
    refused.err = 'cũ';
    refused.toggle();
    assert.deepEqual([refused.open, refused.from, refused.to, refused.err], [true, '2026-12-18', '2026-12-24', '']);
    await refused.apply();
    assert.deepEqual([refused.open, refused.err, refused.busy], [true, 'Chỉ xem được 90 ngày', false]);
    assert.deepEqual(refused.$wire.sent, [['2026-12-18', '2026-12-24']]);

    const taken = box('');
    taken.toggle();
    await taken.apply();
    assert.deepEqual([taken.open, taken.err], [false, '']);
});

test('a missing day and the wrong order are said at once, without a request', async () => {
    for (const [from, to, hint] of [['', '2026-12-24', 'Chọn đủ'], ['2026-12-18', '', 'Chọn đủ'], ['2026-12-24', '2026-12-23', 'Đổi lại']]) {
        const one = box('');
        one.toggle();
        Object.assign(one, { from, to });
        await one.apply();
        assert.deepEqual([one.open, one.err, one.busy, one.$wire.sent.length], [true, hint, false, 0]);
    }
    const sameDay = box('');
    sameDay.toggle();
    sameDay.from = sameDay.to;
    await sameDay.apply();
    assert.equal(sameDay.$wire.sent.length, 1);
});

test('a lost or failed request keeps the box open and says so; a refusal is left to Livewire', async () => {
    for (const [status, hint] of [[null, 'Mất kết nối'], [503, 'Mất kết nối'], [419, '']]) {
        const lost = box({ status });
        lost.toggle();
        await lost.apply();
        assert.deepEqual([lost.open, lost.err, lost.busy, lost.from], [true, hint, false, '2026-12-18']);
    }
});

test('a press outside closes the box, a press on its own button is left to the button', () => {
    const one = box('');
    one.toggle();
    one.leave({ target: own });
    assert.equal(one.open, true);
    one.away = true;
    one.leave({ target: {} });
    assert.equal(one.open, false);
    // the focus stays where the press put it
    assert.equal(one.$refs.btn.pressed, undefined);
    one.toggle();
    assert.equal(one.away, false);
});

test('closing from the box itself, or applying its days, gives the focus back to «Chọn ngày»', async () => {
    const one = box('');
    one.toggle();
    one.close();
    assert.equal(one.$refs.btn.pressed, 1);
    one.toggle();
    await one.apply();
    assert.equal(one.$refs.btn.pressed, 2);
});

/** The box with Livewire's `$intercept` wired up; `lose` ends one request of an action without an answer
 *  (`status` null) or with a failed one, and tells whether Livewire's own error page was held back. */
const listening = () => {
    const said = [];
    globalThis.window = { bsToast: (toast) => said.push(toast) };
    let intercept;
    const one = box('');
    one.stopped = false;
    one.$wire.$intercept = (callback) => { intercept = callback; return () => { one.stopped = true; }; };
    one.init();

    const lose = (name, params, status) => {
        const on = {};
        let prevented = false;
        intercept({ action: { name, params }, onFailure: (f) => { on.failure = f; }, onError: (f) => { on.error = f; } });
        if (status === null) {
            on.failure?.();
        } else {
            on.error?.({ response: { status }, preventDefault: () => { prevented = true; } });
        }
        return prevented;
    };

    return { one, said, lose };
};

const toast = { text: 'Mất kết nối', icon: '<svg/>', stay: true, close: 'Đóng' };

test('a lost request of a range button or «Thử lại» says so, and another action says nothing', () => {
    const { one, said, lose } = listening();

    assert.equal(lose('setViewsRange', ['year'], null), false);
    assert.equal(lose('retry', ['chart'], 503), true);
    assert.deepEqual(said, [toast, toast]);
    assert.equal(lose('setViewsRange', ['30d'], 419), false);
    lose('retry', ['todo'], null);
    assert.equal(said.length, 2);

    one.destroy();
    assert.equal(one.stopped, true);
    delete globalThis.window;
});

test('lost days are said once: in the box while it is open, by the toast after it closed', () => {
    const { one, said, lose } = listening();

    one.toggle();
    assert.equal(lose('applyViewsDays', [], null), false);
    // no error page over a box that says it itself
    assert.equal(lose('applyViewsDays', [], 503), true);
    assert.deepEqual(said, []);

    one.leave({ target: {} });
    lose('applyViewsDays', [], null);
    assert.equal(lose('applyViewsDays', [], 500), true);
    assert.deepEqual(said, [toast, toast]);
    // a refusal stays Livewire's
    assert.equal(lose('applyViewsDays', [], 403), false);
    assert.equal(said.length, 2);
    delete globalThis.window;
});

test('what a part keeps is declared in its own data, not written on the screen around it', () => {
    assert.ok('stop' in bsViewsDays());
    assert.ok('watch' in bsViewsChart());
});

test('a box closed while its days are on their way stays closed', async () => {
    const one = box('Chỉ xem được 90 ngày');
    one.toggle();
    const answer = one.apply();
    one.close();
    await answer;
    assert.equal(one.open, false);
});

test('days applied after a press outside closed the box leave the focus alone', async () => {
    const one = box('');
    one.toggle();
    const answer = one.apply();
    one.leave({ target: {} });
    await answer;
    assert.equal(one.$refs.btn.pressed, undefined);
});

test('a second press while the days are on their way sends nothing', async () => {
    const one = box('');
    one.toggle();
    await Promise.all([one.apply(), one.apply()]);
    assert.equal(one.$wire.sent.length, 1);
});
