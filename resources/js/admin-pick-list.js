// The «Chọn ảnh» picker's grid and list as one listbox (Alpine.data 'bsPickList'): one Tab stop (a
// roving tabindex, the option and then its own buttons), ←/→/↑/↓ Home End move, Space chooses and
// Enter does the same as a click. Keys count only when an option itself has the focus, so typing in
// the search box or pressing a button is left alone. An option holds no control: its buttons sit
// beside the listbox and name it in data-mp-of. The server draws all of it; after each redraw the
// Tab stop and the focus are put back.

/** Where a key moves from option i of n, ↑ ↓ by a row of `cols`; null for a key that does not move. */
export function moveTo(key, i, n, cols) {
    const to = { ArrowRight: i + 1, ArrowLeft: i - 1, ArrowDown: i + cols, ArrowUp: i - cols, Home: 0, End: n - 1 }[key];

    return to === undefined ? null : Math.max(0, Math.min(n - 1, to));
}

export function pickList(box) {
    let current = null; // the id of the option that holds the one Tab stop
    let inside = false; // the focus is in the list, so a redraw that drops the focused node gives it back
    let observer = null;

    const options = () => [...box.querySelectorAll('[role="option"]')];
    const id = (el) => el.getAttribute('data-mpid');
    const buttons = () => [...box.querySelectorAll('[data-mp-of]')];

    function held(list) {
        return (
            list.find((o) => id(o) === current) ??
            list.find((o) => o.getAttribute('aria-selected') === 'true') ??
            list.find((o) => o.getAttribute('aria-disabled') !== 'true') ??
            list[0] ??
            null
        );
    }

    function sync() {
        const list = options();
        const stop = held(list);
        const stopId = stop ? id(stop) : null;
        for (const el of [...list, ...buttons()]) {
            const value = (el.getAttribute('data-mp-of') ?? id(el)) === stopId ? '0' : '-1';
            if (el.getAttribute('tabindex') !== value) {
                el.setAttribute('tabindex', value);
            }
        }
        if (stop) {
            current = id(stop);
        }
        const doc = box.ownerDocument;
        if (inside && (!doc.activeElement || doc.activeElement === doc.body)) {
            stop?.focus({ preventScroll: true });
        }
    }

    return {
        start() {
            sync();
            observer = new box.ownerDocument.defaultView.MutationObserver(sync);
            observer.observe(box, { childList: true, subtree: true, attributes: true, attributeFilter: ['tabindex'] });
        },
        stop() {
            observer?.disconnect();
        },
        sync,
        focusin(e) {
            inside = true;
            const of = e.target.getAttribute('data-mp-of') ?? id(e.target);
            if (of && of !== current) {
                current = of;
                sync();
            }
        },
        focusout(e) {
            const from = e.target;
            const to = e.relatedTarget;
            if (to) {
                inside = box.contains(to);

                return;
            }
            // nowhere named: a click on bare page leaves the list, a node the redraw removed does not
            queueMicrotask(() => {
                if (from.isConnected) {
                    inside = false;
                }
            });
        },
        keydown(e) {
            const list = options();
            const i = list.indexOf(e.target);
            if (i < 0 || e.altKey || e.ctrlKey || e.metaKey) {
                return;
            }
            if (e.key === ' ' || e.key === 'Enter') {
                e.preventDefault();
                if (!e.repeat && e.target.getAttribute('aria-disabled') !== 'true') {
                    e.target.click();
                }

                return;
            }
            const cols = list.filter((o) => o.offsetTop === list[0].offsetTop).length;
            const to = moveTo(e.key, i, list.length, cols);
            if (to === null) {
                return;
            }
            e.preventDefault();
            list[to].focus();
        },
    };
}

if (typeof document !== 'undefined') {
    document.addEventListener('alpine:init', () => {
        window.Alpine.data('bsPickList', () => {
            let list = null;

            return {
                init() {
                    list = pickList(this.$el);
                    list.start();
                },
                destroy() {
                    list?.stop();
                },
                focusin(e) {
                    list.focusin(e);
                },
                focusout(e) {
                    list.focusout(e);
                },
                keydown(e) {
                    list.keydown(e);
                },
            };
        });
    });
}
