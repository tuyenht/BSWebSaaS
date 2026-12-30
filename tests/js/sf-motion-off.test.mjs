// A website with its motion switched off (<html data-motion="off">): every storefront script that moves
// something by itself holds still, as for a visitor whose device asks for reduced motion (here the device
// asks for nothing), and the buttons still work. Each test also runs with the motion on, so it shows the
// difference the attribute makes. In a DOM without a browser: `node --test tests/js/sf-motion-off.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

let load = 0;

// A page whose timers, frames and observers only record what the script asks of them.
function page(body, off) {
    const dom = new JSDOM(`<!doctype html><html${off ? ' data-motion="off"' : ''}><body>${body}</body></html>`, { url: 'https://a.test/', pretendToBeVisual: true });
    const w = dom.window;
    const seen = { timers: [], observed: [], callbacks: [], frames: [], listened: [] };
    w.matchMedia = (query) => ({ matches: query.includes('max-width: 1023') || query.includes('no-preference'), addEventListener() {}, removeEventListener() {} });
    class Observer {
        constructor(callback) {
            seen.callbacks.push(callback);
        }
        observe(el) {
            seen.observed.push(el);
        }
        unobserve() {}
        disconnect() {}
    }
    w.IntersectionObserver = Observer;
    const listen = (type, fn, options) => {
        seen.listened.push(type);
        w.addEventListener(type, fn, options);
    };
    const globals = {
        window: w, document: w.document, navigator: w.navigator, location: w.location, matchMedia: w.matchMedia,
        IntersectionObserver: Observer, CustomEvent: w.CustomEvent, addEventListener: listen,
        setTimeout: (fn, ms) => seen.timers.push({ fn, ms }), clearTimeout: () => {},
        requestAnimationFrame: (fn) => seen.frames.push(fn),
    };
    for (const [name, value] of Object.entries(globals)) {
        Object.defineProperty(globalThis, name, { value, configurable: true, writable: true });
    }

    return { w, d: w.document, seen, run: (file) => import(`../../resources/js/${file}.js?motion=${++load}`) };
}

const real = { setTimeout: globalThis.setTimeout, clearTimeout: globalThis.clearTimeout };
test.afterEach(() => Object.assign(globalThis, real));

test('sf-slider: no slide turns by itself, and the buttons still turn it', async () => {
    for (const off of [true, false]) {
        const p = page('<div data-sf-slider data-interval="5000"><div class="sf-slider__viewport"><div class="sf-slide is-active"></div><div class="sf-slide"></div></div><div class="sf-slider__controls" hidden><button data-sf-next></button></div></div>', off);
        p.w.requestIdleCallback = (fn) => fn();
        await p.run('sf-slider');
        p.w.dispatchEvent(new p.w.Event('keydown'));
        assert.equal(p.seen.timers.some((t) => t.ms === 5000), !off);
        p.d.querySelector('[data-sf-next]').click();
        assert.ok(p.d.querySelectorAll('.sf-slide')[1].classList.contains('is-active'));
    }
});

test('sf-footer-rot: the cards do not turn by themselves', async () => {
    for (const off of [true, false]) {
        const p = page('<div><ul data-sf-rot><li class="sf-factory">A</li><li class="sf-factory">B</li></ul><div data-sf-rot-nav hidden><button data-sf-rot-next></button></div></div>', off);
        await p.run('sf-footer-rot');
        assert.equal(p.seen.timers.some((t) => t.ms === 5000), !off);
        p.d.querySelector('[data-sf-rot-next]').click();
        assert.equal(p.d.querySelectorAll('.sf-factory')[1].getAttribute('aria-hidden'), 'false');
    }
});

test('sf-post: the reading line does not follow the scroll', async () => {
    for (const off of [true, false]) {
        const p = page('<div class="post-progress__bar"></div>', off);
        await p.run('sf-post');
        assert.equal(p.seen.listened.includes('scroll'), !off);
    }
});

test('sf-stats: the server\'s number stands, nothing counts up', async () => {
    for (const off of [true, false]) {
        const p = page('<p><span data-count="1200">1.200</span></p>', off);
        await p.run('sf-stats');
        assert.equal(p.d.querySelector('[data-count]').textContent, off ? '1.200' : '0');
    }
});

test('sf-toc: an arrow of the product bar jumps instead of gliding', async () => {
    for (const off of [true, false]) {
        const p = page('<nav class="product-toc"><ul class="product-toc__list"><li><a href="#a">A</a></li></ul><button data-toc-next></button></nav><h2 id="a">A</h2>', off);
        const asked = [];
        p.d.querySelector('.product-toc__list').scrollBy = (options) => asked.push(options.behavior);
        await p.run('sf-toc');
        p.d.querySelector('[data-toc-next]').click();
        assert.deepEqual(asked, [off ? 'auto' : 'smooth']);
    }
});

test('sf-video: a video set to play on its own waits for the press', async () => {
    const player = 'https://www.youtube-nocookie.com/embed/x';
    for (const off of [true, false]) {
        const p = page(`<div data-sf-video data-src="${player}" data-autoplay="${player}"><a class="sf-video__play" href="#">Play</a></div>`, off);
        await p.run('sf-video');
        assert.equal(p.seen.observed.length, off ? 0 : 1);
        p.d.querySelector('button').click();
        assert.ok(p.d.querySelector('iframe'), 'the press still plays');
    }
});

test('sf-bgvideo: the hero video is never given its source', async () => {
    for (const off of [true, false]) {
        const p = page('<div class="hero"><video data-sf-bgvideo data-src="/v.mp4"></video><button class="hero__vctl" hidden><span class="hero__vctl-label"></span></button></div>', off);
        p.d.querySelector('video').play = () => Promise.resolve();
        Object.defineProperty(p.d, 'readyState', { value: 'complete' });
        await p.run('sf-bgvideo');
        assert.equal(p.d.querySelector('video source') === null, off);
    }
});

test('sections: nothing is set back to be brought in on scroll', async () => {
    for (const off of [true, false]) {
        const p = page('<section class="sf-s--m-rise">A</section>', off);
        const section = p.d.querySelector('section');
        section.getBoundingClientRect = () => ({ top: 2000, bottom: 2100 });
        Object.defineProperty(p.d.documentElement, 'scrollHeight', { value: 5000 });
        await p.run('sections');
        p.w.dispatchEvent(new p.w.Event('scroll'));
        assert.equal(section.classList.contains('sf-s--before'), !off);
    }
});

test('storefront: a lazy photo is left to show as it arrives, with no fade', async () => {
    for (const off of [true, false]) {
        const p = page('<img loading="lazy" src="/a.jpg" alt="">', off);
        const img = p.d.querySelector('img');
        Object.defineProperty(img, 'complete', { value: false });
        await p.run('storefront');
        assert.equal(p.seen.observed.includes(img), !off);
    }
});
