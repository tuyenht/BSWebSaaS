// The writing area of a text block's form (partials/text-area.blade.php): one card of the shared writing
// engine (proseAreas in admin-rich-editor.js, loaded the first time an area shows). The engine runs only
// while the area shows: a block that is not chosen holds none, and what was written goes into the field
// before it stops. A text the server changed (an undo, another language) is shown when its card is drawn
// again. An engine that cannot start shows the text to read and says so (the form's error block, app.css),
// never an empty box; the next time the area shows it is tried again. What an area keeps is in its own
// closure, never on `this`: Alpine hands an unknown name to the outermost scope, which every area of the
// page shares. `node --test tests/js/admin-text-area.test.mjs`.

export function textArea(load = () => import('./admin-rich-editor.js')) {
    let area = null;
    let wait = null;
    let eye = null;
    let drawn = null;
    let gone = false;
    let focus = null;

    return {
        init() {
            const root = this.$el;
            const start = async () => {
                if (area || gone || !root.isConnected) {
                    return area;
                }
                wait ??= load().then(({ proseAreas }) => {
                    if (!gone && root.isConnected && root.offsetParent !== null) {
                        area = proseAreas(root);
                        root.removeAttribute('data-bs-lazy-failed');
                    }
                }).catch((e) => {
                    root.setAttribute('data-bs-lazy-failed', '');
                    console.error(e);
                }).finally(() => {
                    wait = null;
                });
                await wait;

                return area;
            };
            // the caret in the area, its tab and its group of the panel opened first
            focus = async () => {
                const group = root.closest('[data-pb-grp]');
                group?.closest('[data-pb-groups]')?.dispatchEvent(new CustomEvent('pb-grp', { detail: group.dataset.pbGrp }));
                root.closest('[data-pb-insp]')?.dispatchEvent(new CustomEvent('pb-at', { detail: { tab: 'content', item: null } }));
                await new Promise((drawn) => requestAnimationFrame(drawn));
                // (once the writing engine is here: unless the focus went elsewhere meanwhile. From one page of the
                // preview to the next one is no move: leftFor in admin-builder.js)
                const at = document.activeElement;
                const to = await start();
                const now = document.activeElement;
                if (now !== at && now !== document.body && ![at, now].every((el) => el?.matches('body, .pb-fr'))) {
                    return;
                }
                // (admin-builder-panel.js: from a press on the page in the frame)
                (globalThis.bsTake ?? ((el) => el?.focus()))(to);
            };
            root.addEventListener('bs-text-focus', focus);
            // shown or hidden with its block's form; one only scrolled out of sight goes on
            eye = new IntersectionObserver(() => {
                if (root.offsetParent !== null) {
                    start();
                } else if (area) {
                    area.flush();
                    area.destroy();
                    area = null;
                }
            });
            eye.observe(root);
            drawn = new MutationObserver(() => area?.sync());
            drawn.observe(root, { attributes: true, attributeFilter: ['data-pv-now'], subtree: true });
        },

        destroy() {
            gone = true;
            eye?.disconnect();
            drawn?.disconnect();
            area?.destroy();
            area = null;
        },
    };
}

if (typeof window !== 'undefined' && window.Alpine) {
    window.Alpine.data('bsTextArea', () => textArea());
}
