// The preview frame of «Đầu trang & chân trang» (admin.settings.chrome.preview): runs only in a page that
// names the frame's nonce (<meta name="bs-ch">) inside a frame of the same origin, and speaks only to that
// parent, with the nonce in every message (the admin page drops anything else). A refused preview is the page
// builder's small page, whose own script passes the code on as `error` with the same nonce.
//
// The admin page lays its own buttons over the frame, so this says where everything stands (`boxes`): each part
// with data-ch (`<row>`, `<row>.<cell>` or `<row>.<cell>.<item>`, in the header or the footer) that is seen, in the
// page's own pixels, and for a row how far its content runs past its width (`spill`, 0 = it fits). Said at first
// (`ready`), and again whenever the page may have moved them: its size, a picture or a font loaded.
//
// The admin page asks for two things: `drawer` opens or closes the phone menu, and `gap` keeps room free
// under one row for the tray of the chosen row (`at`: its data-ch and `part`; none = no room).
// Nothing in the page is ever used here: a link followed or a form sent is stopped.

const nonce = document.querySelector('meta[name="bs-ch"]')?.content;

if (nonce && window.parent !== window) {
    const send = (message) => window.parent.postMessage({ ...message, nonce }, window.location.origin);
    const partOf = (el) => (el.closest('footer') ? 'footer' : 'header');

    const boxes = () => Array.from(document.querySelectorAll('[data-ch]')).flatMap((el) => {
        const r = el.getBoundingClientRect();
        if (r.width === 0 || r.height === 0 || getComputedStyle(el).visibility === 'hidden') {
            return [];
        }
        const box = {
            ch: el.dataset.ch, part: partOf(el),
            x: Math.round(r.left + window.scrollX), y: Math.round(r.top + window.scrollY), w: Math.round(r.width), h: Math.round(r.height),
        };
        if (!box.ch.includes('.')) {
            const line = el.querySelector('.sf-container') ?? el;
            box.spill = Math.max(0, line.scrollWidth - line.clientWidth);
        }

        return [box];
    });

    let said = '';
    const tell = (type) => {
        const now = { boxes: boxes(), width: document.documentElement.clientWidth, height: document.documentElement.scrollHeight };
        const text = JSON.stringify(now);
        if (type === 'ready' || text !== said) {
            said = text;
            send({ type, ...now });
        }
    };
    let asked = 0;
    const later = () => {
        asked ||= requestAnimationFrame(() => {
            asked = 0;
            tell('boxes');
        });
    };

    const gap = document.createElement('div');
    gap.setAttribute('aria-hidden', 'true');
    const keep = ({ part, at, height }) => {
        gap.remove();
        const row = typeof at === 'string' ? Array.from(document.querySelectorAll('[data-ch]')).find((el) => el.dataset.ch === at && partOf(el) === part) : null;
        if (row && Number.isFinite(height) && height > 0) {
            gap.style.height = `${Math.min(Math.round(height), 2000)}px`;
            row.after(gap);
        }
        later();
    };

    const drawer = (open) => {
        const toggle = Array.from(document.querySelectorAll('[data-menu-toggle]')).find((el) => el.getClientRects().length > 0);
        if (toggle && (toggle.getAttribute('aria-expanded') === 'true') !== open) {
            toggle.click();
        }
        later();
    };

    window.addEventListener('message', (e) => {
        if (e.source !== window.parent || e.origin !== window.location.origin || e.data?.nonce !== nonce) {
            return;
        }
        if (e.data.type === 'drawer') {
            drawer(e.data.open === true);
        } else if (e.data.type === 'gap') {
            keep(e.data);
        }
    });

    window.addEventListener('click', (e) => e.target.closest?.('a[href]') && e.preventDefault(), true);
    window.addEventListener('submit', (e) => {
        e.preventDefault();
        e.stopImmediatePropagation();
    }, true);

    new ResizeObserver(later).observe(document.documentElement);
    document.addEventListener('load', later, true);
    document.addEventListener('transitionend', later, true);
    window.addEventListener('resize', later);
    document.fonts?.ready.then(later);
    tell('ready');
}
