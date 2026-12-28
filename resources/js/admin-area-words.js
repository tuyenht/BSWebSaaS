// Which words of a writing area (proseAreas, admin-rich-editor.js) are the newest. One rule for its whole
// life: the form's own state (what the hidden [data-pv-sync] field is bound to) holds them, never the HTML
// of the last redraw. What is written goes there at once, sent or not; a request that fails leaves it
// there; an undo, a restored version or a translation arrives there. So an area starts, is drawn again and
// comes back from it. Only one thing can make the state older than the member: the answer to a request sent
// before the last words, when the server spells or changes that text its own way (Livewire then puts the
// server's text over them). keepNewest() puts the newer words back and has them sent, in the block they were
// written in, wherever the answer put it: each block is known by its id (idOf). `node --test tests/js/admin-prose-areas.test.mjs`.

const BLOCK = /^blocks\.(\d+)\.(.+)$/;
const BODY = 'bodyHtml';
const FIELD = '[data-pv-sync]';

const at = (data, path) => path.split('.').reduce((v, key) => v?.[key], data);
const pathOf = (field) => field.getAttribute('wire:model');
const held = (wire, path) => wire.$get(path, false);

/** The text the form holds for a hidden field; on no form (a test page) the field's own value. */
export function formText(field) {
    const wire = field.closest('[wire\\:id]')?.$wire;

    return wire ? held(wire, pathOf(field)) : field.value;
}

// the hidden fields of one form (a form inside it has its own)
const fieldsOf = (root) => Array.from(root.querySelectorAll(FIELD)).filter((field) => field.closest('[wire\\:id]') === root);

// What a block is known by: a page's block has an id; the blocks of a shared block and of a category band
// have one while their form is open (FormBlockIds). Never its place, its kind or its text: two blocks can
// have the same.
const idOf = (block) => block?.form_id ?? block?.id;

/** What is sent for $path, and the id of its block (none for a field that is in no block). */
function sentAt(wire, path) {
    const i = BLOCK.exec(path)?.[1];

    return { html: held(wire, path), id: i === undefined ? undefined : idOf(held(wire, `blocks.${i}`)) };
}

/**
 * Where the text of $path stands in the server's answer; null when it is gone. A page that is one written
 * text holds it in `bodyHtml`, a page of blocks in the block `proseId`: the answer may turn one into the other.
 */
function placeOf(path, sent, data) {
    const [, i, prop] = BLOCK.exec(path) || [];
    if (i === undefined && !(path === BODY && data.prose === false)) {
        return path;
    }
    const id = i === undefined ? data.proseId : sent.id;
    if (!id) {
        return null;
    }
    if (data.prose && data.proseId === id) {
        return BODY;
    }
    const place = Object.entries(data.blocks || {}).find(([, block]) => idOf(block) === id)?.[0];

    return place === undefined ? null : `blocks.${place}.${prop ?? 'props.html'}`;
}

/** The running engines: { root, push(), back(path, html), moved(field), sync() }, added and removed by proseAreas. */
export const engines = new Set();
let watching = null;

export function keepNewest(lw = window.Livewire) {
    if (watching === lw || typeof lw?.interceptMessage !== 'function') {
        return;
    }
    watching = lw;
    // called as a request is made up: the form holds exactly what it carries
    lw.interceptMessage(({ message, onSuccess }) => {
        const { el: root, $wire: wire } = message.component || {};
        const fields = root && wire ? fieldsOf(root) : [];
        if (fields.length === 0) {
            return;
        }
        const locale = held(wire, 'locale');
        const sent = new Map(fields.map((field) => [pathOf(field), sentAt(wire, pathOf(field))]));
        const each = (fn) => engines.forEach((engine) => root.contains(engine.root) && fn(engine));

        onSuccess(({ onSync, onMorphed }) => {
            // before the answer is put into the form: letters typed a moment ago are in it too
            each((engine) => engine.push());
            const newest = new Map([...sent.keys()].map((path) => [path, held(wire, path)]));
            const back = [];
            onSync(() => {
                const data = message.component.canonical;
                // another language's text in the same place is not the one that was written in
                const place = new Map([...sent].map(([path, was]) => [path, held(wire, 'locale') === locale ? placeOf(path, was, data) : null]));
                for (const [path, to] of place) {
                    if (to !== path) {
                        // another block stands here now: with its own text, whatever was being written here
                        const own = at(data, path);
                        if (typeof own === 'string' && held(wire, path) !== own) {
                            wire.$set(path, own, false);
                        }
                        fieldsOf(root).filter((field) => pathOf(field) === path).forEach((field) => each((engine) => engine.moved(field)));
                    }
                }
                for (const [path, to] of place) {
                    const mine = newest.get(path);
                    if (to !== null && typeof mine === 'string' && mine !== sent.get(path).html && held(wire, to) !== mine) {
                        wire.$set(to, mine, false);
                        back.push([to, mine]);
                    }
                }
            });
            onMorphed(() => {
                for (const [path, mine] of back) {
                    // the form's own frame of a written body: one that runs, and one that starts with this answer
                    each((engine) => engine.back(path, mine));
                    root.querySelectorAll(`[data-rich-editor][data-rich-target="${path}"]`).forEach((frame) => (frame.value = mine));
                    const on = fieldsOf(root).filter((field) => pathOf(field) === path);
                    const cards = on.map((field) => field.closest('[data-pv-send]'));
                    const field = on.find((f, i) => cards[i]) || on[0];
                    if (field) {
                        // said again, as when they were written: they are not sent yet
                        field.value = mine;
                        field.dispatchEvent(new Event('input', { bubbles: true }));
                        if (cards.some(Boolean) && !on.some((f) => f.parentElement.contains(document.activeElement))) {
                            field.dispatchEvent(new Event('change', { bubbles: true }));
                        }
                    }
                }
                each((engine) => engine.sync());
            });
        });
    });
}
