// The features of a plan a customer puts together, in the browser (resources/js/admin-new-plan.js): sent once per
// pause, nobody goes on before their price is back, asked again by itself only while no answer comes at all.
// `node --test tests/js/admin-new-plan.test.mjs`.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { registerHooks } from 'node:module';
import { mock, test } from 'node:test';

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
const { bsNewPlan, bsPrintSheet } = await import('../../resources/js/admin-new-plan.js');

const settle = async () => { for (let i = 0; i < 5; i++) { await Promise.resolve(); } };
let online = true;
let hidden = false;
Object.defineProperty(globalThis, 'navigator', { configurable: true, value: { get onLine() { return online; } } });
globalThis.document = { get hidden() { return hidden; } };

// The part on a page: `sent` holds each request waiting for its answer.
function part(t, choice = {}) {
    mock.timers.enable({ apis: ['setTimeout'] });
    t.after(() => { mock.timers.reset(); online = true; hidden = false; });
    const sent = [];
    const it = Object.assign(bsNewPlan(), {
        waits: false,
        stuck: false,
        $refs: { say: { textContent: '' }, lost: { textContent: 'No price' } },
        $wire: { choice, $refresh: () => new Promise((yes, no) => { sent.push({ choice: { ...it.$wire.choice }, answer: yes, fail: (status) => no({ status }) }); }) },
    });

    return { it, sent, after: async (ms) => { mock.timers.tick(ms); await settle(); } };
}
const row = (nwFeature, max = 1, name = nwFeature) => ({ closest: () => ({ dataset: { nwFeature, max: String(max), name } }) });

test('sends what is ticked once the customer pauses, and waits for its price', async (t) => {
    const { it, sent, after } = part(t, { news: 0, jobs: 0 });
    it.tick(row('news'), 1);
    assert.equal(it.waits, true);
    await after(400);
    it.tick(row('jobs'), 1);
    await after(400);
    assert.equal(sent.length, 0);
    await after(100);
    assert.deepEqual(sent.map((s) => s.choice), [{ news: 1, jobs: 1 }]);
    assert.equal(it.waits, true);
    sent[0].answer();
    await settle();
    assert.equal(it.waits, false);
});

test('an answer to an earlier choice ends no wait and stops nothing', async (t) => {
    const { it, sent, after } = part(t);
    it.tick(row('news'), 1);
    await after(500);
    it.tick(row('jobs'), 1);
    sent[0].answer();
    await settle();
    assert.equal(it.waits, true);
    await after(500);
    it.tick(row('docs'), 1);
    sent[1].fail(500);
    await settle();
    assert.deepEqual([it.waits, it.stuck], [true, false]);
    await after(500);
    sent[2].answer();
    await settle();
    assert.equal(it.waits, false);
});

test('any error the server answers with stops it, says so, and asks again only when told to', async (t) => {
    const { it, sent, after } = part(t);
    it.tick(row('news'), 1);
    await after(500);
    sent[0].fail(500);
    await settle();
    assert.deepEqual([it.waits, it.stuck, it.$refs.say.textContent], [true, true, 'No price']);
    await after(60000);
    it.again();
    await after(0);
    assert.equal(sent.length, 1);
    it.price(0);
    assert.equal(it.stuck, false);
    await after(0);
    sent[1].answer();
    await settle();
    assert.deepEqual([it.waits, it.stuck], [false, false]);
});

test('with no answer at all it asks again by itself, but only while online and looked at', async (t) => {
    const { it, sent, after } = part(t);
    it.tick(row('news'), 1);
    await after(500);
    sent[0].fail(null);
    await settle();
    assert.deepEqual([it.waits, it.stuck], [true, false]);
    await after(4000);
    assert.equal(sent.length, 2);
    online = false;
    sent[1].fail(null);
    await settle();
    await after(60000);
    it.again();
    await after(0);
    assert.equal(sent.length, 2);
    [online, hidden] = [true, true];
    it.again();
    await after(0);
    assert.equal(sent.length, 2);
    hidden = false;
    it.again();
    it.again();
    await after(0);
    assert.equal(sent.length, 3);
    it.again();
    await after(60000);
    assert.equal(sent.length, 3);
    sent[2].answer();
    await settle();
    assert.equal(it.waits, false);
});

test('nothing goes on after leaving the page', async (t) => {
    const { it, sent, after } = part(t);
    it.tick(row('news'), 1);
    await after(500);
    it.destroy();
    assert.equal(it.waits, false);
    sent[0].fail(null);
    await settle();
    await after(60000);
    assert.equal(sent.length, 1);
    it.tick(row('news'), 1);
    it.destroy();
    await after(60000);
    assert.equal(sent.length, 1);
});

test('a number stays between none and the most, and is read out with its name', async (t) => {
    const { it, sent, after } = part(t, { lang: 1 });
    const lang = row('lang', 2, 'Language');
    it.step(lang, 1);
    assert.equal(it.$refs.say.textContent, 'Language: 2');
    it.step(lang, 1);
    assert.equal(it.held('lang'), 2);
    await after(500);
    sent[0].answer();
    await settle();
    it.step(lang, -2);
    it.step(lang, -1);
    assert.deepEqual([it.held('lang'), it.counted(lang)], [0, 'Language: 0']);
});

test('another plan, or back to the plan as it is, ends a price that could not be worked out', async (t) => {
    const { it, sent, after } = part(t);
    it.mend();
    await after(0);
    assert.deepEqual([it.waits, sent.length], [false, 0]);
    it.tick(row('news'), 1);
    await after(500);
    sent[0].fail(500);
    await settle();
    it.mend();
    await after(0);
    sent[1].answer();
    await settle();
    assert.deepEqual([it.waits, it.stuck], [false, false]);
});

test('hands the payment request to the browser to print', () => {
    let printed = 0;
    globalThis.window = { print: () => { printed++; } };
    bsPrintSheet().print();
    delete globalThis.window;
    assert.equal(printed, 1);
});

test('brings the look of the paper along, which no other page loads', () => {
    assert.deepEqual(styles, ['../css/admin-print.css']);
    assert.doesNotMatch(readFileSync(new URL('../../resources/css/app.css', import.meta.url), 'utf8'), /admin-print/);
});
