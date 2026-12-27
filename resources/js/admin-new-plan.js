// The features of a plan the customer puts together (admin::livewire.websites.partials.custom), Alpine.data
// 'bsNewPlan', started by the shared lazy loader (admin-lazy.js). What is ticked shows at once and is sent once the
// customer pauses; until its price is back nobody goes on (`waits`), and an answer to an earlier choice changes
// nothing. With no answer at all it asks again by itself, only while the page is online and looked at; any error
// the server answers with stops it: the page says so (`stuck`) and offers to ask again. `waits` and `stuck` are the
// page's own (create.blade.php), whose button and live line use them.

import '../css/admin-print.css';

const PAUSE = 500;
const AGAIN = 4000;

export function bsNewPlan() {
    return {
        timer: null,
        turn: 0, // counts what was asked for: only the answer to the last one is used
        lost: false, // the last one got no answer

        destroy() {
            this.turn++;
            clearTimeout(this.timer);
            this.waits = this.stuck = false;
        },

        held(key) {
            return this.$wire.choice?.[key] ?? 0;
        },

        counted(el) {
            const of = el.closest('[data-nw-feature]').dataset;

            return `${of.name}: ${this.held(of.nwFeature)}`;
        },

        step(el, by) {
            const of = el.closest('[data-nw-feature]').dataset;
            const n = this.held(of.nwFeature) + by;
            if (n < 0 || n > Number(of.max)) {
                return;
            }
            this.tick(el, n);
            this.say(this.counted(el));
        },

        tick(el, n) {
            this.$wire.choice = { ...this.$wire.choice, [el.closest('[data-nw-feature]').dataset.nwFeature]: n };
            this.price(PAUSE);
        },

        price(after) {
            clearTimeout(this.timer);
            const mine = ++this.turn;
            this.waits = true;
            this.stuck = false;
            this.timer = setTimeout(() => {
                if (this.lost && !reachable()) {
                    return; // again() goes on once it is
                }
                this.lost = false;
                this.$wire.$refresh().then(
                    () => {
                        if (mine === this.turn) {
                            this.waits = false;
                        }
                    },
                    (why) => {
                        if (mine === this.turn) {
                            this.fail(why?.status);
                        }
                    },
                );
            }, after);
        },

        fail(status) {
            if (status) {
                this.stuck = true;
                this.say(this.$refs.lost?.textContent ?? '');

                return;
            }
            this.lost = true;
            this.price(AGAIN);
        },

        // back online, or back on the page
        again() {
            if (this.lost && reachable()) {
                this.price(0);
            }
        },

        // another plan, or back to the plan as it is: what could not be worked out is no longer what is asked for
        mend() {
            if (this.stuck) {
                this.price(0);
            }
        },

        say(words) {
            if (this.$refs.say) {
                this.$refs.say.textContent = words;
            }
        },
    };
}

const reachable = () => navigator.onLine && !document.hidden;

// The payment request of an order (partials.request): the browser prints it, or keeps it as a PDF.
// How it looks on paper (admin-print.css) comes with this script and is there before the button works.
export const bsPrintSheet = () => ({
    print() {
        window.print();
    },
});

if (typeof window !== 'undefined' && window.Alpine) {
    window.Alpine.data('bsNewPlan', bsNewPlan);
    window.Alpine.data('bsPrintSheet', bsPrintSheet);
}
