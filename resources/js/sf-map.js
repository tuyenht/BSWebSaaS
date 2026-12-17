// Click-to-load map (partials/sf-map-load: the contact block and the form beside a map), loaded only by
// a page with one. The server prints a placeholder with a real button and keeps the map's address in
// data-src, so nothing is requested from the map host until the visitor presses the button. On the
// press the map's frame takes the placeholder's place in the same box (the box keeps its size, so
// nothing below moves) and the focus moves to it, so a keyboard user stays in place.
const ADDRESS = /^(?:https?:\/\/|\/(?!\/))/i;

for (const box of document.querySelectorAll('[data-sf-map]')) {
    const button = box.querySelector('button');
    const src = box.dataset.src || '';
    if (!button || !ADDRESS.test(src)) {
        continue;
    }

    button.addEventListener('click', () => {
        const frame = document.createElement('iframe');
        frame.className = 'sf-map__frame';
        frame.src = src;
        frame.title = box.dataset.title || '';
        frame.setAttribute('referrerpolicy', 'no-referrer-when-downgrade');
        frame.setAttribute('sandbox', 'allow-scripts allow-same-origin allow-popups');
        box.replaceChildren(frame);
        box.classList.add('sf-map__box--on');
        frame.focus();
    }, { once: true });
}
