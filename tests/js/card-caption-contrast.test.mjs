// The words on a photo card (resources/css/sf-cards.css): white on the veil behind them, whatever the photo is.
// `node --test tests/js/card-caption-contrast.test.mjs`.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const css = readFileSync(new URL('../../resources/css/sf-cards.css', import.meta.url), 'utf8');
const linear = (c) => (c / 255 <= 0.04045 ? c / 255 / 12.92 : ((c / 255 + 0.055) / 1.055) ** 2.4);
const lum = (rgb) => 0.2126 * linear(rgb[0]) + 0.7152 * linear(rgb[1]) + 0.0722 * linear(rgb[2]);
const over = (rgb, a, under) => rgb.map((c, i) => c * a + under[i] * (1 - a));

test('white words on a white photo keep a contrast of 4.5 to 1 at the thinnest part of the veil behind them', () => {
    const rule = /\n\.sf-card__caption \{([^}]*)\}/.exec(css)[1];
    const [, top] = /padding: ([\d.]+)rem /.exec(rule);
    const stops = [...rule.matchAll(/rgb\((\d+) (\d+) (\d+) \/ ([\d.]+)\)/g)].map((m) => m.slice(1).map(Number));
    const [, fade] = /calc\(100% - ([\d.]+)rem\)/.exec(rule);
    assert.equal(stops.length, 3);
    assert.ok(Number(fade) < Number(top), 'the fade is in the padding, above the first word');
    const [bottom, thin] = stops;
    assert.ok(bottom[3] >= thin[3]);
    const ratio = 1.05 / (lum(over(thin.slice(0, 3), thin[3], [255, 255, 255])) + 0.05);
    assert.ok(ratio >= 4.5, `${ratio.toFixed(2)} to 1`);
});

test('the name of a photo card stays white under the pointer', () => {
    assert.doesNotMatch(css, /\.sf-card--product-overlay:hover \.sf-card__title/);
});
