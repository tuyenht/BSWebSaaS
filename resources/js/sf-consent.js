// The consent banner (theme::partials.consent, board c-dong-y-cookie), loaded after the content only by a
// page that prints it. The edge keeps one copy of the page for every visitor, so everything about this
// visitor is decided here:
//  - a visitor without a choice for this notice sees the bar (moved right after the skip link, so it is the
//    next stop for Tab); a choice made on a page of the same language under another notice version is
//    dropped (cookie removed) and asked again; the cookie lives 12 months, then the visitor is asked again;
//  - «Từ chối», «Đồng ý tất cả», or «Tùy chọn» → the «Cài đặt cookie» dialog (modal, focus kept inside,
//    Esc or × closes it and changes nothing); the footer's «Cài đặt cookie» opens it with the saved choice;
//  - a choice is written into the `bs_consent` cookie (`v1.<analytics><ads><functional>`, the contract
//    ConsentCookie reads), sent to the website (POST /_consent, a text/plain JSON body, no cookie sent) and
//    passed to the Google tag as a Consent Mode v2 update of all four signals, so a granted Google Ads
//    starts at once, with no reload;
//  - a browser that asks not to be tracked (GPC / Do Not Track) gets the Advertising switch locked off and
//    a line saying why; only groups the page names can be granted;
//  - after a refusal the page says so for 4 seconds (role=status).
// The visitor's random key and the notice they answered stay in localStorage; without it, each choice
// gets a new key and an earlier choice is kept as it is.
const COOKIE = 'bs_consent';
const STORE = 'bs_consent';
const MAX_AGE = 31536000;
const GROUPS = ['analytics', 'ads', 'functional'];
const KEY = /^[A-Za-z0-9_-]{22,64}$/;

export function start(w) {
    const d = w.document;
    const bar = d.querySelector('[data-sf-consent]');
    const dialog = d.getElementById('sf-cookie-dlg');
    let cfg;
    try {
        cfg = JSON.parse(bar.getAttribute('data-sf-consent'));
    } catch {
        return;
    }
    if (!dialog || !Array.isArray(cfg.g)) {
        return;
    }
    const root = d.documentElement;
    const room = d.querySelector('.sf-cookie-room');
    const toast = d.querySelector('.sf-cookie-toast__box');
    const gpcNote = dialog.querySelector('[data-sf-consent-gpc]');
    const switches = [...dialog.querySelectorAll('[data-sf-consent-group]')];
    const nav = w.navigator;
    let opener = null;
    let timer = 0;
    let watch = null;

    const gpc = () => nav.globalPrivacyControl === true || nav.doNotTrack === '1' || w.doNotTrack === '1';
    const stored = () => {
        const m = /(?:^|;\s*)bs_consent=v1\.([01])([01])([01])(?:;|$)/.exec(d.cookie);
        return m ? { analytics: m[1] === '1', ads: m[2] === '1', functional: m[3] === '1' } : null;
    };
    const memo = () => {
        try {
            return JSON.parse(w.localStorage.getItem(STORE)) || {};
        } catch {
            return {};
        }
    };
    const remember = (value) => {
        try {
            w.localStorage.setItem(STORE, JSON.stringify(value));
        } catch {
            // no storage: the next choice gets a new key
        }
    };
    const write = (value, age) => {
        d.cookie = `${COOKIE}=${value}; Max-Age=${age}; Path=/; SameSite=Lax${w.location.protocol === 'https:' ? '; Secure' : ''}`;
    };
    // The saved choice, unless it answered an older notice of this page's language (then it is dropped).
    const current = () => {
        const choice = stored();
        const last = memo();
        if (choice && last.l === cfg.l && last.v !== cfg.v) {
            write('', 0);
            return null;
        }
        return choice;
    };
    const newKey = () => {
        const bytes = new Uint8Array(18);
        w.crypto.getRandomValues(bytes);
        return w.btoa(String.fromCharCode(...bytes)).replace(/\+/g, '-').replace(/\//g, '_');
    };
    const signal = (choice) => {
        if (typeof w.gtag === 'function') {
            const ads = choice.ads ? 'granted' : 'denied';
            w.gtag('consent', 'update', { ad_storage: ads, ad_user_data: ads, ad_personalization: ads, analytics_storage: choice.analytics ? 'granted' : 'denied' });
        }
    };

    const measure = () => root.style.setProperty('--sf-consent-h', `${bar.offsetHeight}px`);
    const showBar = () => {
        const skip = d.querySelector('.sf-skip');
        if (skip) {
            skip.after(bar);
        } else {
            d.body.prepend(bar);
        }
        bar.hidden = false;
        if (room) {
            room.hidden = false;
        }
        measure();
        if (typeof w.ResizeObserver === 'function') {
            watch = new w.ResizeObserver(measure);
            watch.observe(bar);
        } else {
            w.addEventListener('resize', measure);
        }
    };
    const hideBar = () => {
        bar.hidden = true;
        if (room) {
            room.hidden = true;
        }
        root.style.removeProperty('--sf-consent-h');
        watch?.disconnect();
        w.removeEventListener('resize', measure);
    };

    const choose = (picked) => {
        const from = bar.hidden ? 'settings' : 'banner';
        const before = stored();
        const choice = {};
        for (const group of GROUPS) {
            choice[group] = picked[group] === true && cfg.g.includes(group) && !(group === 'ads' && gpc());
        }
        const none = !GROUPS.some((group) => choice[group]);
        const last = memo();
        const visitor = typeof last.k === 'string' && KEY.test(last.k) ? last.k : newKey();
        remember({ k: visitor, l: cfg.l, v: cfg.v });
        write(`v1.${GROUPS.map((group) => (choice[group] ? '1' : '0')).join('')}`, MAX_AGE);
        const source = none && before && GROUPS.some((group) => before[group]) ? 'withdraw' : from;
        if (typeof w.fetch === 'function') {
            w.fetch(cfg.p, {
                method: 'POST',
                headers: { 'Content-Type': 'text/plain' },
                body: JSON.stringify({ visitor_key: visitor, locale: cfg.l, version: cfg.v, source, gpc: gpc(), choices: choice }),
                keepalive: true,
                credentials: 'omit',
            }).catch(() => {});
        }
        signal(choice);
        hideBar();
        shut();
        if (none && toast) {
            toast.hidden = false;
            w.clearTimeout(timer);
            timer = w.setTimeout(() => {
                toast.hidden = true;
            }, 4000);
        }
    };

    const shut = () => {
        if (typeof dialog.close === 'function') {
            dialog.close();
        } else if (dialog.hasAttribute('open')) {
            dialog.removeAttribute('open');
            dialog.dispatchEvent(new w.Event('close'));
        }
    };
    const setSwitch = (sw, on, locked) => {
        sw.setAttribute('aria-checked', on ? 'true' : 'false');
        sw.disabled = locked;
        sw.firstElementChild.textContent = on ? sw.dataset.on : sw.dataset.off;
    };
    const open = (from) => {
        opener = from;
        const choice = current() || {};
        const locked = gpc();
        for (const sw of switches) {
            const lock = locked && sw.dataset.sfConsentGroup === 'ads';
            setSwitch(sw, !lock && choice[sw.dataset.sfConsentGroup] === true, lock);
        }
        if (gpcNote) {
            gpcNote.hidden = !locked;
        }
        if (typeof dialog.showModal === 'function') {
            dialog.showModal();
        } else {
            dialog.setAttribute('open', '');
        }
    };

    const act = (event) => {
        const button = event.target.closest('[data-sf-consent-do]');
        if (!button) {
            return;
        }
        const what = button.dataset.sfConsentDo;
        if (what === 'reject') {
            choose({});
        } else if (what === 'accept') {
            choose({ analytics: true, ads: true, functional: true });
        } else if (what === 'save') {
            choose(Object.fromEntries(switches.map((sw) => [sw.dataset.sfConsentGroup, sw.getAttribute('aria-checked') === 'true'])));
        } else if (what === 'options') {
            open(button);
        } else if (what === 'close') {
            shut();
        }
    };
    bar.addEventListener('click', act);
    dialog.addEventListener('click', act);
    for (const sw of switches) {
        sw.addEventListener('click', () => {
            if (!sw.disabled) {
                setSwitch(sw, sw.getAttribute('aria-checked') !== 'true', false);
            }
        });
    }
    for (const link of d.querySelectorAll('[data-sf-consent-open]')) {
        link.addEventListener('click', () => open(link));
    }
    // Tab and Shift+Tab go round the dialog's own controls.
    dialog.addEventListener('keydown', (event) => {
        if (event.key !== 'Tab') {
            return;
        }
        const items = [...dialog.querySelectorAll('button, a[href]')].filter((el) => !el.disabled && !el.closest('[hidden]'));
        const first = items[0];
        const last = items[items.length - 1];
        if (event.shiftKey && d.activeElement === first) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && d.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    });
    dialog.addEventListener('close', () => {
        if (opener && opener.isConnected && !opener.closest('[hidden]')) {
            opener.focus();
        }
        opener = null;
    });

    const choice = current();
    if (choice) {
        signal(choice);
    } else {
        showBar();
    }
}

if (typeof window !== 'undefined' && window.document) {
    start(window);
}
