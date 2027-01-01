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
            assert.ok(ratio(on(ink), on(hill)) >= 3 || hill.l < bg.l, `hills, hue ${hue}`);
        }
    }
});

test('the glyph reads at least 3:1 on the mixed tint of a browser that cannot take a colour apart', () => {
    const share = Number(css.match(/--nopic-bg: color-mix\(in srgb, var\(--color-primary\) (\d+)%, #fff\)/)[1]) / 100;
    const ink = light(hex(css.match(/--nopic-ink: (#[0-9a-f]{6});/)[1]).map(linear));
    for (const brand of ['#000000', '#ffffff', '#ff0000', '#00ff00', '#0000ff', '#ffff00', '#2050a0', '#7a1d1d']) {
        const tint = light(hex(brand).map((v) => linear(v * share + (1 - share))));
        assert.ok(ratio(ink, tint) >= 3, `${brand}: ${ratio(ink, tint)}`);
    }
});

// The two lines of the script, run on pictures of their own.
function pictures(list) {
    const lines = js.match(/const noPicture = [\s\S]*?noPicture\(img\)\);\n/)[0];
    let heard = null;
    const page = list.map((img) => {
        const frame = { marks: [], classList: { add: (name) => frame.marks.push(name) } };

        return { tagName: 'IMG', currentSrc: 'https://files.test/a.webp', complete: true, naturalWidth: 10, parentElement: { closest: () => (img.loose ? null : frame) }, frame, ...img };
    });
    new Function('document', 'addEventListener', lines)({ querySelectorAll: () => page }, (kind, run, capture) => {
        assert.deepEqual([kind, capture], ['error', true]);
        heard = run;
    });

    return { page, fail: (target) => heard({ target }) };
}

test('a picture that fails marks its frame, before or after the script runs, and nothing else does', () => {
    const { page, fail } = pictures([
        {}, // loaded
        { naturalWidth: 0 }, // failed before the script
        { naturalWidth: 0, currentSrc: 'https://files.test/logo.svg' }, // an SVG without a size
        { complete: false, naturalWidth: 0 }, // still to come
        { naturalWidth: 0, loose: true }, // no frame around it
    ]);

    assert.deepEqual(page.map((img) => img.frame.marks), [[], ['sf-nopic'], [], [], []]);
    fail(page[3]);
    assert.deepEqual(page[3].frame.marks, ['sf-nopic']);
    fail({ tagName: 'SCRIPT' });
    assert.ok(css.includes('.sf-nopic.sf-nopic {'));
});
