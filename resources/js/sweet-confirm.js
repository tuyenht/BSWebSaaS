// Branded confirm dialog to replace the native window.confirm (what wire:confirm uses). SweetAlert2
// is lazy-loaded on first use, so it costs nothing until a confirm actually fires.
//
// Blade usage (drop wire:confirm, keep wire:click's action on the Alpine handler):
//   <button x-on:click="$bsConfirm({ text: '…', danger: true, confirm: '…', cancel: '…' })
//           .then(ok => ok && $wire.someAction(arg))">…</button>
// Registered as the Alpine magic $bsConfirm and as window.bsConfirm.

// Remix "delete-bin" glyph — shown in the icon circle for trash actions (clearer than a generic "!").
const BIN_SVG =
    '<svg viewBox="0 0 24 24" width="34" height="34" fill="currentColor" aria-hidden="true"><path d="M17 6H22V8H20V21C20 21.5523 19.5523 22 19 22H5C4.44772 22 4 21.5523 4 21V8H2V6H7V3C7 2.44772 7.44772 2 8 2H16C16.5523 2 17 2.44772 17 3V6ZM18 8H6V20H18V8ZM9 11H11V17H9V11ZM13 11H15V17H13V11ZM9 4V6H15V4H9Z"/></svg>';

// Remix "logout-box-r" glyph — the sign-out question, in a red circle like the menu item.
const LOGOUT_SVG =
    '<svg viewBox="0 0 24 24" width="34" height="34" fill="currentColor" aria-hidden="true"><path d="M5 22C4.44772 22 4 21.5523 4 21V3C4 2.44772 4.44772 2 5 2H19C19.5523 2 20 2.44772 20 3V6H18V4H6V20H18V18H20V21C20 21.5523 19.5523 22 19 22H5ZM18 16V13H11V11H18V8L23 12L18 16Z"/></svg>';

// Remix "global" glyph — going live on the website («Duyệt đăng “…”?»), in a green circle.
const PUBLISH_SVG =
    '<svg viewBox="0 0 24 24" width="34" height="34" fill="currentColor" aria-hidden="true"><path d="M12 22C6.47715 22 2 17.5228 2 12C2 6.47715 6.47715 2 12 2C17.5228 2 22 6.47715 22 12C22 17.5228 17.5228 22 12 22ZM9.71002 19.6674C8.74743 17.6259 8.15732 15.3742 8.02731 13H4.06189C4.458 16.1765 6.71639 18.7747 9.71002 19.6674ZM10.0307 13C10.1811 15.4388 10.8778 17.7297 12 19.752C13.1222 17.7297 13.8189 15.4388 13.9693 13H10.0307ZM19.9381 13H15.9727C15.8427 15.3742 15.2526 17.6259 14.29 19.6674C17.2836 18.7747 19.542 16.1765 19.9381 13ZM4.06189 11H8.02731C8.15732 8.62577 8.74743 6.37407 9.71002 4.33256C6.71639 5.22533 4.458 7.8235 4.06189 11ZM10.0307 11H13.9693C13.8189 8.56122 13.1222 6.27025 12 4.24799C10.8778 6.27025 10.1811 8.56122 10.0307 11ZM14.29 4.33256C15.2526 6.37407 15.8427 8.62577 15.9727 11H19.9381C19.542 7.8235 17.2836 5.22533 14.29 4.33256Z"/></svg>';

const escapeHtml = (s) => String(s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);

// Takes the question that is up out of the page, while there is one.
let drop = null;

// Livewire keeps the page for Back as markup: a question still up would come back with buttons that do nothing,
// over a page it keeps locked. It goes before the page is kept, answered as not confirmed.
document.addEventListener('livewire:navigating', () => drop?.());
window.addEventListener('pagehide', () => drop?.());

/**
 * @param {object} opts
 * @param {'warning'|'trash'|'trash-danger'|'logout'|'publish'} [opts.icon] warning "!" (default), a trash bin
 *   in an amber circle (reversible soft-delete), a trash bin in a red circle (irreversible purge), the
 *   sign-out arrow in a red circle, or the globe in a green circle (a post goes live on the website).
 * @param {boolean} [opts.focusCancel] open focused on Cancel; by default only a destructive dialog does, so
 *   a question whose second Enter must not make the change (a shortcut opened it) asks for it.
 * @param {string} [opts.note] a line of its own under the text (with `opts.noteIcon`, trusted icon markup from the
 *   server, drawn before it): what the answer leads to, e.g. «Bản dịch lại thành thay đổi chờ duyệt».
 * @param {boolean} [opts.closed] answer only once the dialog is gone and the focus is back on its opener: for a caller
 *   whose next step moves the focus itself (else the dialog, closing later, takes it back).
 * @param {string} [opts.deny] a third button between the two (e.g. «Thoát không lưu»); with it the answer is
 *   'confirm', 'deny' or false instead of true / false, and on a phone the three buttons stack.
 */
async function bsConfirm(opts = {}) {
    // read before anything waits (resources/js/admin-opener.js): the focus goes back there as the question closes
    const opener = window.bsOpener?.(document.createElement('div'));
    const page = document.body;
    const { default: Swal } = await import('sweetalert2');
    // the page was left while the library loaded: its question is not asked on the next one
    if (document.body !== page) {
        return false;
    }
    const danger = opts.danger !== false; // default: destructive styling
    const isTrash = typeof opts.icon === 'string' && opts.icon.startsWith('trash');

    let gone;
    const closed = opts.closed ? new Promise((resolve) => (gone = resolve)) : null;
    let box = null;
    let left = false;
    let done = false;
    const leave = () => {
        left = true;
        if (!box?.isConnected) {
            return;
        }
        box.style.setProperty('animation', 'none', 'important');
        box.style.setProperty('transition', 'none', 'important');
        Swal.close();
        box.dispatchEvent(new window.Event('animationend')); // one already on its way out waits for this
    };
    const onGone = () => {
        if (done) {
            return;
        }
        done = true;
        if (drop === leave) {
            drop = null;
        }
        if (!left) {
            window.bsFocusBack?.(box, () => opener);
        }
        // after the two timers of bsFocusBack
        if (gone) {
            setTimeout(() => setTimeout(gone));
        }
    };
    const asked = Swal.fire({
        willOpen: (el) => (box = el),
        // another dialog or a toast opened meanwhile takes this one's place without didClose
        didClose: onGone,
        didDestroy: onGone,
        returnFocus: false, // SweetAlert2 gives it to what has it as the box opens, which may be hidden or turned off by then
        // The title and the button words may carry a name someone typed, and SweetAlert2 reads both as HTML:
        // every caller passes plain text, so they are escaped here, once for all dialogs.
        title: escapeHtml(opts.title ?? ''),
        // a note is a second line with its own icon, so the body is built as HTML from escaped text
        ...(opts.note
            ? { html: `<p class="bs-swal-text">${escapeHtml(opts.text ?? '')}</p><p class="bs-swal-note">${opts.noteIcon ?? ''}<span>${escapeHtml(opts.note)}</span></p>` }
            : { text: opts.text ?? '' }),
        // A trash bin instead of "!"; the circle stays amber (reversible) or turns red (permanent).
        icon: opts.icon === 'trash-danger' || opts.icon === 'logout' ? 'error' : (opts.icon === 'publish' ? 'success' : 'warning'),
        iconHtml: isTrash ? BIN_SVG : (opts.icon === 'logout' ? LOGOUT_SVG : (opts.icon === 'publish' ? PUBLISH_SVG : undefined)),
        showCancelButton: true,
        confirmButtonText: escapeHtml(opts.confirm ?? 'OK'),
        cancelButtonText: escapeHtml(opts.cancel ?? 'Cancel'),
        reverseButtons: true, // Cancel on the left, primary action on the right (platform norm)
        focusCancel: opts.focusCancel ?? danger, // a destructive dialog opens focused on Cancel, not the delete button
        ...(opts.deny ? { showDenyButton: true, denyButtonText: escapeHtml(opts.deny) } : {}),
        // Drawn by the admin's own classes, the unsaved-changes dialog's buttons (admin-unsaved.css), so it
        // follows the colour scheme: SweetAlert2 styles and colours no button.
        buttonsStyling: false,
        customClass: {
            popup: 'bs-swal',
            actions: opts.deny ? 'bs-swal-actions bs-swal-stack' : 'bs-swal-actions',
            confirmButton: danger ? 'sx-ud-b sx-ud-d hit-area' : 'sx-ud-b sx-ud-p hit-area',
            cancelButton: 'sx-ud-b sx-ud-s hit-area',
            denyButton: 'sx-ud-b sx-ud-x hit-area',
        },
    });
    drop = leave;

    const result = await asked;
    await closed;
    if (opts.deny) {
        return result.isConfirmed ? 'confirm' : (result.isDenied ? 'deny' : false);
    }

    return result.isConfirmed;
}

document.addEventListener('alpine:init', () => {
    window.Alpine.magic('bsConfirm', () => bsConfirm);
});

window.bsConfirm = bsConfirm;
