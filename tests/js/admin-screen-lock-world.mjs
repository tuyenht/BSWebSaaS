// One browser with two tabs, one storage and a clock the test moves, a stand-in for the server, and in each tab the real
// script of the lock (resources/js/admin-screen-lock.js). Used by admin-screen-lock-orders and admin-screen-idle.
import { readFileSync } from 'node:fs';

const file = new URL('../../resources/js/admin-screen-lock.js', import.meta.url);
const source = readFileSync(file, 'utf8').replace(/^import .*$/gm, '').replace(/^export /gm, '');
const make = new Function('window', 'document', 'navigator', 'AbortSignal', 'hasKept', 'EXIT_WAIT_MS', 'expiredUrl', 'takeFocus', 'serverState', 'Date',
    `${source}\nreturn { lock, screenLock, MARK, USE, state: () => ({ covered, coveredBy, pending, leaving }) };`);
export const MINUTE = 60_000;
export const USE = 'bs-admin-use';
const MARK = 'bs-admin-lock';
const COVERED = 'data-bs-covered';

class El extends EventTarget {
    kept = new Set();
    open = false;
    isConnected = true;
    setAttribute(name) { this.kept.add(name); this.changed?.(); }
    removeAttribute(name) { this.kept.delete(name); this.open = name !== 'open' && this.open; this.changed?.(); }
    hasAttribute(name) { return this.kept.has(name); }
    showModal() { this.open = true; }
    close() { this.open = false; }
    querySelector() { return null; }
    contains() { return true; }
    focus() {}
}

const reply = (status, body = {}) => ({ status, ok: status < 300, headers: { get: () => (status === 423 ? '1' : null) }, json: async () => body });
export const settle = async () => {
    for (let i = 0; i < 40; i += 1) {
        await null;
    }
};

export class World {
    constructor(minutes = 15) {
        Object.assign(this, { minutes, now: 1_800_000_000_000, stamp: 0, step: 0, count: 1, store: new Map(), writes: [], proofs: [], faults: [], refuses: false, failLock: false });
        this.session = { key: 'k1', member: 'm1', token: 't1', locked: false, pressed: false };
        this.used = this.now; // when a person last used a tab, or counting began again
        this.known = { minutes: 0, stamp: 0, key: null }; // the newest page a tab has shown
        this.tabs = [new Tab(this, 0), new Tab(this, 1)];
    }

    async start() {
        this.tabs.forEach((tab) => tab.load());
        await settle();

        return this;
    }

    page() {
        const { key, member, token, locked } = this.session;

        return { key, member, token, page: locked, minutes: this.minutes, stamp: (this.stamp += 1) };
    }

    serve(url, body, token) {
        const session = this.session;
        if (url === '/lock' && this.failLock) {
            this.failLock = false;

            return [500];
        }
        if (token !== session.token) {
            return [419];
        }
        if (url === '/lock') {
            session.locked = true;

            return [204];
        }
        if (body.member !== session.member) {
            return [419];
        }
        if (body.value !== session.member) {
            return [422, { result: 'wrong' }];
        }
        session.locked = session.pressed = false;
        this.used = this.now;
        this.proofs.push({ member: session.member, step: this.step });

        return [200, { result: 'confirmed' }];
    }

    signIn(tab, member) {
        this.count += 1;
        this.session = { key: `k${this.count}`, member, token: `t${this.count}`, locked: false, pressed: false };
        tab.load();
    }

    put(tab, key, value) {
        if (this.refuses) {
            throw new Error('refused');
        }
        this.store.set(key, value);
        this.writes.push([key, this.now]);
        this.tabs.filter((other) => other !== tab && other.window && !other.away).forEach((other) => (other.asleep ? other.missed.add(key) : other.heard(key)));
    }

    // Time goes on in one jump, as for a tab whose timer the browser holds back; each awake tab looks again after it.
    wait(ms) {
        [ms, 6_000, 6_000].forEach((part) => {
            this.now += part;
            this.tabs.filter((tab) => tab.awake).forEach((tab) => tab.tick());
        });
    }

    // the clock of the computer is put back: a time ahead of it counts as now, once for what each tab remembers
    clockBack(ms) {
        this.now -= ms;
        this.tabs.forEach((tab) => (tab.ahead = Boolean(tab.window)));
        this.tabs.filter((tab) => tab.awake).forEach((tab) => tab.tick());
    }

    learn(tab) {
        if (tab.ahead) {
            tab.ahead = false;
            this.used = this.now;
        }
        const { page, key, minutes, stamp } = tab.p;
        if (!page && stamp > this.known.stamp) {
            if (this.known.key !== key || !this.known.minutes) {
                this.used = this.now;
            }
            this.known = { minutes, stamp, key };
        }
    }

    timeUp(tab) {
        this.learn(tab);
        this.session.pressed = true;
        tab.locks += 1;
        if (!this.known.minutes) {
            this.faults.push('locks by itself though the setting is off');
        } else if (this.now - this.used < this.known.minutes * MINUTE) {
            this.faults.push(`tab ${tab.id} locks while the session is used`);
        }
    }

    check() {
        this.tabs.forEach((tab) => tab.look());
        const mark = JSON.parse(this.store.get(MARK) ?? 'null');
        if (mark?.locked && !this.session.locked && !this.tabs.some((tab) => tab.window && tab.m.state().pending)) {
            this.faults.push('shown as locked, not locked on the server');
        }
        if (this.session.locked && !this.session.pressed) {
            this.faults.push('a session nobody locked is locked');
        }
        const open = this.tabs.filter((tab) => tab.awake && !tab.covered && !tab.p.page);
        open.forEach((tab) => this.learn(tab));
        if (this.known.minutes && this.now - this.used > this.known.minutes * MINUTE + 12_000 && open.length > 0) {
            this.faults.push(`tab ${open[0].id} shows its page after the time without use`);
        }
    }
}

class Tab {
    constructor(world, id) {
        Object.assign(this, { w: world, id, locks: 0, missed: new Set() });
    }

    get awake() {
        return Boolean(this.window) && !this.away && !this.asleep;
    }

    get covered() {
        return this.html.hasAttribute(COVERED);
    }

    load(page = this.w.page()) {
        const tab = this;
        const { w } = this;
        if (this.window) {
            this.window.live = false;
        }
        Object.assign(this, { away: false, asleep: false, ahead: false, reloading: false, late: null, nav: null, before: null, p: null, box: null, coveredAt: null, timers: new Map(), clocks: new Map(), heardBy: {}, redrawn: [] });
        this.missed.clear();
        const html = new El();
        const observers = [];
        html.changed = () => observers.forEach((run) => queueMicrotask(run));
        const attribute = { getAttribute: () => `${tab.p.minutes}:${tab.p.stamp}` };
        const document = Object.assign(new EventTarget(), {
            documentElement: html,
            body: new El(),
            activeElement: null,
            querySelector: (query) => (query.includes('csrf') ? { content: tab.p?.token } : null),
            querySelectorAll: () => (tab.p && !tab.p.page ? [attribute] : []), // the lock page says no minutes
        });
        const timer = (list, run) => {
            const id = Symbol();
            list.set(id, run);

            return id;
        };
        const window = Object.assign(new EventTarget(), {
            document, live: true, scrollX: 0, scrollY: 0, scrollTo() {},
            XMLHttpRequest: class { send() {} },
            MutationObserver: class {
                constructor(run) { this.run = run; }
                observe(el, { attributeFilter, subtree }) { if (el === html) { (subtree && attributeFilter.includes('data-idle-lock') ? tab.redrawn : observers).push(this.run); } }
                disconnect() {}
            },
            localStorage: { getItem: (key) => { if (w.refuses) { throw new Error('refused'); } return w.store.get(key) ?? null; }, setItem: (key, value) => window.live && w.put(tab, key, value) },
            location: { reload: () => { tab.reloading = tab.reloading || window.live; }, assign: () => { tab.reloading = tab.reloading || window.live; } },
            setTimeout: (run, ms) => (ms > 1000 ? timer(tab.timers, run) : Symbol()),
            clearTimeout: (id) => tab.timers.delete(id),
            setInterval: (run) => timer(tab.clocks, run),
            clearInterval: (id) => tab.clocks.delete(id),
            fetch: async (url, options) => {
                if (url === '/late') {
                    return reply(await options.wait);
                }
                const [status, body] = w.serve(url, JSON.parse(options.body), options.headers['X-CSRF-TOKEN']);

                return reply(status, body);
            },
            Alpine: { data() {} },
            Livewire: { interceptRequest() {} },
        });
        const add = window.addEventListener;
        window.addEventListener = function (type, run, options) {
            tab.heardBy[type] = [...(tab.heardBy[type] ?? []), { run, options }];
            add.call(window, type, run, options);
        };
        const state = async () => ({ signedIn: true, token: w.session.token });
        this.m = make(window, document, { onLine: true }, { timeout: () => null }, () => false, 1, () => '/x', () => {}, state, { now: () => w.now });
        const own = window.bsLockScreen;
        window.bsLockScreen = () => {
            w.timeUp(tab);
            own();
        };
        Object.assign(this, { window, html, document });
        this.draw(page);
    }

    draw(page) {
        this.box?.destroy();
        if (this.p && !this.p.page) {
            this.before = this.p;
        }
        this.p = page;
        this.box = this.m.screenLock({ ...page, home: '/', lock: '/lock', unlock: '/unlock', state: '/state', password: true, app: false, words: {} });
        Object.assign(this.box, { $root: new El(), $nextTick: (run) => run(), $refs: {} });
        this.box.init();
    }

    // wire:navigate: another body in the same document
    show(page) {
        this.html.kept.delete(COVERED);
        this.draw(page);
        this.html.changed();
        this.document.dispatchEvent(new Event('livewire:navigated'));
    }

    // the row of the setting, drawn again by its save with what was chosen
    save(minutes) {
        this.w.minutes = minutes;
        Object.assign(this.p, { minutes, stamp: this.w.page().stamp });
        this.redrawn.forEach((run) => run());
    }

    heard(key) {
        this.window.dispatchEvent(Object.assign(new Event('storage'), { key }));
    }

    tick() {
        [...this.clocks.values()].forEach((run) => run());
    }

    // An event of a person: the browser alone makes a trusted one, so it goes to the listeners by hand.
    use(type = 'keydown', event = {}) {
        [...this.heardBy[type]].forEach(({ run }) => run({ type, isTrusted: true, target: null, stopImmediatePropagation() {}, preventDefault() {}, ...event }));
        if (!this.covered) {
            this.w.used = this.w.now;
        }
    }

    sleep() {
        this.asleep = true;
    }

    wake() {
        this.asleep = false;
        this.document.dispatchEvent(new Event('visibilitychange'));
        [...this.missed].forEach((key) => this.heard(key));
        this.missed.clear();
    }

    unlock(value = this.m.state().coveredBy) {
        this.box.state = '';
        this.box.value = value;
        this.box.unlock();
    }

    // a covered page shows again only after its own member's proof, given since it was covered
    look() {
        if (!this.window || this.away) {
            return;
        }
        if (this.covered) {
            this.coveredAt ??= this.w.step;
        } else {
            if (this.coveredAt !== null && !this.w.proofs.some(({ member, step }) => member === this.p.member && step >= this.coveredAt)) {
                this.w.faults.push(`tab ${this.id} shows a page without a proof of its member`);
            }
            this.coveredAt = null;
            if (this.p.page) {
                this.w.faults.push(`tab ${this.id} shows a lock page uncovered`);
            }
        }
        if (this.clocks.size > 1) {
            this.w.faults.push(`tab ${this.id} counts twice`);
        }
    }
}
