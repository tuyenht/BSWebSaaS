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
const here = { closest: () => ({}) };
const on = (extra) => ({ target: here, ...extra });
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

test('a held Enter presses nothing the focus came to meanwhile', () => {
    const { $wire, data } = panel();
    const stopped = [];
    const enter = (extra) => key('Enter', { preventDefault: () => stopped.push('held'), ...extra });
    data.aim(enter());
    data.aim(enter({ repeat: true }));
    assert.deepEqual(stopped, []);
    // the question it answered is gone, and the focus is back on the button that asked it
    $wire.seen = { run: 2 };
    const back = { target: { closest: () => ({}) } };
    data.aim(enter({ repeat: true, ...back }));
    data.aim(enter({ repeat: true, ...back }));
    assert.deepEqual(stopped, ['held', 'held']);
    // pressed anew there, it is a press like any other
    data.aim(enter(back));
    data.aim(enter({ repeat: true, ...back }));
    assert.equal(stopped.length, 2);
    assert.equal(data.drawn().run, 2);
});

test('a press on the checks names the prices shown as it goes down', (t) => {
    t.mock.timers.enable({ apis: ['setTimeout'] });
    const { $wire, data } = panel();
    assert.equal(data.drawnCheck(), null); // nothing drawn yet
    $wire.checked = { mark: 'old' };
    data.aim(down);
    $wire.checked.mark = 'new';
    data.release('pointer');
    assert.equal(data.drawnCheck(), 'old');
    t.mock.timers.tick(400);
    assert.equal(data.drawnCheck(), 'new');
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
    ['takes the draft it shows', { seen: { ulid: 'a', run: 3, status: 'done' } }, 'a'],
    ['takes none while a draft of another time is asked about', { seen: { ulid: 'a', run: 3 }, asks: true }, null],
    ['takes none once a new one is to be started over it', { seen: { ulid: 'a', run: 3 }, fresh: true }, null],
    ['takes none where there is none', { seen: null }, null],
]) {
    test(`a post not saved yet ${name}`, () => {
        const { $wire, data } = panel();
        const parent = { writerDraft: 'before' };
        Object.assign($wire, { ulid: null, asks: false, fresh: false, ...wire, $parent: parent });
        data.claim();
        assert.deepEqual(parent.writerDraft, draft);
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
    const presses = [];
    const { $wire, data } = panel();
    Object.assign($wire, { shown: true, seoOnly: true, seoBack: false, seo, $parent: {
        suggestSeoInWriter: (at, press) => { asked.push(['ask', at]); presses.push(press); return answer(); },
        acceptSeoInWriter: (saw) => { asked.push(['use', saw]); return answer(); },
    } });
    const focused = [];
    data.$root = { dataset: { close: 'x', lost: 'no answer' }, pair: null, querySelector() { return this.pair; } };
    data.show = (at) => { data.$root.pair = { dataset: { awSeoPair: at }, focus: () => focused.push(at) }; };

    return { $wire, data, asked, presses, focused };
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

test('a refusal is said in the panel, and so is an answer that never came, with the button free again', async () => {
    const { data } = seoPanel(async () => ({ ok: false, said: 'no words' }));
    await data.askSeo();
    assert.equal(data.seoSaid, 'no words');
    for (const fault of [new Error('gone'), { status: null }, { status: 504 }]) {
        for (const press of ['askSeo', 'useSeo']) {
            const { data: broken } = seoPanel(async () => { throw fault; });
            await broken[press]();
            assert.deepEqual([broken.seoSaid, broken.seoBusy], ['no answer', false]);
        }
    }
    // the server did answer: a right taken away is told by the page itself
    const { data: denied } = seoPanel(async () => { throw { status: 403 }; });
    await denied.askSeo();
    assert.deepEqual([denied.seoSaid, denied.seoBusy], ['', false]);
});

test('a press goes by one name until a suggestion is heard of, closed panel or not', async () => {
    const answers = [
        () => { throw { status: null }; },
        () => ({ ok: false, said: 'busy' }),
        () => ({ ok: true, said: '' }),
        () => { $wire.shown = false; return { ok: true, said: '' }; },
        () => ({ ok: true, said: '' }),
    ];
    const { $wire, data, presses } = seoPanel(async () => answers.shift()());
    while (answers.length) await data.askSeo();
    assert.ok(presses.every((press) => typeof press === 'string' && press !== ''));
    assert.equal(presses[1], presses[0]);
    assert.equal(presses[2], presses[0]);
    assert.equal(new Set(presses.slice(2)).size, 3);
});

test('what was said goes with the kind and the step it was said at', () => {
    const start = root.match(/x-init="(.*?)@if/)[1];
    const watched = {};
    const $wire = { $hook() {}, $watch: (at, then) => { watched[at] = then; } };
    for (const at of ['seoOnly', 'seoBack']) {
        const scope = { $wire, seoSaid: 'busy' };
        new Function('scope', `with (scope) { ${start} }`)(scope);
        watched[at]();
        assert.equal(scope.seoSaid, '');
    }
});

test('a refusal that comes after the panel closed is said on the page', async (t) => {
    const said = [];
    globalThis.window = { dispatchEvent: (event) => said.push(event.detail.text) };
    t.after(() => { delete globalThis.window; });
    const { $wire, data } = seoPanel(async () => { $wire.shown = false; return { ok: false, said: 'no words' }; });
    await data.askSeo();
    assert.deepEqual([said, data.seoSaid], [['no words'], '']);
});

test('the main key presses the button of this kind, and names the button it was pressed at', () => {
    assert.match(root, /\$wire\.seoOnly \? \$root\.querySelector\('\[data-aw-seo-main\]'\)\?\.click\(\) : \$wire\.runStep\(drawn\(\), \$root\.querySelector\('\[data-aw-main\]'\)\?\.dataset\.awMain \?\? null\)/);
});

test('closing asks about texts nobody put in, not when the page holds them, and always while a fix runs', (t) => {
    t.mock.timers.enable({ apis: ['setTimeout'] });
    for (const [state, asked] of [[{}, true], [{ inserted: ['title'] }, false], [{ inPage: true }, false], [{ step: 'outline' }, false], [{ step: 'check', inserted: ['title'], checked: { busy: '' } }, false], [{ step: 'check', inserted: ['title'], checked: { busy: 'run' } }, true],
        [{ step: 'check', done: true }, false], [{ step: 'check', done: true, checked: { busy: 'run' } }, true]]) {
        const { $wire, data } = panel();
        // the main button says «Xong» once nothing that is ticked is left to put in
        data.$root = { querySelector: (what) => (what === '[data-aw-main=close]' && state.done ? {} : null) };
        Object.assign($wire, { step: 'draft', asks: false, inserted: [], inPage: false, ask: '', ...state });
        assert.equal(data.leaving(), asked);
        t.mock.timers.tick(1);
        assert.equal($wire.ask, asked ? 'close' : '');
    }
});

test('a redraw that takes the pressed button away leaves the focus at its row, never on a button there', (t) => {
    assert.ok(root.includes('x-on:click.capture="keep($event.target)"'));
    assert.ok(root.includes('x-on:focusin="keep($event.target); land()"'));
    const went = [];
    const step = { focus: () => went.push('step') };
    const paid = { focus: () => went.push('paid') };
    const row = { isConnected: true, querySelector: () => paid, focus: () => went.push('row') };
    const at = (found) => ({ closest: (what) => (what === '[data-aw-keep]' ? found : null) });
    const body = at(null);
    const before = globalThis.document;
    globalThis.document = { body, activeElement: body };
    t.after(() => { globalThis.document = before; });
    const { $wire, data } = panel();
    Object.assign($wire, { shown: true, ask: '' });
    data.$root = { querySelector: () => step };

    data.keep(at(row));
    data.refocus();
    row.isConnected = false; // the row went too
    data.refocus();
    row.isConnected = true;
    data.keep(at(null)); // pressed outside every row since
    data.refocus();
    data.keep(at(row));
    globalThis.document.activeElement = at(null); // the focus is somewhere: left alone
    data.refocus();
    assert.deepEqual(went, ['row', 'step', 'step']);
});
