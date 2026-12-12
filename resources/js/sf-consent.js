// The consent banner (theme::partials.consent, board c-dong-y-cookie), loaded after the content only by a
// page that prints it. The edge keeps one copy of the page for every visitor, so everything about this
// visitor is decided here:
//  - a visitor without a choice for this page's notice sees the bar (moved right after the skip link, so it
//    is the next stop for Tab). A choice counts only for the notice it answered, per language: the version
//    each language's notice had is kept beside the visitor's key, and a choice with no version for this
//    page's language, or another one, is no choice: the bar asks again, and the `bs_consent` cookie is
//    deleted on load, so the website never reads a choice made for other words (or with no storage at
//    all). The cookie lives 12 months, then the visitor is asked again;
//  - «Từ chối», «Đồng ý tất cả», or «Tùy chọn» → the «Cài đặt cookie» dialog (modal, focus kept inside,
//    Esc or × closes it and changes nothing); the footer's «Cài đặt cookie» opens it with the saved choice.
//    A page for a visitor with a session has no bar, only the dialog;
//  - a choice is sent to the website (POST /_consent, a text/plain JSON body, no cookie sent) and written
//    into the `bs_consent` cookie (`v1.<analytics><ads><functional>`, the contract ConsentCookie reads),
//    passed to the Google tag as a Consent Mode v2 update of all four signals (a granted Google Ads starts
//    at once), and the bar goes. Withdrawing is never harder than granting:
//     - a choice that grants nothing new (a refusal, or fewer groups than were granted) takes effect at
//       once, whatever the website answers;
//     - one that adds a group counts only once the website has recorded it (2xx, within WAIT); the groups
//       it turns off are turned off at once all the same. A notice the website no longer shows (422)
//       reloads the page once, to ask with the current one; any other answer (429, 403, 5xx, no network,
//       no answer in time) grants nothing and the bar (or the dialog) stays;
//     - the newest click decides: one made while a grant waits stops that grant (its request is aborted
//       and a late answer to it is ignored);
//  - a choice that leaves off a group granted before, or whose Google cookies are on this host, deletes
//    that group's Google cookies (_ga, _ga_*, _gid, _gat*; _gcl_*, _gac_*) on this host, where the Google
//    tag writes them (GoogleTag::INIT's cookie_domain), and reloads the page, so the loaded Google tag is
//    gone. Cookies of a parent domain belong to the other websites under it and stay;
//  - a browser that asks not to be tracked (GPC / Do Not Track) gets the Advertising switch locked off and
//    a line saying why; only groups the page names can be granted;
//  - after a refusal the page says so for 4 seconds (role=status), after the reload when there is one.
// Without localStorage no choice can be matched to its notice, so the bar asks on every page.
const COOKIE = 'bs_consent';
const STORE = 'bs_consent';
const MAX_AGE = 31536000;
const GROUPS = ['analytics', 'ads', 'functional'];
const KEY = /^[A-Za-z0-9_-]{22,64}$/;
const GOOGLE = { analytics: /^(?:_ga|_ga_.+|_gid|_gat.*)$/, ads: /^(?:_gcl_.+|_gac_.+)$/ };
// how long a grant waits for the website to record it, in ms
const WAIT = 10000;
const SAID = 'bs_consent_said';
const RELOADED = 'bs_consent_reloaded';

export function start(w, { reload = () => w.location.reload(), wait = WAIT } = {}) {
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
    // each choice's number: only the newest one's answer counts
    let seq = 0;
    // the grant waiting for the website's answer: {key: its cookie digits, stop()}
    let pending = null;
    // whether this page runs a Google tag for a group the visitor has since turned off (gone on a reload)
    let stale = false;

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
    // The saved choice, when it answered the notice this page shows; null otherwise.
    const valid = () => (answered(memo())[cfg.l] === cfg.v ? stored() : null);
    // The same, deleting a cookie that answers no notice of this page.
    const current = () => {
        const choice = valid();
        if (!choice && stored()) {
            write('', 0);
        }
        return choice;
    };
    const digits = (choice) => GROUPS.map((group) => (choice[group] ? '1' : '0')).join('');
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
    // The names of the cookies of $groups this page can read (one per cookie: a name on this host and on
    // a parent domain counts twice).
    const google = (groups) =>
        d.cookie
            .split(';')
            .map((pair) => pair.split('=')[0].trim())
            .filter((name) => groups.some((group) => GOOGLE[group]?.test(name) === true));
    // Deletes Google's cookies of $groups on this host, where the Google tag writes them; true when one
    // went. A parent domain's cookie is another website's: left alone, and not counted.
    const forget = (groups) => {
        const had = google(groups);
        for (const name of new Set(had)) {
            for (const domain of ['', `; Domain=${w.location.hostname}`]) {
                d.cookie = `${name}=; Max-Age=0; Path=/${domain}`;
            }
        }
        return google(groups).length < had.length;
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
        const choice = {};
        for (const group of GROUPS) {
            choice[group] = picked[group] === true && cfg.g.includes(group) && !(group === 'ads' && gpc());
        }
        const key = digits(choice);
        // what this page's notice holds as granted: a choice within it needs no proof
        const granted = valid() || {};
        const adds = GROUPS.some((group) => choice[group] && granted[group] !== true);
        if (adds && pending?.key === key) {
            // the same grant is already on its way
            return;
        }
        const mine = ++seq;
        pending?.stop();
        pending = null;

        const from = bar && !bar.hidden ? 'banner' : 'settings';
        const before = stored();
        const grants = key !== '000';
        const off = GROUPS.filter((group) => !choice[group]);
        const last = memo();
        const visitor = typeof last.k === 'string' && KEY.test(last.k) ? last.k : newKey();
        const source = !grants && before && GROUPS.some((group) => before[group]) ? 'withdraw' : from;
        const send = (abort) =>
            typeof w.fetch === 'function'
                ? w.fetch(cfg.p, {
                      method: 'POST',
                      headers: { 'Content-Type': 'text/plain' },
                      body: JSON.stringify({ visitor_key: visitor, locale: cfg.l, version: cfg.v, source, gpc: gpc(), choices: choice }),
                      keepalive: true,
                      credentials: 'omit',
                      signal: abort,
                  })
                : Promise.reject(new Error('no fetch'));
        // the groups now off: the Google tag is told $value, and their cookies go
        const withdraw = (value) => {
            signal(value);
            const gone = forget(off);
            stale = stale || ((gone || off.some((group) => before?.[group])) && typeof w.gtag === 'function');
        };
        // the whole choice, kept for this page's notice
        const keep = () => {
            remember({ k: visitor, n: { ...answered(last), [cfg.l]: cfg.v } });
            write(`v1.${key}`, MAX_AGE);
            withdraw(choice);
            hideBar();
            shut();
        };

        if (!adds) {
            // nothing new granted: no proof needed to take effect
            send().catch(() => {});
            keep();
            if (stale) {
                if (!grants) {
                    put(SAID, '1');
                }
                reload();
            } else if (!grants) {
                say();
            }
            return;
        }

        // a group turned off goes now, while the new one waits for the website
        if (off.some((group) => granted[group] === true || google([group]).length > 0)) {
            const kept = Object.fromEntries(GROUPS.map((group) => [group, choice[group] && granted[group] === true]));
            if (off.some((group) => granted[group] === true)) {
                write(`v1.${digits(kept)}`, MAX_AGE);
            }
            withdraw(kept);
        }

        const status = await new Promise((resolve) => {
            const ctl = typeof w.AbortController === 'function' ? new w.AbortController() : null;
            // no answer in time, or a later click: the request is aborted and nothing is granted
            const end = () => {
                w.clearTimeout(timer);
                ctl?.abort();
                resolve(0);
            };
            const timer = w.setTimeout(end, wait);
            pending = { key, stop: end };
            send(ctl?.signal).then(
                (answer) => {
                    w.clearTimeout(timer);
                    resolve(answer.status);
                },
                () => {
                    w.clearTimeout(timer);
                    resolve(0);
                },
            );
        });
        if (mine !== seq) {
            // a later click decided
            return;
        }
        pending = null;
        if (status >= 200 && status < 300) {
            keep();
            if (stale) {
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
