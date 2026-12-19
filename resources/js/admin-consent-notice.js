// «Thông báo cookie» (Cài đặt › Tích hợp, board c-dong-y-cookie 5 and 5b-4): no typed word is lost
// on the way out of the screen, and the preview never shows older words than the form.
//
// Words are in one of two places. On the server: each redraw says which languages are changed (the
// [data-cn-dirty] span, with the sentence naming them). Still in the browser: typed, but not carried by
// a round trip that came back well. The fields write to the component as they are typed in and are sent
// when left (wire:model.live.blur), and $wire.$dirty('text') compares them with the last good answer,
// so a send still on its way, one that failed, or words typed while it ran all count as unsent.
//
//  - Leaving by a link: unsent words are sent first; then, only if something is changed, «Rời trang khi
//    chưa xuất bản?» — «Bỏ thay đổi» drops the words (the component's discard()) and goes on, «Ở lại»
//    (the focused button, also Esc) keeps them. Closing the tab or reloading asks the browser's own
//    question.
//  - «Xem trước trên website» ([data-cn-preview]): a plain link to the page that draws the member's
//    draft. With unsent words its tab opens empty inside the click (a later one would be blocked), cut
//    from this page, and goes to the preview once the words are sent; a send that fails closes it and
//    leaves the words in the fields.
import { guardLeave } from './admin-leave.js';

export function consentLeave(cfg) {
    let off = null;
    let block = null;
    let onClick = null;

    return {
        init() {
            const root = this.$el;
            const wire = this.$wire;
            const state = () => root.querySelector('[data-cn-dirty]');
            const unsent = () => wire.$dirty('text');
            const dirty = () => state()?.dataset.cnDirty === '1' || unsent();
            let asking = false;

            off = guardLeave({
                dirty,
                ask: async (go) => {
                    if (asking) {
                        return;
                    }
                    asking = true;
                    try {
                        if (unsent()) {
                            await wire.$commit().catch(() => {}); // not sent: still unsent, so it asks
                        }
                        if (dirty()) {
                            const ok = await window.bsConfirm({
                                title: cfg.title,
                                text: state()?.dataset.cnBody ?? '',
                                confirm: cfg.discard,
                                cancel: cfg.stay,
                                danger: true,
                                focusCancel: true,
                            });
                            if (!ok) {
                                return;
                            }
                            await wire.discard().catch(() => {}); // leaving drops the words all the same
                        }
                        go();
                    } finally {
                        asking = false;
                    }
                },
            });

            onClick = (e) => {
                const link = e.target.closest?.('[data-cn-preview]');
                if (!link || e.defaultPrevented || !unsent()) {
                    return;
                }
                e.preventDefault();
                const url = link.href;
                const tab = window.open('', '_blank');
                if (tab) {
                    tab.opener = null;
                }
                wire.$commit().then(
                    () => (tab ? tab.location.replace(url) : window.open(url, '_blank', 'noopener')),
                    () => tab?.close(),
                );
            };
            block = root.closest('[wire\\:id]');
            block?.addEventListener('click', onClick);
        },
        destroy() {
            off?.();
            block?.removeEventListener('click', onClick);
        },
    };
}

if (typeof window !== 'undefined' && window.Alpine) {
    window.Alpine.data('bsConsentLeave', consentLeave);
}
