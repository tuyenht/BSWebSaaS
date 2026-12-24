// The filter sheet of the list of official documents. The page works without it (two GET forms and a
// native popover); the script keeps the two search boxes saying the same, keeps the focus in the open
// sheet and closes the sheet when the window grows to where the same form is part of the page.
const sheet = document.getElementById('sf-legal-sheet');
const outer = document.querySelector('.sf-legal__find input[name="q"]');
const inner = sheet?.querySelector('input[name="q"]');

if (inner && outer && sheet.showPopover) {
    for (const [from, to] of [[outer, inner], [inner, outer]]) {
        from.addEventListener('input', () => {
            to.value = from.value;
        });
    }
    sheet.addEventListener('beforetoggle', (event) => {
        const open = event.newState === 'open';
        // words typed before this script ran
        if (open) {
            inner.value = outer.value;
        }
        sheet.setAttribute('role', open ? 'dialog' : 'group');
        if (open) {
            sheet.setAttribute('aria-modal', 'true');
        } else {
            sheet.removeAttribute('aria-modal');
        }
    });

    document.addEventListener('keydown', (event) => {
        if (event.key !== 'Tab' || !sheet.matches(':popover-open')) {
            return;
        }
        const stops = [...sheet.querySelectorAll('a[href], button, input, select')].filter((el) => el.getClientRects().length);
        const at = stops.indexOf(document.activeElement);
        const next = event.shiftKey ? (at <= 0 ? stops.length - 1 : at - 1) : (at + 1) % stops.length;
        event.preventDefault();
        stops[next]?.focus();
    });

    window.matchMedia('(min-width: 1024px)').addEventListener('change', (event) => {
        if (event.matches && sheet.matches(':popover-open')) {
            sheet.hidePopover();
        }
    });
}
