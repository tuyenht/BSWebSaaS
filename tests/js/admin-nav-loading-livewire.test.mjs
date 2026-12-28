// The page-opening layer with the real Livewire (its wire:navigate code, run in jsdom on a whole page):
// `node --test tests/js/admin-nav-loading-livewire.test.mjs`. What a page that cannot be opened leaves behind
// depends on Livewire's own order of events (the press's prefetch, the second request it makes when that
// fails, the copy it keeps of a page for Back, its note of the history entry on screen), so it is checked
// against Livewire itself here and against a stand-in in admin-nav-loading.test.mjs.
// Needs the Composer packages (vendor/livewire): without them, as in the CI job for the front end, every test
// here is skipped; the CI job for the admin screens has them and runs this file. Run it after upgrading Livewire.
import assert from 'node:assert/strict';
import { existsSync, readFileSync } from 'node:fs';
import { test } from 'node:test';
import { JSDOM, VirtualConsole } from 'jsdom';

const livewire = new URL('../../vendor/livewire/livewire/dist/livewire.js', import.meta.url);
const options = existsSync(livewire) ? {} : { skip: 'vendor/livewire is not installed' };

// one of our modules as a classic script: its imports are run before it, `names` stay on the window
const script = (file, names = []) => '(function () {'
    + readFileSync(new URL('../../resources/js/' + file, import.meta.url), 'utf8').replace(/^import .*$/gm, '').replace(/^export (?=const|function|let)/gm, '')
    + names.map((name) => `;window.${name} = ${name};`).join('') + '})();';

const html = (name) => `<!doctype html><html><head><title>${name}</title></head><body>
<nav><a id="a" href="/a" wire:navigate>A</a><a id="b" href="/b" wire:navigate>B</a><a id="old" href="/old" wire:navigate>Old</a></nav>
<p data-nvb-live></p>
<main data-nav-area>
  <div class="nvb-veil" aria-hidden="true"><div role="alert" data-nvb-failed data-text="Chưa mở được trang"></div><button data-nvb-retry>Thử lại</button><button data-nvb-stay>Ở lại</button></div>
  <div id="content"><h1>${name}</h1><input id="words"></div>
</main></body></html>`;

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

// waits for something that comes a moment later, however busy the machine is; the test then says what is missing
async function until(there) {
    for (let i = 0; i < 1000 && ! there(); i++) {
        await sleep(5);
    }
}

async function open(path = '/home', { livewireFirst = false } = {}) {
    const problems = [];
    const virtualConsole = new VirtualConsole();
    virtualConsole.on('jsdomError', (e) => problems.push(e.message)); // e.g. a full page load
    const dom = new JSDOM(html(path), { url: 'https://a.test' + path, runScripts: 'outside-only', pretendToBeVisual: true, virtualConsole });
    const { window } = dom;
    const { document } = window;
    let connected = true;
    Object.defineProperty(window.navigator, 'onLine', { get: () => connected });
    window.Headers = Headers;
    window.scrollTo = () => {};
    window.Element.prototype.scrollTo = () => {};
    window.matchMedia = () => ({ matches: false, addEventListener() {} });
    window.CSS ??= { escape: (x) => x };
    window.livewireScriptConfig = { csrf: 'x', uri: '/livewire/update', progressBar: 'data-no-progress-bar', nonce: '' };
    const calls = [];
    window.fetch = (uri) => new Promise((resolve, reject) => {
        const call = { uri, waiting: true };
        const end = (settle) => (value) => {
            call.waiting = false;
            settle(value);
        };
        const [answered, failed] = [end(resolve), end(reject)];
        call.fail = () => failed(new TypeError('Failed to fetch'));
        // like the server: Livewire swaps in only what is said to be a page of HTML
        call.answer = (status = 200, type = 'text/html; charset=utf-8') => answered({ status, url: new URL(uri, 'https://a.test').href, headers: new Headers({ 'Content-Type': type }), text: async () => html(uri) });
        calls.push(call);
    });
    const ours = () => {
        window.eval(script('admin-nav-warm.js'));
        window.eval(script('admin-nav-loading.js'));
        window.eval(script('admin-leave.js', ['guardLeave']));
    };
    // heard before our own listener, which hides the steps of its way back from everyone after it
    window.addEventListener('popstate', () => page.arrived?.(), true);
    if (! livewireFirst) {
        ours();
    }
    window.eval(readFileSync(livewire, 'utf8'));
    window.Livewire.start();
    await sleep(20);
    if (livewireFirst) {
        ours();
    }
    const $ = (s) => document.querySelector(s);
    const page = {
        window,
        $,
        calls,
        problems,
        arrived: null, // called when a step through the history ends
        asked: () => calls.map((c) => c.uri),
        connect(on) {
            connected = on;
            window.dispatchEvent(new window.Event(on ? 'online' : 'offline'));
        },
        // what is on the screen: the state of the layer, the address, the page, and whether it can be used
        now: () => [document.documentElement.getAttribute('data-nav-load'), window.location.pathname, $('h1').textContent, $('#content').hasAttribute('inert') ? 'covered' : 'usable'].join(' '),
        async press(id) {
            $(id).click();
            await sleep(5);
        },
        // the page request numbered i (the last one by default) is made a moment after the press, the step or the
        // failure that asks for it: until then the last one is an older one, already settled
        async request(i = -1) {
            await until(() => calls.at(i)?.waiting);
            assert.ok(calls.at(i)?.waiting, `page request ${i} was made`);
        },
        async settle(i, how = 'answer', status) {
            await page.request(i);
            calls.at(i)[how](status);
            await sleep(20);
        },
        async step(n) {
            const moved = new Promise((resolve) => window.addEventListener('popstate', resolve, { once: true }));
            window.history.go(n);
            await moved;
            await sleep(5);
        },
        // wait for it (a busy machine), then say what is there instead
        async shows(expected, message) {
            await until(() => page.now() === expected);
            assert.equal(page.now(), expected, message);
            if (expected.startsWith('failed')) {
                await sleep(60); // what the visitor does next is not of the same moment as our way back
            }
        },
        // open a page the usual way
        async visit(id) {
            await page.press(id);
            await page.settle(-1);
            const path = $(id).getAttribute('href');
            await page.shows(` ${path} ${path} usable`);
        },
        // as after a reload: the entries stay in the browser's history, Livewire has forgotten its copies
        // (their keys and page ids mean nothing to it any more)
        forget() {
            const { alpine } = window.history.state;
            window.history.replaceState({ alpine: { ...alpine, snapshotIdx: 'gone-' + alpine.snapshotIdx, documentId: 'gone-' + alpine.documentId } }, '');
        },
        close: () => window.close(),
    };
    return page;
}

const FAILED_ON_HOME = 'failed /home /home covered';

test('offline for a moment: no late answer and no second request opens the page, on the card or after it', options, async () => {
    for (const stay of [false, true]) {
        const page = await open();
        await page.press('#a');
        page.connect(false);
        await sleep(10);
        await page.shows(FAILED_ON_HOME);
        page.connect(true);
        if (stay) {
            await page.press('[data-nvb-stay]');
        }
        page.$('#words').value = 'chữ chưa lưu';
        for (const call of page.calls) {
            call.answer();
        }
        await sleep(20);
        await page.shows(stay ? ' /home /home usable' : FAILED_ON_HOME);
        assert.equal(page.$('#words').value, 'chữ chưa lưu');
        assert.deepEqual(page.asked(), ['/a'], 'Livewire\'s second request is refused');

        // the page still opens when the visitor asks for it
        await page.press(stay ? '#a' : '[data-nvb-retry]');
        await page.settle(-1);
        await page.shows(' /a /a usable');
        assert.deepEqual(page.problems, []);
        page.close();
    }
});

test('the browser goes offline at every other point of a page request', options, async () => {
    // on the press, before the navigation; on Livewire's second request; with the connection reset first
    const page = await open();
    page.connect(false);
    await page.press('#a');
    await page.settle(0, 'fail');
    await page.settle(1, 'fail');
    await page.shows(FAILED_ON_HOME);
    page.connect(true);
    await page.press('[data-nvb-stay]');

    await page.press('#a');
    await page.settle(-1, 'fail');
    await page.request();
    await page.shows('busy /home /home usable', 'asked again');
    page.connect(false);
    await sleep(10);
    page.connect(true);
    const asked = page.calls.length;
    await page.settle(-1);
    await page.shows(FAILED_ON_HOME);
    assert.equal(page.calls.length, asked);
    assert.deepEqual(page.problems, [], 'never a full page load');
    page.close();
});

test('a slow page a newer link replaced cannot open under the card of the newer one', options, async () => {
    const page = await open();
    await page.press('#a');
    await page.press('#b');
    await page.settle(1, 'fail');
    await page.settle(2, 'fail');
    await page.shows(FAILED_ON_HOME);
    await page.settle(0);
    await page.shows(FAILED_ON_HOME);
    await page.press('[data-nvb-stay]');
    await sleep(20);
    await page.shows(' /home /home usable');
    assert.deepEqual(page.asked(), ['/a', '/b', '/b']);
    page.close();
});

test('Back and Forward after the card show pages as they were before it', options, async () => {
    const page = await open();
    await page.press('#a');
    page.connect(false);
    await sleep(10);
    page.connect(true);
    await page.press('#b'); // another link, straight from the card
    await page.settle(-1);
    await page.shows(' /b /b usable');
    await page.step(-1);
    await page.shows(' /home /home usable');
    assert.equal(page.$('.nvb-veil').getAttribute('aria-hidden'), 'true');
    assert.equal(page.$('[data-nvb-failed]').textContent, '');
    assert.equal(page.$('main').outerHTML.includes('inert'), false);
    assert.equal(page.$('main').hasAttribute('tabindex'), false);
    await page.step(1);
    await page.shows(' /b /b usable');
    page.close();
});

test('the page Livewire keeps for Back carries nothing of the layer or the card', options, async () => {
    const page = await open();
    await page.press('#a');
    page.connect(false);
    await sleep(10);
    page.connect(true);
    await page.press('[data-nvb-stay]'); // the focus is on <main> now
    assert.equal(page.$('main').getAttribute('tabindex'), '-1');
    // the copy is taken right after livewire:navigating
    let kept = null;
    page.window.document.addEventListener('livewire:navigating', () => {
        kept = page.window.document.documentElement.outerHTML;
    });
    await page.visit('#b');
    await page.shows(' /b /b usable');
    for (const mark of ['data-nav-load', 'aria-busy', 'inert', 'tabindex', '>Chưa mở được trang']) {
        assert.equal(kept.includes(mark), false, mark);
    }
    page.close();
});

// /home · /old · /a, on /a, and a step back to /old, which Livewire no longer keeps, that fails (with fail:
// false it is still on its way; with numbered: false the entry of /old carries no number)
async function failedStepBack({ numbered = true, fail = true, ...settings } = {}) {
    const page = await open('/home', settings);
    await page.visit('#old');
    await page.visit('#a');
    // Livewire writes the entry it leaves when it opens the next page, so /old is forgotten from there
    await page.step(-1);
    page.forget();
    if (! numbered) {
        const { alpine } = page.window.history.state;
        page.window.History.prototype.replaceState.call(page.window.history, { alpine }, '');
    }
    await page.step(1);
    await page.shows(' /a /a usable');
    page.$('#words').value = 'chữ chưa lưu';
    await page.step(-1);
    await page.shows('busy /old /a usable', 'Livewire has changed the address already');
    if (fail) {
        await page.settle(-1, 'fail');
    }
    return page;
}

test('steps back that fail: the address is that of the page on screen again, and no entry is lost', options, async () => {
    for (const livewireFirst of [false, true]) {
        const page = await failedStepBack({ livewireFirst });
        for (let i = 0; i < 3; i++) {
            await page.shows('failed /a /a covered');
            await page.press('[data-nvb-stay]');
            await page.shows(' /a /a usable');
            assert.equal(page.$('#words').value, 'chữ chưa lưu');
            await page.step(-1);
            await page.shows('busy /old /a usable', 'the page before is asked for again');
            await page.settle(-1, i < 2 ? 'fail' : 'answer');
        }
        await page.shows(' /old /old usable');
        await page.step(-1);
        await page.shows(' /home /home usable');
        await page.step(2);
        await page.shows(' /a /a usable');
        assert.equal(page.window.history.length, 3);
        assert.deepEqual(page.problems, []);
        page.close();
    }
});

test('a step back that fails on an entry without a number: that entry becomes one of the page on screen', options, async () => {
    const page = await failedStepBack({ numbered: false });
    await page.shows('failed /a /a covered');
    await page.press('[data-nvb-stay]');
    // the entry after this one is the same page: going there and back changes nothing on screen
    await page.step(1);
    await page.shows(' /a /a usable');
    assert.equal(page.$('#words').value, 'chữ chưa lưu');
    await page.step(-1);
    assert.equal(page.$('#words').value, 'chữ chưa lưu');
    // the page before the one that failed
    await page.step(-1);
    await page.shows(' /home /home usable');
    await page.step(1);
    await page.shows(' /a /a usable');
    assert.deepEqual(page.problems, []);
    page.close();
});

test('«Thử lại» after a step back that failed is an ordinary visit: every page keeps its own address', options, async () => {
    const page = await failedStepBack();
    await page.shows('failed /a /a covered');
    await page.press('[data-nvb-retry]');
    await page.shows('busy /a /a usable');
    await page.settle(-1);
    await page.shows(' /old /old usable');
    await page.step(-1);
    await page.shows(' /a /a usable');
    await page.step(-2);
    await page.shows(' /home /home usable');
    await page.step(2);
    await page.shows(' /a /a usable');
    await page.step(1);
    await page.shows(' /old /old usable');
    page.close();
});

test('a link pressed before the address is back waits for it', options, async () => {
    const page = await failedStepBack({ fail: false });
    const { documentElement } = page.window.document;
    let at = null;
    new page.window.MutationObserver(() => {
        if (at === null && documentElement.getAttribute('data-nav-load') === 'failed') {
            at = page.window.location.pathname;
            page.$('#b').click();
        }
    }).observe(documentElement, { attributes: true });
    await page.settle(-1, 'fail');
    await until(() => at !== null);
    assert.equal(at, '/old', 'pressed while the browser is on its way back');
    await page.shows('busy /a /a usable');
    await page.settle(-1);
    await page.shows(' /b /b usable');
    await page.step(-1);
    await page.shows(' /a /a usable', 'the page the link was on');
    await page.step(-2);
    await page.shows(' /home /home usable');
    page.close();
});

test('«Thử lại» after a step back that failed is held by the leave guard, which sees another page', options, async () => {
    const page = await failedStepBack();
    await page.shows('failed /a /a covered');
    const questions = [];
    page.window.guardLeave({
        dirty: () => true,
        // as the unsaved-changes dialog: a link to the page already open asks nothing
        ask: (go, url) => new URL(url).pathname !== page.window.location.pathname && questions.push(go),
    });
    const before = page.calls.length;
    await page.press('[data-nvb-retry]');
    assert.equal(questions.length, 1);
    await page.shows(' /a /a usable', 'the page stays while the question is open');
    assert.equal(page.window.document.activeElement === page.$('main'), true, 'the focus is not left on the hidden button');
    assert.equal(page.calls.length, before);
    questions[0]();
    await sleep(5);
    await page.settle(-1);
    await page.shows(' /old /old usable');
    await page.step(-1);
    await page.shows(' /a /a usable');
    page.close();
});

test('a leave guard asks again after a step to another place on the page under the card', options, async () => {
    const page = await open();
    await page.visit('#a');
    page.window.Livewire.navigate('/a#x');
    await sleep(20);
    const questions = [];
    page.window.guardLeave({ dirty: () => true, ask: (go) => questions.push(go) });
    await page.press('#b');
    questions[0]();
    await sleep(5);
    page.connect(false);
    await page.shows('failed /a /a covered');
    page.connect(true);
    await page.step(-1);
    await page.shows(' /a /a usable');
    const closing = new page.window.Event('beforeunload', { cancelable: true });
    page.window.dispatchEvent(closing);
    assert.equal(closing.defaultPrevented, true, 'closing the tab asks');
    await page.press('#old');
    assert.equal(questions.length, 2, 'a link asks');
    await page.shows(' /a /a usable');
    page.close();
});

test('a link that gives a file: the page on screen is usable again and its guard asks again', options, async () => {
    const page = await open();
    const questions = [];
    page.window.guardLeave({ dirty: () => true, ask: (go) => questions.push(go) });
    await page.press('#a');
    questions[0]();
    await page.request();
    page.calls.at(-1).answer(200, 'text/csv; charset=utf-8');
    await sleep(20);
    assert.match(page.now(), /^(busy|veil) \/home /, 'the browser is still on its way to the file');
    await page.shows(' /home /home usable');
    assert.equal(page.problems.length, 1, 'the browser is sent to the file once'); // jsdom says it cannot go
    await page.press('#b');
    assert.equal(questions.length, 2, 'a link asks');
    page.close();
});

test('a page asked for while a file is on its way keeps its own layer', options, async () => {
    const page = await open();
    await page.press('#a');
    await page.request();
    page.calls.at(-1).answer(200, 'text/csv');
    await sleep(20);
    await page.press('#b');
    await sleep(1100);
    assert.match(page.now(), /^veil \/home /);
    await page.settle(-1);
    await page.shows(' /b /b usable');
    page.close();
});

test('only the page asked for last may open: the late answer of an older one says and does nothing', options, async () => {
    const page = await open();
    await page.press('#a');
    await page.press('#b');
    await page.settle(0);
    await page.shows('busy /home /home usable');
    page.connect(false);
    await page.shows(FAILED_ON_HOME, 'the failure of the newer page is told');
    page.connect(true);
    await page.press('[data-nvb-stay]');

    // a step back shows the page Livewire keeps: the link pressed before it opens nothing any more
    await page.visit('#old');
    await page.press('#a');
    const late = page.calls.at(-1);
    await page.step(-1);
    await page.shows(' /home /home usable');
    late.answer();
    await sleep(20);
    await page.shows(' /home /home usable');
    page.close();
});

test('Back to the kept copy of a page whose link is on its way: no late answer opens it again', options, async () => {
    const page = await open();
    await page.visit('#old');
    await page.visit('#a');
    await page.press('#old');
    const { asked, window } = page;
    const before = asked().length;
    await page.step(-1);
    await page.shows(' /old /old usable');
    page.$('#words').value = 'chữ chưa lưu';
    const entry = window.history.state.bsNav;
    assert.equal(asked().length, before, 'Livewire\'s second request is refused');
    page.calls.forEach((call) => call.answer());
    await sleep(20);
    await page.shows(' /old /old usable');
    assert.equal(page.$('#words').value, 'chữ chưa lưu');
    assert.equal(window.history.state.bsNav, entry);
    assert.deepEqual(page.problems, []);
    page.close();
});

test('Back pressed just as a step back fails: no entry loses its address', options, async () => {
    // a browser counts our way back from where the visitor's step ended, or from where it was asked for
    for (const later of [true, false]) {
        const page = await open();
        await page.visit('#old');
        await page.visit('#a');
        await page.step(-1);
        page.forget();
        await page.step(1);
        await page.step(-1);
        await page.shows('busy /old /a usable');
        const { history } = page.window;
        history.go = (steps) => {
            delete history.go;
            history.go(-1); // the visitor's, on its way when ours starts
            if (later) {
                setTimeout(() => history.go(steps), 5);
            } else {
                history.go(steps);
            }
        };
        await page.settle(-1, 'fail');
        await sleep(50);
        await page.shows('failed /a /a covered');
        await page.press('[data-nvb-stay]');
        assert.deepEqual(page.problems, []);
        const seen = [];
        for (let i = 0; i < 2; i++) {
            const moved = new Promise((resolve) => page.window.addEventListener('popstate', resolve, { once: true, capture: true }));
            page.window.history.go(-1);
            await moved;
            seen.push(page.window.location.pathname);
        }
        assert.deepEqual(seen, ['/old', '/home']);
        page.close();
    }
});

// From here on a timer of the page that is due waits while a step through the history is on its way.
// `after()`, called when a step has just been asked for: jsdom does it in two setImmediate, one after the other, and
// ours come right behind them, also when the step leads nowhere and sends no event.
function holdTimers(window) {
    const { setTimeout: set, clearTimeout: clear } = window;
    const now = new Map(); // the number the page has for a timer → the one it runs under now
    let onTheWay = 0;
    window.setTimeout = (f, ms, ...rest) => {
        const id = set.call(window, function due() {
            if (onTheWay > 0) {
                now.set(id, set.call(window, due, 0));
                return;
            }
            now.delete(id);
            f(...rest);
        }, ms);
        now.set(id, id);
        return id;
    };
    window.clearTimeout = (id) => {
        clear.call(window, now.get(id) ?? id);
        now.delete(id);
    };
    return {
        after() {
            onTheWay++;
            setImmediate(() => setImmediate(() => onTheWay--));
        },
        // a timer of the test's own, which waits for nothing
        later: (f, ms) => set.call(window, f, ms),
    };
}

// Entries /home · /old · /a and, with `ahead`, /b, on /a. A step of `failing` entries whose page does not come,
// and the visitor's own step of `own`, pressed just then. `order` of the two in the browser:
// - 'visitor, ours': ours is asked for as the visitor's ends, and counted from there;
// - 'both': the two are asked for at once, the visitor's first, both counted from the same entry;
// - 'ours, visitor': the visitor's comes as ours ends.
// The second step is asked for 30 ms after the first one's popstate: within the 50 ms the page waits for it, and
// ahead of that timer however late both run. The page's own timers wait for a step that has been asked for: on a busy machine jsdom can take longer over it than the pause after which the way back is
// over, and that step would then be a new one, not of this moment.
async function stepsOfOneMoment(failing, own, ahead, order) {
    const page = await open();
    const ids = ahead ? ['#old', '#a', '#b'] : ['#old', '#a'];
    for (const id of ids) {
        await page.visit(id);
    }
    // nothing kept of any page, as after a reload: every step asks for its page
    for (let i = 0; i < ids.length; i++) {
        page.forget();
        await page.step(-1);
        if (page.calls.length > ids.length + i) {
            await page.settle(-1);
        }
    }
    page.forget();
    await page.step(2);
    if (page.window.document.documentElement.getAttribute('data-nav-load') === 'busy') {
        await page.settle(-1);
    }
    await page.shows(' /a /a usable');
    const { history } = page.window;
    const entry = history.state.bsNav;
    await page.step(failing);
    await page.shows(`busy ${page.window.location.pathname} /a usable`);
    const steps = [];
    const timers = holdTimers(page.window);
    const go = (n) => {
        page.window.History.prototype.go.call(history, n);
        timers.after();
    };
    history.go = (n) => {
        steps.push(n);
        if (steps.length > 1) {
            go(n);
            return;
        }
        const [first, second] = order === 'ours, visitor' ? [n, own] : [own, n];
        // a step past the last page goes nowhere and ends with no event
        if (order === 'both' || (first > 0 && page.window.location.pathname === '/b')) {
            go(first);
            go(second);
            return;
        }
        page.arrived = () => {
            page.arrived = null;
            timers.later(() => go(second), 30);
        };
        go(first);
    };
    page.connect(false);
    await sleep(10);
    page.connect(true);
    assert.ok(steps.length > 0, 'our way back has started');
    await sleep(1500);
    await page.shows('failed /a /a covered');
    assert.ok(steps.length <= 2, `one step more at most, not ${steps}`);
    delete history.go;
    assert.equal(history.state.bsNav, entry, 'the entry the visitor stood on');
    await page.press('[data-nvb-stay]');
    // every entry still has its own address
    const seen = [];
    for (const n of ahead ? [1, -1, -1, -1] : [-1, -1]) {
        const moved = new Promise((resolve) => page.window.addEventListener('popstate', resolve, { once: true, capture: true }));
        history.go(n);
        await moved;
        seen.push(page.window.location.pathname);
    }
    assert.deepEqual(seen, ahead ? ['/b', '/a', '/old', '/home'] : ['/old', '/home']);
    assert.deepEqual(page.problems, []);
    page.close();
}

for (const [failing, own, ahead, name] of [
    [-1, 1, true, 'Back fails, Forward pressed'],
    [1, -1, true, 'Forward fails, Back pressed'],
    [-1, -1, true, 'Back fails, Back pressed'],
    [1, 1, true, 'Forward fails, Forward pressed'],
    [-2, 1, true, 'two back fail, Forward pressed'],
    [-2, 1, false, 'two back fail, Forward pressed, no page after this one'],
]) {
    test(`two steps of one moment (${name}): the way back ends on the entry it left`, options, async () => {
        for (const order of ['visitor, ours', 'both', 'ours, visitor']) {
            await stepsOfOneMoment(failing, own, ahead, order);
        }
    });
}

test('entries of two series are never taken for neighbours', options, async () => {
    const [one, two] = [await open(), await open()];
    await one.visit('#a');
    await two.visit('#a');
    const distance = Math.abs(one.window.history.state.bsNav - two.window.history.state.bsNav);
    assert.ok(distance >= 1000, String(distance));
    one.close();
    two.close();
});

test('a step out of the page builder that fails: the address does not name a builder that has closed', options, async () => {
    for (const closes of [true, false]) {
        const page = await open();
        const { window } = page;
        await page.visit('#a');
        // as after a reload with the builder open: its entry after the page's own, both of an older document
        page.forget();
        window.history.pushState({ ...window.history.state, bsBuilder: 1 }, '', '/a?builder=1');
        const lock = window.document.documentElement.classList;
        lock.add('pb-lock');
        window.addEventListener('popstate', () => closes && ! window.location.search.includes('builder') && lock.remove('pb-lock'));
        await page.step(-1);
        await page.settle(-1, 'fail');
        // both entries have the path /a, so shows() cannot tell them apart: wait to be back on the builder's own, with its address settled
        const search = closes ? '' : '?builder=1';
        await until(() => window.history.state.bsBuilder === 1 && window.location.search === search);
        await page.shows('failed /a /a covered');
        assert.deepEqual([window.history.state.bsBuilder, window.location.search], [1, search]);
        await page.press('[data-nvb-stay]');
        await page.step(-1);
        await page.shows(' /a /a usable');
        assert.equal(window.history.length, 3);
        page.close();
    }
});

test('a link pressed while a step back is still on its way starts from the page on screen', options, async () => {
    const page = await failedStepBack({ fail: false });
    const late = page.calls.at(-1);
    await page.press('#b');
    late.answer();
    await sleep(20);
    await page.shows('busy /a /a usable', 'the step was given up');
    await page.settle(-1);
    await page.shows(' /b /b usable');
    await page.step(-1);
    await page.shows(' /a /a usable');
    await page.step(-2);
    await page.shows(' /home /home usable');
    page.close();
});

// /home · /old · /old#x (two places on one page) · /a, on /a, with nothing kept of any but /home, as after a reload
async function twoPlaces() {
    const page = await open();
    await page.visit('#old');
    page.window.Livewire.navigate('/old#x');
    await sleep(20);
    await page.visit('#a');
    page.forget();
    await page.step(-1);
    page.forget();
    await page.step(-1);
    page.forget();
    await page.step(2);
    if (page.calls.length > 2) {
        await page.settle(-1);
    }
    await page.shows(' /a /a usable');
    return page;
}

test('a step back that failed leaves no other entry of that page under a wrong page', options, async () => {
    const page = await twoPlaces();
    await page.step(-1);
    await page.settle(-1, 'fail');
    await page.shows('failed /a /a covered');
    await page.press('[data-nvb-stay]');
    const asked = page.calls.length;
    await page.step(-1);
    await page.shows('busy /old /a usable');
    assert.equal(page.calls.length, asked + 1, 'the page of that address is asked for');
    await page.settle(-1);
    await page.shows(' /old /old#x usable');
    page.close();
});

test('two quick steps back, the second to a place on the page of the first: address and page still agree', options, async () => {
    const page = await twoPlaces();
    await page.step(-1);
    await page.shows('busy /old /a usable');
    await page.step(-1);
    await page.shows(' /a /a usable');
    await page.settle(-1);
    await page.shows(' /a /a usable', 'the late answer opens nothing');
    page.close();
});

test('a step back that fails after an error page answered a prefetch reloads nothing', options, async () => {
    const page = await open();
    await page.visit('#old');
    await page.visit('#a');
    await page.step(-1);
    page.forget();
    await page.step(1);
    await page.step(-1);
    const step = page.calls.at(-1);
    page.$('#b').dispatchEvent(new page.window.MouseEvent('mousedown', { bubbles: true, button: 0 })); // pressed, not let go
    await page.settle(-1, 'answer', 500);
    // now Livewire answers any step it hears of with a full page load
    let steps = 0;
    page.window.addEventListener('popstate', () => (steps += 1));
    step.fail();
    await sleep(20);
    await page.shows('failed /a /a covered');
    assert.equal(steps, 0);
    assert.deepEqual(page.problems, []);
    page.close();
});

test('a redraw of the page under the card leaves it covered', options, async () => {
    const page = await open();
    await page.press('#a');
    page.connect(false);
    await sleep(10);
    page.window.Alpine.morph(page.$('#content'), '<div id="content"><h1>/home</h1><p>mới</p></div>');
    await sleep(5);
    assert.equal(page.$('p:not([data-nvb-live])').textContent, 'mới');
    await page.shows(FAILED_ON_HOME);
    page.close();
});
