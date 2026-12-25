// "Back to the default" under the text size leaves once pressed: focus goes to the size now chosen, in the
// look panel and in My account. Runs the expressions the two Blade files carry, on a small page.
// `node --test tests/js/admin-look-focus.test.mjs`.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

const view = (path) => readFileSync(new URL(`../../app/Modules/Admin/resources/views/${path}`, import.meta.url), 'utf8');

function dom(chosen) {
    const { window } = new JSDOM(`<div class="fs-box"><div>
        <button role="radio" id="md" ${chosen}="false">md</button><button role="radio" id="lg" ${chosen}="true">lg</button>
        </div><div id="back"><button id="reset">back</button></div></div>`);
    return window.document;
}

test('the panel: the button that leaves hands focus to the chosen size', () => {
    const init = view('partials/customizer.blade.php').match(/x-init="(\$watch\('\$store\.adminTheme\.textSizeDiffers'[^"]*)"/)?.[1];
    assert.ok(init, 'the watcher is on the button\'s box');
    const document = dom('aria-checked');
    const $el = document.getElementById('back');
    // what the watcher sees is the radios' own box, the parent of the button's one
    $el.parentElement.querySelector('[role=radio]').parentElement.after($el);
    let changed;
    new Function('$watch', '$el', '$nextTick', 'document', init)((name, callback) => { changed = callback; }, $el, (run) => run(), document);

    document.getElementById('reset').focus();
    changed(false);
    assert.equal(document.activeElement.id, 'lg');

    document.getElementById('md').focus();
    changed(false);
    assert.equal(document.activeElement.id, 'md', 'focus elsewhere stays');
});

test('My account: once the size is given back, focus is on the chosen size', async () => {
    const click = view('livewire/account.blade.php').match(/x-on:click="(const box = [^"]*resetTextSize\(\)[^"]*)"/)?.[1];
    assert.ok(click, 'the press is wired');
    const document = dom('aria-pressed');
    const reset = document.getElementById('reset');
    reset.focus();
    const answered = Promise.resolve();
    new Function('$el', '$wire', '$nextTick', click)(reset, {
        resetTextSize: () => answered.then(() => document.getElementById('back').remove()),
    }, (run) => run());
    await new Promise((done) => setTimeout(done, 0));

    assert.equal(document.activeElement.id, 'lg');
});
