// The one leave guard for an admin screen that holds unsaved work in the browser. Closing the tab
// or reloading asks the browser's own question while dirty() is true. With ask, a link inside the
// admin (wire:navigate opens it in place, so the browser never asks) waits too: ask(go, url) puts
// the screen's own question about leaving for url (null when the event names none), and go() leaves
// after all. A move back or forward through the history is let through, as Livewire has already
// changed the address by then. Returns the function that takes the guard off (the screen's
// destroy()). When the page it let go to could not be opened and the member stays, or the browser brings
// this page back from its own cache (bs-nav-stay, admin-nav-loading.js), the guard is on again.
//
// Two guards on one page (a settings page and a block in it that guards its own words) ask one after
// the other: the first one dirty takes the link, the others leave that event alone, and the go() of the
// first sends it again for the next one to ask. A guard asks once per click: it lets the link it has
// already agreed to pass when another guard sends it, even with its words still there (dropping them
// failed). When another guard keeps the page, all are on guard again.
const taken = new WeakSet(); // the events a guard has put its question about
let agreed = null; // while a go() sends its link again: the guards that have let this click through

export function guardLeave({ dirty, ask = null, win = window, doc = document, navigate = (url) => win.Livewire.navigate(url) }) {
    const self = { leaving: false };
    const unload = (e) => {
        if (!self.leaving && dirty()) {
            e.preventDefault();
            e.returnValue = '';
        }
    };
    const nav = (e) => {
        if (self.leaving || taken.has(e) || !dirty() || (e.detail && e.detail.history)) {
            return;
        }
        taken.add(e);
        e.preventDefault();
        const passed = agreed ?? new Set();
        passed.forEach((guard) => (guard.leaving = false)); // this question may still keep the page
        const url = e.detail && e.detail.url ? (e.detail.url.href ?? String(e.detail.url)) : null;
        ask(() => {
            if (url) {
                passed.add(self);
                passed.forEach((guard) => (guard.leaving = true));
                agreed = passed;
                try {
                    navigate(url); // sends the event at once
                } finally {
                    agreed = null;
                }
            }
        }, url);
    };
    const stay = () => (self.leaving = false);
    win.addEventListener('beforeunload', unload);
    win.addEventListener('bs-nav-stay', stay);
    if (ask) {
        doc.addEventListener('livewire:navigate', nav);
    }
    return () => {
        win.removeEventListener('beforeunload', unload);
        win.removeEventListener('bs-nav-stay', stay);
        doc.removeEventListener('livewire:navigate', nav);
    };
}
