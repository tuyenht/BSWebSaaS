// The lead form when the device is offline at the send: the browser would leave the page for its own error
// screen. The send stays here instead, what was typed stays in the boxes, and the form's hidden line says so,
// with its «Gửi lại». Runs before the anti-spam check's listener (capture), so an offline send never waits on it.
document.addEventListener('submit', (e) => {
    const note = e.target.querySelector?.(':scope > .lead-form__alert[id$="--offline"]');
    if (!note) {
        return;
    }
    // Held only while the line is still hidden: once it shows, «Gửi lại» always goes out, so a browser that
    // wrongly reports offline can never lock the form.
    if (navigator.onLine === false && note.hidden) {
        e.preventDefault();
        e.stopImmediatePropagation();
        note.setAttribute('role', 'alert');
        note.hidden = false;
        return;
    }
    // Hidden again only once the browser says online: a resend made later by the anti-spam check, still
    // offline, then finds the line shown and goes out instead of being held a second time.
    if (navigator.onLine !== false) {
        note.hidden = true;
    }
}, true);
