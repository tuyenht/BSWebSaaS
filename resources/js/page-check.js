// The background bot check of a contact form, the sign-in and the password-reset request. It asks the server for a
// challenge, solves it in one worker (a slow hash repeated until it meets a prefix, a second or so on a phone) and
// leaves the answer in a hidden field, so it goes out with the send. Nothing is shown and nobody waits: whatever
// fails here (no network, a blocked file, an old browser), the send goes as it would without this script.
//
// An answer works once and for a few minutes, so a page left open gets a new one at the next touch. The field says
// `wait` while the first one is being solved: the server then knows the visitor was quicker than the browser.
import Solver from 'altcha/workers/pbkdf2?worker';

const WAITING = 'wait'; // AltchaChallenge::WAITING
const EARLY = 30_000; // renewed this long before it runs out
const REST = 30_000; // after a failure, before another try
const GIVE_UP = 60_000; // the longest one solving may take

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

/** Gets an answer for `address` into `field` unless a good one is there or on its way. Never rejects. */
export async function prepare(field, address) {
    const state = states.get(field) ?? { until: 0, busy: false };
    states.set(field, state);
    const asked = Date.now();
    if (state.busy || asked < state.until) {
        return;
    }
    state.busy = true;
    if (!field.value) {
        put(field, WAITING);
    }
    try {
        const reply = await fetch(address, { credentials: 'omit', cache: 'no-store', headers: { Accept: 'application/json' } });
        if (!reply.ok) {
            throw new Error();
        }
        const { ttl, ...challenge } = await reply.json();
        const solution = await solve(challenge);
        state.until = asked + ttl * 1000 - EARLY;
        put(field, btoa(JSON.stringify({ challenge, solution })));
    } catch {
        state.until = Date.now() + REST;
        if (field.value === WAITING) {
            put(field, '');
        }
    }
    state.busy = false;
}

/** The answer in `field` was used: drops it. One still being solved was not sent, and stays. */
function spent(field) {
    const state = states.get(field);
    put(field, state?.busy ? WAITING : '');
    if (state) {
        state.until = 0;
    }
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
    return prepare(field, `/_check/contact?form=${form.getAttribute('action').split('/').pop()}`);
}

// A page brought back by the browser's Back button is as it was left: what its forms sent is used up.
addEventListener('pageshow', (e) => {
    if (e.persisted) {
        document.querySelectorAll('input[name="_check"]').forEach(spent);
    }
});

/** The sign-in page and the reset request: the field is in the page, with the address to ask in data-bs-check. */
export function signIn(field) {
    const ready = () => prepare(field, field.dataset.bsCheck);
    for (const type of ['focusin', 'pointerdown', 'input']) {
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
