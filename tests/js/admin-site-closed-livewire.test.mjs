// The two dialogs of partials/session-guard over an open form dialog, with the real Livewire (its Alpine
// and its x-trap) and the real focus: `node --test tests/js/admin-site-closed-livewire.test.mjs`. The
// markup is the partial's own, its Blade tags turned into plain ones, so what it says about the focus, the
// keys and the live region is what is checked.
// Needs the Composer packages (vendor/livewire): without them, as in the CI job for the front end, every test
// here is skipped; the CI job for the admin screens has them and runs this file.
import assert from 'node:assert/strict';
import { existsSync, readFileSync } from 'node:fs';
import { test } from 'node:test';
import { JSDOM, VirtualConsole } from 'jsdom';

const livewire = new URL('../../vendor/livewire/livewire/dist/livewire.js', import.meta.url);
const options = existsSync(livewire) ? {} : { skip: 'vendor/livewire is not installed' };
const ours = readFileSync(new URL('../../resources/js/admin-session.js', import.meta.url), 'utf8')
    .replace(/^import .*$/gm, '').replace(/^export (?=const|function|let|async)/gm, '');

const partial = readFileSync(new URL('../../app/Modules/Admin/resources/views/partials/session-guard.blade.php', import.meta.url), 'utf8')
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

// a form dialog as components/modal draws one: it holds the focus and closes on Escape
const html = `<!doctype html><html><head></head><body>
<div wire:id="c1" wire:name="t" wire:snapshot='${snapshot}' wire:effects="[]">
  <div x-data="{ open: false }" x-on:keydown.escape.window="open = false">
    <button type="button" id="open" x-on:click="open = true">open</button>
    <div id="form" x-show="open" x-trap="open" role="dialog" aria-modal="true">
      <input id="field"><button type="button" id="msave" wire:click="save">save</button>
    </div>
  </div>
</div>
${partial}
</body></html>`;

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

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
    const server = { status: 403 };
    window.fetch = async (uri, init) => {
        if (! String(uri).includes('livewire')) {
            return new Response('', { status: 200 });
        }
        // the wait turns the pressed button off, which drops its focus in a browser
        document.activeElement?.blur();
        await sleep(20);
        if (server.status !== 200) {
            return new Response('<h1>closed</h1>', { status: 403, headers: { 'X-Bs-Site-Closed': 'owner' } });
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

    return { window, document, server, problems, $, press, fill, formOpen, box, strip, focused };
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
