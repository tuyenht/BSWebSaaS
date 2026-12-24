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
        'x-on:pointercancel.window.capture="delete aimed.pointer"']) {
        assert.ok(root.includes(wired), wired);
    }
    assert.doesNotMatch(root, /x-on:blur/); // a key held as the window loses the focus keeps what it was pressed at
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
        t.mock.timers.tick(400); // held that long: its click comes with a repeat (Enter) or as it comes up
        if (by === 'Enter') data.aim({ ...press, repeat: true });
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
    data.release('pointer'); // its click comes as it comes up
    assert.equal(data.drawn().run, 2);
});

test('another press meanwhile does not renew the one that is held', () => {
    const { $wire, data } = panel();
    data.aim(down);
    $wire.seen = { run: 2 };
    data.aim(key('Enter'));
    data.release('Enter');
    data.release('pointer');
    assert.equal(data.drawn().run, 1);
});

test('a right click and a click without a press read the state of the moment', () => {
    for (const press of [on({ type: 'pointerdown', button: 2 }), key('Tab'), null]) {
        const { $wire, data } = panel();
        if (press) data.aim(press);
        $wire.seen = { run: 2 };
        assert.equal(data.drawn().run, 2);
    }
});

test('the shortcut names the state it is pressed at', () => {
    const { $wire, data } = panel();
    data.aim(key('Enter'));
    $wire.seen = { run: 2 };
    data.aim(key('Enter', { metaKey: true }));
    assert.equal(data.drawn().run, 2);
});

for (const [name, other] of [['⌘', key('Meta', { metaKey: true })], ['Alt', key('Alt', { altKey: true })]]) {
    test(`a held Enter names what it was pressed at while ${name} goes down and it goes on clicking`, () => {
        const { $wire, data } = panel();
        data.aim(key('Enter'));
        data.aim(other);
        $wire.seen = { run: 2 };
        assert.equal(data.drawn().run, 1);
        data.aim(key('Enter', { repeat: true, metaKey: other.metaKey, altKey: other.altKey }));
        assert.equal(data.drawn().run, 1);
    });

    test(`Space, which clicks as it comes up, names what it was pressed at while ${name} goes down`, () => {
        const { $wire, data } = panel();
        data.aim(key(' '));
        data.aim(other);
        $wire.seen = { run: 2 };
        data.aim(key(' ', { repeat: true }));
        $wire.seen = { run: 3 };
        data.release(' ');
        assert.equal(data.drawn().run, 1);
    });
}

test('a key whose coming up was never told does not speak for the presses after it', () => {
    const { $wire, data } = panel();
    data.aim(key('Enter'));
    $wire.seen = { run: 2 };
    data.aim(down);
    data.release('pointer');
    $wire.seen = { run: 3 };
    assert.equal(data.drawn().run, 2);
    data.aim(key('Enter'));
    assert.equal(data.drawn().run, 3);
});

test('a click with no press of its own reads the state of the moment, though a key was never told to be up', (t) => {
    t.mock.timers.enable({ apis: ['setTimeout'] });
    const { $wire, data } = panel();
    data.aim(key('Enter'));
    $wire.seen = { run: 2 };
    t.mock.timers.tick(400);
    assert.equal(data.drawn().run, 2);
    data.aim(key('Enter', { repeat: true })); // it was held after all
    assert.equal(data.drawn().run, 1);
});

for (const [name, wire, draft] of [
    ['takes the draft it shows', { seen: { ulid: 'a' } }, 'a'],
    ['takes none while a draft of another time is asked about', { seen: { ulid: 'a' }, asks: true }, null],
    ['takes none once a new one is to be started over it', { seen: { ulid: 'a' }, fresh: true }, null],
    ['takes none where there is none', { seen: null }, null],
]) {
    test(`a post not saved yet ${name}`, () => {
        const { $wire, data } = panel();
        const parent = { writerDraft: 'before' };
        Object.assign($wire, { ulid: null, asks: false, fresh: false, ...wire, $parent: parent });
        data.claim();
        assert.equal(parent.writerDraft, draft);
    });
}

test('a click names its own press when a key is held beside the pointer', () => {
    const { $wire, data } = panel();
    data.aim(key('Enter'));
    $wire.seen = { run: 2 };
    data.aim(down);
    data.release('Enter');
    assert.equal(data.drawn().run, 2);
    data.release('pointer');
    assert.equal(data.drawn().run, 2);
});

test('a key already down as the panel comes keeps the first state it could see', () => {
    const { $wire, data } = panel();
    data.aim(key('Enter', { repeat: true }));
    $wire.seen = { run: 2 };
    data.aim(key('Enter', { repeat: true }));
    assert.equal(data.drawn().run, 1);
});

test('no draft yet is a state too', () => {
    const { $wire, data } = panel();
    $wire.seen = null;
    data.aim(down);
    $wire.seen = { run: 5 };
    assert.equal(data.drawn(), null);
});

/** The panel at the kind that writes only the title and description for Google; the editor answers with $answer. */
function seoPanel(answer, seo = { at: null, saw: '' }) {
    const asked = [];
    const { $wire, data } = panel();
    Object.assign($wire, { shown: true, seoOnly: true, seoBack: false, seo, $parent: {
        suggestSeoInWriter: (at) => { asked.push(['ask', at]); return answer(); },
        acceptSeoInWriter: (saw) => { asked.push(['use', saw]); return answer(); },
    } });
    const focused = [];
    data.$root = { dataset: { close: 'x' }, pair: null, querySelector() { return this.pair; } };
    data.show = (at) => { data.$root.pair = { dataset: { awSeoPair: at }, focus: () => focused.push(at) }; };

    return { $wire, data, asked, focused };
}
const settle = () => new Promise((done) => { setTimeout(done, 5); });

test('a second press while the suggestion is under way asks nothing', async () => {
    let come;
    const { data, asked } = seoPanel(() => new Promise((done) => { come = done; }), { at: 'one', saw: '' });
    const first = data.askSeo();
    await data.askSeo();
    await data.useSeo();
    assert.deepEqual(asked, [['ask', 'one']]);
    come({ ok: true, said: '' });
    await first;
    assert.equal(data.seoBusy, false);
});

test('a suggestion takes the focus only once the new one is drawn', async () => {
    const { data, focused } = seoPanel(async () => ({ ok: true, said: '' }), { at: 'one', saw: '' });
    data.show('one');
    await data.askSeo();
    await settle();
    assert.deepEqual(focused, []);
    data.show('two');
    data.landSeo();
    data.landSeo();
    assert.deepEqual(focused, ['two']);
});

test('a refusal is said in the panel, and a fault leaves the button to be pressed again', async () => {
    const { data } = seoPanel(async () => ({ ok: false, said: 'no words' }));
    await data.askSeo();
    assert.equal(data.seoSaid, 'no words');
    const broken = seoPanel(async () => { throw new Error('gone'); });
    await broken.data.askSeo();
    assert.equal(broken.data.seoBusy, false);
});

test('a refusal that comes after the panel closed is said on the page', async (t) => {
    const said = [];
    globalThis.window = { dispatchEvent: (event) => said.push(event.detail.text) };
    t.after(() => { delete globalThis.window; });
    const { $wire, data } = seoPanel(async () => { $wire.shown = false; return { ok: false, said: 'no words' }; });
    await data.askSeo();
    assert.deepEqual([said, data.seoSaid], [['no words'], '']);
});

test('the main key presses the button of this kind, never the step of a post', () => {
    assert.match(root, /\$wire\.seoOnly \? \$root\.querySelector\('\[data-aw-seo-main\]'\)\?\.click\(\) : \$wire\.runStep\(drawn\(\)\)/);
});
