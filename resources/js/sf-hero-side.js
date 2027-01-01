// The list beside the home slider, loaded only on a page whose slider has one. The styles open a row's panel
// for a mouse and for keyboard focus; this file adds what they cannot do: the phone's button, a touch screen
// wide enough for panels (the first tap opens the row, its name in the panel is the way in), Esc, and the
// rest of a long menu.
const wide = window.matchMedia('(min-width: 768px)');

for (const list of document.querySelectorAll('[data-sf-side]')) {
    const rows = [...list.querySelectorAll('[data-sf-side-row]')];
    const open = (row) => {
        rows.forEach((other) => {
            other.classList.toggle('is-open', other === row);
            other.classList.remove('is-shut');
        });
        list.classList.toggle('has-open', row !== null);
    };
    const toggle = list.querySelector('[data-sf-side-toggle]');
    toggle?.addEventListener('click', () => {
        toggle.setAttribute('aria-expanded', toggle.getAttribute('aria-expanded') === 'true' ? 'false' : 'true');
    });
    list.querySelector('[data-sf-side-all]')?.addEventListener('click', (event) => {
        const next = [...list.querySelectorAll('.sf-hc__row--more .sf-hc__link')][0];
        list.classList.add('is-all');
        event.currentTarget.closest('li').remove();
        next?.focus();
    });

    let touch = false;
    list.addEventListener('pointerdown', (event) => { touch = event.pointerType !== 'mouse'; }, true);
    list.addEventListener('keydown', () => { touch = false; }, true);
    rows.forEach((row) => {
        const link = row.querySelector('.sf-hc__link');
        link.addEventListener('click', (event) => {
            const button = link.tagName === 'BUTTON';
            if (!wide.matches) {
                // a phone lists the level under each row; a heading with no page of its own folds its rows
                if (button) {
                    link.setAttribute('aria-expanded', row.classList.toggle('is-folded') ? 'false' : 'true');
                }
                return;
            }
            if (!touch && !button) {
                return;
            }
            if (!row.classList.contains('is-open')) {
                event.preventDefault();
                open(row);
            } else if (button) {
                open(null);
            }
        });
        row.addEventListener('mouseleave', () => row.classList.remove('is-shut'));
        row.addEventListener('focusout', (event) => {
            if (!row.contains(event.relatedTarget)) {
                row.classList.remove('is-shut');
            }
        });
    });
    document.addEventListener('pointerdown', (event) => {
        if (!list.contains(event.target)) {
            open(null);
        }
    });
    document.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape' || !wide.matches) {
            return;
        }
        open(null);
        rows.forEach((row) => {
            if (!row.contains(document.activeElement) && !row.matches(':hover')) {
                return;
            }
            if (row.querySelector('.sf-hc__sub').contains(document.activeElement)) {
                row.querySelector('.sf-hc__link').focus();
            }
            row.classList.add('is-shut');
        });
    });
}
