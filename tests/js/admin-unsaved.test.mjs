// The shared unsaved-changes dialog (resources/js/admin-unsaved.js) in a DOM without a browser: when
// it asks, what each of its buttons does, and how text typed but not yet sent counts.
// `node --test tests/js/admin-unsaved.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://a.test/admin/settings/general', pretendToBeVisual: true });
globalThis.window = dom.window;
globalThis.document = dom.window.document;
window.HTMLCanvasElement.prototype.getContext = () => null; // no layout here: the row/stacked choice is tested through layoutOf
let factory = null;
const hooks = [];
window.Alpine = { data: (name, fn) => (name === 'bsUnsaved' ? (factory = fn) : null) };
const went = [];
window.Livewire = {
    navigate: (url) => went.push(url),
    hook: (name, cb) => {
        hooks.push(cb);
        return () => hooks.splice(hooks.indexOf(cb), 1);
    },
};
const { layoutOf, ORDER } = await import('../../resources/js/admin-unsaved.js');

const tick = () => new Promise((r) => setTimeout(r, 0));
const frame = () => new Promise((r) => window.requestAnimationFrame(() => r()));
let last = null;
// what Livewire hands a commit's `succeed`: the component drawn again, or an action that draws nothing
const drawn = { effects: { html: '<div></div>' } };
const notDrawn = { effects: { returns: [{}] } };

// A settings page with one .blur field, its count and the dialog; `wire` answers its server calls.
function page(count = 0, wire = {}) {
    if (last) {
        last.destroy();
    }
    went.length = 0;
    document.body.innerHTML = `<div wire:id="c1"><input id="f" wire:model.live.blur="form.phone"><a id="link" href="/elsewhere">x</a>
        <div id="root"><span id="count" data-unsaved-count="${count}"></span><div class="sx-ud" id="box"><div id="foot">
        <button data-ud="p">Lưu</button><button data-ud="s">Ở lại</button><button data-ud="x">Bỏ</button></div></div></div></div>`;
    const calls = [];
    const setCount = (n) => document.getElementById('count').setAttribute('data-unsaved-count', String(n));
    const c = factory({ save: 'save', discard: 'resetChanges', sections: ['/admin/settings/general', '/admin/settings/seo'] });
    c.$root = document.getElementById('root');
    c.$refs = { count: document.getElementById('count'), foot: document.getElementById('foot'), box: document.getElementById('box') };
    c.$nextTick = (fn) => fn();
    c.$wire = {
        $id: 'c1',
        save: async () => {
            calls.push('save');
            (wire.save || (() => setCount(0)))(setCount);
        },
        resetChanges: async () => {
            calls.push('resetChanges');
            setCount(0);
        },
        $commit: async () => {
            calls.push('$commit');
            if (wire.commit) {
                wire.commit(setCount);
            }
        },
    };
    c.init();
    last = c;

    return { c, calls, setCount };
}

// A wire:navigate link to `path`: true when it went through untouched.
async function navigate(path) {
    const passed = document.dispatchEvent(new window.CustomEvent('livewire:navigate', { cancelable: true, detail: { url: new URL(path, 'https://a.test'), history: false } }));
    await tick();

    return passed;
}

test('a page with nothing unsaved lets every link and the tab close through', async () => {
    const { c } = page(0);
    assert.equal(await navigate('/admin/settings/seo'), true);
    assert.equal(c.open, false);
    const e = new window.Event('beforeunload', { cancelable: true });
    window.dispatchEvent(e);
    assert.equal(e.defaultPrevented, false);
});

test('with changes, a link asks first: another settings section says so, any other page reads "rời đi"', async () => {
    const { c } = page(2);
    assert.equal(await navigate('/admin/settings/seo'), false);
    assert.equal(c.open, true);
    assert.equal(c.section, true);
    assert.equal(document.activeElement, document.querySelector('[data-ud="s"]'), 'the focus starts on Ở lại');
    c.stay();
    assert.equal(await navigate('/admin/posts'), false);
    assert.equal(c.open, true);
    assert.equal(c.section, false);
    assert.deepEqual(went, []);
    const e = new window.Event('beforeunload', { cancelable: true });
    window.dispatchEvent(e);
    assert.equal(e.defaultPrevented, true, 'closing the tab asks the browser’s question');
});

test('a page that gives its own sentence and save label shows them, read when the dialog opens', async () => {
    const { c } = page(1);
    const count = document.getElementById('count');
    count.setAttribute('data-unsaved-body', 'Thay đổi vừa rồi chưa kịp tự lưu.');
    count.setAttribute('data-unsaved-save', 'Lưu nháp và rời đi');
    assert.equal(await navigate('/admin/catalog'), false);
    assert.equal(c.body, 'Thay đổi vừa rồi chưa kịp tự lưu.');
    assert.equal(c.saveText, 'Lưu nháp và rời đi');
    c.stay();
    count.setAttribute('data-unsaved-save', 'Cập nhật và rời đi');   // published meanwhile: the label follows
    assert.equal(await navigate('/admin/catalog'), false);
    assert.equal(c.saveText, 'Cập nhật và rời đi');
    c.stay();
});

test('a link with its own words (another language version of the editor) is asked about in them, then goes there', async () => {
    const { c, calls } = page(1);
    const own = document.createElement('a');
    own.href = '/admin/settings/general?locale=en';
    own.setAttribute('data-ud-body', 'Bạn đang chuyển sang bản Tiếng Anh.');
    own.setAttribute('data-ud-save', 'Lưu rồi chuyển');
    own.setAttribute('data-ud-discard', 'Bỏ thay đổi và chuyển');
    document.body.appendChild(own);
    assert.equal(await navigate('/admin/settings/general?locale=en'), false, 'the same page in another language still asks');
    assert.equal(c.open, true);
    assert.equal(c.own, true);
    assert.equal(c.section, false);
    assert.equal(c.body, 'Bạn đang chuyển sang bản Tiếng Anh.');
    assert.equal(c.saveText, 'Lưu rồi chuyển');
    assert.equal(c.discardText, 'Bỏ thay đổi và chuyển');
    await c.saveGo();
    await tick();
    assert.deepEqual(calls, ['save']);
    assert.deepEqual(went.map((u) => String(u)), ['https://a.test/admin/settings/general?locale=en']);
    // a plain link afterwards reads the page's own words again
    page(1);
    assert.equal(await navigate('/admin/posts'), false);
    assert.equal(last.own, false);
    assert.equal(last.discardText, '');
    last.stay();
});

test('the focus goes back to the button of a popup closed meanwhile, when it came from a row inside it', async () => {
    const { c } = page(1);
    const host = document.createElement('div');
    host.innerHTML = '<button id="opener" aria-controls="pop">EN</button><div id="pop"><a id="row" href="/x?locale=ja">ja</a></div>';
    document.body.appendChild(host);
    const row = document.getElementById('row');
    row.focus();
    assert.equal(await navigate('/admin/posts'), false);
    document.getElementById('pop').style.display = 'none'; // the panel closed under the dialog
    c.stay();
    assert.equal(document.activeElement, document.getElementById('opener'));
});

test('a link to the section already open does nothing', async () => {
    const { c } = page(1);
    assert.equal(await navigate('/admin/settings/general'), false);
    assert.equal(c.open, false);
    assert.deepEqual(went, []);
});

test('Ở lại, Escape and the backdrop keep the page and put the focus back', async () => {
    const { c } = page(1);
    const link = document.getElementById('link');
    link.focus();
    await navigate('/admin/posts');
    assert.equal(c.open, true);
    c.key(new window.KeyboardEvent('keydown', { key: 'Escape', cancelable: true }));
    assert.equal(c.open, false);
    assert.equal(document.activeElement, link);
    assert.deepEqual(went, []);
});

test('Tab stays inside the dialog', async () => {
    const { c } = page(1);
    await navigate('/admin/posts');
    const box = document.getElementById('box');
    const [first, , lastBtn] = box.querySelectorAll('button');
    lastBtn.focus();
    const tab = new window.KeyboardEvent('keydown', { key: 'Tab', cancelable: true });
    c.key(tab);
    assert.equal(tab.defaultPrevented, true);
    assert.equal(document.activeElement, first);
    const back = new window.KeyboardEvent('keydown', { key: 'Tab', shiftKey: true, cancelable: true });
    c.key(back);
    assert.equal(document.activeElement, lastBtn);
    // focus fallen to the page (a click on the dialog's text): Tab comes back into the dialog
    document.body.focus();
    document.activeElement.blur();
    c.key(new window.KeyboardEvent('keydown', { key: 'Tab', cancelable: true }));
    assert.equal(document.activeElement, first);
    // a closed dialog leaves keys alone
    c.stay();
    const esc = new window.KeyboardEvent('keydown', { key: 'Escape', cancelable: true });
    c.key(esc);
    assert.equal(esc.defaultPrevented, false);
});

test('"Lưu và …" saves, then goes on once nothing is unsaved', async () => {
    const { c, calls } = page(1);
    await navigate('/admin/settings/seo');
    await c.saveGo();
    assert.deepEqual(calls, ['save']);
    assert.equal(c.open, false);
    assert.deepEqual(went, ['https://a.test/admin/settings/seo']);
});

test('a page with no save to offer is asked about without one, read when the dialog opens', async () => {
    const { c, calls } = page(1);
    document.getElementById('count').setAttribute('data-unsaved-nosave', '');
    await navigate('/elsewhere');
    assert.equal(c.open, true);
    assert.equal(c.nosave, true);
    await c.saveGo();
    assert.deepEqual(calls.filter((call) => call === 'save'), []);
    assert.equal(c.open, true);
    c.stay();
    document.getElementById('count').removeAttribute('data-unsaved-nosave');
    await navigate('/elsewhere');
    assert.equal(c.nosave, false);
});

test('a save that fails stays on the page with its errors and the typed text', async () => {
    const { c, calls } = page(1, {
        save: () => document.getElementById('f').setAttribute('aria-invalid', 'true'),
    });
    const field = document.getElementById('f');
    field.value = 'typed';
    await navigate('/admin/posts');
    await c.saveGo();
    await frame();
    assert.deepEqual(calls, ['save']);
    assert.equal(c.open, false);
    assert.deepEqual(went, []);
    assert.equal(field.value, 'typed');
    // a save refused without a field in error (the settings were busy) stays too
    const busy = page(1, { save: () => {} });
    await navigate('/admin/posts');
    await busy.c.saveGo();
    assert.deepEqual(went, []);
});

test('"Bỏ thay đổi và …" drops the draft through the page, then goes', async () => {
    const { c, calls } = page(3);
    await navigate('/admin/posts');
    await c.discardGo();
    assert.deepEqual(calls, ['resetChanges']);
    assert.deepEqual(went, ['https://a.test/admin/posts']);
});

test('text typed but not yet sent counts: the draft is sent first and the count decides', async () => {
    const reverted = page(0);
    const f = document.getElementById('f');
    f.focus();
    f.dispatchEvent(new window.Event('input', { bubbles: true }));
    assert.equal(reverted.c.dirty(), true);
    const e = new window.Event('beforeunload', { cancelable: true });
    window.dispatchEvent(e);
    assert.equal(e.defaultPrevented, true);
    // the text typed matches what was saved: no question, the link goes on
    assert.equal(await navigate('/admin/posts'), false);
    await tick();
    assert.deepEqual(reverted.calls, ['$commit']);
    assert.equal(reverted.c.open, false);
    assert.deepEqual(went, ['https://a.test/admin/posts']);

    const changed = page(0, { commit: (setCount) => setCount(1) });
    const g = document.getElementById('f');
    g.focus();
    g.dispatchEvent(new window.Event('input', { bubbles: true }));
    await navigate('/admin/posts');
    await tick();
    assert.equal(changed.c.open, true);
    assert.deepEqual(went, []);
});

test('typed text whose send fails asks instead of leaving: the text stays', async () => {
    const lost = page(0, { commit: () => { throw new Error('offline'); } });
    const f = document.getElementById('f');
    f.focus();
    f.dispatchEvent(new window.Event('input', { bubbles: true }));
    await navigate('/admin/posts');
    await tick();
    assert.deepEqual(lost.calls, ['$commit']);
    assert.equal(lost.c.open, true);
    assert.deepEqual(went, []);
});

test('a round trip that carried the typed text clears it; one sent while the field is still being typed in does not', () => {
    const { c } = page(0);
    const f = document.getElementById('f');
    f.focus();
    f.dispatchEvent(new window.Event('input', { bubbles: true }));
    const commit = () => hooks.forEach((h) => h({ component: { id: 'c1' }, succeed: (cb) => cb(drawn) }));
    commit();
    assert.equal(c.dirty(), true, 'the .blur field still holds the focus: not sent yet');
    f.blur();
    commit();
    assert.equal(c.dirty(), false);
    // another component's round trip changes nothing
    f.focus();
    f.dispatchEvent(new window.Event('input', { bubbles: true }));
    f.blur();
    hooks.forEach((h) => h({ component: { id: 'other' }, succeed: (cb) => cb(drawn) }));
    assert.equal(c.dirty(), true);
});

test('a round trip that draws nothing leaves the typed text unsaved: leaving still asks', async () => {
    const { c, calls } = page(0, { commit: (setCount) => setCount(1) });
    const f = document.getElementById('f');
    f.focus();
    f.dispatchEvent(new window.Event('input', { bubbles: true }));
    f.blur();
    hooks.forEach((h) => h({ component: { id: 'c1' }, succeed: (cb) => cb(notDrawn) }));
    assert.equal(c.dirty(), true);
    assert.equal(await navigate('/admin/posts'), false);
    await tick();
    assert.deepEqual(calls, ['$commit']);
    assert.equal(c.open, true, 'the server counts the text as unsaved');
    c.stay();
});

test('the page hears that leaving is asked for before the typed text is sent, then how it ended', async () => {
    const heard = [];
    const hear = (e) => heard.push(e.detail);
    window.addEventListener('bs-unsaved-question', hear);
    const refused = { save: () => {} }; // the count stays: nothing was saved
    for (const [wire, press, ended] of [[{}, 'stay', 'stay'], [{}, 'saveGo', 'leave'], [refused, 'saveGo', 'stay'], [{}, 'discardGo', 'leave']]) {
        heard.length = 0;
        const { c } = page(1, wire);
        await navigate('/admin/posts');
        assert.deepEqual(heard, ['ask']);
        await c[press]();
        assert.deepEqual(heard, ['ask', ended], press);
    }
    // typed text that turns out to be nothing new: heard before it is sent, and nothing is asked
    heard.length = 0;
    const { calls } = page(0, { commit: () => calls.push('heard ' + heard.join()) });
    document.getElementById('f').dispatchEvent(new window.Event('input', { bubbles: true }));
    await navigate('/admin/posts');
    await tick();
    assert.deepEqual(calls, ['$commit', 'heard ask']);
    assert.deepEqual(heard, ['ask', 'leave']);
    window.removeEventListener('bs-unsaved-question', hear);
});

test('a round trip that sends the focused field\'s text (Enter pressed "Lưu" in it) clears it too', () => {
    const { c } = page(0);
    const f = document.getElementById('f');
    const name = f.getAttribute([...f.attributes].find((a) => a.name.startsWith('wire:model')).name);
    f.focus();
    f.dispatchEvent(new window.Event('input', { bubbles: true }));
    const commit = (updates) => hooks.forEach((h) => h({ component: { id: 'c1' }, commit: { updates, calls: [] }, succeed: (cb) => cb(drawn) }));
    commit({ other: 'x' });
    assert.equal(c.dirty(), true, 'another field\'s value: this one is still unsent');
    commit({ [name]: 'typed' });
    assert.equal(c.dirty(), false);
    // typed again after the round trip left: changed again
    f.dispatchEvent(new window.Event('input', { bubbles: true }));
    assert.equal(c.dirty(), true);
});

test('typed text not yet sent marks the root data-typed (a settings save bar on a phone shows then), cleared with it', () => {
    const { c } = page(0);
    const root = document.getElementById('root');
    const f = document.getElementById('f');
    assert.equal(root.hasAttribute('data-typed'), false, 'nothing typed: a clean save bar may hide on a phone');
    f.focus();
    f.dispatchEvent(new window.Event('input', { bubbles: true }));
    assert.equal(root.hasAttribute('data-typed'), true);
    f.blur();
    hooks.forEach((h) => h({ component: { id: 'c1' }, succeed: (cb) => cb(drawn) }));
    assert.equal(c.dirty(), false);
    assert.equal(root.hasAttribute('data-typed'), false, 'the round trip carried it: the server count decides again');
});

test('typing in an embedded block that guards its own words ([data-unsaved-skip]) is not the page\'s change', () => {
    const { c } = page(0);
    const root = document.getElementById('root');
    const block = document.createElement('section');
    block.setAttribute('data-unsaved-skip', '');
    block.innerHTML = '<div wire:id="c2"><input id="g" wire:model.blur="text.vi.title"></div>';
    document.querySelector('[wire\\:id="c1"]').appendChild(block);
    const g = document.getElementById('g');
    g.focus();
    g.dispatchEvent(new window.Event('input', { bubbles: true }));
    assert.equal(c.dirty(), false);
    assert.equal(root.hasAttribute('data-typed'), false, 'the page\'s save bar stays as the server drew it');
    // the page's own field still counts
    document.getElementById('f').dispatchEvent(new window.Event('input', { bubbles: true }));
    assert.equal(c.dirty(), true);
});

test('taken off with the page: no guard is left behind', async () => {
    const { c } = page(1);
    c.destroy();
    last = null;
    assert.equal(await navigate('/admin/posts'), true);
    assert.equal(hooks.length, 0);
});

test('once the record is gone (moved to the Trash from the editor), leaving asks nothing', async () => {
    const { c } = page(2);
    window.dispatchEvent(new window.CustomEvent('admin-editor-leave'));
    assert.equal(await navigate('/admin/content?section=posts'), true);
    assert.equal(c.open, false);
    const e = new window.Event('beforeunload', { cancelable: true });
    window.dispatchEvent(e);
    assert.equal(e.defaultPrevented, false);
    // the list could not be opened and the member stays: what is typed from now on is guarded again
    window.dispatchEvent(new window.CustomEvent('bs-nav-stay'));
    assert.equal(await navigate('/admin/content?section=posts'), false);
    // another page's guard is its own: a fresh one asks again
    page(1);
    assert.equal(await navigate('/admin/posts'), false);
});

test('the buttons sit on one row only when all three fit; otherwise stacked, the main one first', () => {
    assert.equal(layoutOf(520, [150, 70, 200]), 'row');
    assert.equal(layoutOf(400, [150, 70, 200]), 'col');
    assert.equal(layoutOf(0, [150, 70, 200]), null);
    assert.deepEqual(ORDER.row, ['x', 's', 'p']);
    assert.deepEqual(ORDER.col, ['p', 's', 'x']);
});

test('leaving twice while the first leave is still sending the typed text sends once and goes once', async () => {
    const { c, calls } = page(0);
    let release = () => {};
    c.$wire.$commit = () => {
        calls.push('$commit');

        return new Promise((r) => {
            release = r;
        });
    };
    c.$wire.$commit.bind(c);
    document.getElementById('f').dispatchEvent(new window.Event('input', { bubbles: true }));
    let gone = 0;
    const first = c.ask(() => gone++);
    const second = c.ask(() => gone++);
    release();
    await Promise.all([first, second]);
    assert.deepEqual(calls.filter((x) => x === '$commit'), ['$commit']);
    assert.equal(gone, 1);
});
