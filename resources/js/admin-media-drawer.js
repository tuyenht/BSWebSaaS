// The media library's file detail drawer (partials/media-library-drawer.blade.php, design board 12),
// Alpine.data 'bsMediaDrawer', started by the shared lazy loader (admin-lazy.js). The server draws
// one description field and one title field per website language; this part chooses which language
// shows (the chips, «+N» and its list with a search from six languages), and reads the fields as
// they are typed in: each chip's dot (has a description / none yet / the source still missing), the
// line under the chips, the «n/188» counter, the «x/y bản có mô tả» progress, and how many fields
// differ from what is stored (data-orig), told to the footer as the window event 'mdrw-dirty'.
// After «Lưu» the server's 'media-detail-saved' names the first language in error, which then
// shows with its field focused. «Dịch» fills the empty languages of the form (admin-ai-fill.js). «Sao chép» copies the file address; the toast is the page's.
// «Thay tệp» is the part 'bsMediaReplace', beside the panel (its dialog must not be trapped in it).
import { aiFill } from './admin-ai-fill.js';
import { shrinkPicture, sizeLimit } from './media-shrink.js';
import { presign } from './media-upload-pipeline.js';

/**
 * @param {{ source: string, names: Record<string, string>, few: boolean, near: number, w: Record<string, string>, ai: object | null }} cfg
 *   the source language, the website languages' names by code (source first), whether every chip
 *   shows (three languages or fewer), the recommended description length, the words the part writes,
 *   and «Dịch» as aiFill() takes it (null: not offered).
 */
export function mediaDrawer(cfg) {
    let copyTimer = null;

    return {
        ...aiFill(cfg.ai),
        lang: cfg.source,
        source: cfg.source,
        names: cfg.names,
        w: cfg.w,
        few: cfg.few,
        // past this many characters the «n/188» counter turns to the warning colour, and the
        // field's status line says so once (the counter itself is not announced on every key)
        near: cfg.near,
        open: false,
        q: '',
        filled: {},
        count: 0,
        copied: false,

        init() {
            this.aiStart();
            this.scan();
            setTimeout(() => this.scan(), 0); // after Livewire has filled the wire:model fields
        },

        destroy() {
            clearTimeout(copyTimer);
            this.aiEnd();
        },

        field(c) {
            return this.$root.querySelector('textarea[data-lang="' + String(c).replace(/[^a-zA-Z0-9-]/g, '') + '"]');
        },

        scan() {
            const changed = Array.from(this.$root.querySelectorAll('[data-orig]')).filter((e) => e.value.trim() !== e.dataset.orig).length;
            const st = {};
            this.$root.querySelectorAll('textarea[data-lang]').forEach((e) => {
                st[e.dataset.lang] = e.value.trim() !== '';
            });
            this.filled = st;
            const cur = this.field(this.lang);
            this.count = cur ? cur.value.length : 0;
            window.dispatchEvent(new window.CustomEvent('mdrw-dirty', { detail: changed }));
        },

        st(c) {
            if (this.filled[c]) {
                return this.aiFresh(c) ? 'ai' : 'full';
            }

            return c === this.source ? 'miss' : 'empty';
        },

        /** The shared language dot's kind (.lb-dot): green, just translated by AI, being translated, warning (the source missing) or dashed. */
        dot(c) {
            return this.aiWait.includes(c) ? 'busy' : { full: 'full', ai: 'ai', miss: 'partial', empty: 'empty' }[this.st(c)];
        },

        tip(c) {
            return this.names[c] + ' — ' + this.w[this.st(c)] + (c === this.source ? ' · ' + this.w.tipSrc : '');
        },

        sub(c) {
            return this.w[this.st(c)] + (c === this.source ? ' · ' + this.w.src : '');
        },

        /** With more than three languages only the source and the open one have a chip; «+N» lists the rest. */
        shown(c) {
            return this.few || c === this.source || c === this.lang;
        },

        more() {
            return Object.keys(this.names).filter((c) => !this.shown(c)).length;
        },

        match(c) {
            const q = this.q.trim().toLowerCase();

            return !q || this.names[c].toLowerCase().includes(q) || c.toLowerCase().includes(q);
        },

        anyMatch() {
            return Object.keys(this.names).some((c) => this.match(c));
        },

        progress() {
            const all = Object.keys(this.names);

            return this.w.progress.replace(':x', String(all.filter((c) => this.filled[c]).length)).replace(':y', String(all.length));
        },

        tone() {
            if (this.lang === this.source) {
                return 'src';
            }

            return { full: 'full', ai: 'ai' }[this.st(this.lang)] || 'warn';
        },

        line() {
            if (this.lang === this.source) {
                return this.w.lineSource;
            }

            return { full: this.w.lineFull, ai: this.w.lineAi, empty: this.w.lineEmpty }[this.st(this.lang)].split(':name').join(this.names[this.lang]);
        },

        toggle() {
            this.open = !this.open;
            if (this.open) {
                this.$nextTick(() => {
                    const first = this.$refs.pop && this.$refs.pop.querySelector('input, button');
                    if (first) {
                        first.focus();
                    }
                });
            }
        },

        /** Esc inside the chips closes their list first; the drawer closes on the next one. */
        esc(e) {
            if (!this.open) {
                return;
            }
            e.stopPropagation();
            e.preventDefault();
            this.open = false;
            if (this.$refs.more) {
                this.$refs.more.focus();
            }
        },

        pick(c, focus) {
            this.lang = c;
            this.open = false;
            this.q = '';
            this.$nextTick(() => {
                this.scan();
                const f = focus ? this.field(c) : null;
                if (f) {
                    f.focus();
                }
            });
        },

        /** The server's answer to «Lưu» (after its redraw): recount, and show the language in error. */
        saved(e) {
            if (e && e.detail && e.detail.ok) {
                this.aiSaved();
            }
            setTimeout(() => {
                this.scan();
                const l = e && e.detail ? e.detail.lang : '';
                if (l && this.names[l]) {
                    this.pick(l, true);
                }
            }, 0);
        },

        copy() {
            const input = this.$refs.url;
            const done = (ok) => {
                if (ok) {
                    this.copied = true;
                    clearTimeout(copyTimer);
                    copyTimer = setTimeout(() => {
                        this.copied = false;
                    }, 2000);
                } else if (input) {
                    input.select(); // the address stays chosen, ready for Ctrl+C
                }
                this.$wire.copiedUrl(ok);
            };
            try {
                window.navigator.clipboard.writeText(input ? input.value : '').then(() => done(true), () => done(false));
            } catch {
                done(false);
            }
        },
    };
}

/**
 * «Thay tệp»: the question, then the file chooser (opened inside the click that answered it, as
 * browsers ask), then the upload of the chosen file (a large picture made smaller first, its type
 * kept) straight to storage, and the server's
 * replaceDetail, which checks everything again and says how it went. The part lives as long as its
 * file's drawer: closing the drawer stops the upload, and nothing is replaced.
 *
 * @param {{ ulid: string, presign: string, types: string[], max: number, ok: string, held: string }} cfg
 *   the open file, the presign address, the types its group takes, the size limit, the word of the
 *   question's button (its title comes with the event: the name may change with the file), and the
 *   sentence about places that hold the address as plain text, counted when the question opens.
 */
export function mediaReplace(cfg) {
    let abort = null;
    let wire = null; // the page's own: $wire finds nothing once this part is off the page
    let sent = false; // the server has been asked: the answer is its own toast

    return {
        ask: null,
        held: '',

        init() {
            wire = window.Livewire.find(this.$wire.$id);
        },

        destroy() {
            if (abort) {
                abort.abort();
                abort = null;
                this.busy(false);
                if (!sent) {
                    wire.replaceFailed('replace_gone');
                }
            }
        },

        show(title) {
            if (!abort) {
                this.ask = { title, ok: cfg.ok };
                this.held = '';
                wire.replaceHeld(cfg.ulid).then((n) => {
                    if (n > 0) {
                        this.held = cfg.held.replace(':n', n < 50 ? n : '50+');
                    } else if (n < 0 && this.ask) {
                        this.close();
                        wire.replaceFailed('replace_held');
                    }
                }, () => {});
            }
        },

        close() {
            this.ask = null;
        },

        choose() {
            this.$refs.file.value = ''; // the same file again is a new choice
            this.$refs.file.click();
            this.close();
        },

        async send(picked) {
            if (!picked || abort) {
                return;
            }
            if (!cfg.types.includes(picked.type)) {
                wire.replaceFailed('replace_group');

                return;
            }
            if (picked.size > sizeLimit(picked, cfg.max)) {
                wire.replaceFailed('too_large');

                return;
            }
            const mine = new window.AbortController();
            abort = mine;
            sent = false;
            this.busy(true);
            let file = picked;
            try {
                ({ file } = await shrinkPicture(picked, { maxBytes: cfg.max, keepType: true, wanted: () => abort === mine }));
                if (abort !== mine) {
                    return; // closed meanwhile
                }
                if (file.size > cfg.max) {
                    throw Object.assign(new Error('still too large'), { reason: 'too_large' });
                }
                const { url, headers, tempKey } = await presign(cfg.presign, file, { replaces: cfg.ulid }, mine.signal);
                const put = await fetch(url, { method: 'PUT', headers, body: file, signal: mine.signal });
                if (!put.ok) {
                    throw new Error('put ' + put.status);
                }
                if (abort !== mine) {
                    return; // closed at the very end of the upload
                }
                sent = true;
                await wire.replaceDetail(cfg.ulid, tempKey);
            } catch (e) {
                if (abort === mine) {
                    wire.replaceFailed(e && typeof e.reason === 'string' ? e.reason : 'unexpected', file.size);
                }
            } finally {
                if (abort === mine) {
                    this.ended();
                }
            }
        },

        ended() {
            abort = null;
            this.busy(false);
        },

        busy(on) {
            window.dispatchEvent(new window.CustomEvent('mdrw-replacing', { detail: on }));
        },
    };
}

if (typeof window !== 'undefined' && window.Alpine) {
    window.Alpine.data('bsMediaReplace', mediaReplace);
    window.Alpine.data('bsMediaDrawer', mediaDrawer);
}
