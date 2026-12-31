// Two tabs of one browser with the real script of the lock: every order of a few steps, then long orders from fixed
// seeds. After each step the rules of the lock hold (admin-screen-lock-world.mjs, check and look):
//  - a covered page shows only after its own member's proof, given since it was covered;
//  - no tab shows its page once every tab has been without use for longer than the minutes;
//  - while one tab is used, no other locks; with the setting off none locks by itself;
//  - what shows as locked is locked on the server, or is still being told; the right password opens.
// `node --test tests/js/admin-screen-lock-orders.test.mjs`. DEPTH, RUNS and LENGTH widen the search.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { MINUTE, World, settle } from './admin-screen-lock-world.mjs';

const { DEPTH = 2, RUNS = 1500, LENGTH = 14 } = process.env;
const asks = (tab) => tab.awake && tab.m.state().covered && tab.box.state === '';

// a step of a tab: when it can be taken, and what it does
const TAB = {
    use: [(tab) => tab.awake, (tab) => tab.use()],
    lock: [(tab) => tab.awake && !tab.covered, (tab) => { tab.w.session.pressed = true; tab.m.lock(); }],
    unlock: [asks, (tab) => tab.unlock()],
    otherMember: [(tab) => asks(tab) && tab.w.session.member !== tab.m.state().coveredBy, (tab) => tab.unlock(tab.w.session.member)],
    ask: [(tab) => tab.awake && !tab.late, (tab) => {
        const status = tab.w.session.locked ? 423 : 200;
        tab.window.fetch('/late', { wait: new Promise((go) => { tab.late = () => go(status); }) });
    }],
    answer: [(tab) => tab.late && tab.awake, (tab) => { tab.late(); tab.late = null; }],
    load: [() => true, (tab) => tab.load()],
    fetchPage: [(tab) => tab.awake && !tab.nav, (tab) => { tab.nav = tab.w.page(); }],
    showPage: [(tab) => tab.nav && tab.awake, (tab) => { const page = tab.nav; tab.nav = null; tab.show(page); }],
    showKept: [(tab) => tab.awake && tab.before && tab.before !== tab.p, (tab) => tab.show(tab.before)],
    leave: [(tab) => tab.awake, (tab) => { tab.away = true; tab.reloading = false; }],
    comeBack: [(tab) => tab.away, (tab) => { tab.away = false; tab.window.dispatchEvent(Object.assign(new Event('pageshow'), { persisted: true })); }],
    sleep: [(tab) => tab.awake, (tab) => tab.sleep()],
    wake: [(tab) => tab.asleep && !tab.away, (tab) => tab.wake()],
    retry: [(tab) => tab.awake && tab.timers.size > 0, (tab) => { const due = [...tab.timers.values()]; tab.timers.clear(); due.forEach((run) => run()); }],
    newKey: [(tab) => tab.awake && !tab.covered && tab.p.token === tab.w.session.token && !tab.w.session.locked, (tab) => tab.w.signIn(tab, tab.w.session.member)],
    signInOther: [() => true, (tab) => tab.w.signIn(tab, tab.w.session.member === 'm1' ? 'm2' : 'm1')],
};
const BROWSER = {
    wait: [() => true, (w) => w.wait(8 * MINUTE)],
    clockBack: [() => true, (w) => w.clockBack(60 * MINUTE)],
    minutes: [() => true, (w) => { w.minutes = w.minutes ? 0 : 15; }],
    lost: [(w) => !w.failLock, (w) => { w.failLock = true; }],
};
const STEPS = [
    ...Object.entries(TAB).flatMap(([name, [can, run]]) => [0, 1].map((id) => ({ name: `${name}${id}`, can: (w) => can(w.tabs[id]), run: (w) => run(w.tabs[id]) }))),
    ...Object.entries(BROWSER).map(([name, [can, run]]) => ({ name, can, run })),
];

// `soon`: a page the script asks for comes before the next step; else only when a step loads it.
async function play(length, choose, soon) {
    const w = await new World().start();
    const done = [];
    const after = async (tabs = w.tabs) => {
        await settle();
        w.check();
        for (const tab of tabs.filter((one) => one.reloading && !one.away)) {
            tab.load();
            await settle();
            w.check();
        }
    };
    await after([]);
    for (let i = 0; i < length; i += 1) {
        const step = choose(i, STEPS.filter((one) => one.can(w)));
        if (!step) {
            break;
        }
        w.step += 1;
        done.push(step.name);
        step.run(w);
        await after(soon ? w.tabs : []);
        if (w.faults.length > 0) {
            return { w, done };
        }
    }
    // the connection is back: a lock still to be told arrives, and whoever is signed in opens their page
    w.failLock = false;
    w.tabs.filter((tab) => tab.asleep && !tab.away).forEach((tab) => tab.wake());
    await after([]);
    for (const tab of w.tabs.filter((one) => one.awake && !one.reloading && one.timers.size > 0)) {
        TAB.retry[1](tab);
        await after([]);
    }
    await after();
    const [tab] = w.tabs;
    if (tab.away) {
        tab.load();
        await after();
    }
    for (let i = 0; i < 4 && tab.covered; i += 1) {
        w.step += 1;
        tab.unlock(w.session.member);
        await after();
    }
    if (tab.covered) {
        w.faults.push('the right password does not open');
    }

    return { w, done };
}

const none = ({ w, done }) => assert.deepEqual(w.faults, [], done.join(' '));

test('every order of a few steps keeps the rules', async () => {
    const go = async (prefix, soon) => {
        let next = [];
        none(await play(prefix.length + 1, (i, can) => {
            next = i < prefix.length ? next : can;

            return prefix[i];
        }, soon));
        if (prefix.length < Number(DEPTH)) {
            for (const step of next) {
                await go([...prefix, step], soon);
            }
        }
    };
    await go([], true);
    await go([], false);
});

test('long orders keep the rules', async () => {
    const taken = new Set();
    let seed = 7;
    const random = (below) => {
        seed = (seed * 1103515245 + 12345) & 0x7fffffff;

        return (seed >> 8) % below;
    };
    let locks = 0;
    for (let run = 0; run < Number(RUNS); run += 1) {
        const result = await play(Number(LENGTH), (_, can) => {
            const step = can[random(can.length)];
            taken.add(step.name);

            return step;
        }, run % 2 === 0);
        none(result);
        locks += result.w.tabs.reduce((sum, tab) => sum + tab.locks, 0);
    }
    assert.deepEqual(STEPS.map((step) => step.name).filter((name) => !taken.has(name)), [], 'every step is taken');
    assert.ok(locks > Number(RUNS) / 20, `the time was up ${locks} times`);
});
