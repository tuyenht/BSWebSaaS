/**
 * The storefront table of scripts/contrast-check.mjs shows what a page prints: the script's roles for
 * its sample brands are the ones in the shared fixture, which ThemeResolverTest holds the PHP to.
 */
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath(new URL('../../', import.meta.url));
const expected = JSON.parse(readFileSync(new URL('../fixtures/storefront-brand-roles.json', import.meta.url), 'utf8'));

test('the storefront contrast table prints the roles a page prints', () => {
    const report = execFileSync(process.execPath, ['scripts/contrast-check.mjs'], { cwd: root, encoding: 'utf8' });
    const table = report.split('**Storefront — chữ màu thương hiệu**')[1].split('**Storefront — placeholder**')[0];
    const rows = table.split('\n').filter((line) => /^\| [^|]+ \| `#/.test(line)).map((line) => line.split('|'));
    const colours = (cell) => cell.match(/#[0-9a-f]{6}/g);

    assert.deepEqual(rows.map((cells) => ({
        primary: colours(cells[2])[0],
        text: colours(cells[3])[0],
        onDark: colours(cells[6])[0],
        onPrimary: colours(cells[8])[0],
        fill: colours(cells[9])[1],
    })), expected.map(({ primary, text, onDark, onPrimary, fill }) => ({ primary, text, onDark, onPrimary, fill })));
});
