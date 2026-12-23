#!/usr/bin/env node
// The axe scan of the `cwv` CI job, with one guard around it: a page that did not load can neither
// pass nor fail the accessibility gate. Now and then the first navigation of a freshly started Chrome
// fails; axe then reads Chrome's own "this site can't be reached" page and reports its violations as
// ours (or none at all). Such a page is recorded under a chrome-error:// address. It is scanned once
// more; when it still does not load, the job fails with a message that says so.
// A violation on a page that did load fails at once, without a second scan.
//
//   node scripts/storefront/axe-scan.mjs <url>... --save <file> --dir <dir> --exit [other axe options]
import { spawnSync } from 'node:child_process';
import { existsSync, readFileSync, renameSync, rmSync } from 'node:fs';
import { join } from 'node:path';
import { pathToFileURL } from 'node:url';

const isUrl = (arg) => /^https?:\/\//.test(arg);

/** The asked addresses axe has no scan of: Chrome's error page stood in for them, or no result came back. axe answers in the order asked. */
export function unloadedPages(urls, results) {
    return urls.filter((_, i) => !results[i] || String(results[i].url).startsWith('chrome-error://'));
}

/** True when a page that did load has a violation. */
export function hasRealViolation(results) {
    return results.some((r) => !String(r.url).startsWith('chrome-error://') && r.violations.length > 0);
}

/**
 * Runs `scan(urls)` ({ code, results }, results null when axe saved nothing), again at most once and only for
 * the pages that did not load. Returns the exit code of the step.
 */
export function gate(urls, scan, log = console.error) {
    let asked = urls;
    for (let attempt = 1; ; attempt++) {
        const { code, results } = scan(asked);
        if (results === null) {
            log('axe ended without saving a result.');
            return code || 1;
        }
        const missing = unloadedPages(asked, results);
        if (hasRealViolation(results)) {
            missing.forEach((url) => log(`Not scanned, the page did not load: ${url}`));
            return code || 1;
        }
        if (missing.length === 0) return code;
        if (attempt === 2) {
            missing.forEach((url) => log(`The page did not load, twice, so it was never scanned (this is not an accessibility failure): ${url}`));
            return 1;
        }
        missing.forEach((url) => log(`The page did not load, scanning it once more: ${url}`));
        asked = missing;
    }
}

function main(args) {
    const option = (name) => args[args.indexOf(name) + 1];
    if (!args.includes('--save') || !args.includes('--dir') || !args.some(isUrl)) {
        console.error('usage: axe-scan.mjs <url>... --save <file> --dir <dir> [axe options]');
        return 2;
    }
    const file = join(option('--dir'), option('--save'));
    const first = join(option('--dir'), `first-scan-${option('--save')}`);
    const options = args.filter((arg) => !isUrl(arg));
    // never read, nor upload, the result of an earlier run
    [file, first].forEach((path) => rmSync(path, { force: true }));

    return gate(args.filter(isUrl), (urls) => {
        if (existsSync(file)) renameSync(file, first); // the second scan keeps the first one's result beside its own
        const { status, error } = spawnSync('pnpm', ['exec', 'axe', ...urls, ...options], { stdio: 'inherit' });
        if (error) console.error(error.message);
        let results = null;
        try {
            results = JSON.parse(readFileSync(file, 'utf8'));
        } catch {
            // axe stopped before saving: gate() fails the step
        }
        return { code: status ?? 1, results: Array.isArray(results) ? results : null };
    });
}

if (import.meta.url === pathToFileURL(process.argv[1] ?? '').href) process.exit(main(process.argv.slice(2)));
