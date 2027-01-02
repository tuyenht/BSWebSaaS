// A post's table of contents (the side column's list), a product's section bar or a page's contents bar: marks the entry
// being read with aria-current, which the stylesheet draws as the highlighted row (or pill). The entry is the last heading
// whose top has passed a line a third down the window (33%) (the first until then), or the last one once
// the page is scrolled to its end (a short closing section never reaches the line). IntersectionObservers
// tell when a heading crosses that line or the footer scrolls in, so nothing runs between headings.
// The list is plain anchor links and works without this file; nothing here moves the page (the
// product bar only slides sideways inside itself to keep the marked pill in view), and the
// row's colour change is switched off for visitors who asked for reduced motion (stylesheet).
const nav = document.querySelector('.post-toc, .product-toc, .sf-ptoc');
const strip = nav?.querySelector('.product-toc__list, .sf-ptoc__list');
const links = nav ? [...nav.querySelectorAll('a[href^="#"]')] : [];
const target = (link) => {
    try {
        return document.getElementById(decodeURIComponent(link.hash.slice(1)));
    } catch {
        return null;
    }
};
const pairs = links
    .map((link) => [link, target(link)])
    .filter(([, heading]) => heading);

if (pairs.length && 'IntersectionObserver' in window) {
    let current = null;
    const mark = () => {
        const line = window.innerHeight * 0.33;
        const atEnd = window.scrollY + window.innerHeight >= document.documentElement.scrollHeight - 2;
        let next = null;
        for (const [link, heading] of pairs) {
            const box = heading.getBoundingClientRect();
            // a block this screen does not show has no box, and its entry is not shown either
            if (box.width === 0 && box.height === 0) {
                continue;
            }
            if (next && !atEnd && box.top > line) {
                break;
            }
            next = link;
        }
        if (next && next !== current) {
            current?.removeAttribute('aria-current');
            next.setAttribute('aria-current', 'true');
            current = next;
            if (strip) {
                const pill = next.getBoundingClientRect();
                const box = strip.getBoundingClientRect();
                if (pill.left < box.left || pill.right > box.right) {
                    strip.scrollLeft += pill.left - box.left - (box.width - pill.width) / 2;
                }
            }
        }
    };
    const observer = new IntersectionObserver(mark, { rootMargin: '0px 0px -67% 0px' });
    pairs.forEach(([, heading]) => observer.observe(heading));
    const footer = document.querySelector('footer');
    if (footer) {
        new IntersectionObserver(mark, { threshold: [0, 0.25, 0.5, 0.75, 1] }).observe(footer);
    }
    mark();
}

// A page's contents bar sits right under the row of the header that stays (or the header that comes once the
// visitor scrolls; away, the stylesheet has the bar at the top), which is as tall as its logo and the
// visitor's text size make it: its height is read, and a section a link leads to lands below both. The stylesheet's
// own figures hold without this file.
const stays = [...document.querySelectorAll('.sf-rw__stick, .sf-late--on')];
if (stays.length && nav?.matches('.sf-ptoc') && 'ResizeObserver' in window) {
    const observer = new ResizeObserver(() => {
        const height = Math.floor(Math.max(...stays.map((row) => row.getBoundingClientRect().height)));
        nav.style.setProperty('--sf-ptoc-top', `${height}px`);
        document.documentElement.style.scrollPaddingTop = `${height + nav.offsetHeight + 24}px`;
    });
    [...stays, nav].forEach((row) => observer.observe(row));
}

// A product bar wider than its box: the arrows (hidden until needed) slide it by most of its width,
// and a soft fade marks the side that has more. Swiping the bar itself works as it always did.
if (strip) {
    const prev = nav.querySelector('[data-toc-prev]');
    const next = nav.querySelector('[data-toc-next]');
    const sync = () => {
        const start = strip.scrollLeft > 1;
        const end = strip.scrollLeft + strip.clientWidth < strip.scrollWidth - 1;
        nav.toggleAttribute('data-fade-start', start);
        nav.toggleAttribute('data-fade-end', end);
        // an arrow that hides while it has the focus hands it on, so the keyboard is never dropped
        const lost = document.activeElement;
        if (prev) prev.hidden = !start;
        if (next) next.hidden = !end;
        if (lost && lost.hidden && (lost === prev || lost === next)) {
            const other = lost === prev ? next : prev;
            (other && !other.hidden ? other : strip.querySelector('a'))?.focus();
        }
    };
    const calm = window.matchMedia?.('(prefers-reduced-motion: reduce)');
    const slide = (dir) => strip.scrollBy({ left: dir * strip.clientWidth * 0.8, behavior: calm?.matches || document.documentElement.dataset.motion === 'off' ? 'auto' : 'smooth' });
    prev?.addEventListener('click', () => slide(-1));
    next?.addEventListener('click', () => slide(1));
    strip.addEventListener('scroll', sync, { passive: true });
    // the strip's own size: an arrow appearing narrows it, and a resize or font change does too
    if (window.ResizeObserver) {
        new window.ResizeObserver(sync).observe(strip);
    } else {
        window.addEventListener('resize', sync);
    }
    sync();
}
