// The writing area stands on the admin's own surface and spacing, in the light and the dark theme. The engine's
// sheet (jodit.min.css) loads after ours and paints a white page, so a rule of ours on the same boxes counts only
// when it outranks the engine's: light words of the dark theme on that white page cannot be read.
// `node --test tests/js/admin-rich-editor-surface.test.mjs`.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const css = (name) => readFileSync(new URL(`../../resources/css/${name}`, import.meta.url), 'utf8').replace(/\/\*[\s\S]*?\*\//g, '');

/** Every plain rule with its whole selector (nested `&` rules get their parent's), one entry per selector. */
function rules(text) {
    const out = [];
    const stack = [];
    let head = '';
    for (const ch of text) {
        if (ch === '{') {
            const own = head.slice(head.lastIndexOf(';') + 1).trim();
            const up = stack.filter((s) => !s.head.startsWith('@')).at(-1);
            if (stack.length) {
                stack.at(-1).body += head;
            }
            stack.push({ head: own.includes('&') && up ? own.replaceAll('&', up.head) : own, body: '' });
            head = '';
        } else if (ch === '}') {
            const s = stack.pop();
            s.body += head;
            head = '';
            out.push(...s.head.split(',').map((sel) => ({ sel: sel.trim(), body: s.body })));
        } else {
            head += ch;
        }
    }

    return out;
}
// classes, attributes and :not(.x): what the engine's own rules on these boxes are made of (three of them)
const weight = (sel) => (sel.match(/\.[\w-]+|\[[^\]]+\]/g) || []).length;
const all = [...rules(css('admin-rich-editor.css')), ...rules(css('admin-builder.css'))];

test('a rule that takes the engine\'s white page away outranks it, in each of the three writing areas', () => {
    const page = all.filter((r) => /\.jodit-workplace$/.test(r.sel) && /background/.test(r.body) && weight(r.sel) > 3);
    for (const area of ['.rte ', '.tx__area ', '.pb-pv__area ']) {
        assert.ok(page.some((r) => r.sel.startsWith(area) && /background: transparent/.test(r.body)), area);
    }
});

test('a rule on the room around the words, their height or their size outranks the sheet of the engine', () => {
    const words = all.filter((r) => /\.jodit-wysiwyg$/.test(r.sel) && /padding|(min|max)-height|font-size/.test(r.body));
    assert.deepEqual(words.filter((r) => weight(r.sel) <= 3).map((r) => r.sel), []);
    for (const area of ['.rte ', '.tx__area ', '.pb-pv__area ']) {
        assert.ok(words.some((r) => r.sel.startsWith(area) && /padding/.test(r.body)), area);
    }
    assert.ok(words.some((r) => r.sel.startsWith('.rte ') && /font-size: max\(16px/.test(r.body)), 'the 16px floor for a finger');
});
