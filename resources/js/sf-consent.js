// The consent banner (theme::partials.consent, board c-dong-y-cookie), loaded after the content only by a
// page that prints it. The edge keeps one copy of the page for every visitor, so everything about this
// visitor is decided here:
//  - a visitor without a choice for this page's notice sees the bar (moved right after the skip link, so it
//    is the next stop for Tab). A choice counts only for the notice it answered, per language: the version
//    each language's notice had is kept beside the visitor's key, and a choice with no version for this
//    page's language, or another one, is no choice (the bar asks again; an answer to an older notice of
//    this language is dropped). The cookie lives 12 months, then the visitor is asked again;
//  - «Từ chối», «Đồng ý tất cả», or «Tùy chọn» → the «Cài đặt cookie» dialog (modal, focus kept inside,
//    Esc or × closes it and changes nothing); the footer's «Cài đặt cookie» opens it with the saved choice.
//    A page for a visitor with a session has no bar, only the dialog;
//  - a choice is sent to the website (POST /_consent, a text/plain JSON body, no cookie sent). One that
//    grants anything counts only once the website has recorded it (2xx): then it is written into the
//    `bs_consent` cookie (`v1.<analytics><ads><functional>`, the contract ConsentCookie reads), passed to
//    the Google tag as a Consent Mode v2 update of all four signals (a granted Google Ads starts at once)
//    and the bar goes. A notice the website no longer shows (422) reloads the page once, to ask with the
//    current one; any other answer (429, 403, no network) changes nothing and the bar stays. A refusal
//    is written at once;
//  - a choice that leaves off a group granted before (or whose Google cookies are still here) deletes that
//    group's Google cookies (_ga, _ga_*, _gid; _gcl_*) on this host and each parent domain, and reloads the
//    page, so the loaded Google tag is gone;
//  - a browser that asks not to be tracked (GPC / Do Not Track) gets the Advertising switch locked off and
//    a line saying why; only groups the page names can be granted;
//  - after a refusal the page says so for 4 seconds (role=status), after the reload when there is one.
// Without localStorage no choice can be matched to its notice, so the bar asks on every page.
const COOKIE = 'bs_consent';
const STORE = 'bs_consent';
const MAX_AGE = 31536000;
const GROUPS = ['analytics', 'ads', 'functional'];
const KEY = /^[A-Za-z0-9_-]{22,64}$/;
const GOOGLE = { analytics: /^(?:_ga|_ga_.+|_gid)$/, ads: /^_gcl_.+$/ };
const SAID = 'bs_consent_said';
const RELOADED = 'bs_consent_reloaded';

export function start(w, { reload = () => w.location.reload() } = {}) {
    const d = w.document;
    const dialog = d.querySelector('dialog[data-sf-consent]');
    if (!dialog) {
        return;
    }
    let cfg;
    try {
        cfg = JSON.parse(dialog.getAttribute('data-sf-consent'));
    } catch {
        return;
    }
    if (!Array.isArray(cfg.g)) {
        return;
    }
    const bar = d.querySelector('[data-sf-consent-bar]');
    const root = d.documentElement;
    const room = d.querySelector('.sf-cookie-room');
    const toast = d.querySelector('.sf-cookie-toast__box');
    const gpcNote = dialog.querySelector('[data-sf-consent-gpc]');
    const switches = [...dialog.querySelectorAll('[data-sf-consent-group]')];
    const nav = w.navigator;
    let opener = null;
    let timer = 0;
    let watch = null;
    let busy = false;

    const gpc = () => nav.globalPrivacyControl === true || nav.doNotTrack === '1' || w.doNotTrack === '1';
    const stored = () => {
        const m = /(?:^|;\s*)bs_consent=v1\.([01])([01])([01])(?:;|$)/.exec(d.cookie);
        return m ? { analytics: m[1] === '1', ads: m[2] === '1', functional: m[3] === '1' } : null;
    };
    const memo = () => {
        try {
            const value = JSON.parse(w.localStorage.getItem(STORE));
            return value && typeof value === 'object' ? value : {};
        } catch {
            return {};
        }
    };
    const answered = (last) => (last.n && typeof last.n === 'object' ? last.n : {});
    const remember = (value) => {
        try {
            w.localStorage.setItem(STORE, JSON.stringify(value));
        } catch {
            // no storage: the next choice gets a new key, and no page can match it to its notice
        }
    };
    // sessionStorage, quietly: put() a value, peek() at it, take() it away
    const tab = (run) => {
        try {
            return run(w.sessionStorage);
        } catch {
            return null;
        }
    };
    const put = (name, value) => tab((s) => s.setItem(name, value));
    const peek = (name) => tab((s) => s.getItem(name));
    const take = (name) => tab((s) => {
        const value = s.getItem(name);
        s.removeItem(name);
        return value;
    });
    const write = (value, age) => {
        d.cookie = `${COOKIE}=${value}; Max-Age=${age}; Path=/; SameSite=Lax${w.location.protocol === 'https:' ? '; Secure' : ''}`;
    };
    // The saved choice, when it answered the notice this page shows; null otherwise (one that answered an
    // older notice of this page's language is dropped).
    const current = () => {
        const choice = stored();
        if (!choice) {
            return null;
        }
        const seen = answered(memo())[cfg.l];
        if (seen === cfg.v) {
            return choice;
        }
        if (typeof seen === 'string') {
            write('', 0);
        }
        return null;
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
    const names = () => d.cookie.split(';').map((pair) => pair.split('=')[0].trim()).filter(Boolean);
    const kept = (group) => names().some((name) => GOOGLE[group]?.test(name) === true);
    // Google's first-party cookies of $groups, on this host and each parent domain (the Google tag writes
    // them on the highest one it may).
    const forget = (groups) => {
        const labels = w.location.hostname.split('.');
        const domains = [''];
        for (let i = 0; i <= labels.length - 2; i++) {
            domains.push(`; Domain=${labels.slice(i).join('.')}`);
        }
        for (const name of names()) {
            if (groups.some((group) => GOOGLE[group]?.test(name) === true)) {
                for (const domain of domains) {
                    d.cookie = `${name}=; Max-Age=0; Path=/${domain}`;
                }
            }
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
        if (!bar) {
            return;
        }
        bar.hidden = true;
        if (room) {
            room.hidden = true;
        }
        root.style.removeProperty('--sf-consent-h');
        watch?.disconnect();
        w.removeEventListener('resize', measure);
    };
    const say = () => {
        if (toast) {
            toast.hidden = false;
            w.clearTimeout(timer);
            timer = w.setTimeout(() => {
                toast.hidden = true;
            }, 4000);
        }
    };

    const choose = async (picked) => {
        if (busy) {
            return;
        }
        const from = bar && !bar.hidden ? 'banner' : 'settings';
        const before = stored();
        const choice = {};
        for (const group of GROUPS) {
            choice[group] = picked[group] === true && cfg.g.includes(group) && !(group === 'ads' && gpc());
        }
        const grants = GROUPS.some((group) => choice[group]);
        // the groups now off that were granted before, or whose Google cookies are still here (from a
        // grant under an older notice)
        const dropped = GROUPS.filter((group) => !choice[group] && (before?.[group] || kept(group)));
        const last = memo();
        const visitor = typeof last.k === 'string' && KEY.test(last.k) ? last.k : newKey();
        const source = !grants && before && GROUPS.some((group) => before[group]) ? 'withdraw' : from;
        const send = () =>
            typeof w.fetch === 'function'
                ? w.fetch(cfg.p, {
                      method: 'POST',
                      headers: { 'Content-Type': 'text/plain' },
                      body: JSON.stringify({ visitor_key: visitor, locale: cfg.l, version: cfg.v, source, gpc: gpc(), choices: choice }),
                      keepalive: true,
                      credentials: 'omit',
                  })
                : Promise.reject(new Error('no fetch'));
        // what the visitor chose, kept for this page's notice
        const keep = () => {
            remember({ k: visitor, n: { ...answered(last), [cfg.l]: cfg.v } });
            write(`v1.${GROUPS.map((group) => (choice[group] ? '1' : '0')).join('')}`, MAX_AGE);
            signal(choice);
            hideBar();
            shut();
            if (dropped.length > 0) {
                forget(dropped);
            }
        };
        const unload = () => dropped.length > 0 && typeof w.gtag === 'function';

        if (!grants) {
            // a refusal needs no proof to take effect
            send().catch(() => {});
            keep();
            if (unload()) {
                put(SAID, '1');
                reload();
            } else {
                say();
            }
            return;
        }

        busy = true;
        let status = 0;
        try {
            status = (await send()).status;
        } catch {
            status = 0;
        } finally {
            busy = false;
        }
        if (status >= 200 && status < 300) {
            keep();
            if (unload()) {
                reload();
            }
        } else if (status === 422 && peek(RELOADED) !== cfg.v) {
            // the website shows another notice now: ask again with it (once per notice, should a kept copy
            // of the page still carry this one)
            put(RELOADED, cfg.v);
            reload();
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
    bar?.addEventListener('click', act);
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
    } else if (bar) {
        showBar();
    }
    if (take(SAID) === '1') {
        say();
    }
}

if (typeof window !== 'undefined' && window.document) {
    start(window);
}
