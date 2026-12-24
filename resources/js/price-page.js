// The public price page (/bang-gia): the ‹ › buttons beside the plan cards, and dragging a wide row with
// the mouse. Choosing the month or the year is plain CSS on two radio buttons, the questions are
// <details>: prices, the switch and every button work without this file.

const cards = document.getElementById('bp-cards');
const steps = document.querySelectorAll('[data-bp-step]');

if (cards) {
    steps.forEach((button) => {
        button.hidden = false;
        button.addEventListener('click', () => {
            const card = cards.querySelector('.bp-card');
            const width = card ? card.getBoundingClientRect().width + 16 : 300;
            const still = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
            cards.scrollBy({ left: Number(button.dataset.bpStep) * width, behavior: still ? 'auto' : 'smooth' });
        });
    });
}

// Mouse only: a finger scrolls the row by itself. Under six pixels it is a click, not a drag.
document.querySelectorAll('[data-bp-drag]').forEach((row) => {
    let from = null;
    let dragged = false;

    row.addEventListener('pointerdown', (event) => {
        dragged = false;
        if (event.pointerType === 'mouse' && event.button === 0 && row.scrollWidth > row.clientWidth) {
            from = { x: event.clientX, left: row.scrollLeft };
        }
    });
    row.addEventListener('pointermove', (event) => {
        if (!from || (!dragged && Math.abs(event.clientX - from.x) < 6)) {
            return;
        }
        if (!dragged) {
            dragged = true;
            row.setPointerCapture(event.pointerId);
            row.classList.add('is-drag');
        }
        row.scrollLeft = from.left - (event.clientX - from.x);
    });
    const end = () => {
        from = null;
        row.classList.remove('is-drag');
    };
    ['pointerup', 'pointercancel', 'lostpointercapture'].forEach((name) => row.addEventListener(name, end));
    // a link the drag ended on is not opened, and the browser's own link drag never starts
    row.addEventListener('click', (event) => {
        if (dragged) {
            event.preventDefault();
            dragged = false;
        }
    }, true);
    row.addEventListener('dragstart', (event) => event.preventDefault());
});
