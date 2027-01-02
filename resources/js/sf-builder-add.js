// Adding on the page itself, in the page builder's preview frame (board 27, .pb3-addbtn and .pb3-bgchip):
// used only by sf-builder-bridge.js, which loads it when the editor offers the chosen block a button. The
// editor says which buttons (a field, a kind and the words on it) and is told which field was pressed;
// nothing here changes the page's words. The buttons lie on the bridge's layer; the ones that stand between
// the page's words get a room of their own in the page, empty and only in this frame, so they cover nothing.

const KINDS = ['btn', 'line', 'pic', 'bg', 'col', 'part'];
const ICONS = {
    add: 'M11 11V5H13V11H19V13H13V19H11V13H5V11H11Z',
    edit: 'M20 3C20.5523 3 21 3.44772 21 4V5.757L19 7.757V5H5V13.1L9 9.1005L13.328 13.429L11.9132 14.8422L9 11.9289L5 15.928V19H15.533L16.2414 19.0012L17.57 17.671L18.8995 19H19V16.242L21 14.242V20C21 20.5523 20.5523 21 20 21H4C3.45 21 3 20.55 3 20V4C3 3.44772 3.44772 3 4 3H20ZM21.7782 7.80761L23.1924 9.22183L15.4142 17L13.9979 16.9979L14 15.5858L21.7782 7.80761ZM15.5 7C16.3284 7 17 7.67157 17 8.5C17 9.32843 16.3284 10 15.5 10C14.6716 10 14 9.32843 14 8.5C14 7.67157 14.6716 7 15.5 7Z',
    pic: 'M2.9918 21C2.44405 21 2 20.5551 2 20.0066V3.9934C2 3.44476 2.45531 3 2.9918 3H21.0082C21.556 3 22 3.44495 22 3.9934V20.0066C22 20.5552 21.5447 21 21.0082 21H2.9918ZM20 15V5H4V19L14 9L20 15ZM20 17.8284L14 11.8284L6.82843 19H20V17.8284ZM8 11C6.89543 11 6 10.1046 6 9C6 7.89543 6.89543 7 8 7C9.10457 7 10 7.89543 10 9C10 10.1046 9.10457 11 8 11Z',
};
const icon = (name) => `<svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" focusable="false"><path d="${ICONS[name]}"/></svg>`;

/** `layer` is the bridge's layer, `send` its way up, `field` the field a text node was drawn from, `inv` the page's scale. */
export function adding({ layer, send, field, inv }) {
    let now = { i: -1, list: [] };
    let made = [];

    const roots = () => Array.from(document.querySelectorAll(`[data-pb-i="${now.i}"]`));
    const one = (selector, from = null) => (from ? [from] : roots()).map((r) => (r.matches(selector) ? r : r.querySelector(selector))).find(Boolean) ?? null;
    // the item of a list that field `name` was drawn in
    const itemOf = (name) => {
        for (const root of roots()) {
            const walk = document.createTreeWalker(root, 4 /* text */);
            while (walk.nextNode()) {
                if (field(walk.currentNode) === name) {
                    return walk.currentNode.parentElement?.closest('li') ?? null;
                }
            }
        }

        return null;
    };
    const room = (className = '') => {
        const el = document.createElement('span');
        el.className = `pbx-room ${className}`.trim();
        el.setAttribute('aria-hidden', 'true');

        return el;
    };

    // where a button stands: { at: the element it covers, made: whether that is a room put in for it }
    const spot = ({ path, kind }) => {
        const [prop, n] = path.split('.');
        if (kind === 'col') {
            // an empty column takes no room on a phone: here it does while its button stands in it
            const cell = one('.sf-cols__grid')?.children[n - 1];
            const at = room('pbx-room--col');
            const hid = !!cell?.classList.contains('sf-cols__col--empty');
            cell?.classList.remove('sf-cols__col--empty');
            cell?.append(at);

            return cell && { at, made: true, undo: () => hid && cell.classList.add('sf-cols__col--empty') };
        }
        if (kind === 'part') {
            // only where the page keeps the place of a part with no picture (columns.blade.php)
            const at = one(`[data-pb-nopic="${n}"]`);

            return at && { at };
        }
        const slide = prop === 'slides' ? one(`[data-pb-slide="${n}"]`) : null;
        if (prop === 'slides' && !(slide && (slide.classList.contains('is-active') || !one('[data-sf-slider]')))) {
            return null;
        }
        if (kind === 'bg') {
            const at = slide ?? one('.hero, .page-band');

            return at && { at };
        }
        if (kind === 'btn') {
            const row = slide ? one('.sf-slide__ctas', slide) ?? one('.sf-slide__content', slide) : one('.hero__content');
            const at = room('pbx-room--btn');
            row?.append(at);

            // the banner's own words say which ink reads on it: the row around them may keep the page's
            return row && { at, made: true, ink: one('h1, h2, h3', slide ?? row) ?? row };
        }
        if (kind === 'line') {
            const plan = itemOf(`plans.${n}.name`);
            const at = room();
            const after = plan?.querySelector('.sf-plan__features');
            const before = plan?.querySelector('.sf-plan__cta');
            after ? after.after(at) : before ? before.before(at) : plan?.append(at);

            return plan && { at, made: true };
        }
        if (prop === 'image_url') {
            const about = one('.about');
            const at = document.createElement('div');
            at.className = 'about__media pbx-nopic';
            about?.append(at);

            return about && { at, made: true };
        }
        const at = path.endsWith('.icon')
            ? (itemOf(`items.${n}.title`) ?? itemOf(`items.${n}.label`))?.querySelector('.sf-fcard__icon, .sf-feature__icon, .sf-hcard__icon, .sf-card__icon, .sf-qlinks__icon')
            : itemOf(prop === 'members' ? `members.${n}.name` : `items.${n}.quote`)?.querySelector('[class*="sf-member__photo"], [class*="sf-quote__avatar"]');

        return at ? { at } : null;
    };

    const clear = () => {
        made.forEach((m) => {
            m.b.remove();
            if (m.made) {
                m.at.remove();
            }
            m.undo?.();
        });
        made = [];
    };

    const boxOf = (el) => {
        const r = el.getBoundingClientRect();

        return { x: r.left, y: r.top, w: r.width, h: r.height };
    };
    const over = (a, b) => Math.max(0, Math.min(a.x + a.w, b.x + b.w) - Math.max(a.x, b.x)) * Math.max(0, Math.min(a.y + a.h, b.y + b.h) - Math.max(a.y, b.y));

    // the banner's button in its corner (board 27: 12px from the side, 40px from the top; 6px and 6px on a
    // phone-wide page), or, where the page's words or the builder's own buttons are there, in the first
    // corner that is free of them
    const corner = (at, b) => {
        const s = inv();
        const box = boxOf(at);
        const { w, h } = boxOf(b);
        const busy = [];
        const walk = document.createTreeWalker(at, 4 /* text */);
        while (walk.nextNode()) {
            if (walk.currentNode.data.trim() !== '' && typeof document.createRange === 'function') {
                const range = document.createRange();
                range.selectNodeContents(walk.currentNode);
                busy.push(...Array.from(range.getClientRects?.() ?? [], (r) => ({ x: r.left, y: r.top, w: r.width, h: r.height })));
            }
        }
        layer.querySelectorAll('.pbx-sl-arr, .pbx-sl-count, .pbx-sl-dot, .pbx-ins.is-on .pbx-pill, .pbx-add--btn').forEach((el) => busy.push(boxOf(el)));
        const phone = window.innerWidth <= 640;
        const side = (phone ? 6 : 12) * s;
        const left = box.x + side;
        const right = box.x + box.w - w - side;
        const foot = box.y + box.h - h - 12 * s;
        const tries = [[left, box.y + (phone ? 6 : 40) * s], [left, foot], [right, foot], [left, box.y + 8 * s], [right, box.y + 52 * s]]
            .map(([x, y]) => ({ x, y, hit: busy.reduce((sum, r) => sum + over({ x, y, w, h }, r), 0) }));

        return tries.find((c) => c.hit === 0) ?? tries.reduce((a, c) => (c.hit < a.hit ? c : a));
    };

    const place = () => {
        const s = inv();
        // the rooms first: each one moves what stands under it. A column's gives its width and takes the height
        made.filter((m) => m.kind === 'col').forEach((m) => {
            m.b.style.width = boxOf(m.at).w + 'px';
            m.at.style.height = boxOf(m.b).h + 'px';
        });
        made.filter((m) => m.kind === 'btn' || m.kind === 'line').forEach((m) => {
            const r = boxOf(m.b);
            Object.assign(m.at.style, { width: r.w + 'px', height: r.h + 'px' });
            m.at.style.setProperty('--pbx-i', String(s));
        });
        made.forEach((m) => {
            const r = boxOf(m.at);
            m.b.hidden = r.w === 0 && r.h === 0;
            if (m.kind === 'pic') {
                const edge = m.at.closest('ul')?.getBoundingClientRect();
                m.b.hidden ||= !!edge && edge.width > 0 && (r.x < edge.left - 1 || r.x + r.w > edge.right + 1);
                // a small picture's place still has 24 real pixels to press: more to the left and below, as the
                // name stands on its right and the quote above it
                const w = Math.max(r.w, 24 * s);
                const h = Math.max(r.h, 24 * s);
                Object.assign(m.b.style, { width: w + 'px', height: h + 'px' });
                r.x = Math.max(0, r.x + r.w - w);
                m.b.style.borderRadius = window.getComputedStyle(m.at).borderRadius;
            }
            if (m.kind === 'part') {
                Object.assign(m.b.style, { width: r.w + 'px', height: r.h + 'px', borderRadius: window.getComputedStyle(m.at).borderRadius });
            }
            const to = m.kind === 'bg' ? corner(m.at, m.b) : r;
            Object.assign(m.b.style, { left: to.x + window.scrollX + 'px', top: to.y + window.scrollY + 'px' });
        });
    };

    const paint = () => {
        const held = layer.contains(document.activeElement) ? document.activeElement.dataset.path : undefined;
        clear();
        const after = layer.querySelector(`.pbx-sl[data-i="${now.i}"]`) ?? layer.querySelector(`.pbx-pick[data-i="${now.i}"]`);
        if (!after) {
            return;
        }
        let last = after;
        for (const a of now.list) {
            const at = spot(a);
            if (!at) {
                continue;
            }
            const b = document.createElement('button');
            b.type = 'button';
            b.className = `pbx-add pbx-add--${a.kind}`;
            b.dataset.i = String(now.i);
            b.dataset.path = a.path;
            // several say the same (a plan's, a person's): the name read out says whose it is too
            if (a.kind === 'pic' || typeof a.name === 'string') {
                b.setAttribute('aria-label', a.name ?? a.text);
            }
            if (a.kind === 'pic') {
                b.title = a.text;
                b.innerHTML = at.made ? icon('pic') : '';
            } else {
                b.innerHTML = icon({ bg: 'edit', part: 'pic' }[a.kind] ?? 'add');
                const words = document.createElement('span');
                words.textContent = a.text;
                b.append(words);
                if (a.kind === 'bg') {
                    b.title = a.text;
                }
            }
            if (at.ink) {
                b.style.color = window.getComputedStyle(at.ink).color;
            }
            b.addEventListener('click', () => send({ type: 'add', i: now.i, path: a.path }));
            b.addEventListener('keydown', (e) => {
                if (e.key === 'Escape') {
                    // back to the block's own button
                    e.preventDefault();
                    e.stopPropagation();
                    layer.querySelector(`.pbx-pick[data-i="${now.i}"]`)?.focus({ preventScroll: true });
                }
            });
            last.after(b);
            last = b;
            made.push({ ...at, b, kind: a.kind });
        }
        place();
        if (held) {
            made.find((m) => m.b.dataset.path === held)?.b.focus({ preventScroll: true });
        }
    };

    return {
        place,
        paint,
        set: (d) => {
            const list = d.list.filter((a) => a && typeof a.path === 'string' && typeof a.text === 'string' && KINDS.includes(a.kind)).slice(0, 60);
            const same = d.i === now.i && JSON.stringify(list) === JSON.stringify(now.list) && made.every((m) => m.b.isConnected && m.at.isConnected);
            now = { i: d.i, list };
            if (!same) {
                paint();
            }
        },
    };
}
