// The «Chat» button (theme::partials.chat, board 40-website-khach, part 12), loaded only by a page that
// prints it. Nothing of the provider's is asked for before the visitor presses:
//  - the first press of a visit always shows one sentence (who provides the chat, that it keeps cookies) and
//    the visitor agrees there, whatever they answered the cookie notice, whose words name only counting and
//    ads. That yes is kept for this visit (sessionStorage, or this page alone where the browser keeps
//    nothing), names the provider, ends when the visitor later refuses cookies, and never touches that choice;
//  - while the chat opens the button says so (aria-busy) and another press does nothing. The provider's
//    script is added once: «Thử lại» waits again for one still on its way and adds a new one only after it failed;
//  - open means the provider said that its window is open; a script or a frame that merely loaded (an error
//    page loads too) is not. Not open within WAIT, or refused by the browser (an error, the page's policy): a
//    small panel offers the website's number and «Thử lại»;
//  - open: the window is the provider's own. The button goes and the group moves aside, by the measured left
//    edge of that window (sf-chat.css), until the visitor closes it; the provider's own round button is then
//    put away, ours is back;
//  - a very low screen: the open panel lies across the bottom and the button and the contact buttons are put
//    away (sf-chat.css), so the panel has a «Đóng» button and takes the focus they held.
// The script's address and the account id are the server's (ChatWidget), used as they are.
const WAIT = 10000;
const KEY = 'sf-chat-ok';
const HOSTS = /^https:\/\/([\w-]+\.)*(tawk\.to|zalo\.me)(\/|$)/;
const GAP = 16; // between the group and the provider's window
const ZALO_FRAME = 'https://page.widget.zalo.me';
const LOW = '(max-height: 419.98px)'; // as in sf-chat.css

// Tawk.to, through its JavaScript API: its window opens when the script has drawn it and is open when it says
// so; its own button is hidden whenever the window is not open.
function tawk(w, { opened, closed, wanted }) {
    let api = null; // made at the first press, so a page left alone carries nothing of theirs
    let drawn = false;
    let given = false; // we stopped waiting for it: what comes late opens nothing by itself
    const show = () => {
        api.showWidget();
        api.maximize();
        if (api.isChatMaximized?.()) opened(); // it was open already and says nothing new
    };
    const wire = () => {
        w.Tawk_LoadStart = new Date();
        api = w.Tawk_API = w.Tawk_API || {};
        api.onLoad = () => {
            drawn = true;
            if (wanted()) show();
            else api.hideWidget();
        };
        api.onChatMaximized = () => {
            if (given) return api.hideWidget();
            if (!wanted()) api.showWidget(); // it opened by itself, on a new message
            opened();
        };
        api.onChatMinimized = () => {
            api.hideWidget();
            closed();
        };
    };
    return {
        open() {
            given = false;
            if (!api) wire();
            if (drawn) show();
        },
        up: () => drawn && api.isChatMaximized?.() === true,
        shut() {
            given = true;
            if (drawn) api.hideWidget();
        },
    };
}

// Zalo OA: its script turns our box into a frame, which tells the page by messages when its window opens and
// closes. Only that frame's own window, at Zalo's own address, is listened to. A frame that starts closed is
// asked once to open (data-autopopup already asks it to).
function zalo(w, c, { opened, closed, loaded }) {
    const d = w.document;
    let box = null;
    let up = false;
    let asked = false;
    const shut = () => {
        box?.remove();
        box = null;
    };
    const heard = (e) => {
        const frame = box?.querySelector('iframe');
        if (!frame || e.source !== frame.contentWindow || e.origin !== ZALO_FRAME) return;
        if (e.data?.cmd === 'zchat_widget_open_chat_box') {
            up = true;
            box.style.opacity = box.style.pointerEvents = '';
            opened(frame);
        } else if (e.data?.cmd === 'zchat_widget_close_chat_box') {
            if (up) {
                shut();
                closed();
            } else if (!asked) {
                asked = true;
                w.ZaloSocialSDK?.openChatWidget();
            }
        }
    };
    return {
        shut,
        open() {
            shut();
            up = asked = false;
            w.addEventListener('message', heard); // the same listener is added once
            box = d.createElement('div');
            box.className = 'zalo-chat-widget sf-chat__zalo'; // theirs, and ours for its largest size (sf-chat.css)
            // until its window is open, Zalo's small button neither shows nor lies over the contact group
            box.style.opacity = 0;
            box.style.pointerEvents = 'none';
            // Zalo stands its window 52px from the right and lower edges: a phone is offered one that fits there
            const fit = (most, screen) => Math.min(most, screen - 60);
            for (const [k, v] of [['oaid', c.o], ['welcome-message', ''], ['autopopup', '1'], ['width', fit(350, d.documentElement.clientWidth)], ['height', fit(470, w.innerHeight)]]) box.setAttribute(`data-${k}`, v);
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
    let timer = 0;
    let watch = 0;
    let own = null; // the page's own frames, before the provider's

    const busy = (on) => {
        text.textContent = on ? button.dataset.busy : words[0];
        button.setAttribute('aria-label', on ? button.dataset.busyAria : words[1]);
        if (on) button.setAttribute('aria-busy', 'true');
        else button.removeAttribute('aria-busy');
    };
    const low = w.matchMedia?.(LOW);
    const float = el.parentElement;
    let unfit = null; // ends what an open panel listens to
    /** Closes the open list of contacts: on a phone this button and its panels are hidden while it is open (sf-chat.css). */
    const undial = () => d.getElementById('sf-fc-dial')?.hidePopover?.();

    // What an open panel keeps an eye on: the screen turned, and the phone's contact strip, whose height is
    // measured as sf-consent.js measures it (a page without the cookie notice has nobody else to).
    const fit = () => {
        const strip = group.querySelector('.sf-fc-bar:not(.sf-fc-bar--ghost)');
        const dock = () => {
            const { height, top } = strip.getBoundingClientRect();
            const disc = strip.querySelector('.sf-fc-bar__dot--up')?.getBoundingClientRect();
            if (height > 0) group.style.setProperty('--sf-chat-dock', `${height + (disc?.height > 0 ? Math.max(0, top - disc.top) : 0)}px`);
            else group.style.removeProperty('--sf-chat-dock');
        };
        let observer = null;
        if (strip) {
            dock();
            if (w.ResizeObserver) (observer = new w.ResizeObserver(dock)).observe(strip);
        }
        const turned = () => {
            undial();
            const at = d.activeElement;
            const which = ask.hidden ? failed : ask;
            tight(which);
            if (low.matches && float.contains(at) && !which.contains(at)) which.focus({ preventScroll: true });
            else if (!low.matches && at.matches('.sf-chat__x')) button.focus({ preventScroll: true });
        };
        low?.addEventListener('change', turned);
        unfit = () => {
            observer?.disconnect();
            low?.removeEventListener('change', turned);
            unfit = null;
        };
    };
    /** A panel that would leave the screen takes the room of the round buttons. */
    const tight = (which) => {
        group.classList.remove('sf-chat__group--tight');
        group.classList.toggle('sf-chat__group--tight', which !== null && which.getBoundingClientRect().top < 8);
    };
    /** Shows one panel (null: none); focus inside a panel that goes returns to the button. */
    const panel = (which) => {
        if (which) undial();
        const inside = [ask, failed].some((p) => p.contains(d.activeElement));
        const held = !inside && float.contains(d.activeElement); // on a button a low screen puts away
        ask.hidden = which !== ask;
        failed.hidden = which !== failed;
        button.setAttribute('aria-expanded', String(which !== null));
        if (which) {
            which.scrollTop = 0;
            button.setAttribute('aria-controls', which.id);
        } else button.removeAttribute('aria-controls');
        if (which && !unfit) fit();
        else if (!which) unfit?.();
        tight(which);
        if (inside) button.focus({ preventScroll: true });
        else if (which && held && (low?.matches || (group.classList.contains('sf-chat__group--tight') && !el.contains(d.activeElement)))) which.focus({ preventScroll: true });
    };

    /**
     * Moves the group clear of the provider's window, wherever that window stands and however wide it is: its
     * frames are the large ones that came after the press and stay put on the screen. No room beside it: the
     * group is put away until the window is closed or smaller.
     */
    const aside = () => {
        const fixed = (n) => n !== null && (w.getComputedStyle(n).position === 'fixed' || fixed(n.parentElement));
        const left = Math.min(...[...d.querySelectorAll('iframe')].filter((f) => !own.has(f) && !f.closest('dialog') && fixed(f))
            .map((f) => f.getBoundingClientRect()).filter((r) => r.width >= 200 && r.height >= 200).map((r) => r.left));
        if (state !== 'open' || left === Infinity) return;
        const at = float.getBoundingClientRect();
        const room = float.classList.contains('sf-fc__float--left') ? left - at.right : left - GAP - at.width;
        group.style.setProperty('--sf-chat-clear', `${Math.ceil(d.documentElement.clientWidth - left) + GAP}px`);
        group.toggleAttribute('data-sf-chat-full', room < 8);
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
        // the provider sizes and moves its window by itself, also with the browser's: look again while it is open
        w.requestAnimationFrame(aside);
        watch = w.setInterval(aside, 400);
    };
    const closed = () => {
        if (state !== 'open') return;
        state = 'idle';
        w.clearInterval(watch);
        group.removeAttribute('data-sf-chat-open');
        group.removeAttribute('data-sf-chat-full');
        group.style.removeProperty('--sf-chat-clear');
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
    const provider = c.t === 'tawk' ? tawk(w, { opened, closed, wanted: () => state === 'busy' }) : zalo(w, c, { opened, closed, loaded: () => ran });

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
        own ??= new Set(d.querySelectorAll('iframe'));
        panel(null);
        busy(true);
        timer = w.setTimeout(() => (provider.up?.() ? opened() : fail()), wait); // open, and never said so: asked once more
        provider.open();
        load();
    };

    // The yes: the provider's name and the cookie choice it was given beside ('' = none yet).
    let yes = null;
    const recall = () => {
        try {
            yes = w.sessionStorage.getItem(KEY);
        } catch {
            // this page remembers it
        }
    };
    recall();
    // a page the browser kept whole and shows again: another page may have ended the yes meanwhile
    w.addEventListener('pageshow', (e) => e.persisted && recall());
    const choice = () => (d.cookie.match(/(^|; )(__Host-)?bs_consent=[^;]*/g) ?? []).join('').replace(/; /g, '');
    const say = () => {
        yes = `${c.t} ${choice()}`;
        try {
            w.sessionStorage.setItem(KEY, yes);
        } catch {
            // this page remembers it
        }
    };
    /** Whether the yes still holds: for this provider, and no refusal of cookies chosen since. */
    const kept = () => {
        const now = `${c.t} ${choice()}`;
        if (yes === now) return true;
        if (yes?.startsWith(`${c.t} `) && !/=v\d\.00/.test(now)) {
            say(); // another choice than a refusal: a refusal after this one counts again
            return true;
        }
        yes = null; // ended for good: no later choice brings it back
        try {
            w.sessionStorage.removeItem(KEY);
        } catch {
            // nothing was kept
        }
        return false;
    };
    /** Opens the chat for a visitor whose yes holds; anybody else reads the sentence first. */
    const go = () => {
        if (kept()) return open();
        panel(ask);
        // on a short screen the panel scrolls: the visitor starts at the sentence, not below it
        (ask.scrollHeight > ask.clientHeight ? ask : ask.querySelector('button')).focus({ preventScroll: true });
    };
    kept();
    d.addEventListener('click', kept, true); // before the press that may change the cookie choice

    button.addEventListener('click', () => {
        if (state !== 'idle') return;
        if (!ask.hidden || !failed.hidden) {
            panel(null);
        } else go();
    });
    el.addEventListener('click', (e) => {
        const act = e.target.closest('[data-sf-chat-do]')?.getAttribute('data-sf-chat-do');
        if (act === 'close') {
            panel(null);
            button.focus({ preventScroll: true }); // some browsers give a pressed button no focus
            return;
        }
        if (act === 'agree') say();
        if (act) go();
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
