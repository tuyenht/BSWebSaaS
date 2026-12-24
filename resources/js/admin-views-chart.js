// «Lượt xem website» on the overview screen (views-chart.blade.php), two Alpine parts started by the
// shared lazy loader (admin-lazy.js). The server draws the whole chart; bsViewsChart only decides, from
// the widths on screen, whether every column shows its figure and which days are written under them, and
// decides again when the card or the text size changes. bsViewsDays is the «Chọn ngày» box: a missing
// day or the wrong order is said at once, and the server checks the days again and answers with the hint
// to show. It also says so when a range button, «Thử lại» or «Áp dụng» of the card gets no answer.

/** Every figure fits over its own column (34px at most) with a hair to spare. */
export function figuresFit(widths, column) {
    return widths.every((w) => w <= Math.min(34, column) - 0.25);
}

/**
 * Which days are written: the first, the last, and evenly between them as many as stand 6px apart.
 * `lefts` are the left edges of the days' boxes, each `width` wide; `pitch` is one column and its gap.
 */
export function daysShown(lefts, width, pitch) {
    const last = lefts.length - 1;
    if (last < 1) {
        return [0];
    }
    const room = width + 6;
    const step = Math.max(1, Math.ceil(room / pitch));
    const shown = [0];
    let before = lefts[0];
    for (let i = step; i < last; i += step) {
        if (lefts[i] >= before + room && lefts[i] + room <= lefts[last]) {
            shown.push(i);
            before = lefts[i];
        }
    }

    return [...shown, last];
}

/** How far a figure moves sideways to stay between the plot's two edges. */
export function keepInside(left, width, plot) {
    return Math.min(0, plot - (left + width)) || Math.max(0, -left);
}

export function bsViewsChart() {
    return {
        watch: null,
        init() {
            const root = this.$el;
            const plot = root.querySelector('[data-plot]');
            const columns = [...plot.querySelectorAll('[data-col]')];
            const figures = [...plot.querySelectorAll('[data-fig]')];
            const days = [...root.querySelectorAll('[data-day]')];
            const fit = () => {
                if (!plot.clientWidth) {
                    return; // hidden while another range loads
                }
                const edge = plot.getBoundingClientRect().left;
                const at = columns.map((el) => el.getBoundingClientRect());
                const all = 'each' in root.dataset && figuresFit(figures.map((el) => el.getBoundingClientRect().width), at[0].width);
                root.dataset.all = all ? '1' : '0';
                figures.forEach((el) => {
                    el.style.translate = '';
                    const box = el.getBoundingClientRect();
                    const move = keepInside(box.left - edge, box.width, plot.clientWidth);
                    el.style.translate = move ? `${move}px` : '';
                });
                const shown = daysShown(days.map((el) => el.offsetLeft), days[0].offsetWidth, at.length > 1 ? at[1].left - at[0].left : 1);
                days.forEach((el, i) => el.toggleAttribute('data-on', shown.includes(i)));
            };
            // the plot for the card's width, a figure for the text's size
            this.watch = new ResizeObserver(fit);
            [plot, figures[0]].forEach((el) => this.watch.observe(el));
        },
        destroy() {
            this.watch?.disconnect();
        },
    };
}

export function bsViewsDays() {
    return {
        open: false,
        busy: false,
        from: '',
        to: '',
        err: '',
        // pressed outside: the box lets go of the focus before the press moves it
        away: false,
        stop: null,
        init() {
            this.stop = this.$wire.$intercept(({ action, onError, onFailure }) => {
                const days = action.name === 'applyViewsDays';
                if (!days && action.name !== 'setViewsRange' && !(action.name === 'retry' && action.params?.[0] === 'chart')) {
                    return;
                }
                const say = () => {
                    if (days && this.open) {
                        return; // the box is there to say it: apply() does
                    }
                    const { lost, lostIcon, close } = this.$refs.pop.dataset;
                    window.bsToast?.({ text: lost, icon: lostIcon, stay: true, close });
                };
                onFailure(say);
                onError(({ response, preventDefault }) => {
                    if (response && response.status < 500) {
                        return;
                    }
                    preventDefault();
                    say();
                });
            });
        },
        destroy() {
            this.stop?.();
        },
        toggle() {
            if (!this.open) {
                const { from, to } = this.$refs.pop.dataset;
                Object.assign(this, { from, to, err: '', away: false });
            }
            this.open = !this.open;
        },
        /** Escape, «Hủy» and «Áp dụng»: the focus goes back to «Chọn ngày», once the box has let go of it. */
        close() {
            this.open = false;
            this.$nextTick(() => this.$refs.btn.focus());
        },
        /** A press outside the box leaves the focus where it went; the box's own button opens and closes it. */
        leave(event) {
            if (!this.$refs.btn.contains(event.target)) {
                this.open = false;
            }
        },
        async apply() {
            if (this.busy) {
                return;
            }
            const { both, order, lost } = this.$refs.pop.dataset;
            this.err = !this.from || !this.to ? both : this.from > this.to ? order : '';
            if (this.err) {
                return;
            }
            this.busy = true;
            try {
                this.err = (await this.$wire.applyViewsDays(this.from, this.to)) || '';
                if (!this.err && this.open) {
                    this.close();
                }
            } catch (failed) {
                // no answer or a server error; a refusal or an expired page (4xx) Livewire says itself
                this.err = failed?.status >= 400 && failed.status < 500 ? '' : lost;
            } finally {
                this.busy = false;
            }
        },
    };
}

if (typeof window !== 'undefined' && window.Alpine) {
    window.Alpine.data('bsViewsChart', bsViewsChart);
    window.Alpine.data('bsViewsDays', bsViewsDays);
}
