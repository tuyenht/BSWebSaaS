// The screen locks itself after a time without use (resources/js/admin-screen-lock.js, learn/check/used), with a clock
// the test moves. Orders of events across tabs: admin-screen-lock-orders. `node --test tests/js/admin-screen-idle.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { MINUTE, USE, World, settle } from './admin-screen-lock-world.mjs';

const start = (minutes) => new World(minutes).start();
const kept = (w) => JSON.parse(w.store.get(USE) ?? 'null');
const covered = (w) => w.tabs.map((tab) => tab.covered);
const uses = (w) => w.writes.filter(([key]) => key === USE).length;
async function open(tab) {
    tab.unlock();
    await settle();
    assert.equal(tab.covered, false);
}

test('off: nothing is counted or kept, and nothing locks', async () => {
    const w = await start(0);
    w.tabs[0].use();
    w.wait(600 * MINUTE);
    assert.deepEqual(covered(w), [false, false]);
    assert.equal(kept(w), null);
    assert.deepEqual(w.tabs.map((tab) => tab.clocks.size), [0, 0]);
});

test('locks every tab and the server when the time is up, not before', async () => {
    const w = await start(15);
    w.wait(14 * MINUTE);
    assert.deepEqual(covered(w), [false, false]);
    w.wait(MINUTE);
    await settle();
    assert.deepEqual(covered(w), [true, true]);
    assert.equal(w.session.locked, true);
    assert.equal(w.tabs[0].locks + w.tabs[1].locks, 1);
});

test('use in one tab keeps the other open', async () => {
    const w = await start(15);
    for (let i = 0; i < 6; i += 1) {
        w.wait(10 * MINUTE);
        w.tabs[0].use();
        assert.deepEqual(covered(w), [false, false]);
    }
    w.wait(15 * MINUTE);
    assert.deepEqual(covered(w), [true, true]);
});

test('a steady hand writes once in a few seconds, and the last use still reaches the other tabs', async () => {
    const w = await start(15);
    const before = uses(w);
    for (let i = 0; i < 200; i += 1) {
        w.now += 50;
        w.tabs[0].use('pointermove', { screenX: i, screenY: 0 });
    }
    assert.ok(uses(w) - before <= 3, `${uses(w) - before} writes in 10 seconds`);
    const last = w.now;
    w.now += 5_000;
    w.tabs.forEach((tab) => tab.tick());
    assert.ok(last - kept(w).at <= 1_000);
});

test('a use right after a page has loaded is told to the other tabs at once', async () => {
    const w = await start(15);
    w.wait(10 * MINUTE);
    w.tabs[1].load();
    w.now += 1_000;
    w.tabs[1].use();
    assert.equal(kept(w).at, w.now);
});

test('keys, words put in without a key, presses, touches, the wheel and a moving pointer are use, heard without holding the page up', async () => {
    const w = await start(15);
    const [tab] = w.tabs;
    let at = 0;
    for (const type of ['keydown', 'input', 'pointerdown', 'click', 'pointermove', 'wheel', 'touchstart', 'touchmove']) {
        assert.ok(tab.heardBy[type].some(({ options }) => options?.capture && options.passive === !['keydown', 'click'].includes(type)), type);
        w.wait(10 * MINUTE);
        tab.use(type, { screenX: at += 1, screenY: 0 });
        tab.use(type, { screenX: at += 1, screenY: 0 });
        assert.equal(kept(w).at, w.now, type);
    }
});

test('an event of a script, the page moving under a resting pointer and an answer of the server are no use', async () => {
    const w = await start(15);
    const [tab] = w.tabs;
    const { at } = kept(w);
    const { used } = w;
    w.wait(10 * MINUTE);
    tab.use('keydown', { isTrusted: false });
    tab.use('pointermove', { screenX: 5, screenY: 5 });
    tab.use('pointermove', { screenX: 5, screenY: 5 });
    await tab.window.fetch('/late', { wait: Promise.resolve(200) });
    assert.equal(kept(w).at, at);
    w.used = used;
    w.wait(5 * MINUTE);
    assert.equal(tab.covered, true);
});

test('what the person does in the preview of the page builder is use', async () => {
    const w = await start(15);
    w.wait(10 * MINUTE);
    w.tabs[0].window.bsScreenUsed();
    assert.equal(kept(w).at, w.now);
});

test('after a sleep the first sign of life locks: it does not count as use', async () => {
    const life = {
        move: (tab) => { tab.use('pointermove', { screenX: 1, screenY: 1 }); tab.use('pointermove', { screenX: 2, screenY: 1 }); },
        key: (tab) => tab.use(),
        shown: (tab) => tab.document.dispatchEvent(new Event('visibilitychange')),
        focus: (tab) => tab.window.dispatchEvent(new Event('focus')),
        restored: (tab) => tab.window.dispatchEvent(Object.assign(new Event('pageshow'), { persisted: true })),
    };
    for (const [name, act] of Object.entries(life)) {
        const w = await start(15);
        w.now += 180 * MINUTE;
        act(w.tabs[0]);
        await settle();
        assert.deepEqual(covered(w), [true, true], name);
        assert.equal(w.session.locked, true, name);
    }
});

test('a tab that slept while another was used stays open', async () => {
    const w = await start(15);
    w.tabs[1].sleep();
    w.wait(10 * MINUTE);
    w.tabs[0].use();
    w.wait(10 * MINUTE);
    w.tabs[1].wake();
    assert.deepEqual(covered(w), [false, false]);
});

test('a last use ahead of the clock counts as now, and the time then runs on', async () => {
    for (const refuses of [false, true]) {
        const w = new World(15);
        w.refuses = refuses;
        await w.start();
        w.tabs[0].use();
        w.clockBack(120 * MINUTE);
        assert.deepEqual(covered(w), [false, false]);
        if (!refuses) {
            assert.equal(kept(w).at, w.now);
        }
        w.wait(10 * MINUTE);
        w.tabs[0].use();
        w.wait(10 * MINUTE);
        assert.equal(w.tabs[0].covered, false);
        w.wait(5 * MINUTE);
        assert.deepEqual(covered(w), [true, true]);
    }
});

test('a page opened again after the time is locked at once; the first of a new sign-in is not', async () => {
    const w = await start(15);
    w.tabs.forEach((tab) => tab.sleep());
    w.now += 20 * MINUTE;
    w.signIn(w.tabs[0], 'm1');
    await settle();
    assert.equal(w.tabs[0].covered, false);
    w.tabs[0].sleep();
    w.now += 20 * MINUTE;
    w.tabs[0].load();
    await settle();
    assert.equal(w.tabs[0].covered, true);
    assert.equal(w.session.locked, true);
});

test('counts nothing while covered, and begins again with the unlock', async () => {
    const w = await start(15);
    w.wait(16 * MINUTE);
    await settle();
    w.wait(300 * MINUTE);
    assert.equal(w.tabs[0].locks + w.tabs[1].locks, 1);
    await open(w.tabs[1]);
    assert.deepEqual(covered(w), [false, false]);
    w.wait(14 * MINUTE);
    assert.deepEqual(covered(w), [false, false]);
    w.wait(MINUTE);
    assert.deepEqual(covered(w), [true, true]);
});

test('the page loaded after the lock page is open, however old the last use', async () => {
    const w = await start(15);
    w.wait(16 * MINUTE);
    await settle();
    w.wait(300 * MINUTE);
    const [tab] = w.tabs;
    tab.load();
    await settle();
    assert.equal(tab.p.page, true);
    tab.unlock();
    await settle();
    assert.equal(tab.reloading, true);
    tab.load();
    assert.equal(tab.covered, false);
});

test('one timer over wire:navigate, with the minutes of the newest page, in every tab', async () => {
    const w = await start(0);
    const [tab, other] = w.tabs;
    w.minutes = 30;
    tab.show(w.page());
    assert.deepEqual([tab.clocks.size, other.clocks.size], [1, 1]);
    const early = w.page();
    w.minutes = 15;
    tab.show(w.page());
    tab.show(early); // fetched before, or kept for Back: its word is older
    assert.equal(tab.clocks.size, 1);
    assert.equal(kept(w).minutes, 15);
    w.wait(16 * MINUTE);
    await settle();
    assert.deepEqual(covered(w), [true, true]);
    await open(other);
    w.minutes = 0;
    tab.show(w.page());
    assert.deepEqual([tab.clocks.size, other.clocks.size], [0, 0]);
    w.wait(100 * MINUTE);
    assert.deepEqual(covered(w), [false, false]);
});

test('a choice saved on this page holds in every tab with no other sign of life', async () => {
    const w = await start(0);
    w.tabs[0].save(15);
    assert.deepEqual(w.tabs.map((tab) => tab.clocks.size), [1, 1]);
    w.wait(15 * MINUTE);
    assert.deepEqual(covered(w), [true, true]);
});

test('turned off while the screen is locked: it stays locked', async () => {
    const w = await start(15);
    w.wait(16 * MINUTE);
    await settle();
    w.minutes = 0;
    w.tabs[0].load();
    await settle();
    assert.deepEqual(covered(w), [true, true]);
    assert.equal(w.session.locked, true);
});

test('where the storage refuses, a tab counts for itself', async () => {
    const w = new World(15);
    w.refuses = true;
    await w.start();
    w.wait(10 * MINUTE);
    w.tabs[0].use();
    w.wait(10 * MINUTE);
    assert.deepEqual(covered(w), [false, true]);
});

test('an unlock begins the count again in each tab, also where the last use cannot be written', async () => {
    const w = new World(15);
    const put = w.put.bind(w);
    w.put = (tab, key, value) => {
        if (key === USE) {
            throw new Error('full');
        }
        put(tab, key, value);
    };
    await w.start();
    w.wait(15 * MINUTE);
    await settle();
    assert.deepEqual(covered(w), [true, true]);
    await open(w.tabs[0]);
    w.wait(10 * MINUTE);
    assert.deepEqual(covered(w), [false, false]);
});

test('a covered tab that hears late of an unlock counts from the unlock', async () => {
    for (const back of [false, true]) {
        const w = await start(15);
        const [tab, other] = w.tabs;
        w.wait(15 * MINUTE);
        await settle();
        assert.deepEqual(covered(w), [true, true]);
        other.sleep();
        await open(tab);
        const opened = w.now;
        tab.away = true;
        w.now += 180 * MINUTE;
        if (back) {
            other.asleep = false;
            other.missed.clear();
            other.window.dispatchEvent(Object.assign(new Event('pageshow'), { persisted: true }));
        } else {
            other.wake();
        }
        await settle();
        assert.equal(other.covered, true);
        assert.equal(w.session.locked, true);
        assert.equal(kept(w).at, opened);
    }
});

test('an answer heard long after the password was given does not leave the page open', async () => {
    const w = await start(15);
    const [tab, other] = w.tabs;
    other.away = true;
    w.wait(15 * MINUTE);
    await settle();
    const { fetch } = tab.window;
    tab.window.fetch = async (...request) => {
        const answer = await fetch(...request);
        w.now += 180 * MINUTE;

        return answer;
    };
    tab.unlock();
    await settle();
    assert.equal(tab.covered, true);
    assert.equal(tab.locks, 2); // opened, and locked again
    assert.equal(w.session.locked, true);
});

// Holds the answers of `url` back until the test lets them go.
function hold(tab, url) {
    const { fetch } = tab.window;
    let go;
    const gate = new Promise((done) => (go = done));
    tab.window.fetch = async (...request) => {
        const answer = await fetch(...request);
        await (request[0] === url ? gate : null);

        return answer;
    };

    return async () => {
        go();
        await settle();
    };
}

test('a password that waits long for the lock on its way counts from the press', async () => {
    const w = await start(15);
    const [tab, other] = w.tabs;
    other.away = true;
    const heard = hold(tab, '/lock');
    tab.window.bsLockScreen();
    tab.unlock();
    await settle();
    w.now += 180 * MINUTE;
    await heard();
    assert.equal(w.proofs.length, 1);
    assert.equal(tab.covered, true);
    assert.equal(w.session.locked, true);
});

test('an answer heard after another tab was opened and locked again opens nothing', async () => {
    const w = await start(15);
    const [tab, other] = w.tabs;
    w.wait(15 * MINUTE);
    await settle();
    const heard = hold(tab, '/unlock');
    tab.unlock();
    await settle();
    tab.sleep();
    await open(other);
    w.now += 5 * MINUTE;
    other.use();
    other.window.bsLockScreen();
    await settle();
    await heard();
    assert.deepEqual(covered(w), [true, true]);
    assert.equal(w.session.locked, true);
    assert.equal(tab.box.state, '');
    tab.wake();
    await settle();
    assert.deepEqual(covered(w), [true, true]);
    await open(tab);
    assert.deepEqual(covered(w), [false, false]);
    assert.equal(w.session.locked, false);
});

test('a password that reaches the server after another tab was locked again leaves the server locked', async () => {
    const w = await start(15);
    const [tab, other] = w.tabs;
    w.wait(15 * MINUTE);
    await settle();
    const { fetch } = tab.window;
    let go;
    const gate = new Promise((done) => (go = done));
    tab.window.fetch = async (...request) => {
        await (request[0] === '/unlock' ? gate : null); // on its way, not there yet

        return fetch(...request);
    };
    tab.unlock();
    await settle();
    tab.sleep();
    await open(other);
    other.window.bsLockScreen();
    await settle();
    go();
    await settle();
    assert.equal(w.proofs.length, 2);
    assert.deepEqual(covered(w), [true, true]);
    assert.equal(w.session.locked, true);
});

test('an answer heard late takes back no later use of another tab', async () => {
    const w = await start(15);
    const [tab, other] = w.tabs;
    w.wait(15 * MINUTE);
    await settle();
    const heard = hold(tab, '/unlock');
    tab.unlock();
    await settle();
    tab.sleep();
    await open(other);
    w.now += 10 * MINUTE;
    other.use();
    await heard();
    tab.wake();
    w.wait(10 * MINUTE);
    await settle();
    assert.deepEqual(covered(w), [false, false]);
});

test('an answer heard while no box is on show counts from the press for the box that comes', async () => {
    const w = await start(15);
    const [tab, other] = w.tabs;
    other.away = true;
    w.wait(15 * MINUTE);
    await settle();
    const page = { ...tab.p };
    const heard = hold(tab, '/unlock');
    tab.unlock();
    await settle();
    tab.box.destroy();
    w.now += 180 * MINUTE;
    await heard();
    tab.draw(page);
    await settle();
    assert.equal(tab.covered, true);
    assert.equal(w.session.locked, true);
});

test('an unlock of a page from before the time of it was kept opens the other tabs', async () => {
    const w = await start(15);
    const [tab, other] = w.tabs;
    w.wait(15 * MINUTE);
    await settle();
    const put = w.put.bind(w);
    w.put = (from, key, value) => { // the older script: no last use, and no time in the mark
        if (from === other || key !== USE) {
            put(from, key, from === tab ? value.replace(/,"at":\d+}$/, '}') : value);
        }
    };
    await open(tab);
    assert.equal(other.covered, false);
    assert.equal(w.session.locked, false);
});

test('a choice saved while the screen is locked is counted in each tab from the unlock', async () => {
    const w = await start(0);
    const [tab, other] = w.tabs;
    tab.window.bsLockScreen();
    await settle();
    assert.deepEqual(covered(w), [true, true]);
    tab.save(15);
    await open(tab);
    assert.deepEqual(w.tabs.map(({ clocks }) => clocks.size), [1, 1]);
    tab.away = true;
    w.wait(15 * MINUTE);
    assert.equal(other.covered, true);
});

test('a kept record with a value below zero or no number is not believed', async () => {
    for (const wrong of [{ minutes: -1 }, { page: -1 }, { at: -5 }, { minutes: '15' }, { at: null }]) {
        const w = new World(15);
        w.store.set(USE, JSON.stringify({ key: 'k1', minutes: 15, page: 0, at: w.now, ...wrong }));
        await w.start();
        assert.deepEqual(covered(w), [false, false], JSON.stringify(wrong));
        assert.equal(kept(w).minutes, 15);
        assert.equal(kept(w).at, w.now);
    }
});

test('the key or the lone click that finds the time up goes no further; the one before it does', async () => {
    for (const type of ['keydown', 'click']) {
        const w = await start(15);
        const [tab] = w.tabs;
        let held = 0;
        const event = { stopImmediatePropagation: () => (held += 1), preventDefault: () => (held += 1) };
        w.now += 2_000;
        tab.use(type, event);
        assert.equal(held, 0, type);
        w.now += 20 * MINUTE;
        [...tab.heardBy[type]].at(-1).run({ type, isTrusted: true, target: null, ...event });
        assert.equal(tab.covered, true, type);
        assert.equal(held, 2, type);
    }
});

test('a tab left from an earlier sign-in lets the live session lock first, and locks alone when it is the only one', async () => {
    const w = await start(15);
    w.signIn(w.tabs[1], 'm2');
    await settle();
    w.now += 15 * MINUTE;
    w.tabs.forEach((tab) => tab.tick());
    await settle();
    assert.deepEqual(w.tabs.map((tab) => tab.locks), [0, 1]);
    assert.deepEqual(covered(w), [true, true]);
    assert.equal(w.session.locked, true);

    const alone = await start(15);
    alone.signIn(alone.tabs[1], 'm1');
    alone.tabs[1].away = true;
    alone.wait(15 * MINUTE);
    assert.equal(alone.tabs[0].covered, true);
});

test('a page without the box never locks', async () => {
    const w = await start(15);
    const [tab, other] = w.tabs;
    other.away = true;
    tab.box.destroy();
    w.wait(100 * MINUTE);
    tab.use();
    assert.equal(tab.locks, 0);
});
