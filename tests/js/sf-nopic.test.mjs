// The place of a picture that is not there (resources/css/storefront.css --nopic-*): its glyph reads at least 3:1 on
// the tint whatever the brand colour is, and a picture that fails to load turns its frame into it (storefront.js).
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const css = readFileSync(new URL('../../resources/css/storefront.css', import.meta.url), 'utf8');
const js = readFileSync(new URL('../../resources/js/storefront.js', import.meta.url), 'utf8');

const linear = (v) => (v <= 0.04045 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4);
const light = ([r, g, b]) => 0.2126 * r + 0.7152 * g + 0.0722 * b;
const ratio = (a, b) => (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
const hex = (h) => [1, 3, 5].map((i) => parseInt(h.slice(i, i + 2), 16) / 255);

// oklch to linear sRGB, cut to what a screen shows
function oklch(l, c, h) {
    const [a, b] = [c * Math.cos((h * Math.PI) / 180), c * Math.sin((h * Math.PI) / 180)];
    const [L, M, S] = [l + 0.3963377774 * a + 0.2158037573 * b, l - 0.1055613458 * a - 0.0638541728 * b, l - 0.0894841775 * a - 1.291485548 * b].map((v) => v ** 3);

    return [4.0767416621 * L - 3.3077115913 * M + 0.2309699292 * S, -1.2684380046 * L + 2.6097574011 * M - 0.3413193965 * S, -0.0041960863 * L - 0.7034186147 * M + 1.707614701 * S]
        .map((v) => Math.min(1, Math.max(0, v)));
}

const part = (name) => {
    const found = css.match(new RegExp(`--nopic-${name}: oklch\\(from var\\(--color-primary\\) ([\\d.]+) min\\(c, ([\\d.]+)\\) h\\)`));
    assert.ok(found, `--nopic-${name} is a lightness of its own with the brand's hue`);

    return { l: Number(found[1]), c: Number(found[2]) };
};

test('the glyph reads at least 3:1 on the tint and on the hills for every hue, vivid or grey', () => {
    const [bg, hill, ink] = ['bg', 'hill', 'ink'].map(part);
    for (let hue = 0; hue < 360; hue += 3) {
        for (const chroma of [0, 0.03, 0.06, 0.1, 0.2, 0.3]) {
            const on = (p) => light(oklch(p.l, Math.min(p.c, chroma), hue));
            assert.ok(ratio(on(ink), on(bg)) >= 3, `tint, hue ${hue}, chroma ${chroma}: ${ratio(on(ink), on(bg))}`);
            assert.ok(ratio(on(ink), on(hill)) >= 3, `hills, hue ${hue}, chroma ${chroma}: ${ratio(on(ink), on(hill))}`);
        }
    }
});

test('the glyph reads at least 3:1 on the mixed tint of a browser that cannot take a colour apart', () => {
    const shares = ['bg', 'hill'].map((name) => Number(css.match(new RegExp(`--nopic-${name}: color-mix\\(in srgb, var\\(--color-primary\\) (\\d+)%, #fff\\)`))[1]) / 100);
    const ink = light(hex(css.match(/--nopic-ink: (#[0-9a-f]{6});/)[1]).map(linear));
    for (const brand of ['#000000', '#ffffff', '#ff0000', '#00ff00', '#0000ff', '#ffff00', '#2050a0', '#7a1d1d']) {
        for (const share of shares) {
            const tint = light(hex(brand).map((v) => linear(v * share + (1 - share))));
            assert.ok(ratio(ink, tint) >= 3, `${brand}, ${share}: ${ratio(ink, tint)}`);
        }
    }
});

test('the fixed grey of a picture that has no frame reads at least 3:1 on the tint of any brand colour', () => {
    const bg = part('bg');
    const ink = light(hex(css.match(/img\.sf-nopic-self\.sf-nopic-self \{[^}]*fill='%23([0-9a-f]{6})'/)[1].replace(/^/, '#')).map(linear));
    for (let hue = 0; hue < 360; hue += 3) {
        for (const chroma of [0, 0.03, 0.06, 0.1, 0.2, 0.3]) {
            assert.ok(ratio(ink, light(oklch(bg.l, Math.min(bg.c, chroma), hue))) >= 3, `hue ${hue}, chroma ${chroma}`);
        }
    }
});

test('white words read at least 4.5:1 on the calm ground of a large picture', () => {
    const ground = css.match(/img\.sf-nopic-ground\.sf-nopic-ground \{[^}]*no-repeat (#[0-9a-f]{6});/)[1];
    assert.ok(ratio(1, light(hex(ground).map(linear))) >= 4.5);
});

// The script's own lines, run on pictures of their own.
const lines = js.match(/const FRAMES = [\s\S]*?\n\}\);\n(?=\n\/\/ A lazy photo)/)[0];

function classes() {
    const marks = [];

    return { marks, add: (name) => marks.push(name), remove: (...names) => marks.splice(0, marks.length, ...marks.filter((mark) => !names.includes(mark))) };
}

// `is` is the picture's own class, `in` the class of the box around it.
function pictures(list) {
    const heard = {};
    const page = list.map((img) => {
        const frame = { classList: classes() };
        const parentElement = { closest: (selectors) => (selectors.split(', ').includes(`.${img.in ?? 'sf-card__frame'}`) ? frame : null) };
        const one = {
            tagName: 'IMG', currentSrc: 'https://files.test/a.webp', complete: true, naturalWidth: 10, alt: '', parentElement, frame,
            classList: classes(), matches: (selectors) => selectors.split(', ').includes(`.${img.is}`), replaceWith: (other) => (one.now = other), ...img,
        };

        return one;
    });
    // An <img> says nothing to the page as it fails or loads: the document hears it on the way down (capture).
    const addEventListener = (kind, run, capture) => {
        assert.equal(capture, true);
        heard[kind] = run;
    };
    // what the script asks for again, each an <img> of its own
    const asked = [];
    class Image { constructor() { asked.push(this); } }
    new Function('document', 'Image', lines)({ querySelectorAll: () => page, createElement: (tag) => ({ tag }), addEventListener }, Image);

    return { page, asked, fail: (target) => heard.error({ target }), load: (target) => heard.load({ target }) };
}

test('a picture that fails marks its frame, before or after the script runs, and nothing else does', () => {
    const { page, fail } = pictures([
        {}, // loaded
        { naturalWidth: 0 }, // failed before the script
        { naturalWidth: 0, currentSrc: 'https://files.test/logo.svg' }, // an SVG without a size
        { complete: false, naturalWidth: 0 }, // still to come
        { naturalWidth: 0, in: 'nothing' }, // no frame around it
    ]);

    assert.deepEqual(page.map((img) => img.frame.classList.marks), [[], ['sf-nopic'], [], [], []]);
    fail(page[3]);
    assert.deepEqual(page[3].frame.classList.marks, ['sf-nopic']);
    fail({ tagName: 'SCRIPT' });
    assert.ok(css.includes('.sf-nopic.sf-nopic {'));
});

test('an SVG without a size is asked for again and marked only when it does not come', () => {
    const { page, asked } = pictures([
        { naturalWidth: 0, currentSrc: 'https://files.test/one.svg', is: 'partners__logo', alt: 'Một' },
        { naturalWidth: 0, currentSrc: 'https://files.test/two.svg?v=1', is: 'partners__logo', alt: 'Hai' },
        {},
    ]);
    assert.deepEqual(asked.map((img) => img.src), ['https://files.test/one.svg', 'https://files.test/two.svg?v=1']);
    assert.deepEqual([page[0].now, page[1].now], [undefined, undefined]);
    asked[1].onerror();
    assert.deepEqual([page[0].now, page[1].now?.textContent], [undefined, 'Hai']);
});

test('the row of logos is narrowed as a whole, so a row holds the columns the block has', () => {
    const rail = readFileSync(new URL('../../resources/css/sf-rail.css', import.meta.url), 'utf8');
    assert.match(rail, /\.partners \.sf-rail__list--grid \{[^}]*max-width: calc\(13rem \* var\(--sf-c\) \+ var\(--sf-gap\) \* \(var\(--sf-c\) - 1\)\)/);
    assert.doesNotMatch(rail, /\.partners [^{]*> li \{[^}]*max-width/);
});

test('a frame keeps its own place, and nothing over it or on it takes the glyph under 3:1', () => {
    const of = (file) => readFileSync(new URL(`../../resources/css/${file}.css`, import.meta.url), 'utf8');
    const rule = (sheet, selector) => sheet.split(`\n${selector} {`)[1]?.split('}')[0] ?? '';
    const cards = of('sf-cards');
    // a position with any weight would beat the frame that stays in view beside the text
    assert.doesNotMatch(rule(css, '.sf-nopic.sf-nopic'), /position/);
    assert.match(rule(css, ':where(.sf-nopic)'), /position: relative/);
    // three classes: the frame's own ground stands later in the same file with two
    assert.match(rule(cards, '.sf-card--product-overlay .sf-card__frame.sf-nopic'), /--nopic-bg: #5b6b85;[^}]*background: var\(--nopic-bg\)/);
    assert.match(rule(cards, '.sf-card--project .sf-nopic .sf-card__shade'), /display: none/);
    assert.match(rule(of('sf-product'), '.product__thumb.sf-nopic'), /opacity: 1;/);
});

test('every picture frame of the blocks and layouts is marked', () => {
    const frames = ['sf-card__frame', 'sf-gallery__zoom', 'about__media', 'sf-zigzag__media', 'sf-cols__picture', 'sf-ha__item', 'entry-grid__photo',
        'sf-hc__pic', 'sf-branch__photo', 'sf-cap__photo', 'product__main', 'product__thumb', 'post-cover__frame', 'post-band__media'];
    const { page } = pictures(frames.map((name) => ({ naturalWidth: 0, in: name })));

    page.forEach((img, i) => assert.deepEqual([img.frame.classList.marks, img.classList.marks], [['sf-nopic'], []], frames[i]));
});

test('a picture with words on it takes the calm ground, one with no frame takes the tint itself', () => {
    const grounds = ['hero__bg', 'sf-slide__img', 'sf-s__img', 'page-band__bg', 'sf-video__poster'];
    const bare = ['sf-member__photo', 'sf-quote__avatar', 'slot-recent__img', 'sf-search__img', 'sf-rw__pics img'];
    const { page } = pictures([...grounds, ...bare].map((name) => ({ naturalWidth: 0, is: name })));

    assert.deepEqual(page.map((img) => img.classList.marks), [...grounds.map(() => ['sf-nopic-ground']), ...bare.map(() => ['sf-nopic-self'])]);
    assert.deepEqual(page.map((img) => img.frame.classList.marks), page.map(() => []));
});

test('a word longer than the page is wide breaks in every page body', () => {
    assert.match(css, /\nmain \{\n    overflow-wrap: break-word;\n\}/);
    // a box that grows with its longest word is held to its place
    for (const [file, selector, held] of [
        ['sf-about', '.about > *', 'min-width: 0;'], ['sf-lists', '.sf-empty-state > *', 'max-width: 100%;'], ['sf-lists', '.category__title', 'max-width: 100%;'],
        ['sf-cards', '.entry-grid__heading', 'max-width: 100%;'], ['sf-cards', '.latest-posts h2', 'max-width: 100%;'],
        ['sf-form', '.contact__heading', 'max-width: 100%;'], ['sf-form', '.contact__email', 'max-width: 100%;'],
    ]) {
        const sheet = readFileSync(new URL(`../../resources/css/${file}.css`, import.meta.url), 'utf8');
        assert.ok((sheet.split(`\n${selector} {`)[1]?.split('}')[0] ?? '').includes(held), selector);
    }
});

test('a partner logo that fails gives way to the partner name, and with no name is hidden in its place', () => {
    const long = 'Công ty trách nhiệm hữu hạn Một';
    const { page } = pictures(['Đối tác A', long, ' '].map((alt) => ({ naturalWidth: 0, is: 'partners__logo', alt })));

    assert.deepEqual(page[0].now, { tag: 'span', className: 'partners__name', textContent: 'Đối tác A' });
    assert.deepEqual(page[1].now, { tag: 'span', className: 'partners__name partners__name--long', textContent: long });
    assert.deepEqual([page[2].now, page[2].classList.marks], [undefined, ['sf-nopic-gone']]);
});

test('a file that loads after one that failed in the same place takes the mark away', () => {
    const { page, load } = pictures([{ naturalWidth: 0, in: 'product__main' }, { naturalWidth: 0 }, { naturalWidth: 0, is: 'hero__bg' }, { naturalWidth: 0, is: 'sf-search__img' }]);
    const marks = () => page.map((img) => [...img.frame.classList.marks, ...img.classList.marks]);
    assert.deepEqual(marks(), [['sf-nopic'], ['sf-nopic'], ['sf-nopic-ground'], ['sf-nopic-self']]);
    page.forEach(load);
    load({ tagName: 'SCRIPT' });
    assert.deepEqual(marks(), [[], [], [], []]);
});
