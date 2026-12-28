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
const { guardLeave } = await import('../../resources/js/admin-leave.js');

const PREVIEW = 'https://a.test/admin/settings/integrations/consent-preview?locale=vi';
const tick = () => new Promise((r) => setTimeout(r, 0));
let last = null;

// The block with one field. `wire` stands for Livewire's: the form's words now, those of the last good
// answer, and sends (a commit, keepDrafts()) that the test answers itself (done: the words it carried come back; fail).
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
    const send = (name) => {
        calls.push(name);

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
    };
    const wire = {
        $dirty: (name) => {
            assert.equal(name, 'text');

            return s.words !== s.answered;
        },
        $commit: () => send('$commit'),
        keepDrafts: () => send('keepDrafts'),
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

/** A click on the preview link (type auxclick: with another button), with window.open recorded: what it opened and whether the link itself ran. */
function preview({ blocked = false, type = 'click', button = 0 } = {}) {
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
    document.addEventListener(type, end, { once: true });
    document.getElementById('word').dispatchEvent(new window.MouseEvent(type, { bubbles: true, cancelable: true, button }));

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
    assert.deepEqual(b.calls, ['$commit', 'keepDrafts']);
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

test('the preview is a plain link when nothing is changed', () => {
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
    // never assert.equal on a window: when red it prints the whole jsdom window and eats the memory
    assert.ok(opened[0].opener === null);
    assert.equal(opened[0].url, null, 'not before the words are sent');
    await b.sends[0].done();
    assert.equal(opened[0].url, PREVIEW);
    assert.equal(opened[0].closed, false);
});

test('changed words sent long ago are kept again before the preview loads: a draft expires, or another tab replaces it', async () => {
    const b = block();
    b.type('mới');
    b.c.$wire.$commit();
    await b.sends[0].done();
    const { opened, plain } = preview();
    assert.equal(plain, false);
    assert.deepEqual(b.calls, ['$commit', 'keepDrafts']);
    assert.equal(opened[0].url, null);
    await b.sends[1].done();
    assert.equal(opened[0].url, PREVIEW);
});

test('a middle click on the preview waits for the words too; a right click is left to the browser', async () => {
    const b = block();
    b.type('mới');
    assert.equal(preview({ type: 'auxclick', button: 2 }).plain, true);
    assert.deepEqual(b.calls, []);
    const { opened, plain } = preview({ type: 'auxclick', button: 1 });
    assert.equal(plain, false);
    assert.equal(opened.length, 1);
    await b.sends[0].done();
    assert.equal(opened[0].url, PREVIEW);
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

// The page around the block guards its own words too: `page.on` while they are unsaved, page.asked the
// go() of each question it put. window.Livewire.navigate() sends the event again, as Livewire's does, and
// `through` holds what no guard stopped.
async function withPage(run, { pageFirst = false } = {}) {
    const page = { on: true, asked: [] };
    const guard = () => guardLeave({ dirty: () => page.on, ask: (go) => page.asked.push(go) });
    const before = window.Livewire.navigate;
    const through = [];
    window.Livewire.navigate = (url) => {
        if (document.dispatchEvent(new window.CustomEvent('livewire:navigate', { cancelable: true, detail: { url: new URL(url), history: false } }))) {
            through.push(url);
        }
    };
    let off = pageFirst ? guard() : null;
    const b = block();
    off ??= guard();
    b.type('mới');
    b.c.$wire.$commit();
    await b.sends[0].done();
    try {
        await run({ b, page, through });
    } finally {
        off();
        window.Livewire.navigate = before;
    }
}

test('the page and the block both unsaved: one question at a time, and the page is left after both', async () => {
    await withPage(async ({ b, page, through }) => {
        assert.equal(await navigate(), false);
        assert.deepEqual([b.asked.length, page.asked.length], [1, 0], '«Ở lại» in the first: the second is never asked');
        b.answer(true);
        await navigate();
        assert.deepEqual([b.asked.length, page.asked.length], [2, 1]);
        assert.deepEqual(through, []);
        page.on = false;
        page.asked[0]();
        assert.deepEqual(through, ['https://a.test/admin/posts']);
        assert.equal(closing(), false);
    });
});

test('«Bỏ thay đổi» in the block, «Ở lại» on the page: the block still guards what is typed next', async () => {
    await withPage(async ({ b, page, through }) => {
        b.answer(true);
        await navigate();
        assert.equal(page.asked.length, 1); // and left unanswered: the page stays open
        page.on = false;
        b.type('gõ thêm');
        assert.equal(closing(), true);
        b.answer(false);
        assert.equal(await navigate(), false);
        await b.sends[1].done();
        assert.equal(b.asked.length, 2);
        assert.deepEqual(through, []);
    });
});

test('the page asked first, «Ở lại» in the block: the page still guards what is typed next', async () => {
    await withPage(async ({ b, page, through }) => {
        await navigate();
        assert.deepEqual([b.asked.length, page.asked.length], [0, 1]);
        page.on = false;
        page.asked[0]();
        await tick();
        assert.equal(b.asked.length, 1); // «Ở lại»
        page.on = true;
        await navigate();
        assert.deepEqual([b.asked.length, page.asked.length], [1, 2]);
        assert.deepEqual(through, []);
    }, { pageFirst: true });
});

// Two bare guards, each holding unsaved words while g.on; g.asked holds the go() of each of its questions,
// and arrived() counts the links no guard stopped.
function twoGuards(run) {
    last?.destroy(); // the block of the test before listens too
    const before = window.Livewire.navigate;
    let through = 0;
    const link = (url) => {
        if (document.dispatchEvent(new window.CustomEvent('livewire:navigate', { cancelable: true, detail: { url: new URL(url), history: false } }))) {
            through++;
        }
    };
    window.Livewire.navigate = link;
    const guards = [0, 1].map(() => {
        const g = { on: true, asked: [] };
        g.off = guardLeave({ dirty: () => g.on, ask: (go) => g.asked.push(go) });

        return g;
    });
    try {
        run({ a: guards[0], b: guards[1], link, seen: () => [guards[0].asked.length, guards[1].asked.length, through] });
    } finally {
        guards.forEach((g) => g.off());
        window.Livewire.navigate = before;
    }
}

for (const [name, aFails, bFails] of [['both fail', true, true], ['the first fails', true, false], ['the second fails', false, true]]) {
    test(`two guards whose words could not be dropped (${name}): each asks once, the page is left`, () => {
        twoGuards(({ a, b, link, seen }) => {
            link('https://a.test/admin/posts');
            a.on = aFails;
            a.asked[0]();
            assert.deepEqual(seen(), [1, 1, 0]);
            assert.equal(closing(), true); // the second one may still keep the page
            b.on = bFails;
            b.asked[0]();
            assert.deepEqual(seen(), [1, 1, 1]);
            assert.equal(closing(), false);
        });
    });
}

test('a guard that let one click through asks again at the next one', () => {
    twoGuards(({ a, b, link, seen }) => {
        link('https://a.test/admin/posts');
        a.on = false;
        a.asked[0](); // and «Ở lại» in the second: the page stays open
        link('https://a.test/admin/media');
        assert.deepEqual(seen(), [1, 2, 0]);
        a.on = true; // typed while the second one asks
        b.on = false;
        b.asked[1]();
        assert.deepEqual(seen(), [2, 2, 0]);
    });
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

test('a guard that let the member go asks again once the page could not be opened and they stay', () => {
    last?.destroy();
    last = null;
    let asked = 0;
    const off = guardLeave({ dirty: () => true, ask: (go) => (asked += 1, go()), navigate: () => {} });
    const leave = () => {
        const e = new window.CustomEvent('livewire:navigate', { cancelable: true, detail: { url: new URL('https://a.test/admin/content') } });
        document.dispatchEvent(e);
        return e.defaultPrevented;
    };
    const closing = () => {
        const e = new window.Event('beforeunload', { cancelable: true });
        window.dispatchEvent(e);
        return e.defaultPrevented;
    };
    assert.equal(leave(), true);
    assert.equal(leave(), false, 'the retry is not asked about again');
    assert.equal(closing(), false);

    window.dispatchEvent(new window.CustomEvent('bs-nav-stay'));
    assert.equal(closing(), true);
    assert.equal(leave(), true);
    assert.equal(asked, 2);
    off();
    window.dispatchEvent(new window.CustomEvent('bs-nav-stay'));
    assert.equal(closing(), false, 'a guard taken off stays off');
});
