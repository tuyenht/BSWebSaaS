// The background bot check of a contact form, the sign-in and the password-reset request. It asks the server for a
// challenge, solves it in one worker (a slow hash repeated until it meets a prefix, a second or so on a phone) and
// leaves the answer in a hidden field, so it goes out with the send. Nothing is shown and nobody waits: whatever
// fails here (no network, a blocked file, an old browser), the send goes as it would without this script.
//
// An answer works once and for a few minutes, so a page left open gets a new one at the next touch. Without a good
// answer the field says why, for the server's counters: `wait` while one is being solved (the visitor was quicker
// than the browser), `fail` when none could be had. An empty one means this script never ran.
import Solver from 'altcha/workers/pbkdf2?worker';

const WAITING = 'wait'; // AltchaChallenge::WAITING
const FAILED = 'fail'; // AltchaChallenge::FAILED
const TOO_SLOW = 10_000; // the longest the server's address may take
const EARLY = 30_000; // renewed this long before it runs out
const REST = 30_000; // after a failure, before another try
const GIVE_UP = 60_000; // the longest one solving may take

// Per field: `busy` while an answer is on its way, `end` of the one it holds (0: none), `rest` until the next try.
const states = new WeakMap();

const put = (field, value) => {
    field.value = value;
    // for Livewire's wire:model, which listens on the field itself; not bubbling, so it is no touch of the form
    field.dispatchEvent(new Event('input'));
};

const solve = (challenge) => new Promise((resolve, reject) => {
    const worker = new Solver();
    const end = (settle, value) => {
        clearTimeout(timer);
        worker.terminate();
        settle(value);
    };
    const timer = setTimeout(() => end(reject), GIVE_UP);
    worker.onmessage = ({ data }) => (data?.derivedKey ? end(resolve, data) : end(reject));
    worker.onerror = () => end(reject);
    worker.postMessage({ type: 'work', challenge, timeout: GIVE_UP });
});

const ask = async (address) => {
    const late = new AbortController(); // not AbortSignal.timeout(), which browsers of a few years ago lack
    const timer = setTimeout(() => late.abort(), TOO_SLOW);
    try {
        const reply = await fetch(address, { credentials: 'omit', cache: 'no-store', headers: { Accept: 'application/json' }, signal: late.signal });
        if (!reply.ok) {
            throw new Error();
        }
        return await reply.json();
    } finally {
        clearTimeout(timer);
    }
};

/** Gets an answer for `address` into `field` unless a good one is there or on its way. Never rejects. */
export async function prepare(field, address) {
    const state = states.get(field) ?? { busy: false, end: 0, rest: 0 };
    states.set(field, state);
    const asked = Date.now();
    const start = !state.busy && asked >= state.rest && asked >= state.end - EARLY;
    // An answer that is over must not go out while the next one is solved; one that still works may.
    const word = state.busy || start ? WAITING : FAILED;
    if (asked >= state.end && field.value !== word) {
        put(field, word);
    }
    if (!start) {
        return;
    }
    state.busy = true;
    try {
        const { ttl, ...challenge } = await ask(address);
        const solution = await solve(challenge);
        state.end = asked + ttl * 1000;
        put(field, btoa(JSON.stringify({ challenge, solution })));
    } catch {
        const now = Date.now();
        state.rest = now + REST;
        if (now >= state.end) {
            put(field, FAILED);
        }
    }
    state.busy = false;
}

/** The answer in `field` was used: drops it. One still being solved was not sent, and stays. */
export function spent(field) {
    const state = states.get(field);
    if (state) {
        state.end = 0;
    }
    put(field, state?.busy ? WAITING : '');
}

/** A contact form was touched. The field is made here, so a page kept in a cache needs none in its markup. */
export function leadForm(form) {
    let field = form.querySelector('input[name="_check"]');
    if (!field) {
        field = document.createElement('input');
        field.type = 'hidden';
        field.name = '_check';
        form.querySelector('input[type="hidden"]').after(field);
    }
    return prepare(field, `/_check/contact?form=${form.getAttribute('action').split('?')[0].split('/').pop()}`);
}

// A page brought back by the browser's Back button is as it was left: what its forms sent is used up.
addEventListener('pageshow', (e) => {
    if (e.persisted) {
        document.querySelectorAll('input[name="_check"]').forEach(spent);
    }
});

/** The sign-in page and the reset request: the field is in the page, with the address to ask in data-bs-check. */
export function signIn(field) {
    // Another page may be opened in this one's place without a load: its touches ask for nothing.
    const ready = () => field.isConnected && prepare(field, field.dataset.bsCheck);
    for (const type of ['focusin', 'pointerdown', 'keydown', 'input']) {
        document.addEventListener(type, ready, { passive: true });
    }
    // The server used the answer and the page stays (a wrong password, a reset asked): the next try needs a new one.
    for (const type of ['bs-turnstile-reset', 'bs-check-spent']) {
        addEventListener(type, () => {
            spent(field);
            ready();
        });
    }
    return ready();
}
