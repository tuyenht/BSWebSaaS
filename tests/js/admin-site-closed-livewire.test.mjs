// The dialogs of partials/session-guard and partials/site-closed over an open form dialog, with the real Livewire (its Alpine
// and its x-trap) and the real focus: `node --test tests/js/admin-site-closed-livewire.test.mjs`. The
// markup is the partials' own, its Blade tags turned into plain ones, so what it says about the focus, the
// keys and the live region is what is checked.
// Needs the Composer packages (vendor/livewire): without them, as in the CI job for the front end, every test
// here is skipped; the CI job for the admin screens has them and runs this file.
import assert from 'node:assert/strict';
import { existsSync, readFileSync } from 'node:fs';
import { test } from 'node:test';
import { JSDOM, VirtualConsole } from 'jsdom';

const livewire = new URL('../../vendor/livewire/livewire/dist/livewire.js', import.meta.url);
const options = existsSync(livewire) ? {} : { skip: 'vendor/livewire is not installed' };
const ours = ['admin-online', 'admin-session'].map((name) => readFileSync(new URL(`../../resources/js/${name}.js`, import.meta.url), 'utf8')).join('\n')
    .replace('import.meta.url', "'/app.js'").replace(/^import .*$/gm, '').replace(/^export (?=const|function|let|async)/gm, '');

const partial = ['session-guard', 'site-closed']
    .map((name) => readFileSync(new URL(`../../app/Modules/Admin/resources/views/partials/${name}.blade.php`, import.meta.url), 'utf8')).join('')
    .replace(/\{\{--[\s\S]*?--\}\}/g, '')
    .replace(/^@php\(.*\)$/gm, '')
    .replace(/@php\b[\s\S]*?@endphp/g, '')
    .replace(/x-data="bsSession\([\s\S]*?\]\)\)"/, 'x-data="bsSession(testSession)"')
    .replace(/@if \(\$supportChannel[\s\S]*?@endif/, '')
    .replace(/@if \(\$warn\)|@endif|@csrf/g, '')
    .replace(/<x-bs-admin::icon [^>]*\/>/g, '')
    .replace(/<(\/?)x-bs-admin::button/g, '<$1button')
    .replace(/@js\(__\('([^']+)'\)\)/g, "'$1'")
    .replace(/\{\{\s*__\('([^']+)'\)\s*\}\}/g, '$1')
    .replace(/\{\{[\s\S]*?\}\}/g, '');

const snapshot = JSON.stringify({ data: {}, memo: { id: 'c1', name: 't', path: 'admin', method: 'GET', children: [], scripts: [], assets: [], errors: [], locale: 'vi' }, checksum: 'x' });

const vi = JSON.parse(readFileSync(new URL('../../lang/vi.json', import.meta.url), 'utf8'));

// a form dialog as components/modal draws one: it holds the focus and closes on Escape
const html = `<!doctype html><html><head></head><body><h1>Title</h1>
<div wire:id="c1" wire:name="t" wire:snapshot='${snapshot}' wire:effects="[]">
  <input id="one"><input id="two">
  <div x-data="{ open: false }" x-on:keydown.escape.window="open = false">
    <button type="button" id="open" x-on:click="open = true">open</button>
    <div id="form" x-show="open" x-trap="open" role="dialog" aria-modal="true">
      <input id="field"><button type="button" id="msave" wire:click="save">save</button>
    </div>
  </div>
</div>
${partial}
</body></html>`;

// in short steps: on a busy machine one long wait can end before the page had its turns, each step gives it one
async function sleep(ms) {
    for (let left = ms; left > 0; left -= 5) {
        await new Promise((resolve) => setTimeout(resolve, 5));
    }
}

// waits for something that comes a moment later, however busy the machine is; the test then says what is missing
async function until(there) {
    for (let i = 0; i < 1000 && ! there(); i++) {
        await sleep(5);
    }
}

async function open(t, { lifetime = 100000 } = {}) {
    const problems = [];
    const virtualConsole = new VirtualConsole();
    virtualConsole.on('jsdomError', (e) => problems.push(e.message));
    const dom = new JSDOM(html, { url: 'https://a.test/admin', runScripts: 'outside-only', pretendToBeVisual: true, virtualConsole });
    const { window } = dom;
    const { document } = window;
    t.after(() => window.close());
    window.Headers = Headers;
    window.matchMedia = () => ({ matches: false, addEventListener() {} });
    // jsdom lays nothing out: a box is there unless it, or what holds it, is not displayed (the focus
    // trap counts only what has one)
    window.Element.prototype.getClientRects = function () {
        for (let el = this; el; el = el.parentElement) {
            if (el.style?.display === 'none') {
                return [];
            }
        }

        return this.isConnected ? [{ width: 1, height: 1 }] : [];
    };
    window.livewireScriptConfig = { csrf: 'x', uri: '/livewire/update', progressBar: 'data-no-progress-bar', nonce: '' };
    const server = { status: 403, reader: 'owner', wait: 20 };
    window.fetch = async (uri, init) => {
        if (! String(uri).includes('livewire')) {
            return new Response('', { status: 200 });
        }
        // the wait turns the pressed button off, which drops its focus in a browser
        if (document.activeElement?.tagName === 'BUTTON') {
            document.activeElement.blur();
        }
        await sleep(server.wait);
        if (server.status !== 200) {
            return new Response('<h1>closed</h1>', { status: 403, headers: { 'X-Bs-Site-Closed': server.reader } });
        }
        const { components } = JSON.parse(init.body);

        return new Response(JSON.stringify({ components: components.map((c) => ({ snapshot: c.snapshot, effects: { returns: c.calls.map(() => null) } })), assets: [] }), { status: 200, headers: { 'Content-Type': 'application/json' } });
    };
    window.testSession = { lifetime, warn: true, ping: 'https://a.test/admin/ping', expired: '/expired', words: {} };
    window.hasKept = () => false;
    window.eval(`(function () {${ours}})();`);
    window.eval(readFileSync(livewire, 'utf8'));
    window.Livewire.start();
    await sleep(30);

    const $ = (selector) => document.querySelector(selector);
    const press = async (key, shiftKey = false) => {
        document.activeElement.dispatchEvent(new window.KeyboardEvent('keydown', { key, shiftKey, bubbles: true, cancelable: true }));
        await sleep(60);
    };
    // a click as a browser moves the focus by it: to what is clicked, else to the nearest thing around it
    // that can hold it, else to nothing
    const click = async (el) => {
        if (el.dispatchEvent(new window.MouseEvent('mousedown', { bubbles: true, cancelable: true }))) {
            const holder = el.closest('button, input, [tabindex]');
            if (holder) {
                holder.focus();
            } else {
                document.activeElement.blur();
            }
        }
        el.click();
        await sleep(60);
    };
    // an update sent by the page itself, as a poll is
    const send = () => window.Livewire.first().call('save').catch(() => {});
    // the form dialog open with words in it, the focus on its button
    const fill = async () => {
        $('#open').click();
        await sleep(60);
        $('#field').value = 'typed words';
        $('#msave').focus();
        assert.equal(document.activeElement.id, 'msave');
    };
    const formOpen = () => $('#form').style.display !== 'none';
    const box = () => $('[aria-labelledby="te-s-t"]');
    const strip = () => $('.te-strip[data-stale-ui]');
    // which control of a dialog holds the focus: its icon-less words
    const focused = (dialog) => (dialog?.contains(document.activeElement) ? document.activeElement.textContent.trim() : `outside: ${document.activeElement.id || document.activeElement.tagName}`);

    // what a person can read in `el`
    const seen = (el) => {
        const copy = el.cloneNode(true);
        copy.querySelectorAll('template, [style*="display: none"]').forEach((hidden) => hidden.remove());

        return copy.textContent.replace(/errors\.[a-z_.]+|admin\.[a-z_.]+/g, (key) => vi[key]).replace(/\s+/g, ' ').trim();
    };

    return { window, document, server, problems, $, press, click, send, fill, formOpen, box, strip, focused, seen };
}

test('the box takes the focus from a form dialog, keeps Tab, and Escape closes only the box', options, async (t) => {
    const p = await open(t);
    await p.fill();
    p.$('#msave').click();
    await until(() => p.box());
    await sleep(120);

    assert.equal(p.focused(p.box()), 'errors.reload', 'the main button has the focus');
    await p.press('Tab');
    assert.equal(p.focused(p.box()), 'admin.close');
    await p.press('Tab', true);
    assert.equal(p.focused(p.box()), 'errors.reload');

    await p.press('Escape');
    await sleep(120);
    assert.equal(p.box(), null);
    assert.equal(p.formOpen(), true, 'the form behind stays open');
    assert.equal(p.$('#field').value, 'typed words');
    assert.equal(p.document.activeElement.id, 'msave', 'the focus is back on the button pressed');
    assert.deepEqual(p.problems, []);
});

test('the strip’s sentence is announced once, then stands in the page once', options, async (t) => {
    const p = await open(t);
    await p.fill();
    p.$('#msave').click();
    await until(() => p.box());
    await sleep(120);
    await p.press('Escape');

    const live = p.$('[data-stale-live]');
    assert.equal(live.textContent, 'errors.stale.strip_owner');
    await sleep(5200);
    assert.equal(live.textContent, '');
    assert.match(p.strip().textContent, /errors\.stale\.strip_owner/);
});

test('an update that goes through once the website opened again takes the strip, or the box, away', options, async (t) => {
    const p = await open(t);
    await p.fill();
    p.$('#msave').click();
    await until(() => p.box());
    await sleep(120);
    await p.press('Escape');
    assert.ok(p.strip());

    p.server.status = 200;
    p.$('#msave').click();
    await until(() => ! p.strip());
    assert.equal(p.strip(), null);
    assert.equal(p.box(), null);

    p.server.status = 403;
    p.$('#msave').focus();
    p.$('#msave').click();
    await until(() => p.box());
    await sleep(120);
    p.server.status = 200;
    p.$('#msave').click(); // as a poll would, behind the box
    await until(() => ! p.box());
    await sleep(120);
    assert.equal(p.box(), null);
    assert.equal(p.strip(), null);
    assert.equal(p.document.activeElement.id, 'msave');
});

test('the session dialog takes the focus from a form dialog too, and Escape leaves the form open', options, async (t) => {
    const p = await open(t, { lifetime: 121 });
    await p.fill();
    p.$('#field').focus();
    const dialog = () => p.$('[aria-labelledby="te-w-t"]');
    await until(() => dialog());
    await sleep(120);

    assert.match(p.focused(dialog()), /errors\.warn\.continue/);
    await p.press('Tab');
    assert.match(p.focused(dialog()), /errors\.warn\.logout/);
    await p.press('Tab', true);
    assert.match(p.focused(dialog()), /errors\.warn\.continue/);

    await p.press('Escape'); // keeps the session
    await until(() => ! dialog());
    await sleep(120);
    assert.equal(p.formOpen(), true);
    assert.equal(p.$('#field').value, 'typed words');
    assert.equal(p.document.activeElement.id, 'field');
});

for (const which of ['box', 'session dialog']) {
    test(`a click on the words of the ${which} keeps the focus inside it: Escape is not the form’s behind`, options, async (t) => {
        const p = await open(t, which === 'box' ? {} : { lifetime: 121 });
        await p.fill();
        const id = which === 'box' ? 'te-s' : 'te-w';
        const dialog = () => p.$(`[aria-labelledby="${id}-t"]`);
        if (which === 'box') {
            p.$('#msave').click();
        }
        await until(() => dialog());
        await sleep(120);

        await p.click(p.$(`#${id}-d`));
        assert.ok(dialog().contains(p.document.activeElement), 'the focus stays in the dialog');
        await p.press('Escape');
        await until(() => ! dialog());
        await sleep(120);
        assert.equal(dialog(), null);
        assert.equal(p.formOpen(), true, 'the form behind stays open');
        assert.equal(p.$('#field').value, 'typed words');
        assert.equal(p.document.activeElement.id, 'msave');
    });
}

test('the focus goes back to the field the person went on to while the refused update travelled', options, async (t) => {
    const p = await open(t);
    p.server.wait = 100;
    p.$('#one').focus();
    p.send();
    await sleep(30);
    p.$('#two').focus();
    await until(() => p.box());
    await sleep(120);
    assert.equal(p.focused(p.box()), 'errors.reload');

    await p.press('Escape');
    await sleep(120);
    assert.equal(p.document.activeElement.id, 'two');
});

test('the session dialog that comes while the box is up lies over it, and gives the focus back to it', options, async (t) => {
    const p = await open(t, { lifetime: 121 });
    await p.fill();
    p.$('#msave').click();
    await until(() => p.box());
    await sleep(120);
    const dialog = () => p.$('[aria-labelledby="te-w-t"]');
    await until(() => dialog());
    await sleep(120);

    // the two are told apart by the one attribute that sets them under each other
    const css = readFileSync(new URL('../../resources/css/admin-errors.css', import.meta.url), 'utf8');
    const layer = (selector) => Number(css.split(`\n    ${selector} {`)[1]?.match(/z-index: (\d+)/)?.[1]);
    assert.ok(p.box().closest('.te-ov').matches('[data-stale-ui]'));
    assert.ok(! dialog().closest('.te-ov').matches('[data-stale-ui]'));
    assert.ok(layer('.te-ov') > layer('.te-ov[data-stale-ui]'), 'the session dialog is above the box');
    assert.ok(layer('.te-ov[data-stale-ui]') > 90, 'the box is above the dialogs of the pages');

    assert.match(p.focused(dialog()), /errors\.warn\.continue/);
    await p.press('Escape'); // keeps the session
    await until(() => ! dialog());
    await sleep(120);
    assert.ok(p.box(), 'the box is still there');
    assert.equal(p.focused(p.box()), 'errors.reload');
});

test('a strip that goes while its button holds the focus gives it back, to the page’s title when nothing else can', options, async (t) => {
    const p = await open(t);
    for (const before of ['one', null]) {
        p.server.status = 403;
        p.$('#one').focus();
        if (before === null) {
            p.document.activeElement.blur();
        }
        p.send();
        await until(() => p.box());
        await sleep(120);
        await p.press('Escape');
        await until(() => p.strip());
        await sleep(60);
        p.strip().querySelector('button').focus();
        p.server.status = 200;
        // a poll: the button of the strip was not pressed, so it keeps the focus while the answer travels
        const blur = p.window.HTMLElement.prototype.blur;
        p.window.HTMLElement.prototype.blur = () => {};
        p.send();
        await until(() => ! p.strip());
        p.window.HTMLElement.prototype.blur = blur;
        await sleep(120);
        assert.equal(p.strip(), null);
        assert.equal(p.document.activeElement.id || p.document.activeElement.tagName, before ?? 'H1');
    }
});

// the words and the buttons for each reader the server names
const CASES = {
    owner: {
        line: 'Website dùng thử này tạm ngưng vì lâu không có ai dùng. Tải lại trang là website mở lại, dữ liệu vẫn được giữ nguyên.',
        keep: 'Phần đang nhập dở chưa được lưu — hãy chép lại trước khi tải lại trang.',
        buttons: ['Đóng', 'Tải lại trang'],
        strip: 'Website đang tạm ngưng vì lâu không dùng. Tải lại trang để mở lại.',
    },
    hold: {
        line: 'Website đang tạm dừng. Tải lại trang để xem lý do và cách mở lại; dữ liệu vẫn được giữ nguyên.',
        keep: 'Phần đang nhập dở chưa được lưu — hãy chép lại trước khi tải lại trang để dán vào sau khi website mở lại.',
        buttons: ['Đóng', 'Tải lại trang'],
        strip: 'Website đang tạm dừng. Tải lại trang để xem lý do và cách mở lại.',
    },
    member: {
        line: 'Website dùng thử này tạm ngưng vì lâu không có ai dùng. Hãy nhờ chủ website hoặc người có vai trò Quản trị đăng nhập để mở lại hoặc xem cách mở lại; dữ liệu vẫn được giữ nguyên.',
        keep: 'Phần đang nhập dở chưa được lưu — hãy chép lại để dán vào sau khi website mở lại.',
        buttons: ['Tải lại trang', 'Đã hiểu'],
        strip: 'Website đang tạm ngưng. Nhờ chủ website hoặc Quản trị mở lại hoặc xem cách mở lại.',
    },
    closed: {
        line: 'Website này tạm thời không mở được. Dữ liệu vẫn được giữ nguyên — liên hệ hỗ trợ để biết thêm.',
        keep: 'Phần đang nhập dở chưa được lưu — hãy chép lại để dán vào sau khi website mở lại.',
        buttons: ['Đã hiểu'], // and the support channel, which this copy of the partial leaves out
        strip: 'Website đang tạm ngưng — liên hệ hỗ trợ để biết thêm.',
    },
};
for (const [reader, words] of Object.entries(CASES)) {
    test(`the box and the strip say what «${reader}» is to read and do`, options, async (t) => {
        const p = await open(t);
        p.server.reader = reader;
        await p.fill();
        p.$('#msave').click();
        await until(() => p.box());
        await sleep(120);

        assert.equal(p.seen(p.$('#te-s-t')), 'Website đang tạm ngưng');
        assert.equal(p.seen(p.$('#te-s-d')), words.line);
        assert.equal(p.seen(p.$('#te-s-k')), words.keep);
        const buttons = Array.from(p.box().querySelectorAll('button'));
        assert.deepEqual(buttons.map(p.seen), words.buttons);
        assert.equal(p.document.activeElement, buttons.at(-1));

        await p.press('Escape');
        assert.equal(p.seen(p.strip()), `${words.strip} Tải lại trang`);
        assert.equal(p.seen(p.$('[data-stale-live]')), words.strip);
    });
}

test('the page builder ends above the strip: its height is on the page while it stands there, and only then', options, async (t) => {
    const p = await open(t);
    const watched = [];
    p.window.ResizeObserver = class {
        constructor(told) {
            this.told = told;
        }

        observe(el) {
            watched.push({ el, told: this.told });
        }
    };
    const height = () => p.document.documentElement.style.getPropertyValue('--stale-strip-h');
    await p.fill();
    p.$('#msave').click();
    await until(() => p.box());
    await sleep(120);
    assert.equal(height(), '');
    await p.press('Escape');

    assert.equal(watched.length, 1);
    assert.equal(watched[0].el, p.strip());
    Object.defineProperty(p.strip(), 'offsetHeight', { value: 84, configurable: true });
    watched[0].told();
    assert.equal(height(), '84px');

    p.server.status = 200;
    p.send();
    await until(() => ! p.strip());
    watched[0].told(); // as a browser tells of a watched element taken out of the page
    assert.equal(height(), '');
});

test('in the page builder the strip lies along the bottom edge, over the builder, and what is fixed there ends above it', () => {
    const read = (file) => readFileSync(new URL(`../../resources/css/${file}`, import.meta.url), 'utf8').replace(/\/\*[\s\S]*?\*\//g, '');
    const strip = read('admin-errors.css').split('html.pb-lock .te-strip[data-stale-ui] {')[1]?.split('}')[0] ?? '';
    assert.match(strip, /position: fixed;/);
    assert.match(strip, /inset: auto 0 0;/);
    const layer = (rule) => Number(rule.match(/z-index: (\d+)/)?.[1]);
    const rules = read('admin-builder.css').match(/[^{}]+\{[^{}]*\}/g);
    const builder = rules.find((rule) => /^\s*\.pb-ov \{/.test(rule));
    assert.ok(layer(strip) > layer(builder) && layer(strip) < 90, 'over the builder, under the pickers it opens');

    const fixed = rules.filter((rule) => rule.includes('position: fixed'));
    assert.ok(fixed.length >= 5);
    fixed.forEach((rule) => assert.match(rule, /(?:inset: 0 0|bottom:) var\(--stale-strip-h, 0px\)/));
    assert.match(rules.find((rule) => rule.includes('.pb-ov [data-toast-spot]')) ?? '', /margin-bottom: var\(--stale-strip-h, 0px\)/);
});

test('a page opened after another leaves one clock and one listener of each kind, and the page around them ends itself', options, async (t) => {
    const p = await open(t);
    const kinds = ['bs-session-activity', 'storage', 'bs-net-off', 'bs-net-on', 'bs-site-closed', 'bs-site-open', 'bs-toast'];
    const left = Object.fromEntries(kinds.map((type) => [type, 0]));
    const clocks = new Set();
    const { addEventListener: add, removeEventListener: remove } = p.window.EventTarget.prototype;
    p.window.EventTarget.prototype.addEventListener = function (type, ...rest) {
        left[type] += 1; // the other types are never read
        return add.call(this, type, ...rest);
    };
    p.window.EventTarget.prototype.removeEventListener = function (type, ...rest) {
        left[type] -= 1;
        return remove.call(this, type, ...rest);
    };
    const { setInterval: start, clearInterval: stop } = p.window;
    p.window.setInterval = (run, ms, ...rest) => {
        const id = start.call(p.window, run, ms, ...rest);
        if (ms === 1000) {
            clocks.add(id);
        }
        return id;
    };
    p.window.clearInterval = (id) => {
        clocks.delete(id);
        stop.call(p.window, id);
    };
    p.window.ended = 0;

    // the two dialogs inside the page's shell, as layouts/app draws them; the next page replaces the shell whole
    let page = p.document.createElement('div');
    p.document.body.append(page);
    const visit = async (inside) => {
        const next = p.document.createElement('div');
        next.innerHTML = inside;
        page.replaceWith(next);
        page = next;
        await sleep(60);
    };
    const shell = `<div x-data="{ open: false, destroy() { window.ended++ } }"><main>${partial}</main></div>`;
    const one = Object.fromEntries(kinds.map((type) => [type, 1]));
    const now = () => Object.fromEntries(kinds.map((type) => [type, left[type]]));

    for (let visits = 1; visits <= 5; visits++) {
        await visit(shell);
        assert.deepEqual([now(), clocks.size, p.window.ended], [one, 1, visits - 1], `after page ${visits}`);
    }
    await visit('');
    assert.deepEqual([Object.values(now()).some(Boolean), clocks.size, p.window.ended], [false, 0, 5], 'nothing stays');
    assert.deepEqual(p.problems, []);
});
