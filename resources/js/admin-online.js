// Whether the server can be reached, for everything in the admin that says «Mất kết nối» or waits for the line.
//
// The browser's own word (navigator.onLine, its `offline` and `online` events) is only a hint: after sleep, with a
// VPN or a virtual network card it may say "offline" on a machine that is connected, and never take it back. So a
// hint is checked with one small request, and only a request that gets no answer, twice in a row, counts as lost.
// While the line is lost it asks again by itself, and at once when the page is looked at again.
//
// Window events: `bs-net-off`, `bs-net-on`, each only when the answer changes. `window.bsNetOff()` for a Blade view.

// What is asked for: this script's own file, which the page has just loaded, without the cookies, so asking never
// counts as use of the session. Any answer will do, "not found" too (a release may have replaced the file).
const PROBE = import.meta.url;
// a request that hangs counts as no answer
const WAIT_MS = 8000;
// A machine waking up or changing networks fails one request and not the next.
export const SURE_MS = 1500;
// the waits between the questions while the line is lost; the last one stays
export const AGAIN_MS = [5000, 10_000, 30_000];

let off = false;
let run = 0; // only the newest question's answer is used
let tries = 0; // the questions the wait itself asked since the line was lost
let missed = false; // one miss so far: the second question settles it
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
    missed = false;
    window.clearTimeout(timer);
    put(false);
}

function netLost() {
    missed = false;
    put(true);
    window.clearTimeout(timer);
    timer = window.setTimeout(() => {
        tries++;
        askNet();
    }, AGAIN_MS[Math.min(tries, AGAIN_MS.length - 1)]);
}

// Ask now. True: reached. False: lost. Null: a newer question, or an answer heard elsewhere, took its place.
export async function askNet() {
    const mine = ++run;
    missed = false;
    window.clearTimeout(timer);
    let yes = await answers();
    if (!yes && !off && mine === run) {
        missed = true;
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
window.addEventListener('offline', () => missed || askNet()); // already being made sure of: no fresh start
window.addEventListener('online', askIfLost);
window.addEventListener('pageshow', askIfLost);
document.addEventListener('visibilitychange', askIfLost);
document.addEventListener('livewire:navigated', askIfLost); // the page just opened came from the server
if (navigator.onLine === false) {
    askNet();
}
