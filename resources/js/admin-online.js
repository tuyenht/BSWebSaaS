// Whether the server can be reached, for everything in the admin that says «Mất kết nối» or waits for the line.
//
// The browser's own word (navigator.onLine, its `offline` and `online` events) is only a hint: after sleep, with a
// VPN or a virtual network card it may say "offline" on a machine that is connected, and never take it back. So a
// hint is checked with one small request, and only a request that gets no answer, twice in a row, counts as lost.
// While the line is lost it asks again by itself, and at once when the page is looked at again.
//
// Window events: `bs-net-off`, `bs-net-on`, each only when the answer changes. `window.bsNetOff()` for a Blade view.

// What is asked for: this script's own file, which every page of the admin has just loaded. The web server hands it
// out without the application, so asking never counts as use of the session. Any answer will do, "not found" too.
const PROBE = import.meta.url;
// a request that hangs counts as no answer
const WAIT_MS = 8000;
// A machine waking up or changing networks fails one request and not the next.
export const SURE_MS = 1500;
// the waits between the questions while the line is lost; the last one stays
export const AGAIN_MS = [5000, 10_000, 30_000];

let off = false;
let run = 0; // only the newest question's answer is used
let tries = 0;
let timer = null;

export const netOff = () => off;

function put(now) {
    if (off !== now) {
        off = now;
        window.dispatchEvent(new CustomEvent(now ? 'bs-net-off' : 'bs-net-on'));
    }
}

async function answers() {
    try {
        await fetch(PROBE, { method: 'HEAD', mode: 'no-cors', cache: 'no-store', credentials: 'omit', signal: AbortSignal.timeout(WAIT_MS) });

        return true;
    } catch {
        return false;
    }
}

// The server answered something: the line is there, whatever the browser says.
export function netReached() {
    run++;
    tries = 0;
    window.clearTimeout(timer);
    put(false);
}

// A request the person is waiting for got no answer.
export function netLost() {
    run++;
    put(true);
    window.clearTimeout(timer);
    timer = window.setTimeout(askNet, AGAIN_MS[Math.min(tries, AGAIN_MS.length - 1)]);
    tries++;
}

// Ask now. True: reached. False: lost. Null: a newer question, or an answer heard elsewhere, took its place.
export async function askNet() {
    const mine = ++run;
    window.clearTimeout(timer);
    let yes = await answers();
    if (!yes && !off && mine === run) {
        await new Promise((go) => window.setTimeout(go, SURE_MS));
        yes = mine === run && await answers();
    }
    if (mine !== run) {
        return null;
    }
    if (yes) {
        netReached();
    } else {
        netLost();
    }

    return yes;
}

const askIfLost = () => {
    if (off && !document.hidden) {
        askNet();
    }
};

window.bsNetOff = netOff;
window.addEventListener('offline', askNet);
window.addEventListener('online', askIfLost);
window.addEventListener('pageshow', askIfLost);
document.addEventListener('visibilitychange', askIfLost);
if (navigator.onLine === false) {
    askNet();
}
