// The guard around the storefront's axe scan (scripts/storefront/axe-scan.mjs): a page that did not
// load is scanned once more and never counts as scanned. `node --test tests/js/axe-scan.test.mjs`.
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { chmodSync, existsSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { delimiter, join } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { gate } from '../../scripts/storefront/axe-scan.mjs';

const HOME = 'https://x.test/#noi-dung';
const NEWS = 'https://x.test/tin-tuc#noi-dung';
const clean = (url) => ({ url, violations: [] });
const bad = (url) => ({ url, violations: [{ id: 'color-contrast' }] });
// what axe saves when Chrome could not reach the page: its own error page, whose viewport tag stops zooming
const errorPage = { url: 'chrome-error://chromewebdata/', violations: [{ id: 'meta-viewport' }] };

/** Answers the scans in turn and keeps what each was asked. */
function run(...answers) {
    const asked = [];
    const lines = [];
    const code = gate([HOME, NEWS], (urls) => {
        asked.push(urls);
        assert.ok(answers.length >= asked.length, 'one scan too many');
        return answers[asked.length - 1];
    }, (line) => lines.push(line));
    return { code, asked, log: lines.join('\n') };
}

test('pages that all load and are clean pass on one scan', () => {
    const r = run({ code: 0, results: [clean(HOME), clean(NEWS)] });
    assert.deepEqual([r.code, r.asked, r.log], [0, [[HOME, NEWS]], '']);
});

test('a page that did not load is scanned once more, alone, and passes when it is clean', () => {
    const r = run({ code: 1, results: [errorPage, clean(NEWS)] }, { code: 0, results: [clean(HOME)] });
    assert.deepEqual([r.code, r.asked], [0, [[HOME, NEWS], [HOME]]]);
});

test('an error page without violations is no pass either', () => {
    const r = run({ code: 0, results: [{ ...errorPage, violations: [] }, clean(NEWS)] }, { code: 0, results: [clean(HOME)] });
    assert.equal(r.asked.length, 2);
});

test('a page that does not load twice fails, and the message names it and nothing else', () => {
    const r = run({ code: 1, results: [errorPage, clean(NEWS)] }, { code: 1, results: [errorPage] });
    assert.deepEqual([r.code, r.asked.length], [1, 2]);
    const twice = r.log.split('\n').filter((line) => line.includes('did not load, twice'));
    assert.equal(twice.length, 1);
    assert.ok(twice[0].includes(HOME) && !r.log.includes(NEWS));
});

test('a violation on a loaded page fails at once, even beside a page that did not load', () => {
    const alone = run({ code: 1, results: [clean(HOME), bad(NEWS)] });
    assert.deepEqual([alone.code, alone.asked.length], [1, 1]);
    const beside = run({ code: 1, results: [errorPage, bad(NEWS)] });
    assert.deepEqual([beside.code, beside.asked.length], [1, 1]);
    assert.ok(beside.log.includes(HOME));
});

test('a violation found by the second scan fails', () => {
    const r = run({ code: 1, results: [errorPage, clean(NEWS)] }, { code: 1, results: [bad(HOME)] });
    assert.deepEqual([r.code, r.asked.length], [1, 2]);
});

test('no saved result, or one page short, never passes', () => {
    assert.equal(run({ code: 0, results: null }).code, 1);
    assert.equal(run({ code: 0, results: [clean(HOME)] }, { code: 0, results: [] }).code, 1);
});

test('the command hands axe every option, never reads the first result as the second, and keeps it', () => {
    const dir = mkdtempSync(join(tmpdir(), 'axe-scan-'));
    try {
        // a stand-in for `pnpm exec axe`: notes its arguments, saves an error page on the first call only
        const log = join(dir, 'calls');
        const page = JSON.stringify([errorPage]);
        writeFileSync(join(dir, 'pnpm'), `#!/bin/sh\necho "$@" >> '${log}'\n[ "$(wc -l < '${log}')" -gt 1 ] || { echo '${page}' > '${dir}/r.json'; exit 1; }\n`);
        chmodSync(join(dir, 'pnpm'), 0o755);
        const script = fileURLToPath(new URL('../../scripts/storefront/axe-scan.mjs', import.meta.url));
        const r = spawnSync(process.execPath, [script, HOME, '--tags', 'wcag2a,wcag2aa', '--save', 'r.json', '--dir', dir, '--exit'], {
            env: { ...process.env, PATH: dir + delimiter + process.env.PATH }, encoding: 'utf8',
        });
        assert.equal(r.status, 1);
        assert.match(r.stderr, /without saving a result/);
        assert.ok(!existsSync(join(dir, 'r.json')));
        assert.deepEqual(JSON.parse(readFileSync(join(dir, 'first-scan-r.json'), 'utf8')), [errorPage]);
        const call = `exec axe ${HOME} --tags wcag2a,wcag2aa --save r.json --dir ${dir} --exit`;
        assert.deepEqual(readFileSync(log, 'utf8').trim().split('\n'), [call, call]);
    } finally {
        rmSync(dir, { recursive: true, force: true });
    }
});
