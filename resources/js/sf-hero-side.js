// The list beside the home slider, loaded only on a page whose slider has one. The styles open a row's panel
// for a mouse and for keyboard focus; this file adds what they cannot do: the phone's button, a touch screen
// wide enough for panels (the first tap opens the row, its name in the panel is the way in), Esc, the rest of a
// long menu, and telling a screen reader whether a row's panel is open.
const wide = window.matchMedia('(min-width: 768px)');
const desk = window.matchMedia('(min-width: 1024px)'); // where .sf-only-desk and .sf-only-mob change over
const hover = window.matchMedia('(hover: hover)'); // a tap also enters a row, but opens nothing by itself
const seen = (el) => window.getComputedStyle(el).display !== 'none';
let panels = 0;

for (const list of document.querySelectorAll('[data-sf-side]')) {
    const rows = [...list.querySelectorAll('[data-sf-side-row]')];
    let over = null;
    let mouse = false; // in the list: then the row under it shows its panel, not the one with the focus
    // a level whose rows are all for the other kind of screen is no level on this one
    const has = (row) => [...row.querySelectorAll('.sf-hc__sub li')].some(seen);
    const tell = () => rows.forEach((row) => {
        const link = row.querySelector('.sf-hc__link');
        if (!has(row) || (!wide.matches && link.tagName !== 'BUTTON')) {
            link.removeAttribute('aria-expanded'); // a phone always lists the level under a link
            return;
        }
        link.setAttribute('aria-expanded', String(wide.matches
            ? row.classList.contains('is-open') || (!row.classList.contains('is-shut') && ((hover.matches && row === over) || (!mouse && row.contains(document.activeElement))))
            : !row.classList.contains('is-folded')));
    });
    const open = (row) => {
        rows.forEach((other) => {
            other.classList.toggle('is-open', other === row);
            // one panel at a time: the row under a resting mouse gives way to the one opened from the keyboard, and
            // stays shut until the mouse leaves it
            if (other !== over || other === row) {
                other.classList.remove('is-shut');
            } else if (row !== null) {
                other.classList.add('is-shut');
            }
        });
        list.classList.toggle('has-open', row !== null);
        tell();
    };
    const toggle = list.querySelector('[data-sf-side-toggle]');
    toggle?.addEventListener('click', () => {
        toggle.setAttribute('aria-expanded', toggle.getAttribute('aria-expanded') === 'true' ? 'false' : 'true');
    });
    list.querySelector('[data-sf-side-all]')?.addEventListener('click', (event) => {
        const waiting = [...list.querySelectorAll('.sf-hc__row--more')].filter((row) => !seen(row));
        list.classList.add('is-all');
        const next = waiting.find(seen)?.querySelector('.sf-hc__link');
        event.currentTarget.closest('li').remove();
        next?.focus();
    });

    list.addEventListener('mouseenter', () => { mouse = true; tell(); });
    list.addEventListener('mouseleave', () => { mouse = false; tell(); });
    // an open panel lies over the slider's own buttons: it goes when the focus moves on to them (one that Esc
    // closed under a resting mouse stays closed)
    list.addEventListener('focusout', (event) => {
        if (event.relatedTarget && !list.contains(event.relatedTarget)) {
            rows.forEach((row) => row.classList.remove('is-open'));
            list.classList.remove('has-open');
            tell();
        }
    });
    let touch = false;
    list.addEventListener('pointerdown', (event) => { touch = event.pointerType !== 'mouse'; }, true);
    list.addEventListener('keydown', () => { touch = false; }, true);
    // a row opened with a click stays open only until the mouse or the focus goes to another one
    list.querySelectorAll('.sf-hc__row').forEach((row) => ['mouseenter', 'focusin'].forEach((type) => row.addEventListener(type, () => {
        if (rows.some((other) => other !== row && other.classList.contains('is-open'))) {
            open(null);
        }
    })));
    rows.forEach((row) => {
        const link = row.querySelector('.sf-hc__link');
        const panel = row.querySelector('.sf-hc__sub');
        panel.id ||= `sf-hc-sub-${++panels}`;
        link.setAttribute('aria-controls', panel.id);
        link.addEventListener('click', (event) => {
            const button = link.tagName === 'BUTTON';
            if (!wide.matches) {
                // a phone lists the level under each row; a heading with no page of its own folds its rows
                if (button) {
                    row.classList.toggle('is-folded');
                    tell();
                }
                return;
            }
            if ((!touch && !button) || !has(row)) {
                return;
            }
            if (!row.classList.contains('is-open')) {
                event.preventDefault();
                open(row);
            } else if (button) {
                open(null);
            }
        });
        // a shut row opens again when the mouse or the focus comes to it anew, not when the mouse only moves off a
        // panel that Esc closed while the focus stays in the row
        row.addEventListener('mouseenter', () => {
            over = row;
            row.classList.remove('is-shut');
            tell();
        });
        row.addEventListener('mouseleave', () => {
            over = null;
            if (!row.contains(document.activeElement)) {
                row.classList.remove('is-shut');
            }
            tell();
        });
        row.addEventListener('focusin', (event) => {
            if (!row.contains(event.relatedTarget)) {
                row.classList.remove('is-shut');
            }
            tell();
        });
        row.addEventListener('focusout', (event) => {
            if (!row.contains(event.relatedTarget) && row !== over) {
                row.classList.remove('is-shut');
            }
            setTimeout(tell); // once the focus is where it goes
        });
    });
    [wide, desk].forEach((limit) => limit.addEventListener?.('change', tell));
    tell();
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
            if (!row.contains(document.activeElement) && row !== over) {
                return;
            }
            if (row.querySelector('.sf-hc__sub').contains(document.activeElement)) {
                row.querySelector('.sf-hc__link').focus();
            }
            row.classList.add('is-shut');
        });
        tell();
    });
}
