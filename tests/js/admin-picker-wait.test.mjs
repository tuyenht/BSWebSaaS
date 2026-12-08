// The «Chọn ảnh» picker's waiting frame and double-click guard (resources/js/admin-picker-wait.js, its
// drawing in admin-picker-wait-frame.js):
// `node --test tests/js/admin-picker-wait.test.mjs`.
import assert from 'node:assert/strict';
import { mock, test } from 'node:test';
import { JSDOM } from 'jsdom';

const dom = new JSDOM(`<!doctype html><html><body>
  <div id="host" wire:id="h1">
    <button id="cover" wire:island="mediaPicker" wire:click="openCoverPicker">Chọn ảnh</button>
    <button id="block" wire:island="mediaPicker" wire:click="openBlockImagePicker">Chọn ảnh</button>
    <div id="wait" data-picker-wait hidden data-state="loading" aria-busy="true" data-upload="1"
         data-t='{"title":"Chọn ảnh","subtitle":"Chọn từ thư viện","dismiss":"Đóng","upload":"Tải lên tệp mới","library":"Thư viện ảnh","status":"Đang mở hộp chọn ảnh…","slow":"Đang mở lâu hơn thường lệ <b>","reload":"Tải lại","failed":"Chưa mở được hộp chọn ảnh","hint":"Có thể mạng đang chập chờn.","retry":"Thử lại","close":"Đóng","cancel":"Hủy"}'></div>
    <div id="child" wire:id="c1"><div id="childWait" data-picker-wait hidden></div></div>
  </div>
</body></html>`);
const { window } = dom;
globalThis.window = window;
globalThis.document = window.document;
const { guard, forPicker, opens, loadDrawing, forgetDrawing, QUIET_MS, SLOW_MS } = await import('../../resources/js/admin-picker-wait.js');
const { build } = await import('../../resources/js/admin-picker-wait-frame.js');
// a page with a picker fetches the frame's drawing at once; the tests start once it is in
assert.equal(await loadDrawing(), build);
const doc = window.document;
// the frame's parts, as admin-picker-wait.js draws them on its first show
const PARTS = {
    panel: () => doc.querySelector('#wait > div'),
    x: () => doc.querySelector('#wait [data-wait-close]'),
    cancel: () => [...doc.querySelectorAll('#wait [data-wait-close]')].at(-1),
    reload: () => doc.querySelector('#wait [role="status"] [data-wait-retry]'),
    retryFailed: () => doc.querySelector('#wait [role="alert"] [data-wait-retry]'),
    closeFailed: () => doc.querySelector('#wait [role="alert"] [data-wait-close]'),
};
const $ = (id) => (PARTS[id] ? PARTS[id]() : doc.getElementById(id));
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
    assert.equal(doc.activeElement, $('x'), 'focus stays in the frame while the new turn is on its way');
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

test('the frame draws its inside once, from its words: title, both tabs with no count, grey library blocks, the slow and failed parts', () => {
    const frame = $('wait');
    build(frame);
    const inside = frame.innerHTML;
    build(frame);
    assert.equal(frame.innerHTML, inside, 'drawn once');
    const text = frame.textContent;
    for (const words of ['Chọn ảnh', 'Chọn từ thư viện', 'Tải lên tệp mới', 'Thư viện ảnh', 'Đang mở hộp chọn ảnh…', 'Tải lại', 'Chưa mở được hộp chọn ảnh', 'Có thể mạng đang chập chờn.', 'Thử lại', 'Hủy']) {
        assert.ok(text.includes(words), words);
    }
    assert.ok(text.includes('thường lệ <b>') && ! frame.querySelector('b'), 'words are text, never markup');
    assert.equal(frame.querySelectorAll('span.inline-flex').length, 2);
    assert.doesNotMatch([...frame.querySelectorAll('span.inline-flex')].map((t) => t.textContent).join(), /\d/);
    // six folder lines, the filter bar's two, twelve tiles with a name line each; hidden from screen readers
    assert.equal(frame.querySelectorAll('.mp-sk').length, 6 + 2 + 12 * 2);
    assert.ok([...frame.querySelectorAll('.mp-sk')].every((b) => b.closest('div[aria-hidden="true"]')));
    assert.ok(frame.querySelector('[role="status"].group-data-\\[state\\=slow\\]\\:flex [data-wait-retry]'));
    assert.ok(frame.querySelector('[role="alert"].group-data-\\[state\\=failed\\]\\:block [data-wait-retry]'));
    assert.equal(frame.querySelectorAll('[data-wait-close]').length, 3, '✕, «Đóng», «Hủy»');
    assert.equal(frame.querySelector('[data-wait-close]').title, 'Đóng');
    assert.equal(frame.querySelectorAll('svg[aria-hidden="true"] path[d]').length, 6);

    // who may not upload: no tab bar
    const reader = doc.createElement('div');
    reader.dataset.upload = '0';
    reader.dataset.t = frame.dataset.t;
    build(reader);
    assert.equal(reader.querySelectorAll('span.inline-flex').length, 0);
    assert.equal(reader.querySelectorAll('.mp-sk').length, 32);
    // broken words never stop the frame
    const broken = doc.createElement('div');
    broken.dataset.t = '{';
    build(broken);
    assert.equal(broken.querySelectorAll('[data-wait-close]').length, 3);
});

test('a frame on a part of the page added later is drawn on its first show, and a failure there gets focus on «Thử lại»', async () => {
    const late = doc.createElement('div');
    late.setAttribute('wire:id', 'late');
    late.innerHTML = '<button id="lateOpen">Chọn ảnh</button><div data-picker-wait hidden data-state="loading" data-upload="0" data-t="{}"></div>';
    doc.body.appendChild(late);
    const comp = { el: late, $wire: host.$wire };
    const finish = [];
    const failure = [];
    const a = { name: 'openImagePicker', params: [], component: comp, metadata: { island: { name: 'mediaPicker', mode: 'morph' } }, origin: null, cancel() {} };
    guard({ action: a, onFinish: (cb) => finish.push(cb), onFailure: (cb) => failure.push(cb) }, doc);
    const frame = late.querySelector('[data-picker-wait]');
    assert.equal(frame.hidden, false);
    assert.ok(frame.querySelector('[data-wait-close]'), 'drawn at once once the file is in');
    failure.forEach((cb) => cb({}));
    finish.forEach((cb) => cb());
    assert.equal(doc.activeElement, frame.querySelector('[role="alert"] [data-wait-retry]'));
    late.remove();
});

// a host with its own frame, not drawn yet, and an opener turn on it with its callbacks
function lateHost(id) {
    const el = doc.createElement('div');
    el.setAttribute('wire:id', id);
    el.innerHTML = '<div data-picker-wait hidden data-state="loading" data-upload="0" data-t="{}"></div>';
    doc.body.appendChild(el);
    const finish = [];
    const error = [];
    const failure = [];
    let prevented = 0;
    const a = { name: 'openImagePicker', params: [], component: { el, $wire: host.$wire }, metadata: { island: { name: 'mediaPicker', mode: 'morph' } }, origin: null, cancel() {} };
    const run = () => guard({ action: a, onFinish: (cb) => finish.push(cb), onError: (cb) => error.push(cb), onFailure: (cb) => failure.push(cb) }, doc);
    return {
        el,
        frame: el.querySelector('[data-picker-wait]'),
        run,
        finish: () => finish.forEach((cb) => cb()),
        error: () => error.forEach((cb) => cb({ response: { status: 500 }, preventDefault: () => { prevented += 1; } })),
        failure: () => failure.forEach((cb) => cb({})),
        prevented: () => prevented,
    };
}
const settle = () => new Promise((resolve) => setImmediate(resolve));

test('a frame shown before its drawing arrived is drawn when it lands, a failure meanwhile included', async () => {
    let land;
    forgetDrawing(() => new Promise((resolve) => { land = resolve; }));
    const one = lateHost('late1');
    one.run();
    assert.equal(one.frame.hidden, false);
    assert.equal(one.frame.querySelector('[data-wait-close]'), null, 'nothing drawn yet');
    one.failure();
    one.finish();
    assert.equal(one.frame.dataset.state, 'failed');
    land(await import('../../resources/js/admin-picker-wait-frame.js'));
    await settle();
    assert.ok(one.frame.querySelector('[data-wait-close]'));
    assert.equal(doc.activeElement, one.frame.querySelector('[role="alert"] [data-wait-retry]'));
    one.el.remove();
});

test('a drawing that cannot be fetched leaves no empty backdrop: that turn goes on without the frame, the next asks again', async () => {
    forgetDrawing(() => Promise.reject(new Error('offline')));
    const one = lateHost('late2');
    one.run();
    await settle();
    assert.equal(one.frame.hidden, true, 'the empty backdrop is taken away');
    one.error();
    one.finish();
    assert.equal(one.prevented(), 0, 'Livewire says what went wrong, as without the frame');
    assert.equal(one.frame.hidden, true);

    forgetDrawing(() => import('../../resources/js/admin-picker-wait-frame.js'));
    const two = lateHost('late3');
    two.run();
    await settle();
    assert.equal(two.frame.hidden, false);
    assert.ok(two.frame.querySelector('[data-wait-close]'), 'fetched again and drawn');
    two.finish();
    assert.equal(two.frame.hidden, true);
    one.el.remove();
    two.el.remove();
    await loadDrawing();
});

test('a turn that fails before the drawing is in: an error answer is Livewire\'s to tell; a lost connection waits for the drawing, and if that never comes the frame goes', async () => {
    let refuse;
    forgetDrawing(() => new Promise((resolve, reject) => { refuse = reject; }));
    const one = lateHost('late4');
    one.run();
    one.error();
    one.finish();
    assert.equal(one.prevented(), 0);
    assert.equal(one.frame.hidden, true);

    const opener = doc.createElement('button');
    one.el.appendChild(opener);
    opener.focus();
    const two = lateHost('late5');
    two.run();
    two.failure();
    two.finish();
    assert.equal(two.frame.hidden, false);
    assert.equal(two.frame.dataset.state, 'failed');
    refuse(new Error('offline'));
    await settle();
    assert.equal(two.frame.hidden, true, 'never an empty backdrop left in the failed state');
    assert.equal(doc.activeElement, opener);
    one.el.remove();
    two.el.remove();
    forgetDrawing(() => import('../../resources/js/admin-picker-wait-frame.js'));
    await loadDrawing();
});
