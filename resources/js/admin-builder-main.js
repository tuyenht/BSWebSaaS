// The bar's main button of the full-screen page builder (board 27: «Cập nhật», «Vẫn đăng»), mixed into
// 'bsBuilder' (admin-builder.js). It runs the editor's own main action and stays in the builder: the
// block chosen, the page's scroll and the steps of «Hoàn tác» are kept. The server says which action and
// which words (Editor::builderMain); nothing about who may publish is decided here. With items to look at
// («nên xem») a press that would put the page on the website asks once more: for ten seconds the button
// reads «Vẫn đăng», then it goes back. The ten seconds guard the second press only; nothing is lost when
// they end. Errors are left to the editor, which refuses and names them.

/** How long «Vẫn đăng» stays, and how soon after it shows a press is still the first one (a double press). */
export const ARM = 10000;
export const ARM_REST = 700;

export function mainParts() {
    let timer = null;

    return {
        armed: false,
        armedAt: 0,

        // the items to look at before this press puts the page on the website (0: nothing to ask)
        lookCount() {
            const n = Number.parseInt(this.$refs.live?.dataset.pbAsk ?? '0', 10);

            return Number.isNaN(n) ? 0 : n;
        },

        arm(n) {
            clearTimeout(timer);
            this.armed = true;
            this.armedAt = Date.now();
            this.tab = 'outline';
            this.toast = { text: this.say('arm_toast', { n }), tone: 'info', seq: ++this.toastSeq };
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
            this.armed = false;
        },

        async runMain() {
            if (this.busy || (this.armed && Date.now() - this.armedAt < ARM_REST)) {
                return;
            }
            const was = document.activeElement;
            const agreed = this.armed;
            this.busy = true;
            let sent = false;
            try {
                // what is still being typed first, so the check before publishing is of the page as it is now
                this.pv?.flush();
                await this.flush();
                const action = this.$refs.live?.dataset.pbMain ?? '';
                const looks = this.lookCount();
                if (action === '') {
                    return;
                }
                if (looks > 0 && !agreed) {
                    this.arm(looks);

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
