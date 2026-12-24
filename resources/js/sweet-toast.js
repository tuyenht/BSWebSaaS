// Branded success toast (SweetAlert2 toast mode), lazy-loaded like the confirm dialog so it costs
// nothing until an action fires one. Livewire raises it with `$this->dispatch('bs-toast', text: '…')`
// — LW4's dispatch() emits a bubbling CustomEvent (detail = the named params), so the DOM listener
// below shows it with no per-component wiring. Also exposed as the Alpine magic $bsToast.
//
// Styling mirrors design_handoff_pages_admin §3a: a compact dark pill anchored bottom-center with a
// small green ri-checkbox-circle glyph (or the caller's own icon markup, `icon`, in amber and kept longer: a warning) + 13px text — NOT SweetAlert2's large animated success icon
// or timer bar, which read chunky. Text is escaped (it may carry entry titles).
// `stay` keeps it until the person closes it (a refusal that says what to do: an error stays until
// dismissed), with a close button named `close` and a 44px hit area.

import { leaveTo, takeNextToast } from './admin-next-toast.js';

const CHECK_SVG =
    '<svg viewBox="0 0 24 24" width="16" height="16" fill="#0ab39c" aria-hidden="true" style="flex:none;">' +
    '<path d="M12 22C17.5228 22 22 17.5228 22 12C22 6.47715 17.5228 2 12 2C6.47715 2 2 6.47715 2 12C2 17.5228 6.47715 22 12 22ZM17.4571 9.45711L11 15.9142L6.79289 11.7071L8.20711 10.2929L11 13.0858L16.0429 8.04289L17.4571 9.45711Z"/></svg>';

// `icon: 'error'`: a server or Alpine caller that has no markup of its own to send
const ERROR_SVG =
    '<svg viewBox="0 0 24 24" width="16" height="16" fill="currentColor" aria-hidden="true">' +
    '<path d="M12 22C6.47715 22 2 17.5228 2 12C2 6.47715 6.47715 2 12 2C17.5228 2 22 6.47715 22 12C22 17.5228 17.5228 22 12 22ZM11 15V17H13V15H11ZM11 7V13H13V7H11Z"/></svg>';

function escapeHtml(value) {
    return String(value ?? '').replace(/[&<>"']/g, (c) => ({
        '&': '&amp;',
        '<': '&lt;',
        '>': '&gt;',
        '"': '&quot;',
        "'": '&#39;',
    })[c]);
}

async function bsToast(opts = {}) {
    const { default: Swal } = await import('sweetalert2');
    await Swal.fire({
        toast: true,
        position: 'bottom',
        html: `<span style="display:inline-flex;align-items:center;gap:8px;font-size:13px;line-height:1.4;">${opts.icon ? `<span aria-hidden="true" style="display:inline-flex;flex:none;color:#f7b84b;">${opts.icon === 'error' ? ERROR_SVG : opts.icon}</span>` : CHECK_SVG}<span>${escapeHtml(opts.text)}</span></span>`,
        showConfirmButton: false,
        timer: opts.stay ? undefined : opts.icon ? 6000 : 2400,
        showCloseButton: !!opts.stay,
        closeButtonAriaLabel: opts.close || 'Close',
        didOpen: opts.stay
            ? (el) => {
                  const x = el.querySelector('.swal2-close');
                  if (x) {
                      Object.assign(x.style, { color: '#fff', width: '44px', height: '44px', margin: '-10px -16px -10px 4px', fontSize: '22px', alignSelf: 'center' });
                  }
              }
            : undefined,
        background: '#212529', // dark slab (design tokens)
        color: '#fff',
        // a refusal carries a sentence: give it a reading width rather than a narrow column on a phone
        width: opts.stay ? 'min(28rem, calc(100vw - 2rem))' : 'auto',
        padding: '10px 16px',
    });
}

document.addEventListener('alpine:init', () => {
    window.Alpine.magic('bsToast', () => bsToast);
});

document.addEventListener('bs-toast', (event) => {
    bsToast({ text: event.detail?.text, icon: event.detail?.icon, stay: event.detail?.stay, close: event.detail?.close });
});

window.bsToast = bsToast;

// An editor that moved its record to the Trash leaves for the list and says so there (admin-next-toast.js).
document.addEventListener('livewire:navigated', () => {
    let store = null;
    try {
        store = window.sessionStorage;
    } catch {
        store = null;
    }
    const opts = store ? takeNextToast(store) : null;
    if (opts) {
        bsToast(opts);
    }
});

window.bsLeaveTo = (url, toast) => leaveTo(url, toast, { show: bsToast });
