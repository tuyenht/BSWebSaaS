// The «Chọn ảnh» picker's waiting frame and double-click guard (resources/js/admin-picker-wait.js):
// `node --test tests/js/admin-picker-wait.test.mjs`.
import assert from 'node:assert/strict';
import { mock, test } from 'node:test';
import { JSDOM } from 'jsdom';

const dom = new JSDOM(`<!doctype html><html><body>
  <div id="host" wire:id="h1">
    <button id="cover" wire:island="mediaPicker" wire:click="openCoverPicker">Chọn ảnh</button>
    <button id="block" wire:island="mediaPicker" wire:click="openBlockImagePicker">Chọn ảnh</button>
    <div id="wait" data-picker-wait hidden data-state="loading" aria-busy="true"><div id="panel">
      <button id="reload" data-wait-retry>Tải lại</button><button id="cancel" data-wait-close>Hủy</button>
      <div role="alert"><button id="retryFailed" data-wait-retry>Thử lại</button><button id="closeFailed" data-wait-close>Đóng</button></div>
    </div></div>
    <div id="child" wire:id="c1"><div id="childWait" data-picker-wait hidden></div></div>
  </div>
</body></html>`);
const { window } = dom;
globalThis.window = window;
globalThis.document = window.document;
const { guard, forPicker, opens, QUIET_MS, SLOW_MS } = await import('../../resources/js/admin-picker-wait.js');
const doc = window.document;
const $ = (id) => doc.getElementById(id);
// the turns «Tải lại» / «Thử lại» send again: $wire.$island(name, options)[method](...params), as Livewire
// would, each going through the guard as a new action
const sent = [];
const host = {
    el: $('host'),
    $wire: {
        $island: (name, options) => new Proxy({}, {
            get: (_, method) => (...params) => {
                const turn = action(method, { params });
                sent.push({ name, options, method, params, turn });
                turn.run();
            },
        }),
    },
};

// a Livewire action as an interceptor sees it: cancel() (which, as Livewire's, runs its finish
// callbacks) and the finish / error / failure callbacks it collects
function action(name, { el = null, island = 'mediaPicker', directive = 'click', params = [] } = {}) {
    const finish = [];
    const error = [];
    const failure = [];
    let prevented = 0;
    const a = {
        name,
        params,
        component: host,
        metadata: island ? { island: { name: island, mode: 'morph' } } : {},
        origin: el ? { el, directive: { value: directive } } : null,
        cancelled: false,
        cancel() {
            if (this.cancelled) {
                return;
            }
            this.cancelled = true;
            finish.forEach((cb) => cb());
        },
    };
    const run = () => guard({
        action: a,
        onFinish: (cb) => finish.push(cb),
        onError: (cb) => error.push(cb),
        onFailure: (cb) => failure.push(cb),
    }, doc);
    return {
        a,
        run,
        finish: () => finish.forEach((cb) => cb()),
        // an error answer (500, an expired page): Livewire calls the error callbacks, then the finish ones
        error: (status = 500) => {
            error.forEach((cb) => cb({ response: { status }, body: '', preventDefault: () => { prevented += 1; } }));
            finish.forEach((cb) => cb());
        },
        // no answer at all (a lost connection)
        failure: () => {
            failure.forEach((cb) => cb({ error: new Error('offline') }));
            finish.forEach((cb) => cb());
        },
        prevented: () => prevented,
    };
}
const state = () => $('wait').dataset.state;
const click = (id) => $(id).dispatchEvent(new window.MouseEvent('click', { bubbles: true }));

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

test('the frame says «loading» and busy at once, and «slow» after 8 seconds with no answer', () => {
    mock.timers.enable({ apis: ['setTimeout'] });
    const one = action('openCoverPicker', { el: $('cover') });
    one.run();
    assert.equal($('wait').hidden, false);
    assert.equal(state(), 'loading');
    assert.equal($('wait').getAttribute('aria-busy'), 'true');
    mock.timers.tick(SLOW_MS - 1);
    assert.equal(state(), 'loading');
    mock.timers.tick(1);
    assert.equal(state(), 'slow');
    assert.equal($('wait').getAttribute('aria-busy'), 'false', 'the slow notice is said, so the frame is no longer busy');
    one.finish();
    assert.equal($('wait').hidden, true);
    assert.equal(state(), 'loading', 'the next open starts from the start');
    mock.timers.reset();
});

test('an answer in time never turns slow', () => {
    mock.timers.enable({ apis: ['setTimeout'] });
    const one = action('openCoverPicker', { el: $('cover') });
    one.run();
    one.finish();
    mock.timers.tick(SLOW_MS);
    assert.equal(state(), 'loading');
    assert.equal($('wait').hidden, true);
    mock.timers.reset();
});

test('a failed request (an error answer or a lost connection) leaves the frame on «Chưa mở được», with Livewire\'s own dialog held back', () => {
    for (const how of ['error', 'failure']) {
        $('cover').focus();
        const one = action('openCoverPicker', { el: $('cover') });
        one.run();
        one[how]();
        assert.equal($('wait').hidden, false, how);
        assert.equal(state(), 'failed', how);
        assert.equal($('wait').getAttribute('aria-busy'), 'false', how);
        assert.equal(doc.activeElement, $('retryFailed'), 'focus goes to «Thử lại»');
        if (how === 'error') {
            assert.equal(one.prevented(), 1);
        }
        // «Đóng» hides it and gives focus back to the opener; nothing else on the page changed
        click('closeFailed');
        assert.equal($('wait').hidden, true, how);
        assert.equal(doc.activeElement, $('cover'), how);
        // the opener works again
        const again = action('openCoverPicker', { el: $('cover') });
        again.run();
        assert.equal(again.a.cancelled, false);
        again.finish();
    }
});

test('«Thử lại» sends the same opener again as a new turn, once however often it is pressed', () => {
    sent.length = 0;
    $('block').focus();
    const one = action('openBlockImagePicker', { el: $('block'), params: ['0.props.bg_image'] });
    one.run();
    one.error();
    assert.equal(state(), 'failed');
    click('retryFailed');
    click('retryFailed');
    click('reload');
    assert.equal(sent.length, 1);
    assert.deepEqual([sent[0].name, sent[0].options, sent[0].method, sent[0].params], ['mediaPicker', { name: 'mediaPicker', mode: 'morph' }, 'openBlockImagePicker', ['0.props.bg_image']]);
    assert.equal(state(), 'loading');
    assert.equal($('wait').hidden, false);
    assert.equal(doc.activeElement, $('cancel'), 'focus stays in the frame while the new turn is on its way');
    // while the new turn is on its way, the page's openers stay blocked
    const other = action('openCoverPicker', { el: $('cover') });
    other.run();
    assert.equal(other.a.cancelled, true);
    sent[0].turn.finish();
    assert.equal($('wait').hidden, true);
});

test('«Tải lại» drops the slow turn (its late answer is never drawn) and sends a new one', () => {
    mock.timers.enable({ apis: ['setTimeout'] });
    sent.length = 0;
    let closed = 0;
    const picker = doc.createElement('div');
    picker.setAttribute('data-picker-root', '');
    window.Alpine = { $data: (el) => (el === picker ? { close: () => { closed += 1; } } : null) };

    const one = action('openCoverPicker', { el: $('cover') });
    one.run();
    click('reload');
    assert.equal(sent.length, 0, '«Tải lại» does nothing before the turn is slow');
    mock.timers.tick(SLOW_MS);
    assert.equal(state(), 'slow');
    click('reload');
    assert.equal(one.a.cancelled, true, 'the old turn is cancelled, so Livewire never draws its answer');
    assert.equal(sent.length, 1);
    assert.equal($('wait').hidden, false);
    assert.equal(state(), 'loading');
    // the old turn's finish callbacks running again (a late answer) change nothing
    one.finish();
    assert.equal($('wait').hidden, false);
    assert.equal(state(), 'loading');
    // the new turn gets its own 8 seconds
    mock.timers.tick(SLOW_MS - 1);
    assert.equal(state(), 'loading');
    $('host').appendChild(picker);
    sent[0].turn.finish();
    assert.equal($('wait').hidden, true);
    assert.equal(closed, 0, 'the new turn\'s picker stays open');
    picker.remove();
    mock.timers.reset();
});

test('a frame closed after «Thử lại» still closes the picker that then arrives', () => {
    sent.length = 0;
    let closed = 0;
    const picker = doc.createElement('div');
    picker.setAttribute('data-picker-root', '');
    window.Alpine = { $data: (el) => (el === picker ? { close: () => { closed += 1; } } : null) };

    const one = action('openCoverPicker', { el: $('cover') });
    one.run();
    one.failure();
    click('retryFailed');
    click('cancel');
    assert.equal($('wait').hidden, true);
    $('host').appendChild(picker);
    sent[0].turn.finish();
    assert.equal(closed, 1);
    picker.remove();
});

test('✕ / «Hủy» hide the loading frame like Escape', () => {
    let closed = 0;
    const picker = doc.createElement('div');
    picker.setAttribute('data-picker-root', '');
    window.Alpine = { $data: (el) => (el === picker ? { close: () => { closed += 1; } } : null) };
    const one = action('openCoverPicker', { el: $('cover') });
    one.run();
    click('cancel');
    assert.equal($('wait').hidden, true);
    $('host').appendChild(picker);
    one.finish();
    assert.equal(closed, 1);
    picker.remove();
});

test('an expired page: the first answer leaves «Chưa mở được»; the same again after «Thử lại» goes to Livewire, which asks to reload', () => {
    sent.length = 0;
    $('cover').focus();
    const one = action('openCoverPicker', { el: $('cover') });
    one.run();
    one.error(419);
    assert.equal(state(), 'failed');
    assert.equal(one.prevented(), 1);
    click('retryFailed');
    assert.equal(sent.length, 1);
    const again = sent[0].turn;
    again.error(419);
    assert.equal(again.prevented(), 0, 'Livewire\'s own «page expired» question is shown this time');
    assert.equal($('wait').hidden, true);
    assert.equal(doc.activeElement, $('cover'));
    // a later open starts afresh: its first expired answer is the frame's again
    const later = action('openCoverPicker', { el: $('cover') });
    later.run();
    later.error(419);
    assert.equal(later.prevented(), 1);
    assert.equal(state(), 'failed');
    click('closeFailed');
});

test('a hidden frame listens to nothing, and a frame redrawn hidden while it waits keeps its one set of listeners', () => {
    const one = action('openCoverPicker', { el: $('cover') });
    one.run();
    assert.equal(typeof $('wait').pickerOnKey, 'function');
    one.finish();
    assert.equal($('wait').pickerOnKey, null);
    assert.equal($('wait').pickerOnClick, null);
    const two = action('openCoverPicker', { el: $('cover') });
    two.run();
    const onKey = $('wait').pickerOnKey;
    $('wait').hidden = true;
    two.failure();
    assert.equal($('wait').pickerOnKey, onKey);
    assert.equal($('wait').hidden, false, 'the failure is shown, not left on a hidden frame');
    click('closeFailed');
    assert.equal($('wait').pickerOnKey, null);
});
