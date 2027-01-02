// «Tự thu nhỏ ảnh lớn» on the picker's panes «Ảnh trong máy» and «Google Drive»: one choice for the open picker.

// Where it was turned off: the open picker dialog, or the library's upload panel. The panes come and go inside
// it; a newly opened one is another element, so it starts on. Nothing is stored.
const off = new WeakSet();

/**
 * Wires the switch of a pane and the sentence of the limits, which has one wording for on and one for off.
 *
 * @param {HTMLElement} el  the pane's island
 * @returns {() => boolean}  whether large pictures are made smaller now
 */
export function shrinkSwitch(el) {
    const host = el.closest('[data-picker-root], [data-upload-folder]') ?? el;
    const switchEl = el.querySelector('[data-rz]');
    const on = () => !off.has(host);
    const show = () => {
        switchEl?.setAttribute('aria-checked', String(on()));
        el.querySelectorAll('[data-rz-hint]').forEach((hint) => {
            hint.hidden = (hint.dataset.rzHint === 'on') !== on();
        });
    };
    switchEl?.addEventListener('click', () => {
        off[on() ? 'add' : 'delete'](host);
        show();
    });
    if (switchEl) {
        switchEl.disabled = false; // drawn shut: a press before this code is in would be lost
        switchEl.removeAttribute('aria-disabled');
    }
    show();

    return on;
}
