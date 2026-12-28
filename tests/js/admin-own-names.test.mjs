// Parts that stand inside the shell's own x-data (the bell, the «Thông báo» page, the shared tree): Alpine writes a
// name no x-data on the way up declares on the outermost one, where two parts take each other's handle or timer:
// `node --test tests/js/admin-own-names.test.mjs`.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const FILES = ['admin-bell.js', 'admin-notifications.js', 'admin-tree.js'];

for (const file of FILES) {
    test(`${file}: every name it writes on itself is one it declares`, () => {
        const code = readFileSync(new URL(`../../resources/js/${file}`, import.meta.url), 'utf8').replace(/^\s*\/\/.*$/gm, '');
        const written = new Set(Array.from(code.matchAll(/\bthis\.([A-Za-z_]\w*)\s*(?:=(?!=)|\+\+|--|\+=|-=|\?\?=|\|\|=)/g), (m) => m[1]));
        // the part's own names stand at the depth of its init(); a deeper `name:` belongs to some other object
        const depth = /^( +)init\(\) \{/m.exec(code)[1];
        const declared = new Set(Array.from(code.matchAll(new RegExp(`^${depth}([A-Za-z_]\\w*):`, 'gm')), (m) => m[1]));

        assert.ok(written.size > 0, 'the names were read');
        assert.deepEqual([...written].filter((name) => !declared.has(name)), []);
    });
}
