// The lead form's offline line (resources/js/sf-lead-form.js), in a DOM without a browser: a send made while
// the device is offline stays on the page, keeps what was typed and shows the hidden line as an alert, before
// any other submit listener (the anti-spam check's) runs; online, the send goes on and the line hides again.
// A browser that says offline on a connected device costs nothing: one question, and the send goes out.
// `node --test tests/js/sf-lead-form.test.mjs`.
import assert from 'node:assert/strict';
import { mock, test } from 'node:test';
import { JSDOM } from 'jsdom';

// the script's own wait only: time passes when a test says so
mock.timers.enable({ apis: ['setTimeout'] });

const page = `<section class="lead-form" id="lf-contact"><form class="lead-form__form" method="POST" action="/forms/contact" novalidate>
    <input id="name" name="name" value="Lan">
    <div class="lead-form__fail" id="lf-contact--failed" role="alert" hidden><button type="submit" id="retry" class="lead-form__fail-retry">Thử lại</button></div>
    <div class="lead-form__actions"><button type="submit" id="send" class="lead-form__submit">Gửi liên hệ</button></div>
    <p class="lead-form__live" aria-live="polite" data-sending="Đang gửi…"></p>
    <div class="lead-form__alert" id="lf-contact--offline" hidden><p>Mạng đang chập chờn</p><button type="submit" id="again" class="lead-form__retry">Gửi lại</button></div>
</form>
<form id="other"><button type="submit" id="other-send">Gửi</button></form></section>`;

let load = 0;
// the line itself: no network, unless a test says otherwise
const NO_LINE = async () => {
    throw new TypeError('Failed to fetch');
};
let asked = [];
const settle = () => new Promise((go) => setImmediate(go));
async function start(online, line = NO_LINE) {
    asked = [];
    globalThis.fetch = (url, init) => {
        asked.push({ url: String(url), ...init });
        return line();
    };
    const dom = new JSDOM(`<!doctype html><html><body>${page}</body></html>`, { url: 'https://mau.test/lien-he' });
    const w = dom.window;
    Object.defineProperty(w.navigator, 'onLine', { get: () => online.value, configurable: true });
    for (const name of ['window', 'document', 'navigator']) {
        Object.defineProperty(globalThis, name, { value: name === 'window' ? w : w[name], configurable: true, writable: true });
    }
    // jsdom lays nothing out: which elements were brought into view, in order
    const shown = [];
    w.Element.prototype.scrollIntoView = function () {
        shown.push(this.id);
    };
    load += 1;
    await import(`../../resources/js/sf-lead-form.js?run=${load}`);
    // A listener added after the script, like the anti-spam check's, and the browser's own send (the default).
    const later = [];
    const sent = [];
    w.document.addEventListener('submit', (e) => later.push(e.target.id || e.target.className));
    // on window, after the script's own window listener, as the browser's send comes after every listener
    w.addEventListener('submit', (e) => {
        if (!e.defaultPrevented) {
            sent.push(e.target.id || e.target.className);
        }
        e.preventDefault(); // jsdom cannot send a form
    });
    const submit = (id) => w.document.getElementById(id).click();

    return { doc: w.document, later, sent, shown, submit };
}

test('offline, the send stays on the page, keeps what was typed and shows the line as an alert', async () => {
    const online = { value: false };
    const { doc, later, sent, submit } = await start(online);
    const note = doc.getElementById('lf-contact--offline');

    submit('send');
    assert.equal(note.hidden, true, 'nothing is said before the answer');
    await settle();
    assert.equal(note.hidden, false);
    assert.equal(note.getAttribute('role'), 'alert');
    assert.equal(doc.getElementById('name').value, 'Lan');
    assert.deepEqual(sent, [], 'nothing left the page');
    assert.deepEqual(later, [], 'the anti-spam check never started on an offline send');

    online.value = true;
    submit('again');
    assert.equal(note.hidden, true);
    assert.deepEqual(sent, ['lead-form__form']);
});

test('online, the send goes on untouched and the line stays hidden', async () => {
    const { doc, later, sent, submit } = await start({ value: true });

    submit('send');
    assert.equal(doc.getElementById('lf-contact--offline').hidden, true);
    assert.deepEqual(sent, ['lead-form__form']);
    assert.deepEqual(later, ['lead-form__form']);
    assert.deepEqual(asked, [], 'no question while the browser says online');
});

test('the browser says offline on a connected device: the send goes out by itself, once, and the line never shows', async () => {
    const { doc, later, sent, submit } = await start({ value: false }, async () => ({ ok: true }));
    const by = [];
    doc.defaultView.addEventListener('submit', (e) => by.push(e.submitter?.id));

    submit('send');
    submit('send');
    assert.deepEqual(later, [], 'the anti-spam check waits for the answer too');
    await settle();
    assert.equal(asked.length, 1, 'a second press asks nothing more');
    assert.deepEqual([asked[0].method, asked[0].mode, asked[0].credentials, asked[0].cache], ['HEAD', 'no-cors', 'omit', 'no-store']);
    assert.match(asked[0].url, /sf-lead-form\.js/);
    assert.deepEqual(sent, ['lead-form__form']);
    assert.equal(by.at(-1), 'send', 'with the button that was pressed');
    assert.equal(doc.getElementById('lf-contact--offline').hidden, true);
    assert.equal(state(doc).label, 'Đang gửi…');
});

test('the anti-spam check\'s own resend is not asked about again within a minute, and is after it', async () => {
    let clock = 1000;
    const { doc, sent, submit } = await start({ value: false }, async () => ({ ok: true }));
    const now = mock.method(performance, 'now', () => clock);
    let answered = false;
    doc.addEventListener('submit', (e) => {
        if (!answered) {
            e.preventDefault();
        }
    });

    submit('send');
    await settle();
    assert.deepEqual([asked.length, sent], [1, []]);
    answered = true;
    clock += 15000;
    doc.querySelector('.lead-form__form').requestSubmit();
    assert.deepEqual([asked.length, sent], [1, ['lead-form__form']]);
    doc.defaultView.dispatchEvent(new doc.defaultView.Event('pageshow'));
    clock += 60000;
    submit('send');
    await settle();
    assert.equal(asked.length, 2);
    now.mock.restore();
});

test('a question with no answer shows the line after three seconds, and the form is free again', async () => {
    const { doc, sent, submit } = await start({ value: false }, () => new Promise(() => {}));

    submit('send');
    mock.timers.tick(2999);
    await settle();
    assert.equal(doc.getElementById('lf-contact--offline').hidden, true);
    mock.timers.tick(1);
    await settle();
    assert.equal(doc.getElementById('lf-contact--offline').hidden, false);
    assert.deepEqual(sent, []);
    submit('again');
    assert.deepEqual(sent, ['lead-form__form']);
});

// a question the test answers itself
const later = () => {
    const held = {};
    held.line = () => new Promise((yes, no) => Object.assign(held, { yes, no }));
    return held;
};

test('a later press that went out ends the question: its answer sends nothing more and shows no line', async () => {
    for (const answer of ['yes', 'no']) {
        const online = { value: false };
        const question = later();
        const { doc, sent, submit } = await start(online, question.line);

        submit('send');
        online.value = true;
        submit('send');
        assert.deepEqual(sent, ['lead-form__form']);
        doc.defaultView.dispatchEvent(new doc.defaultView.Event('pageshow')); // Back from the thank-you page
        online.value = false;
        question[answer]();
        await settle();
        assert.deepEqual(sent, ['lead-form__form'], answer);
        assert.equal(doc.getElementById('lf-contact--offline').hidden, true, answer);
    }
});

test('a page left in the middle of the question sends nothing when it comes back, and its line says so', async () => {
    const question = later();
    const { doc, sent, submit } = await start({ value: false }, question.line);

    submit('send');
    doc.defaultView.dispatchEvent(new doc.defaultView.Event('pagehide'));
    doc.defaultView.dispatchEvent(new doc.defaultView.Event('pageshow'));
    question.yes();
    await settle();
    assert.deepEqual(sent, []);
    assert.equal(doc.getElementById('lf-contact--offline').hidden, false);
    assert.equal(doc.getElementById('send').hasAttribute('aria-busy'), false);
    submit('again');
    assert.deepEqual(sent, ['lead-form__form']);
});

test('the line that comes after the question leaves a visitor who is typing again where they are', async () => {
    const question = later();
    const { doc, submit } = await start({ value: false }, question.line);
    const failed = doc.getElementById('lf-contact--failed');
    failed.hidden = false;

    submit('retry');
    assert.equal(doc.getElementById('retry').getAttribute('aria-busy'), 'true');
    doc.getElementById('name').focus();
    question.no();
    await settle();
    assert.equal(doc.getElementById('lf-contact--offline').hidden, false);
    assert.equal(doc.activeElement.id, 'name');
    assert.equal(doc.getElementById('retry').hasAttribute('aria-busy'), false);
});

test('a mark the anti-spam check put on the button stays when the question is over', async () => {
    const { doc, submit } = await start({ value: false });
    doc.getElementById('send').setAttribute('aria-busy', 'true');

    submit('send');
    await settle();
    assert.equal(doc.getElementById('lf-contact--offline').hidden, false);
    assert.equal(doc.getElementById('send').getAttribute('aria-busy'), 'true');
});

test('a question that cannot even be asked shows the line, and the form is not locked', async () => {
    const { doc, sent, submit } = await start({ value: false }, () => {
        throw new Error('replaced by a script of the page');
    });

    submit('send');
    await settle();
    assert.equal(doc.getElementById('lf-contact--offline').hidden, false);
    submit('again');
    assert.deepEqual(sent, ['lead-form__form']);
});

test('a browser that cannot send a form from a script shows the line', async () => {
    const { doc, sent, submit } = await start({ value: false }, async () => ({ ok: true }));
    doc.querySelector('.lead-form__form').requestSubmit = undefined;

    submit('send');
    await settle();
    assert.equal(doc.getElementById('lf-contact--offline').hidden, false);
    submit('again');
    assert.deepEqual(sent, ['lead-form__form']);
});

test('the pressed button taken out of the form before the answer: the send still goes out', async () => {
    const question = later();
    const { doc, sent, submit } = await start({ value: false }, question.line);

    submit('send');
    doc.getElementById('send').remove();
    question.yes();
    await settle();
    assert.deepEqual(sent, ['lead-form__form']);
});

test('a form without the line is left alone, even offline', async () => {
    const { sent, submit } = await start({ value: false });

    submit('other-send');
    assert.deepEqual(sent, ['other']);
});

test('«Gửi lại» still goes out while the browser keeps saying offline, so the form never locks', async () => {
    const online = { value: false };
    const { doc, sent, submit } = await start(online);

    submit('send');
    await settle();
    assert.deepEqual(sent, [], 'the first offline send is held');
    submit('again');
    assert.equal(doc.getElementById('lf-contact--offline').hidden, false, 'still offline, the line stays');
    assert.deepEqual(sent, ['lead-form__form'], 'the retry is not held a second time');
    online.value = true;
    doc.defaultView.dispatchEvent(new doc.defaultView.Event('pageshow'));
    submit('send');
    assert.equal(doc.getElementById('lf-contact--offline').hidden, true, 'back online, the line hides');
});

const state = (doc) => ({
    label: doc.getElementById('send').textContent,
    off: doc.getElementById('send').getAttribute('aria-disabled'),
    disabled: doc.getElementById('send').disabled,
    spin: doc.querySelectorAll('#send > .lead-form__spin[aria-hidden="true"]').length,
    live: doc.querySelector('.lead-form__live').textContent,
});
const idle = { label: 'Gửi liên hệ', off: null, disabled: false, spin: 0, live: '' };
const going = { label: 'Đang gửi…', off: 'true', disabled: false, spin: 1, live: 'Đang gửi…' };

test('a send that goes out says «Đang gửi…», and a second press sends nothing', async () => {
    const { doc, later, sent, submit } = await start({ value: true });

    submit('send');
    assert.deepEqual(state(doc), going);
    submit('send');
    submit('again');
    submit('retry');
    assert.deepEqual(sent, ['lead-form__form']);
    assert.deepEqual(later, ['lead-form__form'], 'the anti-spam check never sees the second press');
});

test('a page back from the back/forward cache gives the button back', async () => {
    const { doc, sent, submit } = await start({ value: true });

    submit('send');
    assert.deepEqual(state(doc), going);
    doc.defaultView.dispatchEvent(new doc.defaultView.Event('pageshow'));
    assert.deepEqual(state(doc), idle);
    submit('send');
    assert.deepEqual(sent, ['lead-form__form', 'lead-form__form']);
});

// a key press leaves the focus on the button; a mouse or a finger leaves it nowhere in some browsers, as jsdom's click does
test('a send the offline line holds does not say it is sending, and puts the server banner away', async () => {
    for (const focused of [true, false]) {
        const { doc, sent, submit } = await start({ value: false });
        const failed = doc.getElementById('lf-contact--failed');
        failed.hidden = false;

        if (focused) {
            doc.getElementById('retry').focus();
        }
        submit('retry');
        await settle();
        assert.deepEqual(state(doc), idle);
        assert.deepEqual(sent, []);
        assert.equal(failed.hidden, true);
        assert.equal(doc.activeElement.id, 'again');
    }
});

test('a send the anti-spam check holds is not shown as going, and its resend goes out', async () => {
    const { doc, sent, submit } = await start({ value: true });
    let answered = false;
    doc.addEventListener('submit', (e) => {
        if (!answered) {
            e.preventDefault();
        }
    });

    submit('send');
    assert.deepEqual(state(doc), idle);
    assert.deepEqual(sent, []);
    answered = true;
    doc.querySelector('.lead-form__form').requestSubmit();
    assert.deepEqual(state(doc), going);
    assert.deepEqual(sent, ['lead-form__form']);
});

test('a send with files keeps the button off for as long as a slow line needs to take them', async () => {
    const { doc, sent, submit } = await start({ value: true });
    const box = doc.createElement('input');
    box.type = 'file';
    Object.defineProperty(box, 'files', { value: [{ size: 3 * 1024 * 1024 }, { size: 1024 * 1024 }] });
    doc.querySelector('.lead-form__form').append(box);

    submit('send');
    mock.timers.tick(101000);
    assert.deepEqual(state(doc), going);
    submit('send');
    assert.deepEqual(sent, ['lead-form__form'], 'a second press starts nothing while the files go out');
    mock.timers.tick(1000);
    assert.deepEqual(state(doc), idle);
});

test('a send stopped with no new page gives the form back after 30 seconds', async () => {
    const { doc, sent, submit } = await start({ value: true });

    submit('send');
    mock.timers.tick(29000);
    assert.deepEqual(state(doc), going);
    mock.timers.tick(1000);
    assert.deepEqual(state(doc), idle);
    submit('send');
    assert.deepEqual(sent, ['lead-form__form', 'lead-form__form']);
    // the second send waits its own 30 seconds, whatever was left of an earlier one
    doc.defaultView.dispatchEvent(new doc.defaultView.Event('pageshow'));
    submit('send');
    mock.timers.tick(29000);
    assert.deepEqual(state(doc), going);
    mock.timers.tick(1000);
    assert.deepEqual(state(doc), idle);
});

test('«Thử lại» puts the banner away and shows the main button sending; the banner is back if nothing came', async () => {
    const { doc, sent, shown, submit } = await start({ value: true });
    const failed = doc.getElementById('lf-contact--failed');
    failed.hidden = false;

    submit('retry');
    doc.activeElement.blur(); // a browser drops the focus of a button that is hidden, jsdom does not
    assert.deepEqual(state(doc), going);
    assert.equal(failed.hidden, true);
    assert.deepEqual(shown, ['send']);
    assert.notEqual(doc.activeElement.id, 'send', 'the view moves, the keyboard focus is not sent there');
    assert.deepEqual(sent, ['lead-form__form']);

    mock.timers.tick(30000);
    assert.deepEqual(state(doc), idle);
    assert.equal(failed.hidden, false);
    assert.equal(doc.activeElement.id, 'retry');

    submit('retry');
    doc.getElementById('name').focus();
    mock.timers.tick(30000);
    assert.equal(doc.activeElement.id, 'name', 'a visitor who went back to a box stays there');
});

test('«Gửi lại» of the offline line, sent with no answer, leaves the keyboard on the main button', async () => {
    const online = { value: false };
    const { doc, submit } = await start(online);

    submit('send');
    await settle();
    online.value = true;
    submit('again');
    doc.activeElement.blur();
    assert.deepEqual(state(doc), going);
    mock.timers.tick(30000);
    assert.deepEqual(state(doc), idle);
    assert.equal(doc.activeElement.id, 'send');
});

test('the main button pressed under the banner sends without moving the view, and no banner appears where there was none', async () => {
    const { doc, shown, submit } = await start({ value: true });
    const failed = doc.getElementById('lf-contact--failed');

    submit('send');
    mock.timers.tick(30000);
    assert.equal(failed.hidden, true);
    failed.hidden = false;
    submit('send');
    assert.equal(failed.hidden, true);
    assert.deepEqual(shown, []);
    mock.timers.tick(30000);
    assert.equal(failed.hidden, false);
    assert.notEqual(doc.activeElement.id, 'retry');
});
