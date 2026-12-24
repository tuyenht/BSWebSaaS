// The file fields of a lead form (resources/js/sf-lead-files.js) and the form's own script beside them, in a DOM
// without a browser: the frame, the chosen files, a file refused before the send, a drop, and the main button of a
// form that requires a CV. jsdom has neither DataTransfer nor a writable file list, so the box gets a plain one.
// `node --test tests/js/sf-lead-files.test.mjs`.
import assert from 'node:assert/strict';
import { registerHooks } from 'node:module';
import { mock, test } from 'node:test';
import { JSDOM } from 'jsdom';

mock.timers.enable({ apis: ['setTimeout'] });

// Each page loads its own copy of the script, or one that fails, whatever address the form's script asks for.
let load = 0;
let broken = false;
registerHooks({
    resolve(name, context, next) {
        if (!name.endsWith('/sf-lead-files.js')) {
            return next(name, context);
        }

        return broken
            ? { url: `data:text/javascript,throw new Error('no script ${load}')`, shortCircuit: true }
            : next(`${name}?run=${load}`, context);
    },
});

const field = ({ id = 'cv', max = 1, required = true, cv = true, accept = '.pdf,.doc,.docx' } = {}) => `
    <div class="lead-form__pick" ${cv ? 'data-cv' : ''} data-max="${max}" data-bytes="10485760" data-wrong="Tệp «:name» không hợp lệ."
         data-big="Tệp «:name» lớn quá." data-empty="Tệp «:name» trống." data-many="Tối đa ${max} tệp.">
        <input id="${id}" type="file" name="${id}[]" accept="${accept}" ${max > 1 ? 'multiple' : ''} ${required ? 'required' : ''} aria-describedby="${id}--files">
        <label class="lead-form__drop" for="${id}" hidden><span><strong>Chọn tệp</strong> hoặc kéo thả</span></label>
        <div class="lead-form__chosen" hidden><ul class="lead-form__rows"></ul><label class="lead-form__swap" for="${id}">Đổi tệp</label></div>
        <template><li class="lead-form__row"><svg></svg><span><span class="lead-form__row-name"></span><small></small></span></li></template>
    </div>
    <p id="${id}--wrong" hidden><svg></svg><span></span></p>
    <p id="${id}--files">PDF, Word</p>`;
const need = '<p class="lead-form__need" id="need" role="status" data-both="CV và đồng ý" data-cv="Thiếu CV" data-consent="Thiếu đồng ý"></p>';
const form = (inside, line = need) => `<form class="lead-form__form" method="POST" action="/forms/viec" novalidate>
    <input id="name" name="name">${inside}
    <input type="checkbox" id="consent" name="consent" required>
    <button type="submit" id="send" class="lead-form__submit">Gửi</button>${line}
    <p class="lead-form__live" data-sending="Đang gửi…"></p>
    <div class="lead-form__alert" id="lf--offline" hidden><button type="submit" id="again">Gửi lại</button></div>
</form><p id="outside">Ngoài form</p>`;

const file = (name, size = 655360) => ({ name, size });

async function open(html, { before = () => {}, transfer = true } = {}) {
    const dom = new JSDOM(`<!doctype html><html lang="vi"><body>${html}</body></html>`, { url: 'https://mau.test/viec' });
    const w = dom.window;
    const doc = w.document;
    for (const [name, value] of Object.entries({ window: w, document: doc, navigator: w.navigator, Event: w.Event })) {
        Object.defineProperty(globalThis, name, { value, configurable: true, writable: true });
    }
    globalThis.DataTransfer = transfer ? class {
        files = [];

        items = { add: (one) => this.files.push(one) };
    } : undefined;
    for (const input of doc.querySelectorAll('input[type="file"]')) {
        let files = [];
        Object.defineProperty(input, 'files', {
            get: () => files,
            set(list) {
                files = list;
                input.dispatchEvent(new w.Event('change', { bubbles: true })); // as some browsers do
            },
        });
        Object.defineProperty(input, 'value', { set: () => { files = []; } });
        input.put = (list) => { files = list; };
    }
    before(doc);
    load += 1;
    await import(`../../resources/js/sf-lead-form.js?files=${load}`);
    await new Promise((done) => { setImmediate(() => setImmediate(done)); });
    await import('../../resources/js/sf-lead-files.js').catch(() => {});

    const sent = [];
    w.addEventListener('submit', (e) => {
        if (!e.defaultPrevented) {
            sent.push(e.target.id || 'sent');
        }
        e.preventDefault();
    });
    const at = (id) => doc.getElementById(id);
    const choose = (files, id = 'cv') => {
        at(id).put(files);
        at(id).dispatchEvent(new w.Event('change', { bubbles: true }));
    };
    const fire = (type, target, files, types = ['Files']) => {
        const e = new w.Event(type, { bubbles: true, cancelable: true });
        e.dataTransfer = { types, files };
        target.dispatchEvent(e);

        return e;
    };
    const tick = (on = true) => {
        at('consent').checked = on;
        at('consent').dispatchEvent(new w.Event('change', { bubbles: true }));
    };
    const error = (id = 'cv') => (at(`${id}--wrong`).hidden ? null : at(`${id}--wrong`).textContent);
    const rows = () => [...doc.querySelectorAll('.lead-form__row')].map((r) => [r.querySelector('.lead-form__row-name').textContent, r.querySelector('small').textContent]);

    return { w, doc, at, choose, fire, tick, error, rows, sent };
}

test('the frame shows once the script runs, and a right file takes its place with its kind and size', async () => {
    const { doc, choose, rows, error } = await open(form(field()));
    const hidden = () => ['.lead-form__drop', '.lead-form__chosen'].map((s) => doc.querySelector(s).hidden);

    assert.ok(doc.querySelector('.lead-form__pick--on'));
    assert.deepEqual(hidden(), [false, true]);
    choose([file('CV-Nguyen-Van-Minh.PDF')]);
    assert.deepEqual(rows(), [['CV-Nguyen-Van-Minh.PDF', 'PDF · 640 KB']]);
    assert.deepEqual(hidden(), [true, false]);
    assert.equal(error(), null);
    choose([file('khac.docx', 2.5 * 1048576)]);
    assert.deepEqual(rows(), [['khac.docx', 'DOCX · 2,5 MB']], 'a new choice takes the place of the first');
    choose([]);
    assert.deepEqual(hidden(), [false, true], 'nothing chosen: the frame again');
});

for (const [what, wrong, words] of [
    ['a wrong ending', file('CV.exe'), 'Tệp «CV.exe» không hợp lệ.'],
    ['only the last ending counts', file('CV.pdf.exe'), 'Tệp «CV.pdf.exe» không hợp lệ.'],
    ['part of an accepted ending', file('CV.do'), 'Tệp «CV.do» không hợp lệ.'],
    ['no ending', file('pdf'), 'Tệp «pdf» không hợp lệ.'],
    ['a name with a pattern of the replacement', file("$&$'.exe"), "Tệp «$&$'.exe» không hợp lệ."],
    ['too large', file('CV.pdf', 10485761), 'Tệp «CV.pdf» lớn quá.'],
    ['an ending behind an invisible mark', file('CV.exe\u200E'), 'Tệp «CV.exe\u200E» không hợp lệ.'],
    ['empty', file('CV.pdf', 0), 'Tệp «CV.pdf» trống.'],
]) {
    test(`a file is refused before the send, in words, and not kept: ${what}`, async () => {
        const { at, choose, error } = await open(form(field()));

        choose([wrong]);
        assert.equal(error(), words);
        assert.equal(at('cv--wrong').getAttribute('role'), 'alert');
        assert.equal(at('cv').files.length, 0);
        assert.equal(at('cv').getAttribute('aria-invalid'), 'true');
        assert.equal(at('cv').getAttribute('aria-describedby'), 'cv--files cv--wrong');

        choose([file('CV.pdf', 10485760)]);
        assert.equal(error(), null);
        assert.equal(at('cv').hasAttribute('aria-invalid'), false);
        assert.equal(at('cv').getAttribute('aria-describedby'), 'cv--files');
    });
}

test('a name is read as the server reads it, without its invisible marks and the signs it takes out', async () => {
    const { choose, rows, error } = await open(form(field()));

    for (const name of ['CV.pdf\u200E', 'CV.\u200Bpdf', 'CV.pdf?', ' CV.pdf ']) {
        choose([file(name)]);
        assert.deepEqual([error(), rows()], [null, [[name, 'PDF · 640 KB']]]);
    }
});

test('several files: one row each, the wrong one and those over the number are left out and said', async () => {
    const { choose, rows, error, at } = await open(form(field({ id: 'anh', max: 2, cv: false, accept: '.jpg' }), ''));

    choose([file('a.jpg'), file('b.exe'), file('c.jpg')], 'anh');
    assert.deepEqual(rows().map(([name]) => name), ['a.jpg', 'c.jpg']);
    assert.equal(error('anh'), 'Tệp «b.exe» không hợp lệ.');
    choose([file('a.jpg'), file('b.jpg'), file('c.jpg')], 'anh');
    assert.deepEqual(at('anh').files.map((f) => f.name), ['a.jpg', 'b.jpg']);
    assert.equal(error('anh'), 'Tối đa 2 tệp.');
    choose([...'abc'].map((n) => file(`${n}.jpg`)).concat([...'def'].map((n) => file(`${n}.exe`))), 'anh');
    assert.match(error('anh'), /^Tối đa 2 tệp\. Tệp «d\.exe»/, 'many wrong files never push that sentence out');
});

test('a browser that cannot rebuild the list keeps no refused file', async () => {
    const { choose, rows, at } = await open(form(field({ max: 2 })), { transfer: false });

    choose([file('a.pdf'), file('b.exe')]);
    assert.equal(at('cv').files.length, 0);
    assert.deepEqual(rows(), []);
});

test('a drop on the frame is a choice; outside it the browser never opens the file', async () => {
    const { doc, fire, choose, rows, error, at } = await open(form(field()));
    const frame = doc.querySelector('.lead-form__drop');
    const pick = doc.querySelector('.lead-form__pick');

    assert.equal(fire('dragover', frame).dataTransfer.dropEffect, 'copy');
    assert.ok(pick.classList.contains('lead-form__pick--over'));
    assert.equal(fire('dragover', at('outside')).dataTransfer.dropEffect, 'none');
    assert.equal(pick.classList.contains('lead-form__pick--over'), false);
    assert.equal(fire('drop', at('outside'), [file('CV.pdf')]).defaultPrevented, true);
    assert.deepEqual(rows(), []);

    assert.equal(fire('drop', frame, [file('CV.pdf')]).defaultPrevented, true);
    assert.deepEqual(rows(), [['CV.pdf', 'PDF · 640 KB']]);
    fire('drop', doc.querySelector('.lead-form__chosen'), [file('CV.exe')]);
    assert.equal(error(), 'Tệp «CV.exe» không hợp lệ.', 'the change a browser raises by itself does not wipe the sentence');
    assert.deepEqual([rows(), at('cv').files.length], [[['CV.pdf', 'PDF · 640 KB']], 1], 'the good file chosen before stays');
    assert.equal(at('cv').hasAttribute('aria-invalid'), false, 'and what the box holds is right');
    choose([file('CV.exe')]);
    assert.deepEqual(rows(), [], 'a choice in the box itself takes the place of the former one');
    fire('drop', doc.querySelector('.lead-form__drop'), [file('CV.exe')]);
    assert.deepEqual(rows(), []);
    assert.equal(fire('drop', at('name'), [], ['text/plain']).defaultPrevented, false, 'dragged text is the browser\'s own');
});

test('a drop with nothing right in it leaves all the files a box of several holds', async () => {
    const { doc, choose, fire, rows, error } = await open(form(field({ id: 'anh', max: 3, cv: false, accept: '.jpg' }), ''));
    const names = () => rows().map(([name]) => name);

    choose([file('a.jpg'), file('b.jpg')], 'anh');
    fire('drop', doc.querySelector('.lead-form__chosen'), [file('c.exe'), file('d.exe')]);
    assert.deepEqual(names(), ['a.jpg', 'b.jpg']);
    assert.equal(error('anh'), 'Tệp «c.exe» không hợp lệ. Tệp «d.exe» không hợp lệ.');
    fire('drop', doc.querySelector('.lead-form__chosen'), [file('c.exe'), file('d.jpg')]);
    assert.deepEqual(names(), ['d.jpg'], 'a right file among them is the new choice');
});

test('what the server said about the last send goes once another file is chosen', async () => {
    const { at, choose } = await open(form(`${field()}<p id="cv--error">Vui lòng chọn tệp</p><p id="cv--lost">Chọn lại tệp</p>`), {
        before: (doc) => {
            doc.getElementById('cv').setAttribute('aria-invalid', 'true');
            doc.getElementById('cv').setAttribute('aria-describedby', 'cv--files cv--error cv--lost');
        },
    });

    assert.equal(at('cv').getAttribute('aria-invalid'), 'true');
    choose([]);
    assert.equal(at('cv--error').hidden, false);
    assert.equal(at('cv').getAttribute('aria-invalid'), 'true');
    choose([file('CV.pdf')]);
    assert.deepEqual([at('cv--error').hidden, at('cv--lost').hidden], [true, true]);
    assert.equal(at('cv').hasAttribute('aria-invalid'), false);
    assert.equal(at('cv').getAttribute('aria-describedby'), 'cv--files', 'nor read out with the box any more');
    choose([file('CV.exe')]);
    choose([]);
    assert.equal(at('cv').hasAttribute('aria-invalid'), false);
});

test('a file chosen before the script ran is shown and checked', async () => {
    const early = (one) => ({ before: (doc) => doc.getElementById('cv').put([one]) });

    assert.deepEqual((await open(form(field()), early(file('CV.pdf')))).rows(), [['CV.pdf', 'PDF · 640 KB']]);
    assert.equal((await open(form(field()), early(file('CV.exe')))).error(), 'Tệp «CV.exe» không hợp lệ.');
});

test('a required CV: the button looks off and says what is missing, and a press goes there instead of being sent', async () => {
    const { doc, at, choose, tick, sent } = await open(form(field()));
    const send = at('send');
    const state = () => [send.getAttribute('aria-disabled'), at('need').textContent, send.getAttribute('aria-describedby')];

    assert.deepEqual(state(), ['true', 'CV và đồng ý', 'need']);
    assert.equal(send.disabled, false, 'still reached by the keyboard');
    assert.equal(at('need').hasAttribute('role'), false, 'written quietly when the page opens');
    const words = at('need').firstChild;
    const heard = [];
    doc.addEventListener('submit', () => heard.push('submit'), true);
    send.click();
    assert.deepEqual([sent, doc.activeElement.id], [[], 'cv']);
    assert.equal(at('need').getAttribute('role'), 'status');
    mock.timers.tick(100);
    assert.notEqual(at('need').firstChild, words, 'the line is written anew, so it is read out');
    assert.equal(at('need').textContent, 'CV và đồng ý');
    assert.deepEqual(heard, [], 'neither the offline line nor the anti-spam check starts on it');

    choose([file('CV.pdf')]);
    assert.deepEqual(state(), ['true', 'Thiếu đồng ý', 'need']);
    assert.equal(at('need').hasAttribute('role'), false, 'quiet again: a change has its own words');
    send.click();
    assert.deepEqual([sent, doc.activeElement.id], [[], 'consent']);

    tick();
    assert.deepEqual(state(), [null, '', null]);
    choose([file('CV.exe')]);
    assert.deepEqual(state(), ['true', 'Thiếu CV', 'need']);
    send.click();
    assert.deepEqual(sent, []);

    choose([file('CV.pdf')]);
    send.click();
    assert.deepEqual(sent, ['sent']);
});

test('a send in progress keeps its own look, and the button given back tells again what is missing', async () => {
    const { w, at, choose, tick, sent } = await open(form(field()));

    choose([file('CV.pdf')]);
    tick();
    at('send').click();
    assert.equal(at('send').textContent, 'Đang gửi…');
    tick(false);
    assert.equal(at('need').textContent, '', 'nothing is said over a send on its way');
    at('send').click();
    assert.deepEqual(sent, ['sent'], 'a second press sends nothing');

    w.dispatchEvent(new w.Event('pageshow'));
    await new Promise((done) => { setImmediate(done); });
    assert.deepEqual([at('send').textContent, at('send').getAttribute('aria-disabled'), at('need').textContent], ['Gửi', 'true', 'Thiếu đồng ý']);
});

test('a send that brought no new page gives back a button that knows what is missing by then', async () => {
    const { at, choose, tick } = await open(form(field()));

    choose([file('CV.pdf')]);
    tick();
    at('send').click();
    tick(false);
    mock.timers.tick(30000);
    await new Promise((done) => { setImmediate(done); });
    assert.deepEqual([at('send').textContent, at('send').getAttribute('aria-disabled'), at('need').textContent], ['Gửi', 'true', 'Thiếu đồng ý']);
});

test('ticks and files the browser puts back after the script ran are seen', async () => {
    const { w, at, rows } = await open(form(field()));

    at('cv').put([file('CV.pdf')]);
    at('consent').checked = true;
    w.dispatchEvent(new w.Event('pageshow'));
    assert.deepEqual(rows(), [['CV.pdf', 'PDF · 640 KB']]);
    assert.equal(at('send').hasAttribute('aria-disabled'), false);
});

test('only a required CV is waited for, and the first empty one gets the focus', async () => {
    const { doc, at, choose, tick } = await open(form(field({ id: 'thu', required: false }) + field() + field({ id: 'bang' })));

    tick();
    at('send').click();
    assert.equal(doc.activeElement.id, 'cv');
    choose([file('CV.pdf')]);
    at('send').click();
    assert.equal(doc.activeElement.id, 'bang');
    choose([file('Bang.pdf')], 'bang');
    assert.equal(at('send').hasAttribute('aria-disabled'), false);
});

test('a form that requires no CV is never held', async () => {
    const { at, sent } = await open(form(field({ required: false }), ''));

    assert.equal(at('send').hasAttribute('aria-disabled'), false);
    at('send').click();
    assert.deepEqual(sent, ['sent']);
});

test('a script that does not arrive leaves the browser\'s own box and a form that sends', async () => {
    broken = true;
    const { doc, at, sent } = await open(form(field()));
    broken = false;

    assert.equal(doc.querySelector('.lead-form__pick--on'), null);
    assert.equal(doc.querySelector('.lead-form__drop').hidden, true);
    assert.equal(at('send').hasAttribute('aria-disabled'), false);
    at('send').click();
    assert.deepEqual(sent, ['sent']);
});

test('a fault while the button looks off lets the send go out', async () => {
    const { at, sent } = await open(form(field()));

    assert.equal(at('send').getAttribute('aria-disabled'), 'true');
    const seen = [];
    globalThis.window.addEventListener('error', (e) => { seen.push(e.error.name); e.preventDefault(); });
    at('cv').remove(); // the frame without its box: looking for what is missing breaks
    at('send').click();
    assert.deepEqual([seen, sent], [['TypeError'], ['sent']]);
});
