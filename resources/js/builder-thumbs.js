// The small picture of a ready-made page or block, drawn from the kinds of its blocks (board 27, `thumb`):
// a new template has one without anybody taking a screenshot. The server sends the outline (the kinds and
// the few settings that change the drawing) and the website's colours; the drawing is decoration only.

const TEXT = '#1e293b';
const MUTED = '#7c8aa3';
const LINE = '#ccd4e1';

// A picture as tall as this stacks the blocks of a whole page; a shorter one centres the first three.
const PAGE_HEIGHT = 110;

// The colours drawn when the website's own could not be read.
const DEFAULTS = { brand: '#2050a0', image: '#a9bce0', soft: '#eef2fa', hill: '#7f97c9', dark: '#0f172a', accent: '#2050a0', button: '#2050a0', play: '#ffffff' };

/**
 * The SVG of an outline: `blocks` are [kind, settings?] pairs, `height` the height in a 160 wide box.
 */
export function thumbSvg(blocks, height, colours) {
    const c = { ...DEFAULTS, ...colours };
    const { image: IM, soft: SO, dark: D2, accent: AC, button: BT, hill, play } = c;
    const H = height;
    let o = '';
    let y = 0;
    const r = (x, yy, w, h, f, rx) => { o += `<rect x="${x}" y="${y + yy}" width="${w}" height="${h}" rx="${rx == null ? 1 : rx}" fill="${f}"/>`; };
    const bx = (x, yy, w, h, f) => { o += `<rect x="${x + 0.5}" y="${y + yy + 0.5}" width="${w - 1}" height="${h - 1}" rx="2.5" fill="${f || '#fff'}" stroke="${LINE}"/>`; };
    const ci = (x, yy, q, f) => { o += `<circle cx="${x}" cy="${y + yy}" r="${q}" fill="${f}"/>`; };
    const hd = (p) => {
        if (!p.heading) {
            return 5;
        }
        r(56, 6, 48, 4, TEXT, 2);

        return 15;
    };
    const grid = (n, x0, w, g, fn) => {
        const cw = (w - g * (n - 1)) / n;
        for (let i = 0; i < n; i++) {
            fn(x0 + i * (cw + g), cw, i);
        }
    };
    const mount = (x, yy, w, h) => { o += `<path d="M${x} ${y + yy + h}l${w * 0.3} -${h * 0.45} ${w * 0.18} ${h * 0.2} ${w * 0.2} -${h * 0.3} ${w * 0.32} ${h * 0.55}z" fill="${hill}"/>`; };
    const draw = {
        hero: () => { r(0, 0, 160, 60, D2, 0); r(12, 16, 70, 6, '#fff', 3); r(12, 27, 54, 3.5, 'rgba(255,255,255,.72)', 1.7); r(12, 38, 26, 9, BT, 2); bx(42, 38, 26, 9, 'none'); return 60; },
        hero_slider: (p) => {
            const list = !!p.list;
            const ads = p.ads || 0;
            const x = list ? 44 : 0;
            const w = 160 - x - (ads ? 34 : 0);
            if (list) {
                bx(4, 4, 37, 58);
                r(4, 4, 37, 8, AC, 2);
                for (let i = 0; i < 6; i++) {
                    r(9, 16 + i * 7.4, i % 2 ? 20 : 26, 2.6, MUTED, 1.3);
                }
            }
            r(x, list ? 4 : 0, w, list ? 58 : 60, D2, list ? 3 : 0);
            const q = x + 10;
            r(q, 18, Math.min(62, w - 22), 5.5, '#fff', 2.7);
            r(q, 28, Math.min(46, w - 28), 3.2, 'rgba(255,255,255,.72)', 1.6);
            r(q, 37, 22, 8, BT, 2);
            [0, 1, 2].forEach((i) => ci(x + w / 2 - 7 + i * 7, 54, 1.7, i ? 'rgba(255,255,255,.55)' : '#fff'));
            if (ads) {
                [0, 1].forEach((i) => r(x + w + 3, 4 + i * 30, 28, 28, IM, 3));
            }

            return list ? 66 : 60;
        },
        page_header: () => { r(0, 0, 160, 30, D2, 0); r(50, 10, 60, 5, '#fff', 2.5); r(60, 19, 40, 3, 'rgba(255,255,255,.72)', 1.5); return 30; },
        about: () => { r(12, 10, 50, 4.5, TEXT, 2); [0, 1, 2, 3].forEach((i) => r(12, 20 + i * 6, i === 3 ? 34 : 62, 2.6, MUTED, 1.3)); r(12, 46, 22, 7, AC, 2); r(86, 8, 62, 46, IM, 3); mount(86, 8, 62, 46); return 62; },
        stats: () => { r(0, 0, 160, 30, SO, 0); grid(4, 12, 136, 10, (x, w) => { r(x + w / 2 - 9, 8, 18, 6, AC, 2); r(x + w / 2 - 11, 18, 22, 2.6, MUTED, 1.3); }); return 30; },
        features: (p) => {
            let t = hd(p);
            const n = p.items || 3;
            const per = n >= 6 ? 3 : Math.min(n, 4);
            const rows = Math.min(2, Math.ceil(n / per));
            for (let q = 0; q < rows; q++) {
                grid(per, 12, 136, 6, (x, w) => {
                    bx(x, t, w, 28);
                    if (p.variant === 'top-rule') {
                        r(x + 1, t, w - 2, 2, AC, 0);
                    } else {
                        ci(x + 8, t + 8, 3.6, AC);
                    }
                    r(x + 5, t + 15, w * 0.6, 2.8, TEXT, 1.4);
                    r(x + 5, t + 21, w * 0.72, 2.2, MUTED, 1.1);
                });
                t += 32;
            }

            return t + 4;
        },
        process: (p) => { const t = hd(p); const n = Math.min(5, p.steps || 4); r(28, t + 7.4, 104, 1.2, LINE, 0); grid(n, 12, 136, 6, (x, w) => { ci(x + w / 2, t + 8, 6, AC); r(x + w / 2 - 10, t + 19, 20, 2.8, TEXT, 1.4); r(x + w / 2 - 12, t + 25, 24, 2.2, MUTED, 1.1); }); return t + 33; },
        cards: (p, n) => { const t = hd(p); grid(n, 12, 136, 6, (x, w) => { bx(x, t, w, 38); r(x + 1, t + 1, w - 2, 22, IM, 2); mount(x + 1, t + 1, w - 2, 22); r(x + 4, t + 27, w * 0.66, 2.6, TEXT, 1.3); r(x + 4, t + 32, w * 0.4, 2.4, AC, 1.2); }); return t + 43; },
        partners: (p) => { const t = hd(p); grid(5, 12, 136, 5, (x, w) => { bx(x, t, w, 15); r(x + 5, t + 6, w - 10, 3.4, MUTED, 1.7); }); return t + 21; },
        team: (p) => { const t = hd(p); grid(4, 12, 136, 6, (x, w) => { ci(x + w / 2, t + 10, 9.5, IM); ci(x + w / 2, t + 8, 3.2, AC); r(x + w / 2 - 5, t + 12.5, 10, 4.6, AC, 2.3); r(x + w / 2 - 11, t + 23, 22, 2.8, TEXT, 1.4); r(x + w / 2 - 8, t + 28.5, 16, 2.2, MUTED, 1.1); }); return t + 35; },
        pricing: (p) => { const t = hd(p); grid(3, 12, 136, 7, (x, w, i) => { bx(x, t, w, 44, i === 1 ? SO : '#fff'); r(x + 6, t + 6, 20, 3, TEXT, 1.5); r(x + 6, t + 13, 26, 5, AC, 2); [0, 1].forEach((q) => r(x + 6, t + 23 + q * 5, 28, 2.2, MUTED, 1.1)); r(x + 6, t + 35, w - 12, 5, i === 1 ? AC : LINE, 2); }); return t + 50; },
        testimonial: (p) => { const t = hd(p); grid(3, 12, 136, 6, (x, w) => { r(x, t, w, 32, SO, 3); r(x + 5, t + 5, 8, 3.4, AC, 1.5); [0, 1].forEach((q) => r(x + 5, t + 12 + q * 5, w - 12, 2.2, MUTED, 1.1)); ci(x + 8, t + 26, 3, IM); r(x + 14, t + 25, 16, 2.4, TEXT, 1.2); }); return t + 38; },
        faq: (p) => { const t = hd(p); [0, 1, 2, 3].forEach((i) => { bx(22, t + i * 10, 116, 8.5); r(27, t + 3 + i * 10, i % 2 ? 58 : 70, 2.5, TEXT, 1.2); r(128, t + 3 + i * 10, 5, 2.5, AC, 1.2); }); return t + 44; },
        gallery: (p) => { const t = hd(p); [0, 1].forEach((q) => grid(3, 12, 136, 4, (x, w) => { r(x, t + q * 23, w, 20, IM, 2); mount(x, t + q * 23, w, 20); })); return t + 48; },
        video: (p) => { const t = hd(p); r(30, t, 100, 48, D2, 3); ci(80, t + 24, 9, BT); o += `<path d="M77 ${y + t + 19}l8 5-8 5z" fill="${play}"/>`; return t + 54; },
        form: (p) => {
            const t = hd(p);
            const m = !!p.map;
            const w = m ? 64 : 100;
            const x = m ? 12 : 30;
            [0, 1, 2].forEach((i) => bx(x, t + i * 10, w, 8));
            r(x, t + 31, 26, 8, AC, 2);
            if (m) {
                r(84, t, 64, 39, IM, 3);
                o += `<path d="M84 ${y + t + 28}L148 ${y + t + 10}M104 ${y + t}L120 ${y + t + 39}" stroke="#fff" stroke-width="2.4"/>`;
                ci(114, t + 18, 4, AC);
            }

            return t + 45;
        },
        contact: (p) => { const t = hd(p); grid(4, 12, 136, 6, (x, w) => { bx(x, t, w, 24); ci(x + w / 2, t + 8, 3.4, AC); r(x + 5, t + 15, w - 10, 2.4, MUTED, 1.2); }); return t + 30; },
        cta: () => { r(8, 5, 144, 28, D2, 4); r(18, 13, 62, 4.5, '#fff', 2.2); r(18, 21, 46, 2.8, 'rgba(255,255,255,.72)', 1.4); r(114, 14, 28, 10, BT, 2); return 38; },
        quick_links: (p) => {
            const t = hd(p);
            const n = p.items || 4;
            if (p.variant === 'grid-2x2') {
                [0, 1].forEach((q) => grid(2, 30, 100, 5, (x, w) => { bx(x, t + q * 14, w, 12); ci(x + 7, t + 6 + q * 14, 2.6, AC); r(x + 13, t + 4.7 + q * 14, w - 22, 2.6, TEXT, 1.3); }));

                return t + 31;
            }
            grid(Math.min(4, n), 12, 136, 6, (x, w) => { bx(x, t, w, 12); ci(x + 6, t + 6, 2.4, AC); r(x + 11, t + 4.7, w - 16, 2.6, TEXT, 1.3); });

            return t + 18;
        },
        branches: (p) => { const t = hd(p); grid(3, 12, 136, 6, (x, w) => { bx(x, t, w, 34); ci(x + 8, t + 8, 3.4, AC); r(x + 14, t + 6.6, w - 22, 2.8, TEXT, 1.4); [0, 1, 2].forEach((q) => r(x + 5, t + 16 + q * 5, w - 12 - q * 6, 2.2, MUTED, 1.1)); }); return t + 40; },
        text: () => { r(12, 6, 50, 4, TEXT, 2); [0, 1, 2].forEach((i) => r(12, 15 + i * 5.4, i === 2 ? 80 : 134, 2.5, MUTED, 1.2)); return 35; },
    };
    const kinds = {
        product_grid: (p) => draw.cards(p, 4),
        entry_grid: (p) => draw.cards(p, 3),
        latest_posts: (p) => draw.cards(p, 3),
    };
    const one = ([type, props]) => (kinds[type] || (Object.hasOwn(draw, type) && type !== 'cards' ? draw[type] : draw.text))(props || {});
    const open = '<svg xmlns="http://www.w3.org/2000/svg" viewBox=';
    if (H > PAGE_HEIGHT) {
        for (let i = 0; i < blocks.length && y < H; i++) {
            y += one(blocks[i]);
        }

        return `${open}"0 0 160 ${H}"><rect width="160" height="${H}" fill="#fff"/>${o}</svg>`;
    }
    for (let i = 0; i < Math.min(3, blocks.length); i++) {
        y += one(blocks[i]);
    }
    const W = Math.max(160, (160 * y) / H);
    const k = (W - 160) / 2;

    return `${open}"${-k} ${-Math.max(0, (H - y) / 2)} ${W} ${Math.max(H, y)}"><rect x="${-k}" y="-90" width="${W}" height="400" fill="#fff"/>${o}</svg>`;
}

/** The picture as the background of its box. */
export function thumbStyle(blocks, height, colours) {
    return `background:#fff url("data:image/svg+xml,${encodeURIComponent(thumbSvg(blocks, height, colours)).replace(/'/g, '%27')}") top center/100% auto no-repeat;`;
}
