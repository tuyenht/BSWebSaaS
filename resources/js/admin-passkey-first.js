// The sign-in card's passkey button and the browser's own offer in the e-mail field (signing in with a
// passkey instead of the password). Lazy part `bsPasskeyFirst` (admin-lazy.js), on the page only where the
// switch is on. `pk` (on, busy, want, msg, tried) belongs to the form around it, which draws it. The server makes
// the options and checks every answer (Livewire\Concerns\PasskeyInsteadOfPassword); it keeps one challenge
// per session, the newest, so one browser request runs at a time: the offer ends before the button's begins,
// and begins again after a try that failed. `node --test tests/js/admin-passkey-first.test.mjs`.
import { FRESH_MS, getPasskey, signalUnknown, supported } from './admin-passkey.js';

/** How long an answer waits for the bot check, as the password form does (partials/turnstile-field). */
const BOT_WAIT_MS = 15_000;

/** The part of the session's life in which the browser's offer is still renewed by itself. */
const SESSION_SHARE = 0.9;

/** Whether the browser can offer passkeys by itself in a field marked `webauthn`. */
async function canOffer(w = globalThis) {
    try {
        return !!(await w.PublicKeyCredential.isConditionalMediationAvailable?.());
    } catch {
        return false;
    }
}

/** The address typed, or null: none, or a text that is no address (the passkey itself says who it is). */
function typedEmail() {
    const field = document.getElementById('email');
    const text = field ? field.value.trim() : '';
    return text !== '' && field.validity.valid ? text : null;
}

/** The bot check's answer; null where the page asks for none, '' when none came in time. */
async function botToken() {
    const box = document.querySelector('.auth-turnstile > .cf-turnstile');
    if (!box) {
        return null;
    }
    const until = Date.now() + BOT_WAIT_MS;
    for (;;) {
        const token = box.querySelector('input[name="cf-turnstile-response"]')?.value || window.bsTurnstileLast || '';
        const lost = document.readyState === 'complete' && !window.turnstile;
        if (token || lost || (Date.now() > until && !window.bsTurnstileAsking)) {
            return token;
        }
        await new Promise((go) => setTimeout(go, 200));
    }
}

/** @param {number} lifetime seconds an idle session lives on the server */
export function bsPasskeyFirst(lifetime) {
    return {
        /** Counts what was begun; what an older turn still waits for is dropped when it comes. */
        turn: 0,
        /** The button's try, or an offer the person took up, is being answered. */
        trying: false,
        /** When the browser's offer began, 0 while there is none. */
        offeredAt: 0,
        /** The open browser request: { ctl, done }. */
        request: null,
        /** The server's pending challenge, still unused: { email, options, at }. */
        held: null,
        /** When the server last answered this page: the session lives on from there. */
        heardAt: performance.timeOrigin,
        field: null,
        onFocus: null,
        /** Ends the listening to the page's own calls. */
        unhook: [],
        init() {
            if (!supported()) {
                this.gone(this.pk.want);
                return;
            }
            this.unhook = [
                this.$wire.$interceptRequest(({ onSuccess }) => onSuccess(() => (this.heardAt = Date.now()))),
                // the form's own error shows again only with a new answer to the form
                this.$wire.$intercept('login', ({ onSuccess }) => onSuccess(() => (this.pk.tried = false))),
            ];
            // an offer whose challenge ran out is made anew when the person comes back to the field
            this.onFocus = () => this.offer();
            this.field = document.getElementById('email');
            this.field?.addEventListener('focus', this.onFocus);
            if (this.pk.want) {
                this.start();
            } else {
                this.offer();
            }
        },
        async start() {
            if (this.trying) {
                return;
            }
            const turn = this.begin();
            try {
                await this.close();
                const got = await this.options(typedEmail());
                if (turn !== this.turn) {
                    return;
                }
                if (got.result !== 'ready') {
                    this.end(got);
                    return;
                }
                const answer = await this.ask(got.options);
                if (turn !== this.turn) {
                    return;
                }
                if (answer.ok) {
                    await this.verify(answer.response, turn);
                } else {
                    this.end({ result: 'cancel' });
                }
            } catch {
                this.lost(turn);
            }
        },
        async offer() {
            if (this.trying || !this.pk.on || (this.offeredAt && Date.now() - this.offeredAt < FRESH_MS)) {
                return;
            }
            if (Date.now() - this.heardAt > lifetime * 1000 * SESSION_SHARE) {
                return; // the session may be over: a call nobody asked for would take the page away while they type
            }
            let turn = ++this.turn;
            this.offeredAt = Date.now();
            try {
                if (!(await canOffer())) {
                    return; // offeredAt stays: a browser that cannot is asked again only much later
                }
                await this.close();
                if (turn !== this.turn) {
                    return;
                }
                const got = await this.options(null);
                if (turn !== this.turn) {
                    return;
                }
                if (got.result !== 'ready') {
                    this.offeredAt = 0;
                    if (got.result === 'switched_off') {
                        this.gone(false, 'switched_off');
                    }
                    return;
                }
                const since = Date.now(); // the browser's own time only, not the server's before it
                const answer = await this.ask(got.options, 'conditional');
                if (turn !== this.turn) {
                    return;
                }
                this.offeredAt = 0;
                if (answer.ok) {
                    turn = this.begin();
                    await this.verify(answer.response, turn);
                } else if (Date.now() - since > 1000) {
                    if (answer.error === 'failed') {
                        this.pk.tried = true;
                        this.pk.msg = 'cancel'; // they picked a passkey and it came to nothing: said like the button's
                    }
                    this.offer(); // closed by the person; one the browser refuses at once waits for the next focus
                }
            } catch {
                this.lost(turn);
            }
        },
        /** The password form was sent: a try still open is let go. */
        stop() {
            if (this.trying) {
                this.turn++;
                this.close();
                this.idle();
            }
        },
        begin() {
            this.trying = true;
            this.offeredAt = 0;
            this.pk.want = false;
            this.pk.busy = this.pk.tried = true;
            this.pk.msg = '';
            return ++this.turn;
        },
        /** Ends the open browser request and waits until it is over: two at once are refused. */
        async close() {
            const open = this.request;
            if (open) {
                open.ctl.abort();
                await open.done;
            }
        },
        /** Options for this address: the ones still unused when they fit, so the prompt opens within the press. */
        async options(email) {
            const held = this.held;
            if (held && held.email === email && Date.now() - held.at < FRESH_MS) {
                return { result: 'ready', options: held.options };
            }
            this.held = null;
            const at = Date.now();
            const got = (await this.$wire.passkeyFirstOptions(email)) ?? { result: '' };
            if (got.result === 'ready') {
                this.held = { email, options: got.options, at };
            }
            return got;
        },
        async ask(options, mediation) {
            const ctl = new AbortController();
            const done = getPasskey(options, { signal: ctl.signal, mediation });
            this.request = { ctl, done };
            const answer = await done;
            if (this.request?.ctl === ctl) {
                this.request = null;
            }
            return answer;
        },
        async verify(response, turn) {
            this.held = null; // the server takes the challenge with the answer
            const token = await botToken();
            if (turn !== this.turn) {
                return;
            }
            if (token !== null) {
                this.$wire.$set('turnstileToken', token, false);
            }
            const got = await this.$wire.passkeyFirstVerify(response);
            if (got?.result === 'removed_key') {
                signalUnknown(got);
            }
            if (turn === this.turn) {
                this.end(got);
            }
        },
        end(got) {
            const result = got?.result ?? '';
            if (result === 'signed_in') {
                return; // the page is on its way to the admin
            }
            this.idle();
            if (result === 'switched_off') {
                this.gone(true, result);
                return;
            }
            this.pk.msg = result === 'removed_key' ? 'refused' : result;
            this.$nextTick(() => {
                if (document.activeElement === document.body) {
                    this.$refs.passkey?.focus(); // it lost the focus while it could not be pressed
                }
            });
            this.offer();
        },
        idle() {
            this.trying = false;
            this.pk.busy = this.pk.want = false;
        },
        /**
         * The button goes away: the focus it has, or lost while it could not be pressed, goes to the password.
         * `why` names the line that tells the person, '' where there is none (a browser without passkeys).
         */
        gone(pressed, why = '') {
            const at = document.activeElement;
            if (at === this.$refs.passkey || (pressed && at === document.body)) {
                document.getElementById('password')?.focus();
            }
            this.pk.on = this.pk.busy = this.pk.want = false;
            this.pk.msg = why;
        },
        /** The call to the server was lost (the admin's own notice says so): the button can be pressed again. */
        lost(turn) {
            if (turn === this.turn) {
                this.offeredAt = 0;
                this.idle();
            }
        },
        destroy() {
            this.turn++;
            this.unhook.forEach((stop) => stop());
            this.field?.removeEventListener('focus', this.onFocus);
            this.close();
        },
    };
}

if (typeof window !== 'undefined' && window.Alpine) {
    window.Alpine.data('bsPasskeyFirst', bsPasskeyFirst);
}
