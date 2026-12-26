// The webhook's signing key on "Tích hợp & Theo dõi" (integrations/webhook-key.blade.php). The page opens with the
// key's last four characters. «Hiện» and «Chép» ask the server for the whole key, which lives in this part's memory
// only: «Ẩn», folding the group, switching the webhook off, a save or a reset, and leaving the page take it out again,
// and an answer that comes after that is dropped.

/** The page's actions after which a shown key is masked again (toggle: the webhook's own switch). */
const MASKS = ['save', 'resetChanges', 'restoreDefaults', 'undoRestore'];

const METHODS = { show: 'showWebhookKey', copy: 'copyWebhookKey', renew: 'renewWebhookKey' };

const DROPPED = { problem: 'dropped' };

window.Alpine.data('bsWebhookKey', (words) => ({
    key: '',
    busy: '', // '' · 'show' · 'copy' · 'renew'
    said: '', // '' · 'copied' · 'renewed' · 'manual'
    problem: '', // '' · 'lost' · 'unsure' · 'wait' · 'plan' · 'none' · 'refused'
    failed: '', // the action «Thử lại» repeats
    ask: null,
    turn: 0,
    why: {},
    stop: null,

    init() {
        this.leave = () => this.clear();
        document.addEventListener('livewire:navigating', this.leave);
        window.addEventListener('pagehide', this.leave);
        this.$watch('open', (group) => {
            if (group !== 'advanced') {
                this.clear();
            }
        });
        // another key came: what was said was about the old one. A renewal nobody answered, or a new address, made it.
        this.$watch('$wire.webhookKeyEnd', (end) => {
            if (this.key.slice(-4) !== end) {
                this.mask();
            }
            const unsure = this.problem === 'unsure';
            if (end) {
                this.problem = this.failed = '';
            }
            if (this.said === 'copied' || (unsure && end)) {
                this.said = unsure ? 'renewed' : '';
            }
        });
        this.stop = this.$wire.$intercept(({ action, onError, onFailure }) => {
            if (MASKS.includes(action.name) || (action.name === 'toggle' && action.params?.[0] === 'webhook')) {
                this.clear();
            }
            if (!Object.values(METHODS).includes(action.name)) {
                return;
            }
            onFailure(() => {
                this.why[action.name] = 'lost';
            });
            // a server that failed, sent no real answer or asks to wait is said under the key, so Livewire's own box
            // stays away; any other refusal (a closed website, a right taken away, an ended session) is the page's own
            onError(({ response, preventDefault }) => {
                const wait = response?.status === 429;
                if (wait || response?.status >= 500 || response?.status < 300) {
                    this.why[action.name] = wait ? 'wait' : 'lost';
                    preventDefault();
                } else {
                    this.why[action.name] = 'dropped';
                    this.clear();
                }
            });
        });
    },

    destroy() {
        document.removeEventListener('livewire:navigating', this.leave);
        window.removeEventListener('pagehide', this.leave);
        this.stop?.();
        this.clear();
        this.turn++;
    },

    text() {
        return this.key || words.masked + this.$wire.webhookKeyEnd;
    },

    say() {
        return this.key ? words.fullSay : words.maskedSay.replace(':end', this.$wire.webhookKeyEnd);
    },

    // The sentence for the screen reader's line; the same one stands in the box that shows it.
    news() {
        return words.news[this.said] || '';
    },

    // Masks the key and drops an answer still on its way (a renewal goes on: its key has changed).
    clear() {
        if (this.busy !== 'renew') {
            this.busy = '';
            this.turn++;
        }
        this.mask();
    },

    // «Ẩn»: a copy still on its way goes on. The text is written at once, not with Alpine's next update:
    // Livewire copies the page for the Back button right after.
    mask() {
        const shown = this.key !== '';
        this.key = '';
        if (this.said === 'manual') {
            this.said = '';
        }
        this.forget();
        if (shown && this.$refs.code) {
            this.$refs.code.textContent = this.text();
            this.$refs.say.textContent = this.say();
        }
    },

    // Livewire keeps the last answer on the component until the next one: the key goes from there too.
    forget() {
        const effects = this.$wire.__instance?.effects;
        if (effects) {
            delete effects.returns;
        }
    },

    start(kind) {
        this.said = this.problem = this.failed = '';
        this.busy = kind;

        return ++this.turn;
    },

    // The server's answer; a lost or refused call and a dropped answer come back as a problem too.
    async call(kind, turn) {
        const name = METHODS[kind];
        let answer;
        this.why[name] = 'lost';
        try {
            answer = await this.$wire[name]();
        } catch {
            answer = { problem: this.why[name] };
        }
        this.forget();

        return turn === this.turn ? answer || { problem: 'lost' } : DROPPED;
    },

    // Whether the answer brought what was asked; else says why.
    took(kind, answer) {
        if (!answer.problem) {
            return true;
        }
        if (answer !== DROPPED) {
            this.busy = '';
            if (answer.problem !== 'dropped') {
                // the old key may have stopped although the answer never came
                this.problem = kind === 'renew' && answer.problem === 'lost' ? 'unsure' : answer.problem;
                this.failed = kind;
            }
        }

        return false;
    },

    async show() {
        if (this.busy) {
            return;
        }
        const answer = await this.call('show', this.start('show'));
        if (this.took('show', answer)) {
            this.busy = '';
            this.key = answer.key;
        }
    },

    async copy() {
        if (this.busy) {
            return;
        }
        const turn = this.start('copy');
        const asked = this.call('copy', turn);
        // begun inside the press, with the key still to come: after a wait Safari no longer allows it
        const written = this.write(asked);
        const answer = await asked;
        if (!this.took('copy', answer)) {
            return;
        }
        let ok = await written;
        if (!ok && turn === this.turn) {
            ok = await this.writeText(answer.key);
        }
        if (turn !== this.turn) {
            return;
        }
        this.busy = '';
        if (ok) {
            this.said = 'copied';

            return;
        }
        if (!this.key) {
            this.problem = 'refused'; // only «Hiện» brings the key onto the screen
            return;
        }
        this.key = answer.key;
        this.said = 'manual';
        this.$nextTick(() => {
            if (this.key) {
                window.getSelection().selectAllChildren(this.$refs.code);
            }
        });
    },

    async write(asked) {
        const blob = asked.then((answer) => {
            if (answer.problem) {
                throw new Error('no key');
            }

            return new Blob([answer.key], { type: 'text/plain' });
        });
        blob.catch(() => {});
        try {
            await navigator.clipboard.write([new window.ClipboardItem({ 'text/plain': blob })]);

            return true;
        } catch {
            return false;
        }
    },

    async writeText(key) {
        try {
            await navigator.clipboard.writeText(key);

            return true;
        } catch {
            return false;
        }
    },

    question() {
        if (!this.busy) {
            this.ask = { ...words.question };
        }
    },

    // «Hủy», Escape and the backdrop. The dialog needs a call here: its Escape line cannot hold an assignment.
    keep() {
        this.ask = null;
    },

    async renew() {
        if (this.busy) {
            return;
        }
        this.ask = null;
        this.clear();
        const answer = await this.call('renew', this.start('renew'));
        if (this.took('renew', answer)) {
            this.busy = '';
            this.said = 'renewed';
        }
    },

    // «Thử lại» goes with its line, so the focus moves to the button of the same action first.
    again() {
        const kind = this.failed;
        if (!kind || this.busy) {
            return;
        }
        this.$refs[kind]?.focus();
        this[kind]();
    },
}));
