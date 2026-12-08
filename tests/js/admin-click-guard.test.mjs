// The shared double-click guard and busy marking (resources/js/admin-click-guard.js):
// `node --test tests/js/admin-click-guard.test.mjs`.
import assert from 'node:assert/strict';
import { mock, test } from 'node:test';
import { JSDOM } from 'jsdom';

const dom = new JSDOM(`<!doctype html><html><body>
  <div id="host" wire:id="h1">
    <button id="save" wire:click="save">Lưu</button>
    <button id="copy" wire:click="duplicate">Nhân bản</button>
    <button id="up" data-repeat wire:click="move(-1)">Lên</button>
    <div data-repeat><button id="inner" wire:click="step(1)">+</button></div>
    <button id="kept" aria-busy="false" wire:click="go">Đi</button>
    <input id="pick" type="checkbox" wire:click="togglePick">
    <form id="form" wire:submit="send"><input name="a"><button id="submit" type="submit">Gửi</button></form>
  </div>
</body></html>`);
const { window } = dom;
globalThis.window = window;
globalThis.document = window.document;
const { guard, drop, leaving, reset, originOf, HOLD_MS } = await import('../../resources/js/admin-click-guard.js');
const { guard: pickerGuard } = await import('../../resources/js/admin-picker-wait.js');
const doc = window.document;
const $ = (id) => doc.getElementById(id);

// A Livewire 4.4 action as an interceptor sees it: cancel() rejects its promise and runs its finish
// callbacks, fire() is what Livewire calls to send an action it had queued behind the request on its way.
function action(name, { el = null, directive = 'click', targetEl, island = null } = {}) {
    const finish = [];
    const origin = el ? { el, directive: { value: directive } } : null;
    if (origin && targetEl !== undefined) {
        origin.targetEl = targetEl;
    }
    let rejected = null;
    const a = {
        name,
        component: { el: $('host') },
        metadata: island ? { island: { name: island } } : {},
        origin,
        cancelled: false,
        sent: 0,
        promise: null,
        cancel() {
            if (this.cancelled) {
                return;
            }
            this.cancelled = true;
            finish.forEach((cb) => cb());
            rejected = { status: null };
        },
        isCancelled() { return this.cancelled; },
        fire() { this.sent += 1; },
    };
    const run = () => {
        guard({ action: a, onFinish: (cb) => finish.push(cb) });
        return a;
    };
    return { a, run, finish: () => finish.forEach((cb) => cb()), rejected: () => rejected };
}

test('a second click on the same element while the first is on its way is dropped, without a request', () => {
    const one = action('save', { el: $('save') });
    one.run();
    assert.equal(one.a.cancelled, false);
    assert.equal($('save').getAttribute('aria-busy'), 'true');

    const two = action('save', { el: $('save') });
    two.run();
    assert.equal(two.a.cancelled, true, 'dropped');
    assert.deepEqual(two.rejected(), { status: null }, 'its promise rejects (quietly: Livewire catches it)');
    // Livewire had queued it behind the first request and fires it once that answer is in: nothing goes out
    two.a.fire();
    assert.equal(two.a.sent, 0);
    assert.equal($('save').getAttribute('aria-busy'), 'true', 'the dropped click does not end the busy mark');

    one.finish();
    assert.equal($('save').hasAttribute('aria-busy'), false);
    const three = action('save', { el: $('save') });
    three.run();
    assert.equal(three.a.cancelled, false, 'a click after the answer is sent');
    three.finish();
});

test('another element still sends while one is on its way', () => {
    const save = action('save', { el: $('save') });
    save.run();
    const copy = action('duplicate', { el: $('copy') });
    copy.run();
    assert.equal(copy.a.cancelled, false);
    assert.equal($('copy').getAttribute('aria-busy'), 'true');
    save.finish();
    copy.finish();
    assert.equal($('save').hasAttribute('aria-busy'), false);
    assert.equal($('copy').hasAttribute('aria-busy'), false);
});

test('actions with no element of their own, typing and other events are left alone', () => {
    const script = action('save');
    script.run();
    const again = action('save');
    again.run();
    assert.equal(again.a.cancelled, false, '$wire.save() from Alpine is never dropped');

    for (const directive of ['model', 'change', 'keydown', 'poll', 'init']) {
        const first = action('x', { el: $('save'), directive });
        first.run();
        const next = action('x', { el: $('save'), directive });
        next.run();
        assert.equal(next.a.cancelled, false, directive);
        assert.equal($('save').hasAttribute('aria-busy'), false, directive + ' marks nothing');
    }
    assert.equal(originOf({ origin: { el: $('save') } }), null, 'a dispatched event (no directive)');
});

test('[data-repeat] elements, on them or around them, send every click and stay busy until the last answer', () => {
    for (const id of ['up', 'inner']) {
        const one = action('move', { el: $(id) });
        one.run();
        const two = action('move', { el: $(id) });
        two.run();
        assert.equal(two.a.cancelled, false, id);
        assert.equal($(id).getAttribute('aria-busy'), 'true');
        one.finish();
        assert.equal($(id).getAttribute('aria-busy'), 'true', 'one click still on its way');
        two.finish();
        assert.equal($(id).hasAttribute('aria-busy'), false);
    }
});

test('a field with a wire:click keeps its own state: never dropped, never marked', () => {
    const one = action('togglePick', { el: $('pick') });
    one.run();
    const two = action('togglePick', { el: $('pick') });
    two.run();
    assert.equal(two.a.cancelled, false);
    assert.equal($('pick').hasAttribute('aria-busy'), false);
});

test('an element whose screen keeps its own aria-busy is never marked or unmarked here', () => {
    const one = action('go', { el: $('kept') });
    one.run();
    assert.equal($('kept').getAttribute('aria-busy'), 'false');
    const two = action('go', { el: $('kept') });
    two.run();
    assert.equal(two.a.cancelled, true, 'still sent once');
    one.finish();
    assert.equal($('kept').getAttribute('aria-busy'), 'false');
});

test('a wire:submit send is never dropped here (Livewire disables the form) and marks its submit button', () => {
    const one = action('send', { el: $('form'), directive: 'submit', targetEl: $('submit') });
    one.run();
    assert.equal($('submit').getAttribute('aria-busy'), 'true');
    assert.equal($('form').hasAttribute('aria-busy'), false);
    const two = action('send', { el: $('form'), directive: 'submit', targetEl: $('submit') });
    two.run();
    assert.equal(two.a.cancelled, false);
    one.finish();
    assert.equal($('submit').getAttribute('aria-busy'), 'true', 'until the last send is answered');
    two.finish();
    assert.equal($('submit').hasAttribute('aria-busy'), false);

    const bare = action('send', { el: $('form'), directive: 'submit', targetEl: null });
    bare.run();
    assert.equal($('form').hasAttribute('aria-busy'), false, 'no submit button: nothing to mark');
    bare.finish();
});

test('a finish that runs twice releases once', () => {
    const one = action('save', { el: $('up') });
    one.run();
    const two = action('save', { el: $('up') });
    two.run();
    one.finish();
    one.finish();
    assert.equal($('up').getAttribute('aria-busy'), 'true');
    two.finish();
    assert.equal($('up').hasAttribute('aria-busy'), false);
});

test('an answer that leaves the page keeps its element guarded until the new page is in (at most HOLD_MS)', () => {
    mock.timers.enable({ apis: ['setTimeout'] });
    try {
        const one = action('create', { el: $('save') });
        one.run();
        leaving({ messages: [{ actions: [one.a] }] });
        one.finish();
        const two = action('create', { el: $('save') });
        two.run();
        assert.equal(two.a.cancelled, true, 'no second post between the answer and the new page');
        assert.equal($('save').getAttribute('aria-busy'), 'true');
        mock.timers.tick(HOLD_MS);
        assert.equal($('save').hasAttribute('aria-busy'), false, 'a page that never came frees it');
        const three = action('create', { el: $('save') });
        three.run();
        assert.equal(three.a.cancelled, false);
        three.finish();
    } finally {
        mock.timers.reset();
    }
});

test('a new page (wire:navigate or the back button) clears every mark; a late answer then changes nothing', () => {
    const one = action('save', { el: $('save') });
    one.run();
    const kept = action('go', { el: $('copy') });
    kept.run();
    doc.dispatchEvent(new window.Event('livewire:navigated'));
    assert.equal($('save').hasAttribute('aria-busy'), false);
    assert.equal($('copy').hasAttribute('aria-busy'), false);
    const two = action('save', { el: $('save') });
    two.run();
    assert.equal(two.a.cancelled, false, 'the element is free on the new page');
    one.finish(); // the old answer arrives late
    assert.equal($('save').getAttribute('aria-busy'), 'true', 'the new click is still on its way');
    two.finish();
    assert.equal($('save').hasAttribute('aria-busy'), false);
    kept.finish();

    const three = action('save', { el: $('save') });
    three.run();
    const shown = new window.Event('pageshow');
    Object.defineProperty(shown, 'persisted', { value: true });
    window.dispatchEvent(shown);
    assert.equal($('save').hasAttribute('aria-busy'), false, 'a page back from the browser cache');
    three.finish();
    reset();
});

test('drop() makes a queued action\'s later fire a no-op and cancels it', () => {
    const { a } = action('save', { el: $('save') });
    drop(a);
    a.fire();
    assert.equal(a.cancelled, true);
    assert.equal(a.sent, 0);
});

test('the picker\'s own guard drops through drop() too, and skips an action already dropped', () => {
    const tile = doc.createElement('button');
    const finishOne = [];
    const one = action('togglePickerItem', { el: tile, island: 'mediaPicker' });
    pickerGuard({ action: one.a, onFinish: (cb) => finishOne.push(cb) }, doc);
    const two = action('togglePickerItem', { el: tile, island: 'mediaPicker' });
    pickerGuard({ action: two.a, onFinish: () => {} }, doc);
    assert.equal(two.a.cancelled, true);
    two.a.fire();
    assert.equal(two.a.sent, 0, 'a picker click Livewire had queued is not sent afterwards');
    finishOne.forEach((cb) => cb());

    const gone = action('togglePickerItem', { el: tile, island: 'mediaPicker' });
    gone.a.cancel();
    let added = 0;
    pickerGuard({ action: gone.a, onFinish: () => { added += 1; } }, doc);
    assert.equal(added, 0, 'an action the shared guard dropped is not tracked by the picker');
});
