// The sums of the box «Nâng cấp bài viết / trang» (resources/js/admin-ai-upgrade.js).
// `node --test tests/js/admin-ai-upgrade.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { upgradeNumber, upgradeOff, upgradeSafe, upgradeSum } from '../../resources/js/admin-ai-upgrade.js';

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

test('numbers are written as the server writes them', () => {
    assert.deepEqual([0, 924, 1254, 1234567].map(upgradeNumber), ['0', '924', '1.254', '1.234.567']);
});
