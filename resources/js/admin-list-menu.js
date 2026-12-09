// The row menus of a long list, built on their first opening from parts sent once per list
// (App\Modules\Admin\Support\ListMenuKit). A row's menu is an empty
// <template x-if="(open && window.bsListMenu.build($el)) || $el._lmBuilt" data-lm='[kit, panel, [parts], {words}]'>;
// build() fills it with the panel, the row's parts in order and the row's words, then Alpine's x-if
// draws it as before. The kit (<template data-lm-kit>) sits in the same Livewire component.
//
// Which parts a row has was decided by the server from the row's own rights; this only copies them.
// A word stands in a part as U+E000, its number, a mark, U+E001; the mark says how the word was
// written there: "/" as HTML text or attribute (escaped as Blade's e() does), "\/" inside a JavaScript
// string (as Laravel's Js::from writes a string), "\\\/" inside the JSON text of a JSON.parse('…')
// (Js::from of an array: the word written twice over).

const MARK = '<!--lm-->';
const SLOT = /\uE000(\d+)(\/|\\\/|\\\\\\\/)\uE001/g;

/** As PHP's htmlspecialchars(ENT_QUOTES | ENT_SUBSTITUTE), Blade's e(). */
export function html(word) {
    return word.replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' })[c]);
}

/**
 * A word inside a JavaScript string as Js::from() writes it (json_encode with the HEX flags, unicode
 * kept), without the quotes: JSON's own escapes, then the ones PHP adds (", /, <, >, &, ', U+2028/9).
 */
export function js(word) {
    return JSON.stringify(word).slice(1, -1).replace(/\\.|[\/<>&'\u2028\u2029]/g, (m) =>
        m === '\\"' ? '\\u0022' : m.length > 1 ? m : m === '/' ? '\\/' : '\\u' + m.charCodeAt(0).toString(16).toUpperCase().padStart(4, '0'));
}

/** Puts a row's words into a part's markup, each written as where it stands. */
export function fill(markup, words) {
    return markup.replace(SLOT, (_, i, mark) => {
        const word = String(words[i] ?? '');
        if (mark === '/') {
            return html(word);
        }

        return mark === '\\/' ? js(word) : js(js(word));
    });
}

/** A row's menu: the panel with its parts where the panel marks them, then the row's words. */
export function assemble(panel, parts, words) {
    return fill(panel.replace(MARK, () => parts.join('')), words);
}

/** Fills a row's menu template on its first opening; true, for the x-if that called it. */
export function build(tpl) {
    if (!tpl._lmBuilt) {
        const [name, panel, ids, words] = JSON.parse(tpl.getAttribute('data-lm'));
        const kit = [...(tpl.closest('[wire\\:id]') ?? document).querySelectorAll('template[data-lm-kit]')].find((k) => k.getAttribute('data-lm-kit') === name);
        const part = (id) => kit.content.querySelector(`template[data-lmp="${id}"]`).innerHTML;
        tpl.innerHTML = assemble(part(panel), ids.map(part), words);
        tpl._lmBuilt = true;
    }

    return true;
}

/**
 * A long list's ⋮ (<x-bs-admin::list.actions :kit>): the state and handlers each row's ⋮ wrote out
 * in full before, word for word, registered once: the ⋮ calls toggle($el), the row's box close(false)
 * on a click outside, close(true) on Esc and resized().
 */
export function listMore() {
    return {
        open: false,
        up: false,
        sheet: false,
        was: '',
        lock(on) {
            const de = document.documentElement.style;
            if (on) {
                this.was = de.overflow;
                de.overflow = 'hidden';
            } else {
                de.overflow = this.was;
            }
            this.sheet = on;
        },
        close(back) {
            this.open = false;
            this.sheet && this.lock(false);
            if (back) {
                this.$refs.more.focus();
            }
        },
        destroy() {
            this.sheet && this.lock(false);
        },
        toggle(button) {
            this.up = window.innerHeight - button.getBoundingClientRect().bottom < 300;
            this.open = !this.open;
            this.sheet && this.lock(false);
            this.open && this.$nextTick(() => {
                getComputedStyle(this.$refs.menu).getPropertyValue('--list-sheet').trim() === '1' && this.lock(true);
                window.bsMenu.move(this.$refs.menu, 'first');
            });
        },
        resized() {
            this.sheet && this.$refs.menu && getComputedStyle(this.$refs.menu).getPropertyValue('--list-sheet').trim() !== '1' && this.lock(false);
        },
    };
}

/**
 * A row's status pill menu on the posts and pages list (entries/index.blade.php), registered once
 * like the ⋮: the pill calls toggle($el), the box esc($event) on Esc.
 */
export function listPill() {
    return {
        open: false,
        up: false,
        close(back) {
            this.open = false;
            if (back) {
                this.$refs.pill.focus();
            }
        },
        esc(event) {
            if (this.open) {
                event.stopPropagation();
                this.close(true);
            }
        },
        toggle(pill) {
            this.up = window.innerHeight - pill.getBoundingClientRect().bottom < 280;
            this.open = !this.open;
            this.open && this.$nextTick(() => this.$focus.within(this.$refs.menu).first());
        },
    };
}

window.bsListMenu = { build };
document.addEventListener('alpine:init', () => {
    window.Alpine.data('bsListMore', listMore);
    window.Alpine.data('bsListPill', listPill);
});
