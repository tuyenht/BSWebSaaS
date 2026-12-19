// The cookie notice block's leave guard and preview link (resources/js/admin-consent-notice.js) in a DOM
// without a browser: words typed but not yet carried by a good round trip count as changed, leaving
// sends them before it asks, and the preview opens only after they are sent.
// `node --test tests/js/admin-consent-notice.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://a.test/admin/settings/integrations', pretendToBeVisual: true });
globalThis.window = dom.window;
globalThis.document = dom.window.document;
const went = [];
window.Livewire = { navigate: (url) => went.push(url) };
const { consentLeave } = await import('../../resources/js/admin-consent-notice.js');

const PREVIEW = 'https://a.test/admin/settings/integrations/consent-preview?locale=vi';
const tick = () => new Promise((r) => setTimeout(r, 0));
let last = null;

// The block with one field. `wire` stands for Livewire's: the form's words now, those of the last good
// answer, and commits that the test answers itself (done: the words it carried come back; fail).
function block({ published = '' } = {}) {
    last?.destroy();
    went.length = 0;
    document.body.innerHTML = `<section wire:id="c1"><div id="root"><span data-cn-dirty="0" data-cn-body="Bạn đã sửa Tiếng Việt."></span></div>
        <a id="preview" data-cn-preview href="${PREVIEW}" target="_blank"><span id="word">Xem trước</span></a></section>`;
    const span = document.querySelector('[data-cn-dirty]');
    const calls = [];
    const sends = [];
    const s = { words: published, answered: published };
    const draw = () => span.setAttribute('data-cn-dirty', s.answered.trim() === published ? '0' : '1');
    const wire = {
        $dirty: (name) => {
            assert.equal(name, 'text');

            return s.words !== s.answered;
        },
        $commit: () => {
            calls.push('$commit');

            return new Promise((resolve, reject) => {
                const carried = s.words;
                sends.push({
                    done: async () => {
                        s.answered = carried;
                        draw();
                        resolve();
                        await tick();
                    },
                    fail: async () => {
                        reject({ status: 500 });
                        await tick();
                    },
                });
            });
        },
        discard: async () => {
            calls.push('discard');
            s.words = s.answered = published;
            draw();
        },
    };
    const asked = [];
    let answer = false;
    window.bsConfirm = async (opts) => {
        asked.push(opts);

        return answer;
    };
    const c = consentLeave({ title: 'Rời trang?', discard: 'Bỏ thay đổi', stay: 'Ở lại' });
    c.$el = document.getElementById('root');
    c.$wire = wire;
    c.init();
    last = c;

    return { c, calls, sends, asked, type: (w) => (s.words = w), answer: (a) => (answer = a) };
}

/** A wire:navigate link: true when it went through untouched. */
async function navigate() {
    const passed = document.dispatchEvent(new window.CustomEvent('livewire:navigate', { cancelable: true, detail: { url: new URL('https://a.test/admin/posts'), history: false } }));
    await tick();

    return passed;
}

function closing() {
    const e = new window.Event('beforeunload', { cancelable: true });
    window.dispatchEvent(e);

    return e.defaultPrevented;
}

/** A click on the preview link, with window.open recorded: what it opened and whether the link itself ran. */
function preview({ blocked = false } = {}) {
    const opened = [];
    window.open = (...args) => {
        const tab = { args, opener: window, url: null, closed: false, location: { replace: (u) => (tab.url = u) }, close: () => (tab.closed = true) };
        opened.push(tab);

        return blocked ? null : tab;
    };
    let plain = false;
    // last in line: whether the browser would follow the link itself (jsdom opens nothing)
    const end = (e) => {
        plain = !e.defaultPrevented;
        e.preventDefault();
    };
    document.addEventListener('click', end, { once: true });
    document.getElementById('word').dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true }));

    return { opened, plain };
}

test('nothing typed: links and the tab close through, nothing is sent', async () => {
    const b = block();
    assert.equal(await navigate(), true);
    assert.equal(closing(), false);
    assert.deepEqual(b.calls, []);
});

test('typed words not sent yet: closing asks the browser’s question, a link sends them and then asks', async () => {
    const b = block();
    b.type('mới');
    assert.equal(closing(), true);
    assert.equal(await navigate(), false);
    assert.deepEqual(b.calls, ['$commit']);
    assert.equal(b.asked.length, 0, 'not before the answer is back');
    await b.sends[0].done();
    assert.equal(b.asked.length, 1);
    assert.equal(b.asked[0].text, 'Bạn đã sửa Tiếng Việt.');
    assert.equal(b.asked[0].focusCancel, true);
    assert.deepEqual(went, [], '«Ở lại» keeps the page');
    assert.equal(closing(), true, 'and the words are still guarded');
});

test('«Bỏ thay đổi» drops the words on the server, then goes', async () => {
    const b = block();
    b.type('mới');
    b.answer(true);
    await navigate();
    await b.sends[0].done();
    assert.deepEqual(b.calls, ['$commit', 'discard']);
    assert.deepEqual(went, ['https://a.test/admin/posts']);
});

test('words the server reads as no change leave without a question', async () => {
    const b = block({ published: 'A' });
    b.type('A ');
    assert.equal(await navigate(), false);
    await b.sends[0].done();
    assert.equal(b.asked.length, 0);
    assert.deepEqual(went, ['https://a.test/admin/posts']);
});

test('a send that fails keeps the words guarded: the link asks, closing asks', async () => {
    const b = block();
    b.type('mới');
    await navigate();
    await b.sends[0].fail();
    assert.equal(b.asked.length, 1);
    assert.deepEqual(went, []);
    assert.equal(closing(), true);
    // later, a send that comes back well carries them
    await navigate();
    await b.sends[1].done();
    assert.equal(b.asked.length, 2);
});

test('words typed while a send is on its way stay unsent when it comes back', async () => {
    const b = block();
    b.type('một');
    b.c.$wire.$commit(); // the field's own send on leaving it
    b.type('một hai');
    await b.sends[0].done();
    assert.equal(closing(), true);
    assert.equal(preview().plain, false, 'the preview sends them first too');
    assert.deepEqual(b.calls, ['$commit', '$commit']);
});

test('a second click on a link while the first one waits asks once', async () => {
    const b = block();
    b.type('mới');
    await navigate();
    assert.equal(await navigate(), false);
    await b.sends[0].done();
    assert.deepEqual(b.calls, ['$commit']);
    assert.equal(b.asked.length, 1);
});

test('the preview is a plain link when every word is sent', () => {
    const b = block();
    const { opened, plain } = preview();
    assert.equal(plain, true);
    assert.equal(opened.length, 0);
    assert.deepEqual(b.calls, []);
});

test('the preview with unsent words opens its tab in the click, cut from this page, and loads once they are sent', async () => {
    const b = block();
    b.type('mới');
    const { opened, plain } = preview();
    assert.equal(plain, false);
    assert.equal(opened.length, 1, 'opened inside the click');
    assert.equal(opened[0].opener, null);
    assert.equal(opened[0].url, null, 'not before the words are sent');
    await b.sends[0].done();
    assert.equal(opened[0].url, PREVIEW);
    assert.equal(opened[0].closed, false);
});

test('the preview opens nothing when the words could not be sent, and they stay guarded', async () => {
    const b = block();
    b.type('mới');
    const { opened } = preview();
    await b.sends[0].fail();
    assert.equal(opened[0].url, null);
    assert.equal(opened[0].closed, true);
    assert.equal(closing(), true);
});

test('a browser that blocks the empty tab still gets the preview after the send, never with older words', async () => {
    const b = block();
    b.type('mới');
    const { opened } = preview({ blocked: true });
    await b.sends[0].done();
    assert.deepEqual(opened.map((t) => t.args), [['', '_blank'], [PREVIEW, '_blank', 'noopener']]);
});

test('taken off with the page: neither the guard nor the preview listens any more', async () => {
    const b = block();
    b.type('mới');
    b.c.destroy();
    last = null;
    assert.equal(await navigate(), true);
    assert.equal(closing(), false);
    assert.equal(preview().plain, true);
    assert.deepEqual(b.calls, []);
});
