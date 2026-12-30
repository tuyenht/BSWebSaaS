// Click-to-load video (the video block and videos in rich text), loaded only on pages with one.
// The server renders the site's own poster (or a placeholder) and a link to the video's own page;
// nothing is requested from YouTube or Vimeo until the visitor presses play. This file turns each
// link into a real button (Enter and Space press it) and, on the press, puts the player in the box
// (with autoplay, so one press plays) and moves focus to it, so a keyboard user stays in place.
// A video the editor set to play on its own (data-autoplay, its muted player) is put in the box once
// half of it scrolls into view, without taking focus; with reduced motion, or the website's motion switched off,
// it waits for the press.
const PLAYER = /^https:\/\/(?:www\.youtube-nocookie\.com\/embed\/|player\.vimeo\.com\/video\/)/;

const play = (box, src, focus) => {
    const frame = document.createElement('iframe');
    frame.className = 'sf-video__frame';
    frame.src = src;
    frame.title = box.dataset.title || '';
    frame.setAttribute('allow', 'accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; fullscreen');
    frame.setAttribute('allowfullscreen', '');
    frame.setAttribute('referrerpolicy', 'strict-origin-when-cross-origin');
    // a keyboard user on the button when it goes keeps their place on the player
    const keep = focus || box.contains(document.activeElement);
    box.replaceChildren(frame);
    box.classList.add('sf-video--playing');
    if (keep) {
        frame.focus();
    }
};

const still = document.documentElement.dataset.motion === 'off' || (window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ?? false);
const seen = !still && 'IntersectionObserver' in window
    ? new window.IntersectionObserver((entries) => {
        for (const entry of entries) {
            if (entry.isIntersecting && !entry.target.classList.contains('sf-video--playing')) {
                seen.unobserve(entry.target);
                play(entry.target, entry.target.dataset.autoplay, false);
            }
        }
    }, { threshold: 0.5 })
    : null;

for (const box of document.querySelectorAll('[data-sf-video]')) {
    const link = box.querySelector('a.sf-video__play');
    const src = box.dataset.src || '';
    if (!link || !PLAYER.test(src)) {
        continue;
    }

    const button = document.createElement('button');
    button.type = 'button';
    button.className = link.className;
    button.append(...link.childNodes);
    link.replaceWith(button);

    button.addEventListener('click', () => {
        seen?.unobserve(box);
        play(box, src, true);
    }, { once: true });

    if (seen && PLAYER.test(box.dataset.autoplay || '')) {
        seen.observe(box);
    }
}
