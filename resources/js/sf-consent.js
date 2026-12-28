// The consent banner (theme::partials.consent, board c-dong-y-cookie), loaded after the content only by a
// page that prints it. The edge keeps one copy of the page for every visitor, so everything about this
// visitor is decided here:
//  - a visitor without a choice for this page's notice sees the bar (printed hidden right after the skip
//    link, so it is the next stop for Tab: theme::partials.consent-bar). A fixed script right after it
//    (StorefrontChrome::CONSENT_BAR_BOOT) already shows it before the first paint by the same cookie
//    rules; this module is still the judge: it shows the bar when it finds no choice and hides it when it
//    finds one, whatever that script did (a script blocked or out of step costs a misplaced bar, never a
//    choice the visitor did not make). A tap on one of the bar's buttons before this module attached,
//    which that script kept (data-sf-consent-wait), is carried out once the bar stays: it is not lost
//    (a «Từ chối» even when the bar goes, as it grants nothing). This module marks the page
//    (data-sf-consent-ready on <html>) when it takes the bar over; one that never ran (blocked, no
//    network, an old browser) leaves no mark, and that script hides its bar again once the page loaded.
//    A choice counts only for the notice it answered, per language: the
//    `__Host-bs_consent` cookie names, beside the choice, the version of each language's notice it answers
//    (`v2.<analytics><ads><functional>.<locale>:<version>[~<locale>:<version>…]`, the contract
//    ConsentCookie reads; the website trusts it only for the notice it shows now). On a page whose
//    language has no entry, or another version, there is no choice: the bar asks, and the cookie is left
//    as it is, so a choice made in one language survives a visit to another. The cookie lives 12 months,
//    then the visitor is asked again. Over HTTPS its `__Host-` prefix keeps it to this host (Secure,
//    Path=/, no Domain), so another website under a shared parent domain (a platform's, always HTTPS)
//    can neither plant nor shadow it, and a plain `bs_consent` is never read and is deleted on this
//    host. A page over plain HTTP (a customer's own domain before its HTTPS is on, where the browser
//    drops a `__Host-` cookie) keeps the choice in a plain `bs_consent` for this host alone (no Domain,
//    no Secure) instead; never on a platform subdomain (`s` in the page's config), which keeps to the
//    `__Host-` name even over HTTP. Two of the name read (only a planted one can be the second) count as
//    no choice;
//  - «Từ chối», «Đồng ý», or «Tùy chọn» → the «Cài đặt cookie» dialog (modal, focus kept inside, Esc or ×
//    closes it and changes nothing; a switch turned there counts only once one of its buttons is
//    pressed); the footer's «Cài đặt cookie» opens it with the saved choice.
//    A page for a visitor with a session has no bar, only the dialog;
//  - a choice is sent to the website (POST /_consent, a text/plain JSON body, no cookie sent) and written
//    into the cookie for this page's notice, passed to the Google tag as a Consent Mode v2 update of all
//    four signals (a granted Google Ads starts at once), and the bar goes. The other languages' entries
//    stay when the choice grants nothing the cookie did not (they answered at least as much); a choice
//    that grants more answers this notice alone. Withdrawing is never harder than granting:
//     - a choice that grants nothing new (a refusal, or fewer groups than were granted) takes effect at
//       once, whatever the website answers;
//     - one that adds a group counts only once the website has recorded it (2xx, within WAIT); the groups
//       it turns off are turned off at once all the same, in every language's answer the cookie holds. A
//       notice the website no longer shows (422) reloads the page once, to ask with the current one; any
//       other answer (429, 403, 5xx, no network, no answer in time) grants nothing and the bar (or the
//       dialog) stays;
//     - while it waits, the pressed button says so (aria-busy; the same grant pressed from the other place moves
//       the words there, and is not sent twice unless a newer press was made elsewhere) and every button still
//       answers a press; a grant that was not recorded puts a line in the bar and the dialog (role=alert) until the
//       next press. «Nothing has changed» is said only when that press turned off no group the visitor has a switch
//       for here; else the line says the one is off and the other is not. With neither the bar nor the dialog on
//       screen by then, a notice says it until dismissed or the next choice;
//     - every press marks itself with a fresh value in a cookie of its own (MARK), so the newest one counts in
//       whichever tab it was made: a grant is written only while its own mark is still the newest one, and what it
//       wrote is taken back when a newer press fell in between. The page then follows the cookie and says what is
//       saved, or, when nothing saved answers this notice, that this choice was not;
//     - the newest click decides: one made while a grant waits stops that grant (its request is aborted
//       and a late answer to it is ignored);
//     - a grant recorded on this page counts on it even when the browser keeps neither the cookie nor
//       storage, so turning it off later is at once too;
//  - a choice that leaves off a group granted before, or whose Google cookies are on this host, deletes
//    that group's Google cookies (_ga, _ga_*, _gid, _gat*; _gcl_*, _gac_*) on this host, where the Google
//    tag writes them (GoogleTag::INIT's cookie_domain), and on the website's own parent domain the page
//    names (`c`: where the tag wrote them before it kept to the host; never a platform's shared domain),
//    and reloads the page, so the loaded Google tag is gone. Any other parent domain's cookies belong to
//    other websites and stay;
//  - the website's Meta Pixel and TikTok Pixel (`x` in the page's config: their ids, only where they may
//    run) load only while the visitor allows ads and the browser does not ask not to be tracked, each once
//    per page: at once when ads are granted here; for a choice saved before, with the page or once it has
//    loaded and is idle, as the website set each. Their code is a file of its own (sf-ad-pixels.js, at
//    the address `u` the page gives, so this file carries no loader), fetched only then; blocked or
//    offline, the page and the choice go on without it. Right before one runs the saved choice is read
//    again: ads may have been turned off on another page or in another tab while it waited. When ads go off
//    after being on, a pixel this page runs is told so, their cookies (PIXELS) are deleted on this host and
//    on every parent domain the browser lets it write to, as both platforms write on the highest one, with
//    what they keep in this host's storage (PIXEL_STORE), and the page is reloaded when it runs one. That
//    clean-up is every page's with `t` in its config (the website, on its own domain, has a pixel switched
//    on), also one that may not run them: a visitor with a session, a page that does not exist, a search.
//    Cookies alone never reload a page: another website's under the same parent may come back at any time.
//    The next page in that tab deletes them once more, for what a pixel wrote on its way out, and so does
//    any page of a browser that has begun to ask not to be tracked, where the saved choice still allows ads.
//    Without that request, a clean-up no click asked for leaves the cookies alone while the newest choice,
//    whatever notice it answers, allows ads. A page
//    brought back by the browser's Back with its pixels still in it, after ads were turned off on another
//    page or the browser began to ask not to be tracked, stops them and reloads too. A tab or window the visitor
//    comes back to stops them as well, without a reload: a form half filled in there keeps what was typed;
//  - a tap on a floating contact button (`bs:contact-click`, storefront.js; sent only where the website
//    sends taps to its tools) is passed on to the tools this page runs itself, each only while the newest
//    choice allows its group at that moment and the browser does not ask not to be tracked: `contact_click`
//    to the website's Analytics id alone (statistics), `Contact` to the pixels running here (ads). The tap
//    never waits for it, and a platform's code that fails changes nothing;
//  - a browser that asks not to be tracked (GPC / Do Not Track) gets the Advertising switch locked off and
//    a line saying why; only groups the page names can be granted;
//  - after a choice took effect the page says what was saved for 4 seconds (role=status, never the
//    focus), after the reload when there is one: nothing beyond the essential, everything, or the groups
//    now on by name. «Đồng ý» says everything only when every group the page offers was granted (not when
//    GPC held Advertising back). A grant the website did not record says nothing. A browser that kept no
//    cookie at all is told so instead: the choice holds for this page alone and will be asked again;
//  - the focus never falls out of the page with the bar: a choice made with the focus in the bar, or in the
//    dialog the bar opened, moves it to the page's content (where the skip link leads), scrolling nothing;
//  - on a phone the height the bar needs for its title, two lines and its buttons goes into --sf-cookie-min
//    (sf-consent.css lifts the bar's 60% cap to it);
//  - where the page has the phone's bottom contact strip, the bar and that line stand on it: its height goes
//    into --sf-dock-h, with what a raised call button stands above it (sf-consent.css has a first guess
//    until then);
//  - on the cookie notice's preview in the admin (`i` in the page's config) the bar is inert: it always
//    shows, reads no saved choice, and its buttons only close it and say what a visitor would read, with
//    nothing sent, no cookie or storage written or deleted, and nothing told to a Google tag.
// Storage keeps only the visitor's key (`k`, sent with each choice).
const COOKIE = '__Host-bs_consent';
// the name on a page over plain HTTP, where the browser drops a `__Host-` cookie
const PLAIN = 'bs_consent';
const STORE = 'bs_consent';
const MAX_AGE = 31536000;
const GROUPS = ['analytics', 'ads', 'functional'];
const KEY = /^[A-Za-z0-9_-]{22,64}$/;
const GOOGLE = { analytics: /^(?:_ga|_ga_.+|_gid|_gat.*)$/, ads: /^(?:_gcl_.+|_gac_.+)$/ };
const PIXELS = /^(?:_fbp|_fbc|_ttp|_tt_enable_cookie|ttclid|ttcsid.*)$/;
// what their scripts keep about the visitor in localStorage (Meta) and in sessionStorage (TikTok)
const PIXEL_STORE = ['multiFbc', 'fbcEbpOrigin', 'tt_sessionId', 'tt_appInfo', 'tt_adInfo', 'tt_pixel_session_index', 'tt_hold_events', 'tt_auto_zip_code', 'ttoclid', 'tt_pixel_is_enrich_ipv6_triggered_by_enrich_am'];
// one notice a choice answers, `<locale>:<version>` (ConsentNotices::LOCALE, ::VERSION); at most ANSWERS kept
const ANSWER = /^[a-z]{2,3}(?:-[A-Za-z0-9]{2,8})?:[A-Za-z0-9._-]{1,64}$/;
const ANSWERS = 8;
// how long a grant waits for the website to record it, in ms
const WAIT = 10000;
// The newest press in any tab, in a cookie named as the choice's with this after it: a fresh value, then the
// choice's cookie as that press left it at once (`<value>.v2.…`, or `<value>.` for none). A cookie, as every tab reads
// it in the order it was written with the choice's own, which localStorage does not promise; so it holds with
// localStorage blocked too. A browser that keeps no cookies has no mark, and no saved choice a grant could be written
// over: each page then holds its own choice alone. It outlives any waiting grant, not the visit.
const MARK = '_press';
const MARK_AGE = 60;
const LEFT = /^[^.;]+\.(v2\.[01]{3}\.[^;\s]+)$/;
// how long after a grant was written the newest press is read again, in ms: a browser may show one tab what another
// wrote only some moments later
const LOOK = 100;
// what the page before a reload saved, for this one to say: 'all', or the choice's cookie digits
const SAID = 'bs_consent_said';
const RELOADED = 'bs_consent_reloaded';
// the page before a reload ran a pixel and stopped it
const STOPPED = 'bs_consent_stopped';

export function start(w, { reload = () => w.location.reload(), wait = WAIT, look = LOOK, code = (address) => import(/* @vite-ignore */ address) } = {}) {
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
    const [title, body, actions] = ['title', 'body', 'actions'].map((part) => bar?.querySelector(`.sf-cookie__${part}`));
    // the line for a saved choice, then the one for a browser that keeps none
    const [toast, unkept] = d.querySelectorAll('.sf-cookie-toast__box');
    const words = toast?.querySelector('[data-all]');
    const none = words?.textContent;
    const alert = bar?.querySelector('.sf-cookie__alert');
    const spinner = dialog.querySelector('template[data-sf-consent-busy]');
    const failures = d.querySelectorAll('[data-sf-consent-failed]');
    const lost = d.querySelector('[data-sf-consent-lost]');
    const scroller = dialog.querySelector('[data-sf-consent-scroll]');
    const strip = d.querySelector('.sf-fc-bar:not(.sf-fc-bar--ghost)');
    const gpcNote = dialog.querySelector('[data-sf-consent-gpc]');
    const switches = [...dialog.querySelectorAll('[data-sf-consent-group]')];
    const nav = w.navigator;
    let opener = null;
    let timer = 0;
    // stops measuring what stands at the bottom of the page (the bar, or the notice)
    let unwatch = null;
    // each choice's number: only the newest one's answer counts
    let seq = 0;
    // the grant waiting for the website's answer: {key: its cookie digits, turned: whether it turned a group off, newest(): whether
    // no press was made and no choice saved since, stop()}
    let pending = null;
    // gives the waiting button its own words back
    let restore = null;
    // whether this page runs a Google tag or a pixel for a group the visitor has since turned off (gone on a reload)
    let stale = false;
    // the choice that took effect on this page, for a browser that keeps no cookie
    let held = null;
    const host = w.location.hostname;
    // a page over plain HTTP keeps the choice in the plain name, except on a platform subdomain (`s`),
    // whose base domain every other website under it can write that name for
    const plain = w.location.protocol === 'http:' && cfg.s !== 1;
    // the admin's preview of the notice: nothing read, sent or kept
    const inert = cfg.i === 1;
    // the cookie this page keeps the choice in
    const own = plain ? PLAIN : COOKIE;
    // the ad pixels not run yet: name → [id, whether it loads with the page]
    const pixels = new Map(Object.entries((!inert && cfg.x) || {}));
    // whether the platforms' cookies here are this website's to delete, on a page that runs no pixel too
    const clears = !inert && cfg.t === 1;
    // each pixel this page runs: how to stop it and how to tell it of a tap (sf-ad-pixels.js)
    const running = [];
    // whether this page was allowed ads, for a pixel whose moment comes later (mayRun() asks again then)
    let adsOn = false;
    // where Google's cookies may be: this host, and the website's own parent domain the page names
    const domains = [host, ...(Array.isArray(cfg.c) ? cfg.c : []).filter((c) => typeof c === 'string' && host.endsWith(`.${c}`))];

    const gpc = () => nav.globalPrivacyControl === true || nav.doNotTrack === '1' || w.doNotTrack === '1';
    // runs what may fail for reasons not this page's (a platform's own code, no storage): null then
    const quietly = (run) => {
        try {
            return run();
        } catch {
            return null;
        }
    };
    // the Analytics id the page's own Google tag runs (GoogleTag prints it for no visitor with a session and in
    // no preview, and never starts it in a browser that asked not to be tracked by then); null when it runs none
    const ga4 = gpc() ? null : quietly(() => JSON.parse(d.querySelector('script[data-sf-gtag]').getAttribute('data-sf-gtag')).ga4);
    // the values of the cookies named $n this page can read
    const copies = (n) =>
        d.cookie
            .split(';')
            .map((pair) => pair.trim())
            .filter((pair) => pair.startsWith(`${n}=`))
            .map((pair) => pair.slice(n.length + 1));
    // The saved choice with the notices it answers (`n`: ['vi:<version>', …]), or null. Two cookies of
    // the name (only a planted one can be the second) are no choice.
    const stored = () => {
        if (inert) {
            return null;
        }
        const all = copies(own);
        const m = all.length === 1 ? /^v2\.([01])([01])([01])\.([^;\s]+)$/.exec(all[0]) : null;
        const n = m ? m[4].split('~').filter((a) => ANSWER.test(a)) : [];
        return n.length > 0 ? { analytics: m[1] === '1', ads: m[2] === '1', functional: m[3] === '1', n } : null;
    };
    const memo = () => {
        try {
            const value = JSON.parse(w.localStorage.getItem(STORE));
            return value && typeof value === 'object' ? value : {};
        } catch {
            return {};
        }
    };
    const remember = (value) => {
        try {
            w.localStorage.setItem(STORE, JSON.stringify(value));
        } catch {
            // no storage: the next choice is sent with a new key; the cookie still holds the choice
        }
    };
    // sessionStorage, quietly: put() a value, peek() at it, take() it away
    const tab = (run) => quietly(() => run(w.sessionStorage));
    const put = (name, value) => tab((s) => s.setItem(name, value));
    const peek = (name) => tab((s) => s.getItem(name));
    const take = (name) => tab((s) => {
        const value = s.getItem(name);
        s.removeItem(name);
        return value;
    });
    const write = (value, age, name = own) => {
        // `__Host-`: Secure, Path=/ and no Domain, or the browser drops it; over HTTP off a platform
        // subdomain the plain name, to this host alone as well (no Domain)
        d.cookie = `${name}=${value}; Max-Age=${age}; Path=/${plain ? '' : '; Secure'}; SameSite=Lax`;
    };
    const digits = (choice) => GROUPS.map((group) => (choice[group] ? '1' : '0')).join('');
    const here = `${cfg.l}:${cfg.v}`;
    // The saved choice, when it answered the notice this page shows; with no saved choice, the one that
    // took effect on this page (a browser that keeps no cookie); else null. Another language's choice is
    // left alone, and a newer cookie outranks what this page held.
    const valid = () => {
        const saved = stored();
        if (!saved) {
            return held;
        }
        return saved.n.includes(here) ? saved : null;
    };
    // $choice as the cookie holds it for this page's notice; the other notices' entries stay when it grants nothing more
    // than the cookie did.
    const text = (choice) => {
        const was = stored();
        const others = was && GROUPS.every((group) => !choice[group] || was[group]) ? was.n.filter((a) => !a.startsWith(`${cfg.l}:`)) : [];
        return `v2.${digits(choice)}.${[here, ...others].slice(0, ANSWERS).join('~')}`;
    };
    const save = (choice) => {
        write(text(choice), MAX_AGE);
        held = choice;
    };
    // the visitor's key, when this browser has a valid one
    const known = () => {
        const { k } = memo();
        return typeof k === 'string' && KEY.test(k) ? k : null;
    };
    const newKey = () => {
        const bytes = new Uint8Array(18);
        w.crypto.getRandomValues(bytes);
        return w.btoa(String.fromCharCode(...bytes)).replace(/\+/g, '-').replace(/\//g, '_');
    };
    const written = () => copies(own).join(';');
    const newest = () => copies(own + MARK).join(';');
    // Marks a press as the newest one, before it writes $left; the mark as this page reads it back.
    const press = (left) => {
        write(`${newKey()}.${left}`, MARK_AGE, own + MARK);
        return newest();
    };
    // Writes the grant $choice the website recorded. No lock holds two tabs' cookies, so a refusal elsewhere can
    // still fall between the caller's last look and this write. It was marked before it was written: a look after the
    // write finds it, and what it left is put back. False then, or when that choice was written later still.
    const land = async (choice, mark) => {
        save(choice);
        const mine = written();
        if (look > 0) {
            await new Promise((resolve) => w.setTimeout(resolve, look));
        }
        const last = newest();
        const left = LEFT.exec(last)?.[1] ?? '';
        // a newer press that left this very grant was made after it: the grant stands until that one is recorded
        if (last && last !== mark && left !== mine && written() === mine) {
            write(left, left ? MAX_AGE : 0);
        }
        const stands = written() === mine;
        if (stands && last === mark) {
            // from now on the mark says this grant is what the press left, so that a page the browser kept frozen
            // in the middle of its own look does not take it back
            press(text(choice));
        }
        return stands;
    };
    const signal = (choice) => {
        if (typeof w.gtag === 'function') {
            const ads = choice.ads ? 'granted' : 'denied';
            w.gtag('consent', 'update', { ad_storage: ads, ad_user_data: ads, ad_personalization: ads, analytics_storage: choice.analytics ? 'granted' : 'denied' });
        }
    };
    // The names of the cookies this page can read (one per cookie: a name on this host and on a parent
    // domain counts twice).
    const names = () => d.cookie.split(';').map((pair) => pair.split('=')[0].trim());
    // Deletes the cookies $which on this host and on each of $where.
    const expire = (which, where) => {
        for (const name of new Set(which)) {
            for (const domain of ['', ...where]) {
                d.cookie = `${name}=; Max-Age=0; Path=/${domain && `; Domain=${domain}`}`;
            }
        }
    };
    const google = (groups) => names().filter((name) => groups.some((group) => GOOGLE[group]?.test(name) === true));
    // Deletes Google's cookies of $groups on this host, where the Google tag writes them, and on the
    // website's own parent domain; true when one went. Any other parent domain's cookie is another
    // website's: left alone, and not counted.
    const forget = (groups) => {
        const had = google(groups);
        expire(had, domains);
        return google(groups).length < had.length;
    };
    // Whether the visitor allows $group at this moment: the saved choice is read again, as another page or
    // tab may have turned it off since this one was allowed it.
    const allows = (group) => !gpc() && valid()?.[group] === true;
    // Whether a pixel may run at this moment.
    const mayRun = () => adsOn && allows('ads');
    // Runs the pixels $due, unless ads went off or tracking was refused by the time their code is here.
    const launch = (due) => {
        if (due.length > 0 && mayRun()) {
            code(cfg.u)
                .then(() => {
                    for (const name of due) {
                        if (pixels.has(name) && mayRun()) {
                            const [id] = pixels.get(name);
                            pixels.delete(name);
                            const pixel = w.sfAdPixels[name](w, id);
                            if (pixel) {
                                running.push(pixel);
                            }
                        }
                    }
                })
                .catch(() => {});
        }
    };
    // The visitor allows ads: $now (granted on this page) runs every pixel, else each at its own moment.
    const allowAds = (now) => {
        adsOn = true;
        const all = [...pixels.keys()];
        launch(all.filter((name) => now || pixels.get(name)[1]));
        if (!now && all.some((name) => !pixels.get(name)[1])) {
            const later = () => {
                const rest = () => launch([...pixels.keys()]);
                if (typeof w.requestIdleCallback === 'function') {
                    w.requestIdleCallback(rest, { timeout: 5000 });
                } else {
                    w.setTimeout(rest, 1);
                }
            };
            if (d.readyState === 'complete') {
                later();
            } else {
                w.addEventListener('load', later);
            }
        }
    };
    // Deletes what the platforms keep in this browser for this website: their cookies, on this host and on
    // every parent domain, and their entries in this host's storage.
    const forgetPixels = () => {
        expire(names().filter((name) => PIXELS.test(name)), host.split('.').map((_, i, labels) => labels.slice(i).join('.')));
        for (const area of ['localStorage', 'sessionStorage']) {
            try {
                PIXEL_STORE.forEach((name) => w[area].removeItem(name));
            } catch {
                // no storage: nothing was kept there
            }
        }
    };
    // whether this page runs a pixel the visitor no longer allows, by what another page or tab has saved since
    const outdated = () => running.length > 0 && (gpc() || !valid()?.ads);
    // whether ads are refused: the browser asks not to be tracked, or no choice saved here, whatever notice it
    // answers, allows them
    const refused = () => gpc() || !stored()?.ads;
    // The visitor no longer allows ads: the running pixels are told and, with $clean, their cookies go. A page
    // that runs one unloads it with its next reload: at once for a choice made here or a page brought by Back.
    const stopAds = (clean = true) => {
        adsOn = false;
        // where the platform's own code fails, its cookies go and the page is reloaded all the same
        running.forEach(({ stop }) => quietly(stop));
        if (clean) {
            forgetPixels();
        }
        if (running.length > 0) {
            put(STOPPED, '1');
            stale = true;
        }
    };

    // A tap on a contact button, told to the tools at once: gtag.js is asked to send it so that it outlives
    // the page (`beacon`), as an app link can leave it.
    d.addEventListener('bs:contact-click', ({ detail }) => {
        if (ga4 && allows('analytics')) {
            quietly(() => w.gtag('event', 'contact_click', { ...detail, send_to: ga4, transport_type: 'beacon' }));
        }
        if (mayRun()) {
            running.forEach(({ contact }) => quietly(() => contact(detail.channel)));
        }
    });

    // room at the end of the page for what stands on its bottom, $height tall (null: nothing does)
    const makeRoom = (height) => {
        if (room) {
            room.hidden = height === null;
        }
        if (height === null) {
            root.style.removeProperty('--sf-consent-h');
        } else {
            root.style.setProperty('--sf-consent-h', `${height}px`);
        }
    };
    // runs $run now and whenever one of $els changes its size
    const watch = (run, els) => {
        run();
        const observer = typeof w.ResizeObserver === 'function' ? new w.ResizeObserver(run) : null;
        els.forEach((el) => observer?.observe(el));
        if (!observer) {
            w.addEventListener('resize', run);
        }
        unwatch = () => {
            observer?.disconnect();
            w.removeEventListener('resize', run);
        };
    };
    const measure = () => {
        const lines = 2 * parseFloat(w.getComputedStyle(body).lineHeight);
        // the failure line, where it shows, stands between the words and the buttons, the bar's gap with it
        const failed = alert?.offsetHeight ? alert.offsetHeight + (parseFloat(w.getComputedStyle(bar).rowGap) || 12) : 0;
        // the buttons stacked (large text on a narrow phone): sf-consent.css gives the sheet the height above the strip
        bar.toggleAttribute('data-sf-stacked', w.getComputedStyle(actions).flexDirection === 'column');
        bar.style.setProperty('--sf-cookie-min', `${Math.ceil(body.offsetTop - title.offsetTop + lines + actions.offsetHeight + failed)}px`);
        makeRoom(bar.offsetHeight);
    };
    // where the focus goes when the bar it was in goes
    const toPage = () => d.querySelector('main[tabindex]')?.focus({ preventScroll: true });
    const showBar = () => {
        bar.hidden = false;
        // the title and the buttons too: their heights can change while the bar's stays at its cap
        watch(measure, [bar, title, actions]);
    };
    const hideBar = () => {
        if (!bar) {
            return;
        }
        const inside = bar.contains(d.activeElement);
        bar.hidden = true;
        if (inside) {
            toPage();
        }
        makeRoom(null);
        unwatch?.();
    };
    // the strip's height, where it shows (phones only)
    const dock = () => {
        const { height, top } = strip.getBoundingClientRect();
        if (height > 0) {
            // a raised call button stands out above the strip's box: the bar stands on its top
            const disc = strip.querySelector('.sf-fc-bar__dot--up')?.getBoundingClientRect();
            const rise = disc?.height > 0 ? Math.max(0, top - disc.top) : 0;
            root.style.setProperty('--sf-dock-h', `${height + rise}px`);
        } else {
            root.style.removeProperty('--sf-dock-h');
        }
    };
    const nameOf = (group) => d.getElementById(`sf-cookie-g-${group}`)?.textContent.trim();
    // says for 4 seconds what became of a choice: $what is 'all' or a choice's digits (saved), or null for
    // one the browser did not keep
    const say = (what) => {
        const box = what === null ? unkept : toast;
        if (words && box) {
            if (what !== null) {
                const on = GROUPS.filter((_, i) => /^[01]{3}$/.test(what) && what[i] === '1');
                words.textContent = none;
                if (what === 'all') {
                    words.textContent = words.dataset.all;
                } else if (on.length > 0) {
                    words.textContent = words.dataset.choice.replace(':groups', () => ['necessary', ...on].map(nameOf).join(' + '));
                }
            }
            toast.hidden = true;
            if (unkept) {
                unkept.hidden = true;
            }
            box.hidden = false;
            w.clearTimeout(timer);
            timer = w.setTimeout(() => {
                box.hidden = true;
            }, 4000);
        }
    };
    // the sentence inside $box for a save that could not be sent: the one for a save that also turned a group off
    const word = (box, turned) => {
        const words = box.querySelector('[data-mixed]');
        words.textContent = turned ? words.dataset.mixed : words.dataset.plain;
    };
    // the line that says a choice was not saved, in the bar and in the dialog
    const fail = (on, turned = false) => {
        failures.forEach((line) => {
            if (on) {
                word(line, turned);
            }
            line.hidden = !on;
        });
        if (bar && !bar.hidden) {
            measure();
            // large text leaves the words little room: the line comes into sight, the words scroll away above it
            // (inside their box on a phone, with the whole bar where that one scrolls)
            const box = body.parentElement;
            const above = on ? alert.offsetTop - box.offsetTop : 0;
            box.scrollTop = above;
            if (!box.scrollTop) {
                bar.scrollTop = above;
            }
        }
    };
    // the notice for a save that failed with nothing on screen to say it. It names the link in the footer: the end
    // of the page scrolls clear of it, and a focus that comes under it scrolls out from there
    const showLost = (turned) => {
        word(lost, turned);
        lost.hidden = false;
        watch(() => {
            // 8px over it, for the link's focus ring
            const rise = lost.offsetHeight + (parseFloat(w.getComputedStyle(lost.parentElement).bottom) || 0) + 8;
            // the page's own end already clears the contact strip
            makeRoom(rise - (strip?.offsetHeight ?? 0));
            root.style.scrollPaddingBottom = `${rise}px`;
        }, [lost]);
        // closing the dialog gave the focus back to that link: not left under the notice
        if (d.activeElement?.matches('[data-sf-consent-open]')) {
            d.activeElement.scrollIntoView?.({ block: 'nearest' });
        }
    };
    const hideLost = () => {
        if (lost && !lost.hidden) {
            lost.hidden = true;
            unwatch();
            makeRoom(null);
            root.style.scrollPaddingBottom = '';
        }
    };
    // a grant that did not take effect, $turned when its press turned a group off: said where the visitor is
    const unsaved = (turned) => {
        fail(true, turned);
        if (scroller) {
            scroller.scrollTop = 0;
        }
        // closed on a page that shows no bar: nothing on screen holds the line
        if (lost && !dialog.hasAttribute('open') && (!bar || bar.hidden)) {
            showLost(turned);
        }
    };
    // the button whose choice waits for the website shows it (it still answers a press)
    const busy = (button) => {
        if (button && spinner) {
            const own = [...button.childNodes];
            button.setAttribute('aria-busy', 'true');
            button.replaceChildren(spinner.content.cloneNode(true));
            restore = () => {
                button.removeAttribute('aria-busy');
                button.replaceChildren(...own);
            };
        }
    };
    const idle = () => {
        restore?.();
        restore = null;
    };

    const choose = async (picked, all = false, button = null) => {
        const choice = {};
        for (const group of GROUPS) {
            choice[group] = picked[group] === true && cfg.g.includes(group) && !(group === 'ads' && gpc());
        }
        const key = digits(choice);
        const saved = all && cfg.g.every((group) => choice[group]) ? 'all' : key;
        if (inert) {
            // the preview: the buttons answer as they would for a visitor, and nothing leaves the page
            hideBar();
            shut();
            say(saved);
            return;
        }
        // what this page's notice holds as granted: a choice within it needs no proof
        const granted = valid() || {};
        const adds = GROUPS.some((group) => choice[group] && granted[group] !== true);
        if (adds && pending?.key === key && pending.newest()) {
            // the same grant is already on its way, and still the newest press: the wait shows on the button pressed now
            idle();
            busy(button);
            return;
        }
        const mine = ++seq;
        const stopped = pending?.turned === true;
        pending?.stop();
        pending = null;
        idle();
        fail(false);
        hideLost();

        const from = bar && !bar.hidden ? 'banner' : 'settings';
        const before = valid();
        const grants = key !== '000';
        const off = GROUPS.filter((group) => !choice[group]);
        // ads go off after being on: allowed by the cookie, whatever notice it answers, or running here
        const adsGo = clears && !choice.ads && Boolean(before?.ads || stored()?.ads || running.length > 0);
        const visitor = known() ?? newKey();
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
        // the groups now off: the Google tag is told $value, the pixels stop, and their cookies go
        const withdraw = (value) => {
            signal(value);
            const gone = forget(off);
            stale = stale || ((gone || off.some((group) => before?.[group])) && typeof w.gtag === 'function');
            if (adsGo) {
                stopAds();
            }
        };
        // the whole choice, once the cookie holds it for this page's notice: carried out, and said (after the
        // reload that unloads a tag)
        const keep = () => {
            remember({ k: visitor });
            withdraw(choice);
            hideBar();
            shut();
            // only what the browser kept is said to be saved
            const now = stored();
            const kept = now !== null && now.n.includes(here) && digits(now) === key;
            if (stale) {
                if (kept) {
                    put(SAID, saved);
                }
                reload();
                return;
            }
            if (choice.ads) {
                allowAds(true);
            }
            if (kept) {
                say(saved);
            } else if (copies(own).length === 0) {
                say(null);
            }
        };

        if (!adds) {
            // nothing new granted: no proof needed to take effect
            send().catch(() => {});
            press(text(choice));
            save(choice);
            keep();
            return;
        }

        // a group turned off goes now, while the new one waits for the website: from every language's
        // answer the cookie holds (one made on another language's page included), and from this page
        const was = stored();
        const goes = off.filter((group) => (was ? was[group] : granted[group] === true));
        const kept = Object.fromEntries(GROUPS.map((group) => [group, choice[group] && granted[group] === true]));
        let left = was ? copies(own)[0] : '';
        if (was && goes.length > 0) {
            left = `v2.${digits(Object.fromEntries(GROUPS.map((group) => [group, choice[group] && was[group]])))}.${was.n.join('~')}`;
        } else if (goes.length > 0) {
            left = text(kept);
            held = kept;
        }
        const mark = press(left);
        if (goes.length > 0) {
            write(left, MAX_AGE);
        }
        if (adsGo || goes.length > 0 || off.some((group) => google([group]).length > 0)) {
            withdraw(kept);
        }
        // whether this press, or the grant it stopped, turned off a group that was on: one the visitor has a switch
        // for here, as only then the line's «the group you turned off» means something to them
        const turned = stopped || goes.some((group) => cfg.g.includes(group) && !(group === 'ads' && gpc()));

        busy(button);
        // the cookie as this press leaves it; a page kept open since before presses were marked changes only that
        const sentWith = written();
        const isNewest = () => newest() === mark && written() === sentWith;
        const status = await new Promise((resolve) => {
            const ctl = typeof w.AbortController === 'function' ? new w.AbortController() : null;
            // no answer in time, or a later click: the request is aborted and nothing is granted
            const end = () => {
                w.clearTimeout(timer);
                ctl?.abort();
                resolve(0);
            };
            const timer = w.setTimeout(end, wait);
            pending = { key, turned, newest: isNewest, stop: end };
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
        const recorded = status >= 200 && status < 300;
        if (recorded && known() === null) {
            // before the look that follows, which the visitor may not stay for: their next choice joins this record
            remember({ k: visitor });
        }
        const landed = recorded && isNewest() && (await land(choice, mark));
        if (mine !== seq) {
            // a click made since decided
            return;
        }
        idle();
        if (landed) {
            keep();
        } else if (recorded) {
            follow(turned);
        } else if (status === 422 && peek(RELOADED) !== cfg.v) {
            // the website shows another notice now: ask again with it (once per notice, should a kept copy
            // of the page still carry this one)
            put(RELOADED, cfg.v);
            reload();
        } else {
            unsaved(turned);
        }
    };
    // A press in another tab was newer than this page's grant: that one stands. This page takes the cookie as it would
    // on loading and says what it holds; with no answer to this notice in it, that nothing was saved.
    const follow = (turned) => {
        held = null;
        const later = valid();
        signal(later ?? {});
        if (outdated()) {
            stopAds(refused());
        }
        if (later === null) {
            unsaved(turned);
            return;
        }
        hideBar();
        if (later.ads) {
            allowAds(false);
        }
        shut();
        say(digits(later));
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
        fail(false);
        const choice = valid() || {};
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
            choose({ analytics: true, ads: true, functional: true }, true, button);
        } else if (what === 'save') {
            choose(Object.fromEntries(switches.map((sw) => [sw.dataset.sfConsentGroup, sw.getAttribute('aria-checked') === 'true'])), false, button);
        } else if (what === 'options') {
            open(button);
        } else if (what === 'close') {
            shut();
        }
    };
    lost?.querySelector('button').addEventListener('click', () => {
        const inside = lost.contains(d.activeElement);
        hideLost();
        if (inside) {
            toPage();
        }
    });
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
        if (opener?.closest('[hidden]')) {
            // it was in the bar, which went with the choice
            toPage();
        } else if (opener?.isConnected) {
            opener.focus();
        }
        opener = null;
    });

    // where the plain name is never read (HTTPS, a platform subdomain): this host's own copy goes
    if (!inert && !plain && copies(PLAIN).length > 0) {
        d.cookie = `${PLAIN}=; Max-Age=0; Path=/`;
    }
    if (strip) {
        if (typeof w.ResizeObserver === 'function') {
            new w.ResizeObserver(dock).observe(strip);
        } else {
            dock();
            w.addEventListener('resize', dock);
        }
    }
    if (clears) {
        // what a pixel of the page before wrote on its way out; what an earlier page's kept, once the browser
        // asks not to be tracked
        const stopped = take(STOPPED);
        if (refused() && (stopped || stored()?.ads)) {
            forgetPixels();
        }
        // before a pixel's own listener: this page comes back from the browser's memory, pixels and all
        w.addEventListener('pageshow', (event) => {
            if (event.persisted && outdated()) {
                stopAds(refused());
                reload();
            }
        });
        const back = () => {
            // adsOn: once is enough
            if (d.visibilityState === 'visible' && adsOn && outdated()) {
                stopAds(refused());
            }
        };
        d.addEventListener('visibilitychange', back);
        // two windows side by side are both visible all the time
        w.addEventListener('focus', back);
    }
    // this module has the bar now: the early script leaves it be when the page has loaded (a bar it showed
    // for a module that never ran is hidden again, so no button that does nothing stays)
    root.setAttribute('data-sf-consent-ready', '');
    // what the page before a reload saved, read before a kept tap is carried out: a kept refusal that
    // reloads leaves it for the page after it, never for this one to say on its way out
    const said = inert ? null : take(SAID);
    // the tap the early script kept for this module, taken whatever the verdict (it stops keeping taps)
    const early = bar?.getAttribute('data-sf-consent-wait');
    bar?.removeAttribute('data-sf-consent-wait');
    const button = early ? [...bar.querySelectorAll('[data-sf-consent-do]')].find((el) => el.dataset.sfConsentDo === early) : null;
    const choice = valid();
    if (choice) {
        // a kept «Từ chối» is carried out all the same: it grants nothing, and withdrawing is never harder
        // than granting (a grant or «Tùy chọn» goes with the bar the visitor should not have seen). It goes
        // instead of passing on the choice found meanwhile, so that choice's grants never start on this page
        if (button && early === 'reject') {
            act({ target: button });
        } else {
            signal(choice);
            if (choice.ads) {
                allowAds(false);
            }
        }
        hideBar();
    } else if (bar) {
        showBar();
        // carried out on the bar the visitor still sees, as if it came now
        if (button) {
            act({ target: button });
        }
    }
    // said only while the cookie still holds that choice: another tab may have saved a later one
    const now = said ? stored() : null;
    if (now?.n.includes(here) && (said === digits(now) || (said === 'all' && cfg.g.every((group) => now[group])))) {
        say(said);
    }
}

if (typeof window !== 'undefined' && window.document) {
    start(window);
}
