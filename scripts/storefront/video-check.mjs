// Behaviour check of resources/js/sf-video.js in jsdom (run in CI's frontend job):
// node scripts/storefront/video-check.mjs. The markup mirrors themes/default/partials/sf-video.
import { JSDOM } from 'jsdom';
import { fileURLToPath, pathToFileURL } from 'node:url';
import path from 'node:path';
import assert from 'node:assert/strict';

const script = pathToFileURL(path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../resources/js/sf-video.js')).href;

const box = (src, title) => `<div class="sf-video sf-video--blank" data-sf-video data-src="${src}" data-title="${title}">
<a class="sf-video__play" href="https://www.youtube.com/watch?v=SxwkhMy4Ywo"><span class="sf-video__icon" aria-hidden="true"><svg></svg></span><span class="sf-video__notice">Bấm để xem video trên YouTube</span></a></div>`;
const html = `<!doctype html><body>
${box('https://www.youtube-nocookie.com/embed/SxwkhMy4Ywo?rel=0&amp;autoplay=1', 'Nhà máy')}
${box('https://player.vimeo.com/video/123456789?autoplay=1', 'Video Vimeo')}
${box('https://evil.example/embed/x', 'Lạ')}
</body>`;

const dom = new JSDOM(html);
globalThis.window = dom.window;
globalThis.document = dom.window.document;
await import(script);

const doc = dom.window.document;
const [youtube, vimeo, unknown] = doc.querySelectorAll('[data-sf-video]');
let checks = 0;
const check = (fn) => {
    fn();
    checks++;
};

// Before any press: a real button with the notice as its name, and no player anywhere.
check(() => assert.equal(doc.querySelectorAll('iframe').length, 0));
for (const playable of [youtube, vimeo]) {
    const button = playable.querySelector('.sf-video__play');
    check(() => assert.equal(button.tagName, 'BUTTON'));
    check(() => assert.equal(button.type, 'button'));
    check(() => assert.equal(button.textContent.trim(), 'Bấm để xem video trên YouTube'));
    check(() => assert.equal(playable.querySelector('a'), null));
}
// An address that is not a known player keeps the plain link and never gets a frame.
check(() => assert.equal(unknown.querySelector('.sf-video__play').tagName, 'A'));

// The press builds the player with autoplay, names it and moves focus to it.
youtube.querySelector('button').click();
const frame = youtube.querySelector('iframe');
check(() => assert.ok(frame));
check(() => assert.equal(frame.getAttribute('src'), 'https://www.youtube-nocookie.com/embed/SxwkhMy4Ywo?rel=0&autoplay=1'));
check(() => assert.equal(frame.title, 'Nhà máy'));
check(() => assert.match(frame.getAttribute('allow'), /autoplay/));
check(() => assert.equal(doc.activeElement, frame));
check(() => assert.equal(youtube.querySelector('.sf-video__play'), null));
check(() => assert.ok(youtube.classList.contains('sf-video--playing')));
// Only the pressed video loads.
check(() => assert.equal(doc.querySelectorAll('iframe').length, 1));

vimeo.querySelector('button').click();
check(() => assert.equal(vimeo.querySelector('iframe').getAttribute('src'), 'https://player.vimeo.com/video/123456789?autoplay=1'));
check(() => assert.equal(unknown.querySelector('iframe'), null));

// A video set to play on its own: its muted player goes in once half of it is in view, without taking
// focus; one pressed first is no longer watched; with reduced motion nothing is watched at all.
const MUTED = 'https://www.youtube-nocookie.com/embed/SxwkhMy4Ywo?rel=0&autoplay=1&mute=1';
const autoBox = (title, autoplay = MUTED) => `<div class="sf-video sf-video--blank" data-sf-video data-src="https://www.youtube-nocookie.com/embed/SxwkhMy4Ywo?rel=0&amp;autoplay=1" data-autoplay="${autoplay.replaceAll('&', '&amp;')}" data-title="${title}">
<a class="sf-video__play" href="https://www.youtube.com/watch?v=SxwkhMy4Ywo"><span class="sf-video__notice">Bấm để xem video trên YouTube</span></a></div>`;
const loadWith = async (reduced, tag) => {
    const page = new JSDOM(`<!doctype html><body><input id="here">${autoBox('Tự phát')}${autoBox('Bấm trước')}${autoBox('Địa chỉ lạ', 'https://evil.example/embed/x?autoplay=1&mute=1')}${autoBox('Đang đứng trên nút')}${box('https://player.vimeo.com/video/123456789?autoplay=1', 'Không tự phát')}</body>`);
    const watch = { callback: null, observed: new Set(), made: 0 };
    page.window.matchMedia = (query) => ({ matches: reduced && query.includes('reduce'), media: query });
    page.window.IntersectionObserver = class {
        constructor(callback, options) {
            watch.callback = callback;
            watch.options = options;
            watch.made++;
        }
        observe(el) { watch.observed.add(el); }
        unobserve(el) { watch.observed.delete(el); }
    };
    globalThis.window = page.window;
    globalThis.document = page.window.document;
    await import(`${script}?${tag}`);
    return { page, watch };
};

{
    const { page, watch } = await loadWith(false, 'in-view');
    const pdoc = page.window.document;
    const [auto, pressed, stranger, focused, plain] = pdoc.querySelectorAll('[data-sf-video]');
    const here = pdoc.getElementById('here');
    here.focus();
    // nothing loads at first paint; only the two autoplay boxes are watched, at half in view
    check(() => assert.equal(pdoc.querySelectorAll('iframe').length, 0));
    // an autoplay address that is not a known player is never watched
    check(() => assert.deepEqual([...watch.observed], [auto, pressed, focused]));
    check(() => assert.ok(!watch.observed.has(stranger)));
    check(() => assert.equal(stranger.querySelector('.sf-video__play').tagName, 'BUTTON'));
    check(() => assert.equal(watch.options.threshold, 0.5));
    check(() => assert.ok(!watch.observed.has(plain)));
    // pressed before it came into view: no longer watched, plays its own (sound) player
    pressed.querySelector('button').click();
    check(() => assert.ok(!watch.observed.has(pressed)));
    check(() => assert.equal(pressed.querySelector('iframe').getAttribute('src'), 'https://www.youtube-nocookie.com/embed/SxwkhMy4Ywo?rel=0&autoplay=1'));
    here.focus();
    // out of view: nothing; in view: the muted player, focus stays where it was, watched no more
    watch.callback([{ target: auto, isIntersecting: false }]);
    check(() => assert.equal(auto.querySelector('iframe'), null));
    watch.callback([{ target: auto, isIntersecting: true }]);
    check(() => assert.equal(auto.querySelector('iframe').getAttribute('src'), MUTED));
    check(() => assert.equal(pdoc.activeElement, here));
    check(() => assert.ok(!watch.observed.has(auto)));
    check(() => assert.equal(plain.querySelector('iframe'), null));
    check(() => assert.equal(stranger.querySelector('iframe'), null));
    // a box already playing is not rebuilt when the watcher reports it in view again
    const playing = pressed.querySelector('iframe');
    watch.callback([{ target: pressed, isIntersecting: true }]);
    check(() => assert.equal(pressed.querySelector('iframe'), playing));
    check(() => assert.equal(playing.getAttribute('src'), 'https://www.youtube-nocookie.com/embed/SxwkhMy4Ywo?rel=0&autoplay=1'));
    // focus on the box's own button when it scrolls into view goes to the player it becomes
    focused.querySelector('button').focus();
    check(() => assert.equal(pdoc.activeElement, focused.querySelector('button')));
    watch.callback([{ target: focused, isIntersecting: true }]);
    check(() => assert.equal(pdoc.activeElement, focused.querySelector('iframe')));
}
{
    const { page, watch } = await loadWith(true, 'reduced');
    const pdoc = page.window.document;
    // reduced motion: no watcher at all, every video waits for its press
    check(() => assert.equal(watch.made, 0));
    check(() => assert.equal(pdoc.querySelectorAll('iframe').length, 0));
    check(() => assert.equal(pdoc.querySelector('[data-sf-video] .sf-video__play').tagName, 'BUTTON'));
}

console.log(`video-check: ${checks} checks passed`);
