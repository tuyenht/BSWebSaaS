// When the page behind a dialog scrolls again, and when its focus trap starts (App\\Modules\\Admin\\Support\\DialogLock,
// printed into the shared modal, the shared question and the drawer). `node --test tests/js/admin-dialog-lock.test.mjs`.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const php = readFileSync(new URL('../../app/Modules/Admin/Support/DialogLock.php', import.meta.url), 'utf8');
const constant = (name) => Array.from(php.split(`const string ${name} =`)[1].split(';\n')[0].matchAll(/'([^']*)'|self::(\w+)/g), (m) => (m[2] ? constant(m[2]) : m[1])).join('');
const release = constant('RELEASE');
const view = (name) => readFileSync(new URL(`../../app/Modules/Admin/resources/views/components/${name}.blade.php`, import.meta.url), 'utf8');

// the dialogs on the page: their Alpine data, the page's scrolling, the frames asked for
function page(t) {
    const all = [];
    const frames = [];
    const kept = ['document', 'Alpine', 'requestAnimationFrame'].map((k) => [k, globalThis[k]]);
    t.after(() => kept.forEach(([k, v]) => {
        globalThis[k] = v;
    }));
    globalThis.document = { body: { style: { overflow: '' } }, querySelectorAll: (s) => (s === '[data-bs-modal]' ? all : []) };
    globalThis.Alpine = { $data: (m) => m };
    globalThis.requestAnimationFrame = (f) => frames.push(f);

    return {
        add(state) {
            const d = new Function('state', `return { ...state, get open() { return !! this.flag && ! this.shut; }, ${release} }`)(state);
            all.push(d);
            document.body.style.overflow = d.open ? 'hidden' : document.body.style.overflow;

            return d;
        },
        remove(d) {
            all.splice(all.indexOf(d), 1);
            d.destroy();
        },
        after() {
            frames.splice(0).forEach((f) => f());

            return document.body.style.overflow;
        },
    };
}

test('an open dialog taken out of the page lets it scroll again', (t) => {
    const p = page(t);
    p.remove(p.add({ flag: true }));
    assert.equal(p.after(), '');
});

test('a dialog replaced by a question in one answer leaves the page locked, until the question closes', (t) => {
    const p = page(t);
    const refusal = p.add({ flag: true });
    const ask = p.add({ flag: true, shut: false });
    p.remove(refusal);
    assert.equal(p.after(), 'hidden');
    // «Hủy» hides it before the server knows: it no longer counts, though the server's flag is still set
    ask.shut = true;
    ask.unlock();
    assert.equal(p.after(), '');
});

test('a closed dialog taken away touches nothing', (t) => {
    const p = page(t);
    const closed = p.add({ flag: false });
    document.body.style.overflow = 'hidden';
    p.remove(closed);
    assert.equal(p.after(), 'hidden');
});

test('the trap flag waits two frames after a dialog opens, and drops at once when it closes', (t) => {
    const p = page(t);
    const d = new Function(`return { open: false, ${constant('TRAP')} }`)();
    const turn = (open) => {
        d.open = open;
        d.trapSet(open);
    };
    turn(true);
    assert.equal(d.trapOn, false);
    p.after();
    assert.equal(d.trapOn, false, 'one frame: the box may not be drawn yet');
    p.after();
    assert.equal(d.trapOn, true);
    turn(false);
    assert.equal(d.trapOn, false);

    // closed before the frames came: it stays off
    turn(true);
    turn(false);
    p.after();
    p.after();
    assert.equal(d.trapOn, false);
});

test('the focus trap of the shared dialogs follows that flag', () => {
    for (const name of ['modal', 'confirm-dialog']) {
        assert.match(view(name), /x-trap="trapOn"/, name);
        assert.match(view(name), /x-effect="trapSet\(open\); if \(open\)/, name);
        assert.match(view(name), /DialogLock::TRAP/, name);
    }
});

test('a drawer taken away lets the page scroll only when no dialog is open over it', (t) => {
    const p = page(t);
    // the drawer's own destroy(), with the shared constant printed in and no focus to give back
    const body = view('drawer').match(/destroy\(\) \{ (.*) \},\n/)[1]
        .replace('{!! \\App\\Modules\\Admin\\Support\\DialogLock::FREE !!}', constant('FREE'))
        .replace('{!! $giveBack !!}', '');
    const destroy = new Function(body);
    const modal = p.add({ flag: true });
    destroy();
    assert.equal(p.after(), 'hidden');
    modal.flag = false;
    destroy();
    assert.equal(p.after(), '');
});
