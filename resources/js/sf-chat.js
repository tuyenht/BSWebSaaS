// The «Chat» button (theme::partials.chat, board 40-website-khach, part 12), loaded only by a page that
// prints it. Nothing of the provider's is asked for before the visitor presses:
//  - a visitor whose cookie choice for this page's notice grants the `functional` group gets the chat at
//    once; anyone else (refused, only other groups, no answer, a page that asks nothing) first reads one
//    sentence and agrees there. That yes is kept for this visit (sessionStorage, or this page alone where
//    the browser keeps nothing), names the provider, and never touches the cookie choice;
//  - while the chat opens the button says so (aria-busy) and another press does nothing. The provider's
//    script is added once: «Thử lại» waits again for one still on its way and adds a new one only after it failed;
//  - not open within WAIT, or refused by the browser (an error, the page's policy): a small panel offers the
//    website's number and «Thử lại»;
//  - open: the window is the provider's own. The button goes and the group moves aside (sf-chat.css) until
//    the visitor closes that window; the provider's own round button is then put away, ours is back.
// The script's address and the account id are the server's (ChatWidget), used as they are.
const WAIT = 10000;
const KEY = 'sf-chat-ok';
const HOSTS = /^https:\/\/([\w-]+\.)*(tawk\.to|zalo\.me)(\/|$)/;

/** Whether the visitor's cookie choice answers this page's notice and grants the functional group. */
export function agreed(w) {
    try {
        const c = JSON.parse(w.document.querySelector('dialog[data-sf-consent]').getAttribute('data-sf-consent'));
        const name = `${w.location.protocol === 'http:' && !c.s ? 'bs_consent' : '__Host-bs_consent'}=`;
        const kept = w.document.cookie.split(';').map((x) => x.trim()).filter((x) => x.startsWith(name));
        const m = kept.length === 1 && /^v2\.[01]{2}1\.([^;\s]+)$/.exec(kept[0].slice(name.length));
        return !!m && m[1].split('~').includes(`${c.l}:${c.v}`);
    } catch {
        return false;
    }
}

// Tawk.to, through its JavaScript API: its window opens when the script has drawn it, and its own button is
// hidden whenever the window is not open.
function tawk(w, c, { opened, closed, wanted }) {
    let api = null; // made at the first press, so a page left alone carries nothing of theirs
    let drawn = false;
    const show = () => {
        api.showWidget();
        api.maximize();
        opened();
    };
    const wire = () => {
        w.Tawk_LoadStart = new Date();
        api = w.Tawk_API = w.Tawk_API || {};
        api.onLoad = () => {
            drawn = true;
            if (wanted()) show();
            else api.hideWidget();
        };
        api.onChatMaximized = opened;
        api.onChatMinimized = () => {
            api.hideWidget();
            closed();
        };
    };
    return {
        open() {
            if (!api) wire();
            if (drawn) show();
        },
        shut: () => drawn && api.hideWidget(),
    };
}

// Zalo OA: its script turns our box into a frame that opens by itself (data-autopopup) and says nothing
// when the visitor closes it, so the frame's height tells: once tall, then small, is closed.
function zalo(w, c, { opened, closed, loaded }) {
    const d = w.document;
    let box = null;
    let sizes = null;
    const shut = () => {
        sizes?.disconnect();
        box?.remove();
        box = null;
    };
    return {
        shut,
        open() {
            shut();
            box = d.createElement('div');
            box.className = 'zalo-chat-widget';
            for (const [k, v] of [['oaid', c.o], ['welcome-message', ''], ['autopopup', '1'], ['width', ''], ['height', '']]) box.setAttribute(`data-${k}`, v);
            const mine = box;
            let tall = false;
            // a frame's load does not bubble: caught on its way down
            box.addEventListener('load', (e) => {
                const frame = e.target; // kept: an event forgets its target once it is over
                if (frame.tagName !== 'IFRAME' || box !== mine) return;
                opened(frame);
                if (!w.ResizeObserver) return;
                sizes?.disconnect();
                sizes = new w.ResizeObserver(() => {
                    const high = frame.offsetHeight > 200;
                    if (tall && !high) {
                        shut();
                        closed();
                    }
                    tall = high;
                });
                sizes.observe(frame);
            }, true);
            d.body.append(box);
            if (loaded()) w.ZaloSocialSDK?.reload();
        },
    };
}

export function start(w, { wait = WAIT } = {}) {
    const d = w.document;
    const el = d.querySelector('[data-sf-chat]');
    if (!el) return;
    const c = JSON.parse(el.getAttribute('data-sf-chat'));
    const group = el.closest('.sf-fc');
    const button = el.querySelector('.sf-chat__btn');
    const text = button.querySelector('.sf-chat__t');
    const words = [text.textContent, button.getAttribute('aria-label')];
    const ask = d.getElementById('sf-chat-ask');
    const failed = d.getElementById('sf-chat-failed');
    let state = 'idle'; // idle · busy · open
    let script = null;
    let ran = false;
    let said = false; // agreed on this page
    let timer = 0;

    const busy = (on) => {
        text.textContent = on ? button.dataset.busy : words[0];
        button.setAttribute('aria-label', on ? button.dataset.busyAria : words[1]);
        if (on) button.setAttribute('aria-busy', 'true');
        else button.removeAttribute('aria-busy');
    };
    /** Shows one panel (null: none); focus inside a panel that goes returns to the button. */
    const panel = (which) => {
        const inside = [ask, failed].some((p) => p.contains(d.activeElement));
        ask.hidden = which !== ask;
        failed.hidden = which !== failed;
        button.setAttribute('aria-expanded', String(which !== null));
        if (which) button.setAttribute('aria-controls', which.id);
        else button.removeAttribute('aria-controls');
        group.classList.remove('sf-fc--tight');
        group.classList.toggle('sf-fc--tight', which !== null && which.getBoundingClientRect().top < 8);
        if (inside) button.focus({ preventScroll: true });
    };

    const opened = (frame) => {
        if (state === 'open') return;
        w.clearTimeout(timer);
        state = 'open';
        busy(false);
        panel(null); // the provider may open its window by itself, on a new message
        const here = d.activeElement === button;
        button.hidden = true;
        group.setAttribute('data-sf-chat-open', '');
        if (here) frame?.focus?.();
    };
    const closed = () => {
        if (state !== 'open') return;
        state = 'idle';
        group.removeAttribute('data-sf-chat-open');
        button.hidden = false;
        if (d.activeElement === d.body || !d.activeElement) button.focus({ preventScroll: true });
    };
    const fail = () => {
        if (state === 'idle') return;
        w.clearTimeout(timer);
        provider.shut();
        closed();
        state = 'idle';
        busy(false);
        panel(failed);
    };
    const provider = (c.t === 'tawk' ? tawk : zalo)(w, c, { opened, closed, wanted: () => state === 'busy', loaded: () => ran });

    const load = () => {
        if (script) return;
        script = d.createElement('script');
        script.async = true;
        script.src = c.s;
        if (c.t === 'tawk') script.crossOrigin = 'anonymous';
        script.addEventListener('load', () => (ran = true));
        script.addEventListener('error', () => {
            script.remove();
            script = null;
            fail();
        });
        d.head.append(script);
    };
    const open = () => {
        if (state !== 'idle') return;
        state = 'busy';
        panel(null);
        busy(true);
        timer = w.setTimeout(fail, wait);
        provider.open();
        load();
    };

    const kept = () => {
        try {
            return w.sessionStorage.getItem(KEY) === c.t;
        } catch {
            return false;
        }
    };
    button.addEventListener('click', () => {
        if (state !== 'idle') return;
        if (!ask.hidden || !failed.hidden) {
            panel(null);
        } else if (said || kept() || agreed(w)) {
            open();
        } else {
            panel(ask);
            ask.querySelector('button').focus({ preventScroll: true });
        }
    });
    el.addEventListener('click', (e) => {
        const act = e.target.closest('[data-sf-chat-do]')?.getAttribute('data-sf-chat-do');
        if (act === 'agree') {
            said = true;
            try {
                w.sessionStorage.setItem(KEY, c.t);
            } catch {
                // this page remembers it
            }
        }
        if (act) open();
    });
    el.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && !(ask.hidden && failed.hidden)) {
            e.stopPropagation();
            panel(null);
        }
    });
    // the page's policy refused the provider's window: say so now, not after the wait
    d.addEventListener('securitypolicyviolation', (e) => {
        if (e.disposition !== 'report' && e.effectiveDirective === 'frame-src' && HOSTS.test(e.blockedURI)) fail();
    });
    el.hidden = false;
}

if (typeof window !== 'undefined' && window.document) {
    start(window);
}
