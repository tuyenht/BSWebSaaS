// The sums of the box «Nâng cấp bài viết / trang» (resources/js/admin-ai-upgrade.js), and the order of its requests
// as its view holds it (the x-data of ai-text-upgrade.blade.php, run here as the browser reads it).
// `node --test tests/js/admin-ai-upgrade.test.mjs`.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { upgradeNumber, upgradeOff, upgradeSafe, upgradeStill, upgradeSum } from '../../resources/js/admin-ai-upgrade.js';

const job = (most, grows = 0, why = '', beside = most) => ({ most, beside, grows, why });
const jobs = { headings: job(144), sections: job(780, 130), outro: job(330, 55), intro: job(480), polish: job(2520, 0, '', 2040), rewrite: job(2520) };

test('the jobs that only add are the ones to begin with, less one the text has no use for', () => {
    assert.deepEqual(upgradeSum(jobs, upgradeSafe(jobs)), { chosen: ['headings', 'sections', 'outro'], most: 1254, grows: 185 });
    assert.deepEqual(upgradeSafe({ ...jobs, headings: job(0, 0, 'nothing') }), ['sections', 'outro']);
});

test('the opening is paid for once when it is rewritten beside the whole text gone over', () => {
    assert.equal(upgradeSum(jobs, ['polish']).most, 2520);
    assert.equal(upgradeSum(jobs, ['polish', 'intro']).most, 2520);
});

test('rewriting the whole text takes the place of both edits', () => {
    assert.equal(upgradeOff(jobs, ['rewrite'], 'intro'), 'within');
    assert.deepEqual(upgradeSum(jobs, ['intro', 'polish', 'rewrite', 'outro']), { chosen: ['outro', 'rewrite'], most: 2850, grows: 55 });
});

test('a job that is off, or that nobody knows, is never chosen', () => {
    const short = { ...jobs, polish: job(300, 0, '', 0) };
    assert.deepEqual(upgradeSum(short, ['intro', 'polish', 'evil']).chosen, ['intro']);
    assert.equal(upgradeSum({ ...jobs, outro: job(0, 55, 'too_long') }, ['outro']).most, 0);
});

test('a refused start keeps the ticked jobs, less those the text can no longer have', () => {
    assert.deepEqual(upgradeStill(jobs, ['polish']), ['polish']);
    assert.deepEqual(upgradeStill({ ...jobs, polish: job(0, 0, 'nothing') }, ['outro', 'polish', 'evil']), ['outro']);
    // ticked before the whole text was: still there when that one is taken off again
    assert.deepEqual(upgradeStill(jobs, ['intro', 'rewrite']), ['intro', 'rewrite']);
    assert.deepEqual(upgradeStill(jobs, []), []);
});

/** The box's own scope, over a $wire whose requests end when the test says so. */
function box() {
    const asked = [];
    const ask = (name) => (...values) => new Promise((resolve) => { asked.push({ name, values, end: async () => { resolve(); await new Promise(setImmediate); } }); });
    const $wire = { seen: { ulid: 'x', run: 2 }, answer: { offer: { mark: 'm' } }, keep: ask('keep'), $parent: { putUpgrade: ask('put'), startUpgrade: ask('start') } };
    const view = readFileSync(new URL('../../app/Modules/Admin/resources/views/livewire/entries/ai-text-upgrade.blade.php', import.meta.url), 'utf8');
    const scope = new Function('$wire', `return (${view.match(/<div data-ai-upgrade x-data="([^"]+)"/)[1]});`)($wire);

    return { asked, scope, names: () => asked.map((one) => one.name) };
}

test('«Xong» waits for every text being kept or given back', async () => {
    const { asked, scope, names } = box();
    scope.keep('3', false);
    scope.keep('1', true);
    scope.put();
    await asked[0].end();
    scope.put();
    assert.deepEqual(names(), ['keep', 'keep']);
    assert.deepEqual(asked[0].values, ['3', false]);
    await asked[1].end();
    scope.put();
    assert.deepEqual(names(), ['keep', 'keep', 'put']);
});

test('nothing is given back while the texts go in', async () => {
    const { asked, scope, names } = box();
    scope.put();
    scope.keep('3', false);
    scope.put();
    assert.deepEqual(names(), ['put']);
    await asked[0].end();
    scope.keep('3', false);
    assert.deepEqual(names(), ['put', 'keep']);
});

test('numbers are written as the server writes them', () => {
    assert.deepEqual([0, 924, 1254, 1234567].map(upgradeNumber), ['0', '924', '1.254', '1.234.567']);
});
