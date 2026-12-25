// Meta Pixel and TikTok Pixel, loaded by sf-consent.js only once the visitor allows ads: each platform's own queue,
// set up as its base code does, then its script. One page view each and, where the website sends taps on its contact
// buttons to its tools, their standard event `Contact` with the channel's name alone, for the saved id only; nothing
// else: a lead is sent from the server. Everything the platforms' code lets a page switch off is off: clicks and
// forms picked up by themselves (`autoConfig`), and a page view on each change of the address (`disablePushState`,
// `historyObserver`); matching form fields to accounts is a switch in the website's ad account that no page can turn
// off. Meta's `<noscript>` image is left out: it would load without consent.
//
// sf-consent.js calls it through window.sfAdPixels: this file is a Vite entry, and the build drops an entry's
// exports. Each function returns how to `stop` what it started and how to tell it of a tap (`contact`; how it is sent
// is left to the platform's script, so one not sent before an app link leaves the page is lost), or null when the
// page already runs that platform's code: the website pasted its own tag (its extra embed code), which counts the
// view by itself, for the id it names. Ours stands aside whatever that id is, so a pasted tag with another id than
// the one saved here leaves the saved one without page views from the browser; leads sent from the server still use
// it.
const add = (w, src) => {
    const script = w.document.createElement('script');
    script.async = true;
    script.src = src;
    w.document.head.appendChild(script);
};

function meta(w, id) {
    if (w.fbq) {
        return null;
    }
    const fbq = (w.fbq = w._fbq = function () {
        if (fbq.callMethod) {
            fbq.callMethod.apply(fbq, arguments);
        } else {
            fbq.queue.push(arguments);
        }
    });
    Object.assign(fbq, { push: fbq, loaded: true, version: '2.0', queue: [], disablePushState: true });
    fbq('set', 'autoConfig', false, id);
    fbq('init', id);
    fbq('track', 'PageView');
    add(w, 'https://connect.facebook.net/en_US/fbevents.js');
    return {
        stop: () => w.fbq('consent', 'revoke'),
        contact: (channel) => w.fbq('trackSingle', id, 'Contact', { channel }),
    };
}

function tiktok(w, id) {
    if (w.ttq) {
        return null;
    }
    const src = 'https://analytics.tiktok.com/i18n/pixel/events.js';
    const ttq = (w.ttq = []);
    const defer = (queue) => {
        for (const method of ttq.methods) {
            queue[method] = (...args) => {
                queue.push([method, ...args]);
            };
        }
        return queue;
    };
    w.TiktokAnalyticsObject = 'ttq';
    ttq.methods = ['page', 'track', 'identify', 'instances', 'debug', 'on', 'off', 'once', 'ready', 'alias', 'group', 'enableCookie', 'disableCookie', 'holdConsent', 'revokeConsent', 'grantConsent'];
    defer(ttq);
    ttq.instance = (code) => defer(ttq._i[code] || []);
    ttq._i = { [id]: Object.assign([], { _u: src }) };
    ttq._t = { [id]: Date.now() };
    ttq._o = { [id]: { autoConfig: false, historyObserver: false } };
    ttq.page();
    add(w, `${src}?sdkid=${encodeURIComponent(id)}&lib=ttq`);
    // never disableCookie(): it writes a refusal on the parent domain, where other websites' pixels read it
    return {
        stop: () => w.ttq.revokeConsent(),
        contact: (channel) => w.ttq.instance(id).track('Contact', { channel }),
    };
}

export const adPixels = { meta, tiktok };

if (typeof window !== 'undefined') {
    window.sfAdPixels = adPixels;
}
