// The page builder's preview frame (admin.entries.builder-preview): runs only in a page that names the
// frame's nonce (<meta name="bs-pb">) inside a frame of the same origin, and speaks only to that parent,
// with the nonce in every message (the editor drops anything else). The editor cannot read the status
// of a form it sent into a frame, so a refused preview is a small page naming its code
// (<meta name="bs-pb-error">, with the seconds to wait for a 429): this passes it on as `error`.
//
// A drawn page first goes back to where the previous one was (`#pb=<block>.<pixels>` on the address
// the editor posted to: that many pixels below the top of that block, data-pb-i), then says `ready`
// with how many of the editor's blocks it drew (distinct data-pb-i: every block a shared block brings
// carries its reference's place, so one reference of three blocks is one) and its height; after that
// it reports where it is scrolled to (`scroll`, at most once a frame) so the next version opens at the
// same place, and passes Escape on (the builder's own Escape steps back while the focus is in the
// page) unless the page used it: a widget that took it (defaultPrevented, seen on window after the
// page's own listeners) or the focus inside an open dialog of the page (the photo viewer, the menu).
const nonce = document.querySelector('meta[name="bs-pb"]')?.content;
const error = document.querySelector('meta[name="bs-pb-error"]');

function send(message) {
    window.parent.postMessage({ ...message, nonce }, window.location.origin);
}

if (nonce && window.parent !== window && error) {
    const retry = Number.parseInt(error.dataset.retry ?? '', 10);
    send({ type: 'error', code: Number.parseInt(error.content, 10), retry: Number.isNaN(retry) ? 0 : retry });
} else if (nonce && window.parent !== window) {
    const blocks = () => Array.from(document.querySelectorAll('[data-pb-i]'));
    const top = (el) => el.getBoundingClientRect().top + window.scrollY;

    const restore = () => {
        const at = /^#pb=(\d{1,4})\.(\d{1,8})$/.exec(window.location.hash);
        const el = at ? document.querySelector(`[data-pb-i="${at[1]}"]`) : null;
        if (el) {
            window.scrollTo({ top: Math.max(0, Math.round(top(el) + Number(at[2]))), behavior: 'instant' });
        }
    };

    let queued = false;
    const where = () => {
        queued = false;
        const y = window.scrollY;
        let i = -1;
        let off = 0;
        for (const el of blocks()) {
            const t = top(el);
            if (t > y + 1) {
                break;
            }
            i = Number.parseInt(el.dataset.pbI, 10);
            off = Math.max(0, Math.round(y - t));
        }
        if (Number.isInteger(i) && i >= 0) {
            send({ type: 'scroll', i, off });
        }
    };

    const ready = () => {
        restore();
        send({ type: 'ready', n: new Set(blocks().map((el) => el.dataset.pbI)).size, height: Math.round(document.documentElement.scrollHeight) });
        window.addEventListener('scroll', () => {
            if (!queued) {
                queued = true;
                requestAnimationFrame(where);
            }
        }, { passive: true });
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', ready, { once: true });
    } else {
        ready();
    }

    window.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && !e.defaultPrevented && !e.target?.closest?.('dialog[open],[role="dialog"]:not([hidden])')) {
            send({ type: 'key', key: 'Escape' });
        }
    });
}
