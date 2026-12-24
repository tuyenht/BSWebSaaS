// The bar's main button of the full-screen page builder (board 27: «Cập nhật», «Vẫn đăng»), mixed into
// 'bsBuilder' (admin-builder.js). It runs the editor's own main action and stays in the builder: the
// block chosen, the page's scroll and the steps of «Hoàn tác» are kept. The server says which action and
// which words (Editor::builderMain); nothing about who may publish is decided here. With items to look at
// («nên xem», or errors the website does not stop at) a press that would put the page on the website asks
// once more: for ten seconds the button reads «Vẫn đăng», then it goes back. The second press agrees to what
// was named and to nothing else: a page changed meanwhile, with other items, asks again. The ten seconds
// guard the second press only; nothing is lost when they end. Errors that stop the publication are left to
// the editor, which refuses and names them.

/** How long «Vẫn đăng» stays, and how soon after it shows, or after a stopped press, a press is still the first one (a double press). */
export const ARM = 10000;
export const ARM_REST = 700;

export function mainParts() {
    let timer = null;
    let asked = null; // what the open question named
    let askedSeq = 0; // its message
    let stoppedAt = -Infinity; // when a press was stopped for words not kept (performance.now(): never set back)

    return {
        armed: false,
        armedAt: 0,

        // the items to name before this press puts the page on the website (0: nothing to ask; null: the
        // page has not been checked yet)
        lookCount() {
            const n = Number.parseInt(this.$refs.live?.dataset.pbAsk ?? '', 10);

            return Number.isNaN(n) ? null : n;
        },

        // what they are, so a second press is known to be about the same ones
        looksAt() {
            const { pbAsk, pbPrint } = this.$refs.live?.dataset ?? {};

            return `${pbAsk}|${pbPrint}`;
        },

        arm() {
            clearTimeout(timer);
            asked = this.looksAt();
            this.armed = true;
            this.armedAt = Date.now();
            this.tab = 'outline';
            askedSeq = ++this.toastSeq;
            this.toast = { text: this.say('arm_toast', { parts: this.$refs.live?.dataset.pbParts ?? '' }), tone: 'info', seq: askedSeq };
            timer = setTimeout(() => {
                if (this.armed) {
                    this.disarm();
                    this.said = '';
                    this.$nextTick(() => {
                        this.said = this.say('arm_off', { button: this.$refs.main?.dataset.pbLabel ?? '' });
                    });
                }
            }, ARM);
        },

        disarm() {
            clearTimeout(timer);
            timer = null;
            asked = null;
            this.armed = false;
            // «Bấm lại trong 10 giây» goes with the question
            if (askedSeq > 0 && this.toast?.seq === askedSeq) {
                this.toast = null;
            }
        },

        // words typed on the page were not kept: the page is not published as if they were. The typing often
        // ends as the button is pressed down, before the click, and other messages may have come over the one
        // that said so: it is said again here, once, and the next press goes on
        unkeptStops() {
            if (this.unkept.size === 0) {
                return false;
            }
            this.disarm();
            this.toast = { text: [...this.unkept.values()].pop(), tone: 'info', seq: ++this.toastSeq };
            this.unkept.clear();
            stoppedAt = performance.now();

            return true;
        },

        // the second half of a double press that was stopped
        justStopped() {
            return performance.now() - stoppedAt < ARM_REST;
        },

        async runMain() {
            if (this.busy || this.justStopped() || (this.armed && Date.now() - this.armedAt < ARM_REST)) {
                return;
            }
            const was = document.activeElement;
            const agreed = this.armed ? asked : null;
            // the time of a press that came is over; every way on from here ends the question or asks anew
            clearTimeout(timer);
            this.busy = true;
            let sent = false;
            try {
                // what is still being typed first, so the check before publishing is of the page as it is now
                this.pv?.flush();
                await this.flush();
                if (this.unkeptStops()) {
                    return;
                }
                if (this.dirty) {
                    // not sent, or typed on while it was: once more, and never a publication without it
                    await this.flush();
                }
                if (this.dirty) {
                    this.disarm();
                    this.lost(this.unsentFor);

                    return;
                }
                const action = this.$refs.live?.dataset.pbMain ?? '';
                if (action === '') {
                    this.disarm();

                    return;
                }
                if (this.lookCount() === null) {
                    // the forms have not come, nor the check that comes with them
                    await this.$wire.openBuilder();
                }
                const looks = this.lookCount();
                if (looks === null) {
                    this.disarm();
                    this.lost();

                    return;
                }
                if (looks > 0 && agreed !== this.looksAt()) {
                    this.arm();

                    return;
                }
                this.disarm();
                await this.$wire[action]();
                sent = true;
                this.track();
            } catch (err) {
                this.disarm();
                this.lost(err);
            } finally {
                this.busy = false;
            }
            if (sent) {
                await this.mainTold();
            }
            this.$nextTick(() => this.focusBack(was));
        },

        // what the editor refused: a field of the builder gets the focus; a sentence about a field of the
        // page behind (its link, its schedule) is said here, where the member is; «Chưa đăng được» lists the
        // errors in «Bố cục»
        async mainTold() {
            if (document.querySelector('[data-entry-refusal]')) {
                this.tab = 'outline';

                return;
            }
            const errors = this.$wire.$errors;
            if (!errors?.any()) {
                return;
            }
            if (this.$root.querySelector('[aria-invalid="true"]:not([disabled])')) {
                await this.toBad(this.$root, this.$refs.main);

                return;
            }
            const first = Object.values(errors.messages() ?? {}).flat()[0];
            if (typeof first === 'string') {
                this.toast = { text: first, tone: 'error', seq: ++this.toastSeq };
            }
        },
    };
}
