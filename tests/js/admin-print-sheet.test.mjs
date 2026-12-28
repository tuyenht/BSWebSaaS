// The payment request of an order, in the browser (resources/js/admin-print-sheet.js): printed with the look of the
// paper it brings along, which nothing else depends on. `node --test tests/js/admin-print-sheet.test.mjs`.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { registerHooks } from 'node:module';
import { test } from 'node:test';

// a stylesheet the script brings along: noted here, and nothing to node
const styles = [];
registerHooks({
    resolve: (name, context, next) => {
        if (!name.endsWith('.css')) {
            return next(name, context);
        }
        styles.push(name);

        return { url: 'data:text/javascript,', shortCircuit: true };
    },
});
const { bsPrintSheet } = await import('../../resources/js/admin-print-sheet.js');
const source = (file) => readFileSync(new URL(`../../resources/${file}`, import.meta.url), 'utf8');

test('hands the payment request to the browser to print', () => {
    let printed = 0;
    globalThis.window = { print: () => { printed++; } };
    bsPrintSheet().print();
    delete globalThis.window;
    assert.equal(printed, 1);
});

test('brings the look of the paper along, alone: a lost stylesheet stops no other part', () => {
    assert.deepEqual(styles, ['../css/admin-print.css']);
    assert.match(source('js/admin-lazy.js'), /bsPrintSheet: \(\) => import\('\.\/admin-print-sheet\.js'\)/);
    for (const other of ['css/app.css', 'js/app.js', 'js/admin-new-plan.js']) {
        assert.doesNotMatch(source(other), /admin-print/, other);
    }
});

test('cuts no row and no marked block of the paper in two', () => {
    assert.match(source('css/admin-print.css'), /\[data-print-sheet\] :is\(dl > \*, \[data-print-whole\]\) \{\s*break-inside: avoid;/);
});
