// The press rule of the AI writer's panel: what spends words names the state the person saw as they pressed.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const view = readFileSync(new URL('../../app/Modules/Admin/resources/views/livewire/entries/ai-post-writer.blade.php', import.meta.url), 'utf8');
const root = view.slice(view.indexOf('<div x-data="{'), view.indexOf('<x-bs-admin::modal'));
const scope = root.slice(root.indexOf('{'), root.indexOf('}" data-ai-writer') + 1);

function panel() {
    const $wire = { seen: { run: 1 } };
    const data = new Function('$wire', `return (${scope});`)($wire);

    return { $wire, data };
}
const on = (extra) => ({ target: { closest: () => ({}) }, ...extra });
const down = on({ type: 'pointerdown', button: 0 });
const space = on({ type: 'keydown', key: ' ', repeat: false });

test('the page hands every press and release to the rule', () => {
    for (const wired of ['x-on:pointerdown.window.capture="aim($event)"', 'x-on:keydown.window.capture="aim($event)"',
        'x-on:pointerup.window="release()"', 'x-on:keyup.window="release()"', 'x-on:pointercancel.window="aimed = null"', 'x-on:blur.window="aimed = null"']) {
        assert.ok(root.includes(wired), wired);
    }
});

for (const [name, press] of [['a pointer', down], ['Space', space]]) {
    test(`${name} names the state shown as it goes down, also when an answer is drawn before it comes up`, (t) => {
        t.mock.timers.enable({ apis: ['setTimeout'] });
        const { $wire, data } = panel();
        data.aim(press);
        $wire.seen.run = 2; // changed in place, as Livewire does
        data.aim({ ...space, repeat: true });
        data.aim(on({ type: 'keydown', key: 'Tab' }));
        data.release();
        assert.equal(data.drawn().run, 1);
        t.mock.timers.tick(400);
        assert.equal(data.drawn().run, 2);
    });
}

test('a new press is not forgotten with the release of the one before', (t) => {
    t.mock.timers.enable({ apis: ['setTimeout'] });
    const { $wire, data } = panel();
    data.aim(down);
    data.release();
    $wire.seen = { run: 2 };
    data.aim(down);
    $wire.seen = { run: 3 };
    t.mock.timers.tick(400);
    assert.equal(data.drawn().run, 2);
});

test('Enter, a right click, a press beside the buttons and a click without a press read the state of the moment', () => {
    for (const press of [on({ type: 'keydown', key: 'Enter' }), on({ type: 'pointerdown', button: 2 }), { type: 'pointerdown', button: 0, target: { closest: () => null } }, null]) {
        const { $wire, data } = panel();
        if (press) data.aim(press);
        $wire.seen = { run: 2 };
        assert.equal(data.drawn().run, 2);
    }
});

test('no draft yet is a state too', () => {
    const { $wire, data } = panel();
    $wire.seen = null;
    data.aim(down);
    $wire.seen = { run: 5 };
    assert.equal(data.drawn(), null);
});
