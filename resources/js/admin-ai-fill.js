// «Dịch sang N ngôn ngữ» / «Dịch bản X» of an editor that keeps every language of an item in one form
// until «Lưu» (partials/ai-form-fill.blade.php, Livewire\Concerns\FillsFormWithAi): the part an editor's
// own Alpine part takes in with a spread (the media library's drawer, admin-media-drawer.js; the category
// panel, admin-categories.js).
//
// The boxes are the fields marked data-ai-box (its key) and data-ai-lang (its language), read by aiTexts() and
// written by aiWrite(); a host that keeps its texts elsewhere has its own two. `ai.main` is the box a
// language's state follows. A run asks the server for one language after another, and each answer
// goes only into boxes still empty, as if typed (an `input` event), so the form, its counters and «Lưu»
// follow. While a run lasts, the source's boxes and those still to come are read-only (aiHeld), so what
// is charged is what lands in the form. Nothing is saved here. A language somebody else filled meanwhile is
// said and passed over; any other refusal ends the run. While the person is asked whether to leave the form
// ('bs-unsaved-question') no further language is asked; staying goes on, leaving ends it. A host whose form
// closes while its part stays on the page says so with aiDrop().
//
// The host has `lang`, `source`, `names` (by code) and `filled` (by code, a new object at each reading
// of the fields, which is what makes the estimate follow what is typed).

const ONE_BY_ONE = /([\p{Script=Han}\p{Script=Hiragana}\p{Script=Katakana}\p{Script=Yi}\uFF21-\uFF3A\uFF41-\uFF5A\uFF10-\uFF19])/gu;
const NO_SPACES = /[\p{Script=Thai}\p{Script=Lao}\p{Script=Khmer}\p{Script=Myanmar}\p{Script=Tibetan}\p{Script=Javanese}\p{Script=Balinese}\p{Script=Tai_Viet}\p{Script=Tai_Tham}]+/gu;

/** The words a list of plain texts counts, as the server counts them (AiWordQuota::words); an estimate for the tips. */
export function aiWords(texts) {
    let count = 0;
    let length = 0;
    for (const text of texts) {
        length += Array.from(text).length;
        const parts = text
            .replace(ONE_BY_ONE, ' $1 ')
            .replace(NO_SPACES, (run) => ' ' + 'w '.repeat(Math.ceil(Array.from(run).length / 4)))
            .split(/[\s\u200B\u2060]+/u)
            .filter(Boolean);
        if (parts.length) {
            count += Math.max(1, parts.filter((p) => /[\p{L}\p{N}\p{So}]/u.test(p)).reduce((n, p) => n + Math.ceil(Array.from(p).length / 24), 0));
        }
    }

    return Math.max(count, Math.ceil(length / 16));
}

const num = (n) => String(n).replace(/\B(?=(\d{3})+(?!\d))/g, '.');
const put = (text, values) => Object.entries(values).reduce((s, [k, v]) => s.split(':' + k).join(String(v)), text);

/**
 * @param {{ item?: string, main: string, on: boolean, locked: boolean, lockMark?: string, left: number, lots?: number, per?: number, w: Record<string, string> } | null} ai
 *   the open item (or the host's own aiItem()), the main box's key, what the server drew
 *   (FillsFormWithAi::aiFormBar), the bought words among those left, the words one item takes (14 unless given) and the words; null when the
 *   editor offers no translation.
 */
export function aiFill(ai) {
    let wire = null; // the page's own: $wire finds nothing once this part is off the page
    let gone = false;
    let leaving = false;
    let asked = false;
    let wake = () => {};
    let run = null; // the run going on: another one, or null, once its form was closed
    let landed = Promise.resolve(); // the language asked last, once its texts are in the form
    const question = (e) => {
        asked = e.detail === 'ask';
        leaving = leaving || e.detail === 'leave';
        wake();
    };
    const toast = (text, more = {}) => document.dispatchEvent(new window.CustomEvent('bs-toast', { detail: { text, ...more } }));

    return {
        aiLeft: ai ? ai.left : 0,
        aiBusy: false,
        /** the languages of the run still to come, the one being translated first */
        aiWait: [],
        /** the main text the AI gave, by language: that language is «AI vừa dịch» while the box still holds it */
        aiMade: {},

        aiStart() {
            wire = ai ? window.Livewire.find(this.$wire.$id) : null;
            window.addEventListener('bs-unsaved-question', question);
        },

        aiEnd() {
            gone = true;
            window.removeEventListener('bs-unsaved-question', question);
            wake();
        },

        /** The boxes of a language by key. */
        aiBoxes(code) {
            const boxes = {};
            this.$root.querySelectorAll('[data-ai-box]').forEach((e) => {
                if (e.dataset.aiLang === code) {
                    boxes[e.dataset.aiBox] = e;
                }
            });

            return boxes;
        },

        /** The texts of a language in the form, by box. */
        aiTexts(code) {
            return Object.fromEntries(Object.entries(this.aiBoxes(code)).map(([key, box]) => [key, box.value]));
        },

        /** Put a text in a box, as if typed. */
        aiWrite(code, key, text) {
            const box = this.aiBoxes(code)[key];
            box.value = text;
            box.dispatchEvent(new window.Event('input', { bubbles: true }));
        },

        /** What the server is told of the open item. */
        aiItem() {
            return ai.item;
        },

        aiFresh(code) {
            return this.filled[code] && this.aiMade[code] !== undefined && this.aiTexts(code)[ai.main].trim() === this.aiMade[code];
        },

        /** The person saved: nothing in the form is «chưa kiểm» any more. */
        aiSaved() {
            this.aiMade = {};
        },

        /** The form was closed: a run for it ends without a word, and what it still gets goes nowhere. */
        aiDrop() {
            run = null;
            asked = false;
            this.aiMade = {};
            this.aiWait = [];
            if (this.aiBusy) {
                this.aiWorking(false);
            }
            wake();
        },

        /** Settled once the language being translated is in the form (at once when there is none). */
        aiLanded() {
            return landed;
        },

        aiHeld(code) {
            return this.aiBusy && (code === this.source || this.aiWait.includes(code));
        },

        aiTargets() {
            const codes = this.lang === this.source ? Object.keys(this.names).filter((c) => c !== this.source) : [this.lang];

            return codes.filter((c) => !this.filled[c]);
        },

        aiCost() {
            const from = this.aiTexts(this.source);

            return this.aiTargets().reduce((n, code) => {
                const to = this.aiTexts(code);
                const texts = Object.keys(from).filter((k) => to[k] !== undefined && !to[k].trim()).map((k) => from[k].trim().replace(/\s+/g, ' ')).filter(Boolean);

                return n + aiWords([...new Set(texts)]);
            }, 0);
        },

        aiLabel() {
            return this.lang === this.source
                ? put(ai.w.toMany, { count: Object.keys(this.names).length - 1 })
                : put(ai.w.toOne, { lang: this.names[this.lang] });
        },

        /** Why the button is off, or ''. */
        aiWhy() {
            if (!ai.on) {
                return ai.w.off;
            }
            if (!this.filled[this.source]) {
                return ai.w.need;
            }
            if (!this.aiTargets().length) {
                return ai.w.full;
            }
            const words = this.aiCost();

            return words > this.aiLeft ? put(ai.w.short, { words: num(words), left: num(this.aiLeft) }) : '';
        },

        aiTip() {
            if (this.aiBusy) {
                return ai.w.busy;
            }
            const words = this.aiCost();

            return this.aiWhy() || put(ai.w.tip, { words: num(words), count: this.aiTargets().length, rest: num(this.aiLeft - words) });
        },

        aiQuota() {
            return this.aiLeft > 0 ? put(ai.w.quota, { left: num(this.aiLeft) }) : ai.w.quotaOut;
        },

        aiQuotaTip() {
            // the month's allowance pays first (AiWordQuota), so bought words go down only once it is used up
            const lots = Math.min(ai.lots || 0, this.aiLeft);
            return put(ai.w.quotaTip, { left: num(this.aiLeft), lots: num(lots), count: num(Math.floor(this.aiLeft / (ai.per || 14))) });
        },

        async aiRun() {
            if (this.aiBusy) {
                return;
            }
            const why = this.aiWhy();
            if (why) {
                toast(why);

                return;
            }
            const queue = this.aiTargets();
            const notes = [];
            let done = 0;
            let words = 0;
            let error = '';
            leaving = false;
            const mine = {};
            run = mine;
            const over = () => gone || run !== mine;
            this.aiWorking(true);
            while (queue.length && !error && !leaving) {
                if (asked) {
                    await new Promise((go) => {
                        wake = go;
                    });
                    if (over()) {
                        return;
                    }
                    continue;
                }
                this.aiWait = [...queue];
                const code = queue.shift();
                const asking = this.aiAsk(code, [...queue], over);
                landed = asking;
                const answer = await asking;
                if (over()) {
                    return;
                }
                if (answer && answer.ok) {
                    done++;
                    words += answer.words;
                    notes.push(...answer.lines);
                } else if (answer && answer.tone === 'warn') {
                    notes.push(answer.message); // this language only
                } else {
                    error = (answer && answer.message) || ai.w.failed;
                }
            }
            this.aiWait = [];
            this.aiWorking(false);
            if (leaving) {
                return; // the form was saved or dropped by choice: that is what is said now
            }
            const said = [...(done ? [put(ai.w.done, { count: done, words: num(words) })] : []), ...notes, ...(error ? [error] : [])].join(' ');
            // something to read again or to do stays until it is closed
            const stay = { stay: true, close: ai.w.close };
            toast(said, error ? { icon: 'error', ...stay } : !notes.length ? {} : done ? stay : { icon: 'error', ...stay });
        },

        /** One language: asked, and its texts put in the form if that is still open. Null when the request failed. */
        async aiAsk(code, after, over) {
            let answer = null;
            try {
                answer = await wire.aiFill(this.aiItem(), code, after);
            } catch {
                // the request failed: said by the run in plain words
            }
            if (!gone && answer && answer.ok) {
                this.aiLeft = answer.left;
                if (!over()) {
                    this.aiPut(code, answer.texts);
                }
            }

            return answer;
        },

        aiWorking(on) {
            this.aiBusy = on;
            window.dispatchEvent(new window.CustomEvent('bs-ai-fill', { detail: on }));
        },

        aiPut(code, texts) {
            const now = this.aiTexts(code);
            Object.entries(texts).forEach(([key, text]) => {
                if (now[key] === undefined || now[key].trim()) {
                    return;
                }
                if (key === ai.main) {
                    this.aiMade = { ...this.aiMade, [code]: text };
                }
                this.aiWrite(code, key, text);
            });
        },

        aiLocked() {
            // a refusal: the lock's mark, and it stays until closed, as in the editors' language bar
            toast(ai.w.locked, { icon: ai.lockMark, stay: true, close: ai.w.close });
        },
    };
}
