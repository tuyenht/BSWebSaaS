// The list beside the home slider (resources/js/sf-hero-side.js), in a DOM without a browser:
// `node --test tests/js/sf-hero-side.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

let load = 0;

const html = `<style>.sf-hc__row--more { display: none } .is-all .sf-hc__row--more { display: flex } .sf-hc__row--more.shown { display: flex }</style><nav data-sf-side>
    <button type="button" data-sf-side-toggle aria-expanded="false">Danh mục</button>
    <ul>
        <li class="sf-hc__row" data-sf-side-row id="a"><a class="sf-hc__link" href="#a">A</a><div class="sf-hc__sub"><ul><li><a href="#a1" id="a1">Under A</a></li></ul></div></li>
        <li class="sf-hc__row" data-sf-side-row id="b"><button type="button" class="sf-hc__link">B</button><div class="sf-hc__sub"><ul><li><a href="#b1">Under B</a></li></ul></div></li>
        <li class="sf-hc__row sf-hc__row--more" id="c"><a class="sf-hc__link" href="#c">C</a></li>
        <li class="sf-hc__row"><button type="button" class="sf-hc__link" data-sf-side-all>Tất cả</button></li>
    </ul>
</nav><p id="out">x</p><button type="button" id="prev">Trước</button>`;

async function start(wide, { hover = wide, more = '' } = {}) {
    const limits = {};
    const dom = new JSDOM(`<!doctype html><body>${html}${more}</body>`);
    globalThis.window = dom.window;
    dom.window.matchMedia = (query) => ({
        matches: query.includes('hover') ? hover : wide,
        addEventListener: (type, heard) => { limits[query.match(/\d+/)?.[0]] = heard; },
    });
    globalThis.document = dom.window.document;
    await import(`../../resources/js/sf-hero-side.js?run=${++load}`);
    const $ = (q) => dom.window.document.querySelector(q);
    const fire = (el, type, init = {}) => {
        const event = new dom.window.Event(type, { bubbles: true, cancelable: true });
        Object.assign(event, init);
        el.dispatchEvent(event);
        return event;
    };
    return { $, fire, limits };
}

test('the phone button folds and unfolds the list', async () => {
    const { $, fire } = await start(false);
    fire($('[data-sf-side-toggle]'), 'click');
    assert.equal($('[data-sf-side-toggle]').getAttribute('aria-expanded'), 'true');
    fire($('[data-sf-side-toggle]'), 'click');
    assert.equal($('[data-sf-side-toggle]').getAttribute('aria-expanded'), 'false');
});

test('a phone follows a link at the first tap and folds the rows of a heading', async () => {
    const { $, fire } = await start(false);
    fire($('#a .sf-hc__link'), 'pointerdown', { pointerType: 'touch' });
    assert.equal(fire($('#a .sf-hc__link'), 'click').defaultPrevented, false);
    fire($('#b .sf-hc__link'), 'click');
    assert.equal($('#b').classList.contains('is-folded'), true);
    assert.equal($('#b .sf-hc__link').getAttribute('aria-expanded'), 'false');
});

test('on a wide touch screen the first tap opens the row, the second follows it', async () => {
    const { $, fire } = await start(true);
    const link = $('#a .sf-hc__link');
    fire(link, 'pointerdown', { pointerType: 'touch' });
    assert.equal(fire(link, 'click').defaultPrevented, true);
    assert.equal($('#a').classList.contains('is-open'), true);
    assert.equal(fire(link, 'click').defaultPrevented, false);
    fire($('#b .sf-hc__link'), 'click');
    assert.equal($('#a').classList.contains('is-open'), false);
    assert.equal($('#b').classList.contains('is-open'), true);
    fire($('#out'), 'pointerdown', { pointerType: 'touch' });
    assert.equal($('#b').classList.contains('is-open'), false);
});

test('a mouse click follows the link at once', async () => {
    const { $, fire } = await start(true);
    fire($('#a .sf-hc__link'), 'pointerdown', { pointerType: 'mouse' });
    assert.equal(fire($('#a .sf-hc__link'), 'click').defaultPrevented, false);
});

test('a heading opened with a click gives way to the row the mouse or the keyboard goes to', async () => {
    const { $, fire } = await start(true);
    const heading = $('#b .sf-hc__link');
    for (const [type, row] of [['mouseenter', '#a'], ['mouseenter', '#c'], ['focusin', '#a']]) {
        fire(heading, 'pointerdown', { pointerType: 'mouse' });
        fire(heading, 'click');
        fire($('#b'), type);
        assert.equal($('#b').classList.contains('is-open'), true);
        fire($(row), type);
        assert.equal($('#b').classList.contains('is-open'), false);
        assert.equal($('[data-sf-side]').classList.contains('has-open'), false);
    }
});

test('a row says whether its panel is open, and which panel it is', async () => {
    const { $, fire } = await start(true);
    const link = $('#a .sf-hc__link');
    assert.equal(link.getAttribute('aria-expanded'), 'false');
    assert.equal(document.getElementById(link.getAttribute('aria-controls')), $('#a .sf-hc__sub'));
    assert.notEqual(link.getAttribute('aria-controls'), $('#b .sf-hc__link').getAttribute('aria-controls'));
    fire($('#a'), 'mouseenter');
    assert.equal(link.getAttribute('aria-expanded'), 'true');
    fire($('#a'), 'mouseleave');
    assert.equal(link.getAttribute('aria-expanded'), 'false');
    $('#a1').focus();
    assert.equal(link.getAttribute('aria-expanded'), 'true');
    fire($('#a1'), 'keydown', { key: 'Escape' });
    assert.equal(link.getAttribute('aria-expanded'), 'false');
});

test('on a phone only a heading folds, so only it says so', async () => {
    const { $ } = await start(false);
    assert.equal($('#a .sf-hc__link').hasAttribute('aria-expanded'), false);
    assert.equal($('#b .sf-hc__link').getAttribute('aria-expanded'), 'true');
});

test('Esc closes the panel and gives the focus back to its row', async () => {
    const { $, fire } = await start(true);
    $('#a1').focus();
    fire($('#a1'), 'keydown', { key: 'Escape' });
    assert.equal($('#a').classList.contains('is-shut'), true);
    assert.equal(document.activeElement, $('#a .sf-hc__link'));
});

test('the rest of a long menu opens in place, with the focus on its first row', async () => {
    const { $, fire } = await start(true);
    fire($('[data-sf-side-all]'), 'click');
    assert.equal($('[data-sf-side]').classList.contains('is-all'), true);
    assert.equal($('[data-sf-side-all]'), null);
    assert.equal(document.activeElement, $('#c .sf-hc__link'));
});

test('an open panel gives way when the focus leaves the list for the slider', async () => {
    const { $, fire } = await start(true);
    const heading = $('#b .sf-hc__link');
    heading.focus();
    fire(heading, 'keydown', { key: 'Enter' });
    fire(heading, 'click');
    $('#b .sf-hc__sub a').focus();
    assert.equal($('#b').classList.contains('is-open'), true);
    $('#prev').focus();
    assert.equal($('#b').classList.contains('is-open'), false);
    assert.equal($('[data-sf-side]').classList.contains('has-open'), false);
});

test('on a touch screen a panel closed with a second tap is told closed', async () => {
    const { $, fire } = await start(true, { hover: false });
    const heading = $('#b .sf-hc__link');
    for (const state of ['true', 'false']) {
        fire(heading, 'pointerdown', { pointerType: 'touch' });
        fire($('#b'), 'mouseenter');
        fire(heading, 'click');
        assert.equal(heading.getAttribute('aria-expanded'), state);
    }
});

test('rows of the other kind of screen count for nothing: no panel, no focus', async () => {
    const { $, fire } = await start(true, { more: '<style>#a li, [data-sf-side] #c { display: none }</style>' });
    const link = $('#a .sf-hc__link');
    assert.equal(link.hasAttribute('aria-expanded'), false);
    fire(link, 'pointerdown', { pointerType: 'touch' });
    assert.equal(fire(link, 'click').defaultPrevented, false);
    $('#c').insertAdjacentHTML('afterend', '<li class="sf-hc__row sf-hc__row--more" id="d"><a class="sf-hc__link" href="#d">D</a></li>');
    fire($('[data-sf-side-all]'), 'click');
    assert.equal(document.activeElement, $('#d .sf-hc__link'));
});

test('a row opened from the keyboard is the only one shown, also over the one a mouse rests on', async () => {
    const { $, fire } = await start(true);
    fire($('[data-sf-side]'), 'mouseenter');
    fire($('#a'), 'mouseenter');
    const heading = $('#b .sf-hc__link');
    fire(heading, 'click');
    assert.equal($('#b').classList.contains('is-open'), true);
    assert.equal($('#a').classList.contains('is-shut'), true);
    assert.equal($('#a .sf-hc__link').getAttribute('aria-expanded'), 'false');
    heading.focus();
    fire(heading, 'keydown', { key: 'Escape' });
    assert.equal($('#b').classList.contains('is-open'), false);
    assert.equal($('#a').classList.contains('is-shut'), true);
    fire($('#a'), 'mouseleave');
    fire($('#a'), 'mouseenter');
    assert.equal($('#a').classList.contains('is-shut'), false);
    assert.equal($('#a .sf-hc__link').getAttribute('aria-expanded'), 'true');
});

test('the rows are told again where the website changes from phone to computer items', async () => {
    const { $, limits } = await start(true, { more: '<style id="kind">#a li { display: none }</style>' });
    assert.equal($('#a .sf-hc__link').hasAttribute('aria-expanded'), false);
    $('#kind').remove();
    limits['1024']();
    assert.equal($('#a .sf-hc__link').getAttribute('aria-expanded'), 'false');
});

test('the focus skips a row that waits only on the other kind of screen: it was there already', async () => {
    const { $, fire } = await start(true);
    $('#c').classList.add('shown');
    $('#c').insertAdjacentHTML('afterend', '<li class="sf-hc__row sf-hc__row--more" id="d"><a class="sf-hc__link" href="#d">D</a></li>');
    fire($('[data-sf-side-all]'), 'click');
    assert.equal(document.activeElement, $('#d .sf-hc__link'));
});

test('a panel closed with Esc under a resting mouse stays closed when the focus leaves the list', async () => {
    const { $, fire } = await start(true);
    fire($('#a'), 'mouseenter');
    $('#b .sf-hc__link').focus();
    fire($('#b .sf-hc__link'), 'keydown', { key: 'Escape' });
    $('#prev').focus();
    assert.equal($('#a').classList.contains('is-shut'), true);
});

test('a row kept shut under a resting mouse opens when the focus comes to it, not when the other row is folded', async () => {
    const { $, fire } = await start(true);
    fire($('[data-sf-side]'), 'mouseenter');
    fire($('#a'), 'mouseenter');
    const heading = $('#b .sf-hc__link');
    heading.focus();
    fire(heading, 'click');
    fire(heading, 'click');
    assert.equal($('#b').classList.contains('is-open'), false);
    assert.equal($('#a').classList.contains('is-shut'), true);
    fire(heading, 'click');
    $('#a1').focus();
    assert.equal($('#b').classList.contains('is-open'), false);
    assert.equal($('#a').classList.contains('is-shut'), false);
    assert.equal($('#a .sf-hc__link').getAttribute('aria-expanded'), 'true');
});

test('a resting mouse is not shut out of its row when another one is closed', async () => {
    const { $, fire } = await start(true);
    fire($('[data-sf-side]'), 'mouseenter');
    fire($('#b .sf-hc__link'), 'click');
    fire($('#a'), 'mouseenter');
    assert.equal($('#b').classList.contains('is-open'), false);
    assert.equal($('#a').classList.contains('is-shut'), false);
});

test('a panel closed with Esc stays closed when the mouse moves off it, while the focus is in its row', async () => {
    const { $, fire } = await start(true);
    $('#a .sf-hc__link').focus();
    fire($('#a'), 'mouseenter');
    fire($('#a .sf-hc__link'), 'keydown', { key: 'Escape' });
    fire($('#a'), 'mouseleave');
    assert.equal($('#a').classList.contains('is-shut'), true);
    assert.equal($('#a .sf-hc__link').getAttribute('aria-expanded'), 'false');
    fire($('#a'), 'mouseenter');
    assert.equal($('#a').classList.contains('is-shut'), false);
});

test('the row under the mouse stays shut when the focus moves on to the row opened over it', async () => {
    const { $, fire } = await start(true);
    fire($('[data-sf-side]'), 'mouseenter');
    fire($('#a'), 'mouseenter');
    $('#a .sf-hc__link').focus();
    fire($('#b .sf-hc__link'), 'click');
    $('#b a').focus();
    assert.equal($('#b').classList.contains('is-open'), true);
    assert.equal($('#a').classList.contains('is-shut'), true);
});

test('closing a row does not shut the one the mouse came to meanwhile', async () => {
    const { $, fire } = await start(true);
    fire($('#a'), 'mouseenter');
    fire($('#b .sf-hc__link'), 'click');
    fire($('#a'), 'mouseleave');
    fire($('#a'), 'mouseenter');
    fire(document.body, 'pointerdown');
    assert.equal($('#a').classList.contains('is-shut'), false);
});
