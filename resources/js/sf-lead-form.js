// The lead form when the device is offline at the send: the browser would leave the page for its own error
// screen. The send stays here instead, what was typed stays in the boxes, and the form's hidden line says so,
// with its «Gửi lại». Runs before the anti-spam check's listener (capture), so an offline send never waits on it.
// A send that does go out shows «Đang gửi…» on the main button, and a second press sends nothing.
//
// The browser's word is only a hint: after sleep or with a VPN it may say offline on a connected device. So the
// held send first asks for this script's own file: with an answer it goes out by itself, and the line never shows.
const ASK = 3000;
// How long an answer counts: the anti-spam check may send the form again up to 15 seconds later.
const SURE = 60000;
let sure = -SURE;
// The held forms whose question has no answer yet, with their line and the button that was pressed.
const asking = new Map();
const reached = () => Promise.race([
    // called inside the promise: a fetch that throws at once is a question without an answer too
    new Promise((go) => go(fetch(import.meta.url, { method: 'HEAD', mode: 'no-cors', cache: 'no-store', credentials: 'omit' })))
        .then(() => true, () => false),
    new Promise((go) => setTimeout(go, ASK, false)),
]);

// The question of this form is over; an answer that comes later does nothing. What was held, or nothing.
function settled(form) {
    const held = asking.get(form);
    asking.delete(form);
    if (held?.mark) {
        held.by.removeAttribute('aria-busy');
    }
    return held;
}

function hold({ note, by }, form) {
    // the visitor may be typing again by now: the focus moves only from the pressed button
    const stayed = [by, document.body].includes(document.activeElement);
    note.setAttribute('role', 'alert');
    note.hidden = false;
    // The server's «Chưa gửi được» banner gives way to this one: one alert at a time.
    const failed = form.querySelector(':scope > .lead-form__fail');
    if (failed) {
        failed.hidden = true;
        if (stayed && failed.contains(by)) {
            note.querySelector('button')?.focus();
        }
    }
}

document.addEventListener('submit', (e) => {
    const note = e.target.querySelector?.(':scope > .lead-form__alert[id$="--offline"]');
    if (!note) {
        return;
    }
    // data-label is there only while a send is going; the button may look off for another reason (sf-lead-files.js).
    if (e.target.querySelector('.lead-form__submit[data-label]')) {
        e.preventDefault();
        e.stopImmediatePropagation();
        return;
    }
    // Held only while the line is still hidden: once it shows, «Gửi lại» always goes out, so a browser that
    // wrongly reports offline can never lock the form.
    if (navigator.onLine === false && note.hidden && performance.now() - sure >= SURE) {
        e.preventDefault();
        e.stopImmediatePropagation();
        const [form, by] = [e.target, e.submitter];
        if (!asking.has(form)) {
            // the anti-spam check may have marked the button for a wait of its own: that mark is not this script's
            const mark = by && !by.hasAttribute('aria-busy');
            asking.set(form, { note, by, mark });
            if (mark) {
                by.setAttribute('aria-busy', 'true');
            }
            reached().then((yes) => {
                const held = settled(form);
                if (held && yes && form.requestSubmit) {
                    sure = performance.now();
                    form.requestSubmit(by?.form === form ? by : undefined);
                } else if (held) {
                    hold(held, form);
                }
            });
        }
        return;
    }
    // This one goes out: an older question of the form must not send it a second time.
    settled(e.target);
    // Hidden again only once the browser says online: a resend made later by the anti-spam check, still
    // offline, then finds the line shown and goes out instead of being held a second time.
    if (navigator.onLine !== false) {
        note.hidden = true;
    }
}, true);

// Left in the middle of a question: nothing was sent, and a page brought back later must say so, not send by itself.
window.addEventListener('pagehide', () => {
    for (const form of [...asking.keys()]) {
        hold(settled(form), form);
    }
});

// The drop frame, the chosen files and the check of them, only on a page with a file field. Without its answer the
// browser's own file box stays, and the form sends as it is.
let files;
if (document.querySelector('.lead-form__form[action] .lead-form__pick')) {
    files = import('./sf-lead-files.js');
    files.catch(() => {});
}

// The first touch of a form starts the background check of the send (page-check.js, fetched only then); a later one
// renews it before it runs out. Nothing here waits for it: a send goes out the same with or without its answer.
let check;
const touch = (e) => {
    const form = e.target.closest?.('.lead-form__form[action]');
    if (form) {
        (check ??= import('./page-check.js')).then((m) => m.leadForm(form)).catch(() => {});
    }
};
for (const type of ['focusin', 'pointerdown', 'keydown', 'input']) {
    document.addEventListener(type, touch, { passive: true });
}
// A page that came back with errors may have put the cursor in the form before this script ran.
if (document.activeElement) {
    touch({ target: document.activeElement });
}

// How long a send may go on with no new page before the form is given back: the browser's Stop leaves the page
// as it is and tells no one. Chosen files take longer to go out: 18 more seconds for each whole megabyte, the time a
// slow phone line (half a megabit a second) needs. Given back sooner, a second press would start the upload again.
const WAIT = 30000;
const wait = (form) => WAIT + 18000 * Math.floor([...form.querySelectorAll('[type=file]')].flatMap((box) => [...box.files])
    .reduce((bytes, file) => bytes + file.size, 0) / 2 ** 20);
const waits = new WeakMap();

// On window, so it runs after every other listener: a send one of them held (the anti-spam check waiting for
// its answer) is not shown as going; the check's own resend is a new submit and comes through here.
window.addEventListener('submit', (e) => {
    const line = e.target.querySelector?.(':scope > .lead-form__live');
    const send = line && e.target.querySelector('.lead-form__submit');
    if (!send || e.defaultPrevented) {
        return;
    }
    const spin = document.createElement('span');
    spin.className = 'lead-form__spin';
    spin.setAttribute('aria-hidden', 'true');
    send.dataset.label = send.textContent;
    send.setAttribute('aria-disabled', 'true');
    send.replaceChildren(spin, line.dataset.sending);
    line.textContent = line.dataset.sending;
    // «Chưa gửi được» goes away while it sends, and its «Thử lại» with it: whoever pressed that sees the main button.
    const failed = e.target.querySelector(':scope > .lead-form__fail:not([hidden])');
    if (failed) {
        failed.hidden = true;
        failed.dataset.back = '';
        if (e.submitter !== send) {
            send.scrollIntoView({ block: 'center' });
        }
    }
    // pressed from a banner or line that is now hidden: the keyboard focus went with it
    if (e.submitter && e.submitter !== send) {
        send.dataset.focus = '';
    }
    waits.set(send, setTimeout(() => giveBack(send), wait(e.target)));
});

function giveBack(send) {
    clearTimeout(waits.get(send));
    send.textContent = send.dataset.label;
    delete send.dataset.label;
    send.removeAttribute('aria-disabled');
    const form = send.closest('form');
    form.querySelector('.lead-form__live').textContent = '';
    const failed = form.querySelector('.lead-form__fail[data-back]');
    if (failed) {
        failed.hidden = false;
        delete failed.dataset.back;
    }
    // «Thử lại» has the focus again, or the main button after the offline line's, unless the visitor moved on
    if ('focus' in send.dataset && document.activeElement === document.body) {
        (failed?.querySelector('button') ?? send).focus({ preventScroll: true });
    }
    delete send.dataset.focus;
    files?.then((m) => m.refresh(form)).catch(() => {});
    // what went out with the send is used up: a second send needs an answer of its own
    check?.then((m) => m.spent(form.elements._check)).catch(() => {});
}

// A page brought back from the back/forward cache is as it was left, mid-send: give the button back.
window.addEventListener('pageshow', () => {
    document.querySelectorAll('.lead-form__submit[data-label]').forEach(giveBack);
});
