// Text the entry editor keeps on this device (resources/js/admin-kept.js) without a browser: one
// record per key with its time, a week's limit, a full store that says so, and the time shown.
// `node --test tests/js/admin-kept.test.mjs`.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://a.test/admin/entries/x/edit' });
globalThis.window = dom.window;
globalThis.document = dom.window.document;

const kept = await import('../../resources/js/admin-kept.js');
const store = window.localStorage;

test('a record is written under its own key and read back with its time', () => {
    store.clear();
    const rec = kept.write('bs-entry-kept:m1:e1:vi', { title: 'Mới' });
    assert.ok(rec);
    assert.deepEqual(kept.read('bs-entry-kept:m1:e1:vi').values, { title: 'Mới' });
    assert.equal(kept.read('bs-entry-kept:m2:e1:vi'), null);
});

test('records older than a week go, newer ones and other keys stay', () => {
    store.clear();
    const old = new Date(Date.now() - 8 * 24 * 3600 * 1000).toISOString();
    store.setItem('bs-entry-kept:m1:e1:vi', JSON.stringify({ at: old, values: {} }));
    store.setItem('bs-entry-kept:m1:e2:vi', JSON.stringify({ at: new Date().toISOString(), values: {} }));
    store.setItem('bs-entry-kept:m1:e3:vi', 'not json');
    store.setItem('other', 'x');
    kept.prune();
    assert.equal(store.getItem('bs-entry-kept:m1:e1:vi'), null);
    assert.notEqual(store.getItem('bs-entry-kept:m1:e2:vi'), null);
    assert.equal(store.getItem('bs-entry-kept:m1:e3:vi'), null);
    assert.equal(store.getItem('other'), 'x');
});

test('the kept values carry the share image, and whether each picture was changed in the form', () => {
    const form = { title: 'Mới', coverUlid: 'C1', coverTouched: false, shareUlid: 'S1', shareTouched: true, blocks: [] };
    const values = kept.valuesOf(form);
    assert.equal(values.shareUlid, 'S1');
    assert.equal(values.shareTouched, true);
    assert.equal(values.coverUlid, 'C1');
    assert.equal(values.coverTouched, false);
    // taken off and put back: the saved picture again, so nothing changed
    const back = kept.valuesOf({ ...form, coverTouched: true, saved: { coverUlid: 'C1', shareUlid: '' } });
    assert.equal(back.coverTouched, false);
    assert.equal(back.shareTouched, true);
    assert.equal(kept.valuesOf({ ...form, saved: { coverUlid: 'C1', shareUlid: 'S1' } }).shareTouched, false);
    // a form that does not say changed nothing
    assert.equal(kept.valuesOf({ blocks: [] }).coverTouched, false);
});

// tests/Feature/Admin/LegalDocumentEditorTest.php puts the same «kept» back into the editor
test('the kept values carry the boxes of a document this form changed, an emptied one too, and no box it left alone', () => {
    const { form, kept: values } = JSON.parse(readFileSync(new URL('../Fixtures/kept-legal.json', import.meta.url), 'utf8'));
    const got = JSON.parse(JSON.stringify(kept.valuesOf(form)));   // as the record is written: a field the form lacks is left out
    assert.deepEqual(got, values);
    assert.equal('legalIssuer' in got, false);
});

test('clearAll removes only the kept records', () => {
    store.clear();
    kept.write('bs-entry-kept:m1:e1:vi', {});
    kept.write('bs-entry-kept:m2:e9:en', {});
    store.setItem('bs-admin-activity', '1');
    kept.clearAll();
    assert.deepEqual(Object.keys(store).sort(), ['bs-admin-activity']);
});

test('a store that refuses the write answers null, so the caller keeps the dialog open', () => {
    const real = window.Storage.prototype.setItem;
    window.Storage.prototype.setItem = () => { throw new Error('QuotaExceededError'); };
    try {
        assert.equal(kept.write('bs-entry-kept:m1:e1:vi', { title: 'x' }), null);
    } finally {
        window.Storage.prototype.setItem = real;
    }
});

test('the time shows alone today and with the day otherwise', () => {
    const now = new Date().toISOString();
    assert.match(kept.when(now, { zone: 'Asia/Ho_Chi_Minh', format: 'dmy' }), /^\d{2}:\d{2}$/);
    assert.equal(kept.when('2026-01-02T03:04:00Z', { zone: 'Asia/Ho_Chi_Minh', format: 'dmy' }), '02/01/2026 10:04');
    assert.equal(kept.when('2026-01-02T03:04:00Z', { zone: 'Asia/Ho_Chi_Minh', format: 'iso' }), '2026-01-02 10:04');
    assert.equal(kept.when('nope', {}), '');
});

// admin-session.js (every admin page) finds and clears the records through admin-kept-keys.js; this file
// keeps its own copy so the editor's lazy part does not load the app chunk. Both must mean the same records.
test('the session dialog\'s lookup (admin-kept-keys.js) finds and clears exactly these records', async () => {
    const shared = await import('../../resources/js/admin-kept-keys.js');
    assert.equal(shared.PREFIX, kept.PREFIX);
    store.clear();
    store.setItem('other', 'x');
    assert.equal(shared.hasAny(), false);
    kept.write('bs-entry-kept:m1:e1:vi', {});
    kept.write('bs-entry-kept:m2:e9:en', {});
    assert.equal(shared.hasAny(), true);
    assert.deepEqual(shared.keys().sort(), ['bs-entry-kept:m1:e1:vi', 'bs-entry-kept:m2:e9:en']);
    shared.clearAll();
    assert.deepEqual(Object.keys(store), ['other']);
});

// The "Phiên đã hết hạn" page's «Khôi phục» preview tells the time through admin-kept-keys.js's copy
// of when(), for the same reason: both must print the same text for the same record and site.
test('the expired page\'s time (admin-kept-keys.js when) reads exactly as the editor\'s band', async () => {
    const shared = await import('../../resources/js/admin-kept-keys.js');
    const now = new Date().toISOString();
    const stamps = [now, '2026-01-02T03:04:00Z', '2025-12-31T23:59:00Z', 1767323040000, 'nope'];
    const cfgs = [{}, { zone: 'Asia/Ho_Chi_Minh', format: 'auto' }, { zone: 'America/New_York', format: 'mdy' }, { zone: 'UTC', format: 'iso' },
        { zone: 'Asia/Tokyo', format: 'long', lang: 'ja' }, { zone: 'Europe/Paris', format: 'long', lang: 'vi' }, { zone: 'Not/AZone', format: 'dmy' }];
    for (const at of stamps) {
        for (const cfg of cfgs) {
            assert.equal(shared.when(at, cfg), kept.when(at, cfg), `${at} ${JSON.stringify(cfg)}`);
        }
    }
    assert.equal(shared.when.toString(), kept.when.toString());
});

test('keeps a page\'s «Khung trang» only when this form changed it', () => {
    const frame = { head: 'mini', foot: 'site', toc: false, side: 'none', side_from: 'group' };
    const text = JSON.stringify(frame);
    assert.equal('pageFrame' in kept.valuesOf({ pageFrame: frame, saved: { pageFrame: text } }), false);
    assert.deepEqual(kept.valuesOf({ pageFrame: { ...frame, head: 'none' }, saved: { pageFrame: text } }).pageFrame, { ...frame, head: 'none' });
    assert.equal('pageFrame' in kept.valuesOf({ pageFrame: [], saved: { pageFrame: '[]' } }), false);
});
