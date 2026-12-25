// What counts as an empty text for the post editor's «Bắt đầu bài» and card (resources/js/admin-writer-start.js).
// `node --test tests/js/admin-writer-start.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { blankText } from '../../resources/js/admin-writer-start.js';

test('what the writing area holds before anything is written is empty', () => {
    for (const html of ['', null, undefined, '<p><br></p>', '<p> </p>\n', '<p>&nbsp;</p>', '<h2>\u200b</h2>', '<p>\u00a0&#160;</p>']) {
        assert.equal(blankText(html), true, JSON.stringify(html));
    }
});

test('a letter, a picture, a video frame, a table or a rule is something written', () => {
    for (const html of ['a', '<p>Đ</p>', '<p>&amp;</p>', '<img src="/a.jpg">', '<iframe src="https://a.test"></iframe>', '<hr>', '<table><tbody></tbody></table>']) {
        assert.equal(blankText(html), false, html);
    }
});
