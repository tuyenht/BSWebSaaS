// The «Chọn ảnh» picker's waiting frame and double-click guard (resources/js/admin-picker-wait.js):
// `node --test tests/js/admin-picker-wait.test.mjs`.
import assert from 'node:assert/strict';
import { mock, test } from 'node:test';
import { JSDOM } from 'jsdom';

const dom = new JSDOM(`<!doctype html><html><body>
  <div id="host" wire:id="h1">
    <button id="cover" wire:island="mediaPicker" wire:click="openCoverPicker">Chọn ảnh</button>
    <button id="block" wire:island="mediaPicker" wire:click="openBlockImagePicker">Chọn ảnh</button>
    <div id="wait" data-picker-wait hidden><div id="panel"></div></div>
    <div id="child" wire:id="c1"><div id="childWait" data-picker-wait hidden></div></div>
  </div>
</body></html>`);
const { window } = dom;
globalThis.window = window;
globalThis.document = window.document;
const { guard, forPicker, opens, QUIET_MS } = await import('../../resources/js/admin-picker-wait.js');
const doc = window.document;
const $ = (id) => doc.getElementById(id);
const host = { el: $('host') };

// a Livewire action as an interceptor sees it: cancel() and the finish callbacks it collects
function action(name, { el = null, island = 'mediaPicker', directive = 'click' } = {}) {
    const finish = [];
    const a = {
        name,
        component: host,
        metadata: island ? { island: { name: island, mode: 'morph' } } : {},
        origin: el ? { el, directive: { value: directive } } : null,
        cancelled: false,
        cancel() { this.cancelled = true; },
    };
    const run = () => guard({ action: a, onFinish: (cb) => finish.push(cb) }, doc);
    return { a, run, finish: () => finish.forEach((cb) => cb()) };
}

test('only the picker island\'s actions are its, and only those named open… open it', () => {
    assert.equal(forPicker({ metadata: { island: { name: 'mediaPicker' } } }), true);
    assert.equal(forPicker({ metadata: {} }), false);
    assert.equal(opens({ name: 'openCoverPicker', metadata: { island: { name: 'mediaPicker' } } }), true);
    assert.equal(opens({ name: 'pickerNext', metadata: { island: { name: 'mediaPicker' } } }), false);
    for (const inside of ['openPickerTrash', 'openPickerSource', 'openPickerDetail']) {
        assert.equal(opens({ name: inside, metadata: { island: { name: 'mediaPicker' } } }), false, inside);
    }
    for (const opener of ['openImagePicker', 'openBlockImagePicker']) {
        assert.equal(opens({ name: opener, metadata: { island: { name: 'mediaPicker' } } }), true, opener);
    }
    assert.equal(opens({ name: 'openCoverPicker', metadata: {} }), false);
});

test('an opener shows the host\'s own frame at once and hides it when the answer is in', () => {
    const one = action('openCoverPicker', { el: $('cover') });
    one.run();
    assert.equal($('wait').hidden, false);
    assert.equal($('childWait').hidden, true);
    one.finish();
    assert.equal($('wait').hidden, true);
});

test('a second click on the opener, or on another opener, is dropped while the first is on its way', () => {
    const one = action('openCoverPicker', { el: $('cover') });
    one.run();
    const again = action('openCoverPicker', { el: $('cover') });
    again.run();
    const other = action('openBlockImagePicker', { el: $('block') });
    other.run();
    const script = action('openImagePicker');
    script.run();
    assert.equal(again.a.cancelled, true);
    assert.equal(other.a.cancelled, true);
    assert.equal(script.a.cancelled, true);
    one.finish();
    const later = action('openCoverPicker', { el: $('cover') });
    later.run();
    assert.equal(later.a.cancelled, false);
    later.finish();
});

test('a picker button cannot send twice while its first click is on its way; typing is never dropped', () => {
    const tile = doc.createElement('button');
    const field = doc.createElement('input');
    const one = action('togglePickerItem', { el: tile });
    one.run();
    const two = action('togglePickerItem', { el: tile });
    two.run();
    assert.equal(two.a.cancelled, true);
    const typed = action('$set', { el: field, directive: 'model' });
    typed.run();
    const typedAgain = action('$set', { el: field, directive: 'model' });
    typedAgain.run();
    assert.equal(typedAgain.a.cancelled, false);
    one.finish();
    const three = action('togglePickerItem', { el: tile });
    three.run();
    assert.equal(three.a.cancelled, false);
    three.finish();
    assert.equal($('wait').hidden, true);
});

test('actions of other parts of the page are left alone', () => {
    const save = action('save', { el: $('cover'), island: null });
    save.run();
    assert.equal(save.a.cancelled, false);
    assert.equal($('wait').hidden, true);
});

test('Escape or a click beside the frame hides it, and a picker that then arrives closes itself', () => {
    let closed = 0;
    const picker = doc.createElement('div');
    picker.setAttribute('data-picker-root', '');
    window.Alpine = { $data: (el) => (el === picker ? { close: () => { closed += 1; } } : null) };

    const one = action('openCoverPicker', { el: $('cover') });
    one.run();
    $('panel').dispatchEvent(new window.MouseEvent('click', { bubbles: true }));
    assert.equal($('wait').hidden, false, 'a click on the frame itself keeps it');
    window.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Escape' }));
    assert.equal($('wait').hidden, true);
    $('host').appendChild(picker);
    one.finish();
    assert.equal(closed, 1);

    let now = 1_000_000;
    const clock = mock.method(Date, 'now', () => now);
    const two = action('openCoverPicker', { el: $('cover') });
    two.run();
    now += QUIET_MS - 1;
    $('wait').dispatchEvent(new window.MouseEvent('click', { bubbles: true }));
    assert.equal($('wait').hidden, false, 'the second tap of a double tap does not close it');
    now += 1;
    $('wait').dispatchEvent(new window.MouseEvent('click', { bubbles: true }));
    assert.equal($('wait').hidden, true);
    clock.mock.restore();
    two.finish();
    assert.equal(closed, 2);

    const three = action('openCoverPicker', { el: $('cover') });
    three.run();
    three.finish();
    assert.equal(closed, 2, 'a picker whose frame was not dismissed stays open');
    window.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Escape' }));
    assert.equal(closed, 2, 'the frame stops listening once the answer is in');
    picker.remove();
});
