// The lead form's offline line (resources/js/sf-lead-form.js), in a DOM without a browser: a send made while
// the device is offline stays on the page, keeps what was typed and shows the hidden line as an alert, before
// any other submit listener (the anti-spam check's) runs; online, the send goes on and the line hides again.
// `node --test tests/js/sf-lead-form.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

const page = `<section class="lead-form" id="lf-contact"><form class="lead-form__form" method="POST" action="/forms/contact" novalidate>
    <input id="name" name="name" value="Lan">
    <div class="lead-form__actions"><button type="submit" id="send" class="lead-form__submit">Gửi liên hệ</button></div>
    <div class="lead-form__alert" id="lf-contact--offline" hidden><p>Mạng đang chập chờn</p><button type="submit" id="again" class="lead-form__retry">Gửi lại</button></div>
</form>
<form id="other"><button type="submit" id="other-send">Gửi</button></form></section>`;

let load = 0;
async function start(online) {
    const dom = new JSDOM(`<!doctype html><html><body>${page}</body></html>`, { url: 'https://mau.test/lien-he' });
    const w = dom.window;
    Object.defineProperty(w.navigator, 'onLine', { get: () => online.value, configurable: true });
    for (const name of ['window', 'document', 'navigator']) {
        Object.defineProperty(globalThis, name, { value: name === 'window' ? w : w[name], configurable: true, writable: true });
    }
    load += 1;
    await import(`../../resources/js/sf-lead-form.js?run=${load}`);
    // A listener added after the script, like the anti-spam check's, and the browser's own send (the default).
    const later = [];
    const sent = [];
    w.document.addEventListener('submit', (e) => later.push(e.target.id || e.target.className));
    w.document.addEventListener('submit', (e) => {
        if (!e.defaultPrevented) {
            sent.push(e.target.id || e.target.className);
        }
        e.preventDefault(); // jsdom cannot send a form
    });
    const submit = (id) => w.document.getElementById(id).click();

    return { doc: w.document, later, sent, submit };
}

test('offline, the send stays on the page, keeps what was typed and shows the line as an alert', async () => {
    const online = { value: false };
    const { doc, later, sent, submit } = await start(online);
    const note = doc.getElementById('lf-contact--offline');

    submit('send');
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
    assert.deepEqual(sent, [], 'the first offline send is held');
    submit('again');
    assert.equal(doc.getElementById('lf-contact--offline').hidden, false, 'still offline, the line stays');
    assert.deepEqual(sent, ['lead-form__form'], 'the retry is not held a second time');
    // The anti-spam check resends the form later, the browser still saying offline: it goes out too.
    submit('send');
    assert.deepEqual(sent, ['lead-form__form', 'lead-form__form']);
    online.value = true;
    submit('send');
    assert.equal(doc.getElementById('lf-contact--offline').hidden, true, 'back online, the line hides');
});
