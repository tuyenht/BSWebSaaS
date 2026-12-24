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
const key = (name, extra = {}) => on({ type: 'keydown', key: name, repeat: false, ...extra });

test('the page hands every press and release to the rule', () => {
    for (const wired of ['x-on:pointerdown.window.capture="aim($event)"', 'x-on:keydown.window.capture="aim($event)"',
        `x-on:pointerup.window.capture="release('pointer')"`, 'x-on:keyup.window.capture="release($event.key)"',
        'x-on:pointercancel.window.capture="delete aimed.pointer"', 'x-on:blur.window="letKeysGo()"']) {
        assert.ok(root.includes(wired), wired);
    }
});

for (const [name, press, by] of [['a pointer', down, 'pointer'], ['a pointer with Ctrl down', { ...down, ctrlKey: true }, 'pointer'], ['Space', key(' '), ' '], ['a held Enter', key('Enter'), 'Enter']]) {
    test(`${name} names the state shown as it goes down, until that same press has come up`, (t) => {
        t.mock.timers.enable({ apis: ['setTimeout'] });
        const { $wire, data } = panel();
        data.aim(press);
        $wire.seen.run = 2; // changed in place, as Livewire does
        data.aim({ ...press, repeat: true, ...(by === 'pointer' ? { type: 'keydown', key: 'a' } : {}) });
        data.aim(key('Tab'));
        data.release('Tab');
        t.mock.timers.tick(400);
        assert.equal(data.drawn().run, 1);
        data.release(by);
        assert.equal(data.drawn().run, 1);
        t.mock.timers.tick(400);
        assert.equal(data.drawn().run, 2);
    });
}

test('a new press is not forgotten with the release of the one before', (t) => {
    t.mock.timers.enable({ apis: ['setTimeout'] });
    const { $wire, data } = panel();
    data.aim(down);
    data.release('pointer');
    $wire.seen = { run: 2 };
    data.aim(down);
    $wire.seen = { run: 3 };
    t.mock.timers.tick(400);
    assert.equal(data.drawn().run, 2);
});

test('another press meanwhile does not renew the one that is held', () => {
    const { $wire, data } = panel();
    data.aim(down);
    $wire.seen = { run: 2 };
    data.aim(key('Enter'));
    data.release('Enter');
    assert.equal(data.drawn().run, 1);
});

test('a shortcut, a right click, a press beside the buttons and a click without a press read the state of the moment', () => {
    const beside = { target: { closest: () => null } };
    for (const press of [key('Enter', { metaKey: true }), key('Enter', { ctrlKey: true }), on({ type: 'pointerdown', button: 2 }), { ...down, ...beside }, { ...key('Enter'), ...beside }, null]) {
        const { $wire, data } = panel();
        if (press) data.aim(press);
        $wire.seen = { run: 2 };
        assert.equal(data.drawn().run, 2);
    }
});

test('⌘ pressed while a key is held, whose coming up is then not told, leaves no copy behind; a held pointer stays', () => {
    const { $wire, data } = panel();
    data.aim(key('Enter'));
    data.aim(key('Meta', { metaKey: true }));
    $wire.seen = { run: 2 };
    assert.equal(data.drawn().run, 2);
    data.aim(down);
    data.aim(key('Meta', { metaKey: true }));
    $wire.seen = { run: 3 };
    assert.equal(data.drawn().run, 2);
});

test('no draft yet is a state too', () => {
    const { $wire, data } = panel();
    $wire.seen = null;
    data.aim(down);
    $wire.seen = { run: 5 };
    assert.equal(data.drawn(), null);
});
