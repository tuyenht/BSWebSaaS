// The one leave guard for an admin screen that holds unsaved work in the browser. Closing the tab
// or reloading asks the browser's own question while dirty() is true. With ask, a link inside the
// admin (wire:navigate opens it in place, so the browser never asks) waits too: ask(go, url) puts
// the screen's own question about leaving for url (null when the event names none), and go() leaves
// after all. A move back or forward through the history is let through, as Livewire has already
// changed the address by then. Returns the function that takes the guard off (the screen's
// destroy()).
//
// Two guards on one page (a settings page and a block in it that guards its own words) ask one after
// the other: the first one dirty takes the link, the others leave that event alone, and the go() of the
// first sends it again for the next one to ask. When that one keeps the page, the first is on guard again.
const taken = new WeakSet(); // the events a guard has put its question about

export function guardLeave({ dirty, ask = null, win = window, doc = document, navigate = (url) => win.Livewire.navigate(url) }) {
    let leaving = false;
    let passed = null; // the event of the last link this guard let through after its own go()
    const unload = (e) => {
        if (!leaving && dirty()) {
            e.preventDefault();
            e.returnValue = '';
        }
    };
    const nav = (e) => {
        if (leaving) {
            passed = e;

            return;
        }
        if (taken.has(e) || !dirty() || (e.detail && e.detail.history)) {
            return;
        }
        taken.add(e);
        e.preventDefault();
        const url = e.detail && e.detail.url ? (e.detail.url.href ?? String(e.detail.url)) : null;
        ask(() => {
            if (url) {
                leaving = true;
                passed = null;
                navigate(url); // sends the event at once
                if (passed && taken.has(passed)) {
                    leaving = false; // another guard asks now, and may keep the page
                }
            }
        }, url);
    };
    win.addEventListener('beforeunload', unload);
    if (ask) {
        doc.addEventListener('livewire:navigate', nav);
    }
    return () => {
        win.removeEventListener('beforeunload', unload);
        doc.removeEventListener('livewire:navigate', nav);
    };
}
