// «Lượt xem website» (resources/js/admin-views-chart.js): which figures and days fit the width on
// screen, and the «Chọn ngày» box. `node --test tests/js/admin-views-chart.test.mjs`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { bsViewsDays, daysShown, figuresFit, keepInside } from '../../resources/js/admin-views-chart.js';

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

const box = (answer) => Object.assign(bsViewsDays(), {
    $refs: { pop: { dataset: { from: '2026-12-18', to: '2026-12-24' } } },
    $wire: { sent: [], async applyViewsDays(...days) { this.sent.push(days); return answer; } },
});

test('the box opens on the days shown, stays open with the hint, and closes once the days are applied', async () => {
    const refused = box('Chọn đủ');
    refused.err = 'cũ';
    refused.toggle();
    assert.deepEqual([refused.open, refused.from, refused.to, refused.err], [true, '2026-12-18', '2026-12-24', '']);
    refused.from = '';
    await refused.apply();
    assert.deepEqual([refused.open, refused.err, refused.busy], [true, 'Chọn đủ', false]);
    assert.deepEqual(refused.$wire.sent, [['', '2026-12-24']]);

    const taken = box('');
    taken.toggle();
    await taken.apply();
    assert.deepEqual([taken.open, taken.err], [false, '']);
});

test('a second press while the days are on their way sends nothing', async () => {
    const one = box('');
    one.toggle();
    await Promise.all([one.apply(), one.apply()]);
    assert.equal(one.$wire.sent.length, 1);
});
