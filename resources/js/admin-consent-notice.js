// «Thông báo cookie» (Cài đặt › Tích hợp, board c-dong-y-cookie 5b-4): leaving the screen while a
// language's words are not published asks «Rời trang khi chưa xuất bản?» — «Bỏ thay đổi» drops the
// words (the component's discard()) and goes on, «Ở lại» (the focused button, also Esc) keeps them.
// Closing the tab or reloading asks the browser's own question. The server says which languages
// are changed on every redraw (the [data-cn-dirty] span, with the sentence naming them).
import { guardLeave } from './admin-leave.js';

export function consentLeave(cfg) {
    return {
        off: null,
        init() {
            const state = () => this.$el.querySelector('[data-cn-dirty]');
            this.off = guardLeave({
                dirty: () => state()?.dataset.cnDirty === '1',
                ask: (go) => {
                    window.bsConfirm({
                        title: cfg.title,
                        text: state()?.dataset.cnBody ?? '',
                        confirm: cfg.discard,
                        cancel: cfg.stay,
                        danger: true,
                        focusCancel: true,
                    }).then(async (ok) => {
                        if (!ok) {
                            return;
                        }
                        try {
                            await this.$wire.discard();
                        } catch {
                            // leaving drops the words all the same
                        }
                        go();
                    });
                },
            });
        },
        destroy() {
            this.off?.();
        },
    };
}

if (typeof window !== 'undefined' && window.Alpine) {
    window.Alpine.data('bsConsentLeave', consentLeave);
}
