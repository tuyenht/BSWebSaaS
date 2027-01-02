// Measures the header and footer templates on the made-up websites written by
// tests/Tools/RenderChromeMatrixTest.php: every page at 1280, 1000 and 390 (the home page also at 320), text
// size 1x, in one Chromium with several pages at once. Per page and width, inside header and footer, as the page
// stands and with everything on it opened (the phone menu with its lists unfolded and each of its tabs, the search
// panel, every list and large panel of the menu row, the lists of a row, the folded places of the footer):
//
//   - the page wider than the window (the widest element is named); an opened panel leaving the window;
//   - words cut off, broken over two lines or laid over each other; an element sticking out of its row;
//   - contrast of every text, of a field's placeholder and typed value and of a list's chosen words (4.5:1, large
//     text 3:1), of icons and of the edge of fields (3:1) against the painted ground: the pixels behind it with
//     words and icons hidden, so gradients and photographs count;
//   - targets under 24 × 24 px (a link inside a sentence is not counted);
//   - axe, WCAG 2 A and AA rules; a second h1, a duplicate id, an unnamed landmark; what axe cannot decide is
//     counted by rule and fails nothing;
//   - the menu: under the row's width a click on the menu button opens the phone menu, which holds every main link,
//     the last one reached by scrolling; on a wide screen every main link is in the row or under «Thêm», and the
//     phone menu stays only where the row has no room for its first links;
//   - the footer's last line can be read above what floats over the page's end; a picture that never loads;
//   - console errors and failed requests (other hosts are cut off and not counted).
//
// Writes <out>/results.json, <out>/table.md (template × website, one table per width) and <out>/shots/: header
// and footer of every template on website F at 1280 and 390, and of every page, width and opened part with a fault.
// Nothing is dropped silently: what could not be judged takes the `pass` from its cell and sets the exit code, and
// both files list what the time budget leaves out and what is not judged by rule. The opened parts of a header that
// is the same on several pages, letter by letter down to the page under it, are measured on one of them and count
// for all.
//
//   node scripts/storefront/chrome-matrix.mjs [--dir=.preview-out/chrome-matrix] [--public=public] [--out=<dir>]
//       [--jobs=4] [--minutes=15] [--only=<regex on the file name>] [--widths=1280,1000,390,320] [--port=8249]
//
// Needs the `playwright` package: PLAYWRIGHT_DIR names the node_modules folder that holds it when it is not
// installed here. Exit 0 = everything measured and nothing found, 1 = a fault, a page left out or a part that could
// not be judged, 2 = could not run.
import { createHash } from 'node:crypto';
import { createReadStream, existsSync, mkdirSync, readFileSync, rmSync, statSync, writeFileSync } from 'node:fs';
import { createServer } from 'node:http';
import { dirname, extname, join, normalize, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const repo = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const args = process.argv.slice(2);
const opt = (name, fallback) => (args.find((a) => a.startsWith(`--${name}=`)) ?? `=${fallback}`).split('=').slice(1).join('=');
const dir = resolve(opt('dir', join(repo, '.preview-out/chrome-matrix')));
const publicDir = resolve(opt('public', join(repo, 'public')));
const out = resolve(opt('out', dir));
const jobs = Number(opt('jobs', '4'));
const minutes = Number(opt('minutes', '15'));
const port = Number(opt('port', '8249'));
const only = opt('only', '');
const widths = opt('widths', '1280,1000,390,320').split(',').map(Number);
if (!existsSync(join(dir, 'manifest.json'))) {
    console.error(`no manifest.json in ${dir}: run tests/Tools/RenderChromeMatrixTest.php first`);
    process.exit(2);
}
const manifest = JSON.parse(readFileSync(join(dir, 'manifest.json'), 'utf8'));

let chromium;
let axeSource;
try {
    const from = process.env.PLAYWRIGHT_DIR;
    ({ chromium } = await import(from ? pathToFileURL(join(from, 'playwright/index.mjs')).href : 'playwright'));
    axeSource = readFileSync(join(repo, 'node_modules/axe-core/axe.min.js'), 'utf8');
} catch (e) {
    console.error(`playwright or axe-core is missing (PLAYWRIGHT_DIR?): ${e.message}`);
    process.exit(2);
}

const types = { '.html': 'text/html; charset=utf-8', '.css': 'text/css', '.js': 'text/javascript', '.json': 'application/json', '.svg': 'image/svg+xml',
    '.webp': 'image/webp', '.jpg': 'image/jpeg', '.png': 'image/png', '.woff2': 'font/woff2', '.ico': 'image/x-icon' };
const server = createServer((req, res) => {
    const path = normalize(decodeURIComponent(new URL(req.url, 'http://x').pathname));
    if (path === '/_view' || path.startsWith('/_view/') || path === '/favicon.ico') {
        res.writeHead(204);
        res.end();
        return;
    }
    // the copy of the built css/js beside the pages comes before public/
    const file = path.startsWith('/p/') ? join(dir, 'pages', path.slice(3))
        : path.startsWith('/media/') ? join(dir, path)
            : [join(dir, path), join(publicDir, path)].find((f) => existsSync(f)) ?? join(publicDir, path);
    if (path.includes('..') || !existsSync(file) || !statSync(file).isFile()) {
        res.writeHead(404);
        res.end();
        return;
    }
    res.writeHead(200, { 'Content-Type': types[extname(file)] ?? 'application/octet-stream' });
    createReadStream(file).pipe(res);
});
await new Promise((ok, fail) => { server.once('error', fail); server.listen(port, '127.0.0.1', ok); }).catch((e) => {
    console.error(`port ${port}: ${e.message}`);
    process.exit(2);
});
const origin = `http://127.0.0.1:${port}`;

// Everything below runs in the page.

// Names the parts the next pass measures: [selector or element, name of the state].
const MARK = (roots) => {
    for (const e of document.querySelectorAll('[data-matrix]')) { e.removeAttribute('data-matrix'); }
    for (const [selector, state] of roots) {
        for (const e of document.querySelectorAll(selector)) { e.setAttribute('data-matrix', state); }
    }
};

const MEASURE = async (opened) => {
    const box = (e) => e.getBoundingClientRect();
    const name = (e) => e.tagName.toLowerCase() + [...e.classList].slice(0, 3).map((c) => '.' + c).join('');
    const words = (s) => s.trim().replace(/\s+/g, ' ').slice(0, 30);
    // out of every visitor's sight, whatever its class says: cut to nothing, or left of or above the page
    const away = new Map();
    const unseen = (e) => {
        if (!e || e === document.documentElement) { return false; }
        if (!away.has(e)) {
            const cs = getComputedStyle(e), r = box(e);
            const cut = cs.position === 'absolute' && /^rect\((0px|1px|auto)(,? (0px|1px|auto)){3}\)$/.test(cs.clip) && cs.clip !== 'rect(auto, auto, auto, auto)';
            const gone = cut || /^inset\((50|100)%/.test(cs.clipPath) || (cs.overflowX !== 'visible' && (r.width <= 1 || r.height <= 1))
                || (r.width > 0 && r.right + scrollX <= 0) || (r.height > 0 && r.bottom + scrollY <= 0);
            away.set(e, gone || unseen(e.parentElement));
        }
        return away.get(e);
    };
    const seen = new Map();
    const shown = (e) => {
        if (!seen.has(e)) { seen.set(e, e.checkVisibility({ visibilityProperty: true, opacityProperty: true }) && !e.closest('noscript') && box(e).width > 1 && box(e).height > 1 && !unseen(e)); }
        return seen.get(e);
    };
    const regionOf = (e) => e?.closest?.('footer.sf-rw__foot') ? 'footer' : e?.closest?.('header.sf-rw__head, .sf-rw__notice') ? 'header' : 'page';
    const stateOf = (e) => e?.closest?.('[data-matrix]')?.getAttribute('data-matrix') || opened;
    const faults = [];
    const add = (kind, el, detail) => faults.push({ kind, region: regionOf(el), state: stateOf(el), detail });
    // parts that could not be judged; what no rule asks of a template (told in the files, takes no `pass`)
    const unjudged = [];
    const miss = (el, detail) => unjudged.push({ region: regionOf(el), state: stateOf(el), detail });
    const exempt = {};
    const spare = (what) => { exempt[what] = (exempt[what] ?? 0) + 1; };
    const regions = [...document.querySelectorAll('[data-matrix]')];
    const all = regions.flatMap((r) => [r, ...r.querySelectorAll('*')]).filter((e) => e.tagName !== 'HEADER' && shown(e));
    const content = (e) => { const cs = getComputedStyle(e), r = box(e); return { left: r.left + parseFloat(cs.borderLeftWidth) + parseFloat(cs.paddingLeft), right: r.right - parseFloat(cs.borderRightWidth) - parseFloat(cs.paddingRight), top: r.top + parseFloat(cs.borderTopWidth) + parseFloat(cs.paddingTop), bottom: r.bottom - parseFloat(cs.borderBottomWidth) - parseFloat(cs.paddingBottom) }; };

    // 1. sideways overflow
    const doc = document.documentElement;
    const view = doc.clientWidth;
    const scrolls = (e) => { for (let p = e.parentElement; p && p !== document.body; p = p.parentElement) { if (getComputedStyle(p).overflowX !== 'visible') { return true; } } return false; };
    const wider = (opened ? all : [...document.querySelectorAll('body *')]).filter((e) => shown(e) && (opened || getComputedStyle(e).position !== 'fixed') && (box(e).right > view + 1 || box(e).left < -1) && !scrolls(e))
        .sort((a, b) => Math.max(box(b).right - view, -box(b).left) - Math.max(box(a).right - view, -box(a).left));
    if (doc.scrollWidth > view + 1 || wider.some((e) => regionOf(e) !== 'page')) {
        const e = wider[0];
        add('overflow', e, `page ${doc.scrollWidth} in ${view}px; widest ${e ? `${name(e)} ${Math.round(box(e).left)}..${Math.round(box(e).right)}` : 'unknown'}`);
    }
    if (opened) {
        const aside = all.find((e) => !e.matches('input, select, textarea') && ['auto', 'scroll'].includes(getComputedStyle(e).overflowX) && e.scrollWidth > e.clientWidth + 1);
        if (aside) { add('overflow', aside, `${name(aside)} holds ${aside.scrollWidth} in ${aside.clientWidth}px`); }
    }

    // 2. words cut, broken or on top of each other; elements out of their row
    // the widest line of words a window of this width has: a longer word must break somewhere
    const line = Math.max(view - 32, ...[...document.querySelectorAll('.sf-container')].filter(shown).map((e) => content(e).right - content(e).left));
    const texts = [];
    for (const region of regions) {
        const walker = document.createTreeWalker(region, NodeFilter.SHOW_TEXT);
        for (let node = walker.nextNode(); node; node = walker.nextNode()) {
            const el = node.parentElement;
            if (node.textContent.trim() === '' || !el || el.closest('option, script, style, template') || !shown(el)) { continue; }
            const range = document.createRange();
            // without the space around the words, which may reach the edge of a neighbour
            range.setStart(node, node.textContent.search(/\S/));
            range.setEnd(node, node.textContent.trimEnd().length);
            const lines = [...range.getClientRects()].filter((r) => r.width > 1 && r.height > 1);
            if (lines.length === 0) { continue; }
            texts.push({ el, node, lines });
            for (const m of node.textContent.matchAll(/[^\s\-‐–—/@.,]+/g)) {
                if (m[0].length < 2 || /[぀-ヿ㐀-鿿가-힯฀-๿]/.test(m[0])) { continue; }
                range.setStart(node, m.index);
                range.setEnd(node, m.index + m[0].length);
                const rects = [...range.getClientRects()].filter((r) => r.width > 0);
                // in a panel or a card of a set width a word longer than its whole line must break too; only the icon before the words of a fact takes room from that line
                const held = el.closest('.sf-drawer__blk, .sf-drawer__panel, .sf-bmap__card');
                const fact = held && el.closest('.sf-rw__fact');
                const icon = fact?.querySelector(':scope > .sf-icon');
                const lead = icon ? box(icon).width + (parseFloat(getComputedStyle(fact).columnGap) || 0) : 0;
                const long = rects.reduce((n, q) => n + q.width, 0) > (held ? Math.min(line, content(held).right - content(held).left - lead) : line);
                if (!long && !/[〜～]/.test(m[0]) && rects.length > 1 && rects.at(-1).top - rects[0].top > rects[0].height / 2) { add('broken word', el, `«${words(m[0])}» in ${name(el)}`); }
            }
            for (let p = el; p; p = p === region ? null : p.parentElement) {
                const cs = getComputedStyle(p);
                if (cs.display === 'contents' || (cs.overflowX === 'visible' && cs.overflowY === 'visible')) { continue; }
                const b = box(p);
                const cut = lines.some((r) => (cs.overflowX !== 'visible' && cs.overflowX !== 'auto' && cs.overflowX !== 'scroll' && (r.right > b.right + 1.5 || r.left < b.left - 1.5))
                    || (cs.overflowY !== 'visible' && cs.overflowY !== 'auto' && cs.overflowY !== 'scroll' && (r.bottom > b.bottom + 2.5 || r.top < b.top - 2.5)));
                if (cut) { add('cut words', el, `«${words(node.textContent)}» by ${name(p)}`); break; }
            }
        }
    }
    const rootOf = (e) => e.closest('[data-matrix]');
    const pieces = texts.flatMap((t) => t.lines.map((r) => ({ el: t.el, r, label: words(t.node.textContent) })))
        .concat(all.filter((e) => e.matches('svg, img, input, select, textarea')).map((e) => ({ el: e, r: box(e), label: name(e) })));
    const laid = (e, top) => { for (let p = e; p && p !== top; p = p.parentElement) { const pos = getComputedStyle(p).position; if (pos === 'absolute' || pos === 'fixed') { return true; } } return false; };
    const field = (e) => e.matches('input, select, textarea');
    const sign = (e) => e.matches('svg, img');
    const pairs = new Set();
    for (let i = 0; i < pieces.length; i++) {
        for (let j = i + 1; j < pieces.length; j++) {
            const a = pieces[i], b = pieces[j];
            const w = Math.min(a.r.right, b.r.right) - Math.max(a.r.left, b.r.left);
            const h = Math.min(a.r.bottom, b.r.bottom) - Math.max(a.r.top, b.r.top);
            if (w <= 2 || h <= 3 || a.el === b.el || a.el.contains(b.el) || b.el.contains(a.el) || rootOf(a.el) !== rootOf(b.el)) { continue; }
            // an icon placed on purpose over its field is not two texts on top of each other
            if ((field(a.el) && sign(b.el) && laid(b.el, rootOf(b.el))) || (field(b.el) && sign(a.el) && laid(a.el, rootOf(a.el)))) { continue; }
            const pair = `«${a.label}» and «${b.label}»`;
            if (!pairs.has(pair) && pairs.size < 5) { add('overlap', a.el, pair); }
            pairs.add(pair);
        }
    }
    for (const row of document.querySelectorAll('.sf-rw')) {
        // a row laid over the picture has no height of its own: its line is what its elements must stay in
        const body = shown(row) ? row : [...row.children].find(shown);
        if (!body || !rootOf(row)) { continue; }
        const b = box(body);
        const out = [...row.querySelectorAll('*')].find((e) => {
            if (!shown(e) || getComputedStyle(e).display === 'contents' || laid(e, body) || (e.closest('svg') && e.tagName !== 'svg')) { return false; }
            const r = box(e);
            return r.left < b.left - 1 || r.right > b.right + 1 || r.top < b.top - 1 || r.bottom > b.bottom + 1;
        });
        const inner = body === row ? row.querySelector(':scope > *') : body;
        const edge = inner ? content(inner) : null;
        const over = edge && texts.find((t) => inner.contains(t.el) && !laid(t.el, inner) && t.lines.some((l) => l.left < edge.left - 2 || l.right > edge.right + 2));
        if (over) { add('out of edge', over.el, `«${words(over.node.textContent)}» passes the edge of ${name(row)}`); }
        if (out) { add('out of row', out, `${name(out)} ${words(out.textContent)} leaves ${name(row)}`); }
    }

    // 3. fields: what they say, whether it fits, and what tells them from the page
    const opacity = (e) => { let o = 1; for (let p = e; p; p = p.parentElement) { o *= Number(getComputedStyle(p).opacity); } return o; };
    const at = (r) => ({ x: r.left + scrollX, y: r.top + scrollY, w: r.width ?? r.right - r.left, h: r.height ?? r.bottom - r.top });
    const clear = (c) => c === 'transparent' || /^rgba\(.*,\s*0\)$|\/\s*0\)$/.test(c);
    const large = (cs) => parseFloat(cs.fontSize) >= 24 || (parseFloat(cs.fontSize) >= 18.66 && Number(cs.fontWeight) >= 700);
    const pen = document.createElement('canvas').getContext('2d');
    const wide = (s, cs) => { pen.font = `${cs.fontStyle} ${cs.fontWeight} ${cs.fontSize} ${cs.fontFamily}`; pen.letterSpacing = cs.letterSpacing === 'normal' ? '0px' : cs.letterSpacing; return pen.measureText(cs.textTransform === 'uppercase' ? s.toUpperCase() : s).width; };
    const measure = [];
    const put = (el, item) => measure.push({ region: regionOf(el), state: stateOf(el), ...item });
    const fields = all.filter((e) => field(e) && !e.matches('[type="hidden"]'));
    const typed = (e) => !e.matches('[type="checkbox"], [type="radio"], [type="range"], [type="color"], [type="file"], [type="image"]');
    for (const e of fields) {
        const trap = e.closest('[aria-hidden="true"]');
        if (trap) { add('bait in sight', e, `${name(e)}[${e.getAttribute('name') ?? ''}] is hidden from screen readers only`); }
        if (e.matches(':disabled')) { spare('disabled field'); continue; }
        if (!typed(e)) { continue; }
        const label = `${name(e)}[${e.getAttribute('name') ?? e.type}]`;
        const cs = getComputedStyle(e);
        const inside = content(e);
        const rects = [at({ ...inside, top: Math.max(inside.top, (inside.top + inside.bottom) / 2 - parseFloat(cs.fontSize) * 0.6), bottom: Math.min(inside.bottom, (inside.top + inside.bottom) / 2 + parseFloat(cs.fontSize) * 0.6) })];
        const says = (what, text, style, alpha) => {
            put(e, { kind: 'contrast', label: `${what} «${words(text)}» of ${label}`, colour: style.color, opacity: opacity(e) * alpha, need: large(style) ? 3 : 4.5, rects });
        };
        if (e.tagName === 'SELECT') {
            const chosen = e.selectedOptions[0]?.textContent.trim() ?? '';
            if (chosen === '') { continue; }
            says('chosen', chosen, cs, 1);
            const copy = e.cloneNode(false);
            copy.append(new Option(chosen));
            copy.style.cssText = 'position:absolute!important;display:block!important;visibility:hidden!important;width:auto!important;min-width:0!important;max-width:none!important;flex:none!important';
            e.after(copy);
            const need = box(copy).width;
            copy.remove();
            if (need > box(e).width + 1.5) { add('cut words', e, `chosen «${words(chosen)}» needs ${Math.round(need)} of ${Math.round(box(e).width)}px in ${label}`); }
            continue;
        }
        const room = inside.right - inside.left;
        if (e.matches('[type="submit"], [type="button"], [type="reset"]')) {
            if (e.value !== '') { says('words', e.value, cs, 1); }
            continue;
        }
        says('typed', e.value, cs, 1);
        const ghost = getComputedStyle(e, '::placeholder');
        if (e.placeholder.trim() !== '') { says('placeholder', e.placeholder, ghost, Number(ghost.opacity)); }
        if (e.tagName === 'TEXTAREA') {
            if (e.scrollHeight > e.clientHeight + 2) { add('cut words', e, `«${words(e.value || e.placeholder)}» needs ${e.scrollHeight} of ${e.clientHeight}px in ${label}`); }
        } else {
            for (const [what, text, style] of [['typed', e.value, cs], ['placeholder', e.placeholder, ghost]]) {
                const need = wide(text, style);
                // an example that ends with «…» in a field that has a name of its own says enough from some ten letters on
                if (what === 'placeholder' && cs.textOverflow === 'ellipsis' && room >= 80 && (e.labels?.length || e.getAttribute('aria-label') || e.getAttribute('aria-labelledby'))) { continue; }
                if (need > room + 1.5) { add('cut words', e, `${what} «${text.trim()}» needs ${Math.round(need)} of ${Math.round(room)}px in ${label}`); }
            }
        }
    }
    // A field is told by its edge: a fill, a border or a thin line drawn as a shadow, whichever stands out most. What
    // stands inside a search field shares the field's edge; a list inside it is told by the line beside it. A button
    // that carries words is told by them (WCAG 1.4.11), and their contrast is measured.
    const shadows = (cs) => (cs.boxShadow === 'none' ? [] : cs.boxShadow.split(/,(?![^(]*\))/)).map((s) => {
        const [x = 0, y = 0, blur = 0, spread = 0] = (s.replace(/(rgba?|color|oklch|oklab|lab|lch|hsla?)\([^)]*\)/, '').match(/-?[\d.]+px/g) ?? []).map(parseFloat);
        return { colour: s.match(/(rgba?|color|oklch|oklab|lab|lch|hsla?)\([^)]*\)/)?.[0] ?? '', line: blur <= 1 && (spread > 0 || x !== 0 || y !== 0) };
    }).filter((s) => s.line && s.colour !== '' && !clear(s.colour)).map((s) => s.colour);
    const border = (cs, side) => (parseFloat(cs[`border${side}Width`]) > 0 && !['none', 'hidden'].includes(cs[`border${side}Style`]) && !clear(cs[`border${side}Color`]) ? [cs[`border${side}Color`]] : []);
    for (const e of [...fields.filter((x) => !x.matches(':disabled, [type="submit"], [type="button"], [type="reset"], [type="image"]')), ...all.filter((x) => x.matches('.sf-sfield'))]) {
        const cs = getComputedStyle(e);
        const label = e.matches('.sf-sfield') ? name(e) : `${name(e)}[${e.getAttribute('name') ?? e.type}]`;
        const within = e.parentElement?.closest('.sf-sfield');
        if (within) {
            if (e.tagName !== 'SELECT') { continue; }
            const sides = ['Left', 'Right'].filter((side) => border(cs, side).length);
            const b = box(e);
            if (sides.length === 0 && (clear(cs.backgroundColor) || cs.backgroundColor === getComputedStyle(within).backgroundColor)) { add('shape contrast', e, `${label} has nothing that tells it from the field around it`); continue; }
            put(e, { kind: 'shape contrast', label, colours: sides.length ? sides.flatMap((side) => border(cs, side)) : [cs.backgroundColor], opacity: opacity(e), need: 3,
                rects: [at({ left: sides[0] === 'Left' ? b.left - 4 : b.right + 2, right: sides[0] === 'Left' ? b.left - 2 : b.right + 4, top: b.top + b.height * 0.25, bottom: b.bottom - b.height * 0.25 })] });
            continue;
        }
        // as Chromium draws it: a grey line round white, or its blue when ticked
        const plain = e.matches('[type="checkbox"], [type="radio"]') && cs.appearance !== 'none';
        const colours = plain ? (e.checked ? [cs.accentColor === 'auto' ? '#0075ff' : cs.accentColor] : ['#767676', '#ffffff'])
            : [...(clear(cs.backgroundColor) ? [] : [cs.backgroundColor]), ...['Top', 'Right', 'Bottom', 'Left'].flatMap((side) => border(cs, side)).slice(0, 4), ...shadows(cs)];
        if (colours.length === 0) { add('shape contrast', e, `${label} has neither a fill nor an edge`); continue; }
        put(e, { kind: 'shape contrast', label, colours: [...new Set(colours)], opacity: opacity(e), need: 3, ring: at(box(e)) });
    }

    // 4. targets
    const seat = (e) => (e.matches('input[type="checkbox"], input[type="radio"]') && e.closest('label') ? e.closest('label') : e);
    const hosts = regions.flatMap((r) => [...r.querySelectorAll('a[href], button, input:not([type="hidden"]), select, textarea, summary')]).filter((e) => shown(e) || (seat(e) !== e && shown(seat(e))));
    for (const e of new Set(hosts)) {
        const inSentence = e.tagName === 'A' && getComputedStyle(e).display === 'inline' && [...e.parentElement.childNodes].some((n) => n.nodeType === 3 && /\p{L}/u.test(n.textContent));
        const r = box(seat(e));
        if (!inSentence && (r.width < 23.5 || r.height < 23.5)) { add('small target', e, `${name(e)} «${words(e.textContent || e.getAttribute('aria-label') || '')}» ${Math.round(r.width)}×${Math.round(r.height)}`); }
    }

    // 5. document structure
    if (!opened) {
        const h1 = document.querySelectorAll('h1').length;
        if (h1 > 1) { add('second h1', [...document.querySelectorAll('h1')].find((e) => regionOf(e) !== 'page'), `${h1} h1`); }
        const ids = new Map();
        for (const e of document.querySelectorAll('[id]')) { ids.set(e.id, [...(ids.get(e.id) ?? []), e]); }
        for (const [id, list] of ids) {
            if (list.length > 1) { add('duplicate id', list.find((e) => regionOf(e) !== 'page') ?? list[0], `#${id} × ${list.length}`); }
        }
        for (const region of regions) {
            for (const e of region.querySelectorAll('nav, aside, [role="navigation"], [role="complementary"], [role="region"], [role="search"], [role="form"]')) {
                const named = (e.getAttribute('aria-label') ?? '').trim() !== '' || (e.getAttribute('aria-labelledby') ?? '').split(' ').some((id) => document.getElementById(id)?.textContent.trim());
                if (!named) { add('unnamed landmark', e, name(e)); }
            }
        }
        for (const img of document.images) {
            if (!img.complete && (regionOf(img) !== 'page' || shown(img))) { add('picture', img, `${img.getAttribute('src')} is still loading`); }
        }
    }

    // 6. what the contrast pass measures, in page coordinates
    for (const { el, node, lines } of texts) {
        if (el.closest(':disabled, [aria-disabled="true"]')) { spare('words of a disabled button'); continue; }
        const cs = getComputedStyle(el);
        put(el, { kind: 'contrast', label: `«${words(node.textContent)}» ${name(el)}`, colour: cs.color, opacity: opacity(el), need: large(cs) ? 3 : 4.5, rects: lines.map(at) });
    }
    // Every shape an icon is made of. A first shape as large as the whole drawing is the plate of the ones after it: these
    // are judged against it. A logo and a flag are theirs to draw; a scan code brings its own white ground.
    for (const svg of all.filter((e) => e.tagName === 'svg' && !e.parentElement.closest('svg'))) {
        if (svg.closest('[class*="flag"], [class*="logo"], [class*="__qr"]')) { spare('flag, logo or scan code'); continue; }
        if (svg.closest(':disabled')) { spare('icon of a disabled button'); continue; }
        const label = `${name(svg)} in ${name(svg.parentElement)} «${words(svg.parentElement.textContent)}»`;
        const paint = (css, e) => {
            if (!css.startsWith('url')) { return [css.startsWith('context') ? getComputedStyle(e).color : css]; }
            return [...(document.getElementById(css.match(/#([^"')]+)/)?.[1])?.querySelectorAll('stop') ?? [])].map((s) => getComputedStyle(s).stopColor);
        };
        const shapes = [...svg.querySelectorAll('path, circle, ellipse, rect, polygon, line, polyline, text')].filter((e) => !e.closest('defs, clipPath, mask, symbol, pattern') && getComputedStyle(e).visibility === 'visible' && getComputedStyle(e).display !== 'none').map((e) => {
            const cs = getComputedStyle(e);
            const fill = cs.fill === 'none' || clear(cs.fill) || Number(cs.fillOpacity) === 0 || e.matches('line') ? null : { paint: paint(cs.fill, e), alpha: Number(cs.fillOpacity) };
            const stroke = cs.stroke === 'none' || clear(cs.stroke) || parseFloat(cs.strokeWidth) === 0 ? null : { paint: paint(cs.stroke, e), alpha: Number(cs.strokeOpacity) };
            return { r: box(e), fill, inks: [fill, stroke].filter(Boolean), opacity: opacity(e) };
        }).filter((s) => s.inks.length && (s.r.width > 0 || s.r.height > 0));
        if (shapes.length === 0 || shapes.some((s) => s.inks.some((i) => i.paint.length === 0))) { miss(svg, `icon ${label} has no shape whose colour can be read`); continue; }
        const own = getComputedStyle(svg).backgroundColor;
        const span = { w: Math.max(...shapes.map((s) => s.r.right)) - Math.min(...shapes.map((s) => s.r.left)), h: Math.max(...shapes.map((s) => s.r.bottom)) - Math.min(...shapes.map((s) => s.r.top)) };
        let plate = clear(own) ? null : [own];
        if (!plate && shapes.length > 1 && shapes[0].fill && shapes[0].r.width >= span.w * 0.9 && shapes[0].r.height >= span.h * 0.9
            && shapes.slice(1).some((s) => s.inks.some((i) => String(i.paint) !== String(shapes[0].fill.paint)))) { plate = shapes.shift().fill.paint; }
        put(svg, { kind: 'icon contrast', label, need: 3, shapes: shapes.map((s) => ({ inks: s.inks.map((i) => ({ paint: i.paint, opacity: i.alpha * s.opacity })), rects: [at(s.r)], plate })) });
    }

    // 7. what this pass has no eyes for
    for (const e of all) {
        if (e.matches('iframe')) { spare('frame of another host'); continue; }
        if (e.matches('canvas, video, object, embed')) { miss(e, `${name(e)}: what it draws is not judged`); }
        for (const part of ['::before', '::after']) {
            const cs = getComputedStyle(e, part);
            if (/"[^"]*[\p{L}\p{N}][^"]*"/u.test(cs.content) && cs.display !== 'none' && Number(cs.opacity) > 0) { miss(e, `words drawn by the stylesheet: ${cs.content} on ${name(e)}${part}`); }
        }
    }
    const frames = Object.fromEntries(['header', 'footer'].map((region) => [region, all.filter((e) => e.matches('iframe') && regionOf(e) === region).length]));

    return { faults, measure, unjudged, exempt, frames };
};

// Reads the ground shot and judges each colour against the pixels behind it.
const JUDGE = async ({ png, origin, items, scale }) => {
    const image = new Image();
    image.src = 'data:image/png;base64,' + png;
    await image.decode();
    const canvas = document.createElement('canvas');
    canvas.width = image.width;
    canvas.height = image.height;
    const ctx = canvas.getContext('2d', { willReadFrequently: true });
    ctx.drawImage(image, 0, 0);
    const ground = ctx.getImageData(0, 0, canvas.width, canvas.height).data;
    const probe = document.createElement('canvas').getContext('2d', { willReadFrequently: true });
    const read = new Map();
    const rgba = (css) => {
        if (!read.has(css)) { probe.clearRect(0, 0, 1, 1); probe.fillStyle = css; probe.fillRect(0, 0, 1, 1); read.set(css, [...probe.getImageData(0, 0, 1, 1).data]); }
        return read.get(css);
    };
    const lum = (c) => { const [r, g, b] = c.map((v) => { const s = v / 255; return s <= 0.04045 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4; }); return 0.2126 * r + 0.7152 * g + 0.0722 * b; };
    const ratio = (a, b) => { const x = lum(a), y = lum(b); return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05); };
    const pixel = ([x, y]) => {
        const px = Math.round((x - origin.x) * scale), py = Math.round((y - origin.y) * scale);
        if (px < 0 || py < 0 || px >= canvas.width || py >= canvas.height) { return null; }
        const i = (py * canvas.width + px) * 4;
        return [ground[i], ground[i + 1], ground[i + 2]];
    };
    const over = (css, opacity, p) => { const [r, g, b, a] = rgba(css); const alpha = (a / 255) * opacity; return [r, g, b].map((v, i) => v * alpha + p[i] * (1 - alpha)); };
    // the worst ground, less the few pixels of a line or an edge crossing the box
    const worst = (css, opacity, pixels) => { const ratios = pixels.map((p) => ratio(over(css, opacity, p), p)).sort((m, n) => m - n); return ratios[Math.floor(ratios.length * 0.03)]; };
    const grid = (r) => Array.from({ length: 144 }, (_, k) => [r.x + (((k % 24) + 0.5) * r.w) / 24, r.y + ((Math.floor(k / 24) + 0.5) * r.h) / 6]);
    const found = [];
    const unjudged = [];
    for (const item of items) {
        let outside = 0;
        const on = (points) => { const pixels = points.map(pixel).filter(Boolean); outside += points.length - pixels.length; return pixels; };
        let got = Infinity;
        if (item.shapes) {
            // the sign stands out when one of its shapes does; a shape by its fill or its line; a gradient by most of its stops
            const ink = ({ paint, opacity }, test) => paint.map((css) => test(css, opacity)).sort((m, n) => m - n)[Math.floor(paint.length / 2)];
            got = Math.max(...item.shapes.map((s) => {
                if (s.plate) { return Math.max(...s.inks.map((i) => ink(i, (css, opacity) => Math.min(...s.plate.map((p) => { const base = rgba(p).slice(0, 3); return ratio(over(css, opacity, base), base); }))))); }
                const pixels = on(s.rects.flatMap(grid));
                return pixels.length === 0 ? 0 : Math.max(...s.inks.map((i) => ink(i, (css, opacity) => worst(css, opacity, pixels))));
            }));
        } else if (item.ring) {
            const { x, y, w, h } = item.ring;
            const pixels = on(Array.from({ length: 11 }, (_, i) => [[x + (w * i) / 10, y - 3], [x + (w * i) / 10, y + h + 2], [x - 3, y + (h * i) / 10], [x + w + 2, y + (h * i) / 10]]).flat());
            // a field is seen by its fill or by its edge, whichever stands out more
            if (pixels.length) { got = Math.max(...item.colours.map((css) => worst(css, item.opacity, pixels))); }
        } else {
            // line by line: one bad line of a long text is a bad text
            for (const r of item.rects) {
                const pixels = on(grid(r));
                if (pixels.length) { got = Math.min(got, Math.max(...(item.colours ?? [item.colour]).map((css) => worst(css, item.opacity, pixels)))); }
            }
        }
        if (outside > 0) { unjudged.push({ region: item.region, state: item.state, detail: `${item.label}: ${outside} points outside the picture` }); }
        if (got < item.need - 0.02) { found.push({ kind: item.kind, region: item.region, state: item.state, detail: `${item.label} ${got.toFixed(2)}:1, needs ${item.need}:1` }); }
    }
    return { found, unjudged };
};

// A link's own words, without its count, its badge or what is hidden.
const OWN = `(a) => { const c = a.cloneNode(true); for (const e of c.querySelectorAll('.sr-only, [aria-hidden="true"], [class*="badge"], [class*="count"]')) { e.remove(); } return c.textContent.replace(/\\s+/g, ' ').trim().toLocaleLowerCase(); }`;
const SEEN = `(e) => e.checkVisibility({ visibilityProperty: true, opacityProperty: true }) && e.getBoundingClientRect().width > 0`;

// the row's menu, when it is drawn; else where the menu button is
const MENU = ({ labels, own, seen }) => {
    own = eval(own); seen = eval(seen);
    const nav = [...document.querySelectorAll('header .sf-rw__nav')].find(seen);
    const burger = [...document.querySelectorAll('[data-menu-toggle]')].find(seen);
    const r = burger?.getBoundingClientRect();
    const button = r ? { x: r.left + r.width / 2, y: r.top + r.height / 2, free: burger.contains(document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2)) } : null;
    const faults = [];
    const wanted = labels.map((l) => l.replace(/\s+/g, ' ').trim().toLocaleLowerCase());
    if (nav && labels.length) {
        // a link counts when its item of the row is drawn: itself, or the list it stands in («Thêm»)
        const items = [...nav.querySelectorAll(':scope > ul > li, :scope > li')].filter((li) => getComputedStyle(li).display !== 'none');
        const links = items.flatMap((li) => [...li.querySelectorAll('a, button')]).map(own);
        const missing = labels.filter((l, i) => !links.includes(wanted[i]));
        if (missing.length) { faults.push(`not in the row or under «Thêm»: ${missing.join(', ')}`); }
    } else if (labels.length && !burger) {
        faults.push('no menu row and no menu button');
    }
    return { mode: labels.length === 0 ? 'none' : nav ? 'row' : burger ? 'drawer' : 'none', row: document.querySelector('header .sf-rw__main .sf-rw__nav') !== null, button, faults };
};

// Would the menu row fit this window? The fewest links a row may hold are its first three and «Thêm»
// (RowsHeader::LINKS), or all of a menu of three. The row is laid out for a moment, each side as wide as its words.
const ROOM = (more) => {
    const nav = document.querySelector('header .sf-rw__main .sf-rw__nav');
    const row = nav.closest('.sf-rw__line');
    const head = nav.closest('.sf-rw__head');
    const put = [];
    const style = (e, css) => { put.push([e, e.getAttribute('style')]); e.style.cssText += ';' + css; };
    const narrow = head.classList.contains('sf-rw__head--mob');
    head.classList.remove('sf-rw__head--mob');
    const items = [...nav.querySelectorAll(':scope > ul > li:not(.sf-rw__rest)')];
    const added = [];
    if (items.length > 3) {
        const last = items[2].cloneNode(true);
        last.querySelector('.sf-nav__panel')?.remove();
        const link = last.querySelector('.sf-nav__link');
        link.textContent = more;
        if (!last.querySelector('.sf-nav__chev')) { link.insertAdjacentHTML('beforeend', '<span style="display:inline-block;width:20px"></span>'); }
        items[2].after(last);
        added.push(last);
        for (const li of nav.querySelectorAll(':scope > ul > li.sf-rw__rest')) { style(li, 'display:none!important'); }
        items.slice(3).forEach((li) => style(li, 'display:none!important'));
    }
    const drawn = getComputedStyle(row).display !== 'none';
    const cs = getComputedStyle(row);
    const room = row.getBoundingClientRect().width - parseFloat(cs.paddingLeft) - parseFloat(cs.paddingRight) - 15; // a scroll bar
    const gap = parseFloat(cs.columnGap) || 0;
    const middle = row.matches('.sf-rw__line--all') && row.querySelector(':scope > .sf-rw__side--m .sf-rw__logo') !== null;
    const wide = {};
    for (const side of row.querySelectorAll(':scope > .sf-rw__side')) {
        for (const e of [side, ...side.querySelectorAll('.sf-rw__it, .sf-nav, .sf-nav__list, .sf-nav__item, .sf-nav__link')]) { if (!e.closest('.sf-nav__panel')) { style(e, 'flex-wrap:nowrap!important;white-space:nowrap!important;flex-shrink:0!important'); } }
        style(side, 'position:absolute!important;width:max-content!important;max-width:none!important');
        wide[side.className.match(/side--(\w)/)?.[1] ?? 'r'] = side.getBoundingClientRect().width;
    }
    const { l = 0, m = 0, r = 0 } = wide;
    const need = middle ? 2 * Math.max(l, r) + m + 2 * gap : l + m + r + gap * (Object.keys(wide).length - 1);
    for (const [e, was] of put.reverse()) { if (was === null) { e.removeAttribute('style'); } else { e.setAttribute('style', was); } }
    added.forEach((e) => e.remove());
    head.classList.toggle('sf-rw__head--mob', narrow);
    return { drawn, need: Math.round(need), room: Math.round(room) };
};

// the opened phone menu: its links, and where the last one is; `wheel` = how far a visitor must scroll to it
const DRAWER = ({ labels, own, seen }) => {
    own = eval(own); seen = eval(seen);
    const drawer = document.getElementById([...document.querySelectorAll('[data-menu-toggle]')].find((b) => b.getAttribute('aria-controls')).getAttribute('aria-controls'));
    const panel = drawer?.querySelector('.sf-drawer__panel') ?? drawer;
    if (!panel || !seen(panel)) { return { open: false }; }
    const rows = [...drawer.querySelectorAll('nav a, nav button')];
    const wanted = labels.map((l) => l.replace(/\s+/g, ' ').trim().toLocaleLowerCase());
    const missing = labels.filter((l, i) => !rows.some((a) => own(a) === wanted[i]));
    const last = labels.length && !missing.includes(labels.at(-1)) ? rows.find((a) => own(a) === wanted.at(-1) && seen(a)) ?? null : undefined;
    const box = panel.getBoundingClientRect();
    const state = { open: true, missing, last: last === undefined ? 'missing' : last === null ? 'hidden' : 'covered', x: box.left + box.width / 2, y: box.top + box.height / 2, wheel: 0 };
    if (last) {
        const r = last.getBoundingClientRect();
        const hit = document.elementFromPoint(r.left + Math.min(r.width / 2, 40), r.top + r.height / 2);
        if (hit && last.contains(hit)) { return { ...state, last: 'reached' }; }
        for (let p = last.parentElement; p && p !== document.body; p = p.parentElement) {
            if (['auto', 'scroll'].includes(getComputedStyle(p).overflowY) && p.scrollHeight > p.clientHeight + 1) {
                const b = p.getBoundingClientRect();
                return { ...state, x: b.left + b.width / 2, y: b.top + b.height / 2, wheel: Math.round(r.top + r.height / 2 - b.top - b.height / 2) };
            }
        }
    }
    return state;
};

// Unfolds the phone menu: every list, one after the other as a visitor would, then all at once; the languages too.
const UNFOLD = ({ seen }) => {
    seen = eval(seen);
    const faults = [];
    const drawer = document.querySelector('.sf-drawer:not([hidden])');
    const pane = drawer.querySelector('.sf-drawer__pane:not([hidden])') ?? drawer;
    const items = [...pane.querySelectorAll('[data-disclosure]')];
    for (const item of items) {
        const toggle = item.querySelector(':scope > button[aria-controls]');
        if (!toggle || !seen(toggle)) { continue; }
        if (toggle.getAttribute('aria-expanded') !== 'true') { toggle.click(); }
        if (!seen(document.getElementById(toggle.getAttribute('aria-controls')))) { faults.push(`the list «${toggle.textContent.trim()}» does not open`); }
    }
    for (const item of items) { item.classList.add('is-open'); item.querySelector(':scope > button[aria-controls]')?.setAttribute('aria-expanded', 'true'); }
    const languages = drawer.querySelector('[data-lang-head][aria-expanded="false"]');
    // (those with a screen of their own have a pass of their own)
    if (languages && seen(languages) && !drawer.querySelector('[data-lang-back]')) { languages.click(); }
    document.activeElement?.blur();
    return faults;
};

// The lists and large panels that hang from the rows, marked and put in groups whose panels do not cover each other.
const LISTS = ({ region, seen }) => {
    seen = eval(seen);
    const faults = [];
    const host = document.querySelector(region);
    const found = [
        ...[...(host?.querySelectorAll('.sf-rw__nav > ul > [data-disclosure]') ?? [])].filter(seen).map((e) => ({ e, toggle: e.querySelector(':scope > button[aria-controls]'), panel: e.querySelector(':scope > .sf-nav__panel') })),
        ...[...(host?.querySelectorAll('details.sf-rw__pop') ?? [])].filter((e) => seen(e.firstElementChild)).map((e) => ({ e, toggle: e.firstElementChild, panel: e.querySelector(':scope > :not(summary)') })),
    ];
    const sticks = host && [host, ...host.querySelectorAll('.sf-rw__stick')].some((e) => ['sticky', 'fixed'].includes(getComputedStyle(e).position));
    const groups = [];
    found.forEach(({ e, toggle, panel }, i) => {
        const label = (toggle.textContent.trim() || e.querySelector('a')?.textContent.trim() || toggle.getAttribute('aria-label') || '').replace(/\s+/g, ' ').slice(0, 30);
        const big = panel?.matches('.sf-nav__panel--mega, .sf-nav__panel--block');
        const state = `${big ? 'large panel' : 'list'} «${label}»`;
        toggle.click();
        if (!panel || !seen(panel)) { faults.push({ state, detail: 'does not open' }); return; }
        const r = panel.getBoundingClientRect();
        // a row that stays in place while the page scrolls keeps the end of a long list out of reach
        const floor = sticks ? innerHeight : Math.max(document.documentElement.scrollHeight - scrollY, innerHeight);
        if (r.bottom > floor + 1) { faults.push({ state, detail: `ends at ${Math.round(r.bottom)} of ${Math.round(floor)}px and cannot be scrolled to` }); }
        e.setAttribute('data-matrix-item', i);
        panel.setAttribute('data-matrix-panel', i);
        const fits = groups.find((g) => g.every(({ r: o }) => r.left >= o.right + 2 || r.right <= o.left - 2 || r.top >= o.bottom + 2 || r.bottom <= o.top - 2));
        const one = { i, state, big, r: { left: r.left, right: r.right, top: r.top, bottom: r.bottom } };
        if (fits) { fits.push(one); } else { groups.push([one]); }
        if (e.tagName === 'DETAILS') { e.open = false; } else { toggle.click(); }
    });
    return { groups, faults, panels: found.filter(({ panel }) => panel?.matches('.sf-nav__panel--mega, .sf-nav__panel--block')).length };
};
const OPEN = (numbers) => {
    for (const e of document.querySelectorAll('[data-matrix-item]')) {
        const on = numbers.includes(Number(e.getAttribute('data-matrix-item')));
        if (e.tagName === 'DETAILS') { e.open = on; continue; }
        for (const one of [e, ...e.querySelectorAll('[data-disclosure]')]) {
            one.classList.toggle('is-open', on);
            one.querySelector(':scope > button[aria-controls]')?.setAttribute('aria-expanded', on ? 'true' : 'false');
        }
    }
    document.activeElement?.blur();
};

// how much taller the window must be for the marked parts to show all they hold without scrolling
const HIDDEN_BELOW = () => {
    const around = (e) => (e && e !== document.body ? [e, ...around(e.parentElement)] : []);
    const all = [...new Set([...document.querySelectorAll('[data-matrix]')].flatMap((r) => [...around(r), ...r.querySelectorAll('*')]))].filter((e) => e.clientHeight > 0 && ['auto', 'scroll'].includes(getComputedStyle(e).overflowY) && !e.matches('textarea'));
    const below = Math.max(0, ...[...document.querySelectorAll('[data-matrix]')].map((r) => r.getBoundingClientRect().bottom - innerHeight));
    return Math.ceil(Math.max(all.reduce((n, e) => n + Math.max(0, e.scrollHeight - e.clientHeight), 0), below));
};

// openers of the header and footer that no pass below opens
const CLOSED = ({ seen }) => {
    seen = eval(seen);
    return [...document.querySelectorAll('[data-matrix] :is([aria-expanded="false"], summary, [aria-haspopup])')]
        .filter((e) => seen(e) && !e.closest('[data-disclosure], details.sf-rw__more') && !(e.closest('details.sf-rw__pop') && !e.closest('.sf-drawer')) && !e.matches('[data-menu-toggle], [data-search-open]') && !(e.matches('[data-lang-head]') && document.querySelector('[data-lang-back]')))
        .map((e) => ({ region: e.closest('footer') ? 'footer' : 'header', detail: `«${(e.textContent.trim() || e.getAttribute('aria-label') || e.className).slice(0, 30)}» opens something that was not opened` }));
};

// the page scrolled to its end: is the footer's last line free of what floats over the page?
const LAST_LINE = async () => {
    const was = scrollY;
    scrollTo({ top: document.documentElement.scrollHeight, behavior: 'instant' });
    await new Promise((ok) => requestAnimationFrame(() => requestAnimationFrame(ok)));
    const footer = document.querySelector('footer.sf-rw__foot');
    const lines = [];
    if (footer) {
        const walker = document.createTreeWalker(footer, NodeFilter.SHOW_TEXT);
        for (let node = walker.nextNode(); node; node = walker.nextNode()) {
            const el = node.parentElement;
            if (node.textContent.trim() === '' || el.closest('option, script, style, noscript') || !el.checkVisibility({ visibilityProperty: true, opacityProperty: true })) { continue; }
            const range = document.createRange();
            range.selectNodeContents(node);
            for (const r of range.getClientRects()) { if (r.width > 1 && r.height > 1 && r.right > 0) { lines.push({ r, text: node.textContent.trim().replace(/\s+/g, ' ').slice(0, 30) }); } }
        }
    }
    const low = Math.max(...lines.map(({ r }) => r.bottom));
    let fault = null;
    for (const { r, text } of lines.filter((l) => l.r.bottom > low - 4)) {
        for (let i = 0; i <= 10 && !fault; i++) {
            const hit = document.elementFromPoint(r.left + 1 + ((r.width - 2) * i) / 10, r.top + r.height / 2);
            if (hit && footer.contains(hit)) { continue; }
            fault = `the footer's last line «${text}» ${hit ? `lies under ${hit.tagName.toLowerCase()}${[...hit.classList].filter((c) => c !== 'matrix-float').slice(0, 2).map((c) => '.' + c).join('')}` : 'is out of the window'} at the end of the page`;
        }
    }
    scrollTo({ top: was, behavior: 'instant' });
    return fault;
};

// header or footer as a clip of the page; the header element itself has no box
const AREA = (selector) => {
    // a row laid over the photo has no height of its own: what it holds tells where it is
    const held = (e) => (getComputedStyle(e).display === 'contents' || e.getBoundingClientRect().height <= 1 ? [...e.children].flatMap(held) : [e]);
    const boxes = [...document.querySelectorAll(selector)].flatMap(held)
        .filter((e) => e.checkVisibility() && getComputedStyle(e).position !== 'fixed')
        .map((e) => e.getBoundingClientRect()).filter((r) => r.width > 1 && r.height > 1);
    if (boxes.length === 0) { return null; }
    const top = Math.max(0, Math.min(...boxes.map((r) => r.top)) + scrollY - 4);
    const bottom = Math.min(Math.max(...boxes.map((r) => r.bottom)) + scrollY + 4, Math.max(document.documentElement.scrollHeight, innerHeight));
    return { x: 0, y: top, width: document.documentElement.clientWidth, height: Math.min(bottom - top, 16000) };
};

const REGIONS = { header: 'header.sf-rw__head, .sf-rw__notice', footer: 'footer.sf-rw__foot' };
const PAGE = Object.values(REGIONS).map((selector) => [selector, '']);

async function shots(page, stem) {
    const files = [];
    for (const [region, selector] of Object.entries(REGIONS)) {
        const clip = await page.evaluate(AREA, selector);
        if (clip) {
            await page.screenshot({ path: join(out, 'shots', `${stem}-${region}.png`), clip, fullPage: true });
            files.push(`shots/${stem}-${region}.png`);
        }
    }
    return files;
}

const AXE = async () => {
    if (!document.querySelector('[data-matrix]')) { return { faults: [], unsure: {} }; }
    const r = await window.axe.run({ include: [['[data-matrix]']] }, { runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'] }, resultTypes: ['violations', 'incomplete'] });
    return {
        faults: r.violations.flatMap((v) => v.nodes.slice(0, 3).map((n) => {
            const el = document.querySelector(n.target[0]);
            return { kind: 'axe', region: el?.closest('footer') ? 'footer' : 'header', state: el?.closest('[data-matrix]')?.getAttribute('data-matrix') ?? '', detail: `${v.id}: ${n.target.join(' ')}` };
        })),
        unsure: Object.fromEntries(r.incomplete.map((v) => [v.id, v.nodes.length])),
    };
};

const empty = () => ({ faults: [], unjudged: [], unsure: {}, exempt: {}, frames: { header: 0, footer: 0 }, states: [], shots: [] });
const add = (sum, more) => {
    sum.faults.push(...more.faults);
    sum.unjudged.push(...more.unjudged);
    sum.states.push(...more.states);
    sum.shots.push(...more.shots);
    for (const key of ['unsure', 'exempt', 'frames']) {
        for (const [name, n] of Object.entries(more[key])) { sum[key][name] = (sum[key][name] ?? 0) + n; }
    }
    return sum;
};

// the part of the window, or of the whole page, that holds these items
const around = (items, { width, height }, up) => {
    const boxes = items.flatMap((m) => m.ring ?? m.rects ?? m.shapes.flatMap((s) => s.rects));
    const x = Math.max(0, Math.min(...boxes.map((r) => r.x)) - 6), right = Math.min(width, Math.max(...boxes.map((r) => r.x + r.w)) + 6);
    const y = Math.max(0, Math.min(...boxes.map((r) => r.y)) - 6 - up), bottom = Math.min(height, Math.max(...boxes.map((r) => r.y + r.h)) + 6 - up);
    return right > x && bottom > y ? { x, y, width: right - x, height: bottom - y } : null;
};

/**
 * One pass over the marked parts: MEASURE, axe and the contrast against the painted ground.
 * `state` is '' for the page as it stands, else the name of what was opened; `full` measures on the whole page
 * instead of the window (the footer), `rest` adds the edge of a field without the focus.
 */
async function look(page, roots, state, { full = false, rest = false, stem = '' } = {}) {
    const window = page.viewportSize();
    if (roots) { await page.evaluate(MARK, roots); }
    // what a panel scrolls is measured in a window tall enough to show it
    for (let i = 0; i < 2 && state !== '' && !full; i++) {
        const below = await page.evaluate(HIDDEN_BELOW);
        if (below < 2) { break; }
        await page.setViewportSize({ width: window.width, height: Math.min(page.viewportSize().height + below + 8, 9000) });
    }
    const first = await page.evaluate(MEASURE, state);
    if (rest) {
        await page.evaluate(() => document.activeElement?.blur());
        const calm = await page.evaluate(MEASURE, state);
        first.measure.push(...calm.measure.filter((m) => m.kind === 'shape contrast'));
        first.faults.push(...calm.faults.filter((f) => f.kind === 'shape contrast' && !first.faults.some((x) => x.detail === f.detail)));
    }
    const sum = { ...empty(), faults: first.faults, unjudged: first.unjudged, exempt: first.exempt, frames: first.frames, states: state === '' ? [] : [state] };

    // axe sees the page as drawn, before anything is hidden for the ground shot
    const axe = await page.evaluate(AXE);
    sum.faults.push(...axe.faults);
    sum.unsure = axe.unsure;

    // the ground: the same page without words and icons, and without what floats over it
    const hide = await page.addStyleTag({ content: '*, *::placeholder { color: transparent !important; -webkit-text-fill-color: transparent !important; text-shadow: none !important; text-decoration-color: transparent !important; caret-color: transparent !important; transition: none !important; animation: none !important; } svg { visibility: hidden !important; } .matrix-float { visibility: hidden !important; } img[class*="flag"] { visibility: hidden !important; }' });
    await page.evaluate(() => {
        for (const e of document.querySelectorAll('body *')) {
            if (getComputedStyle(e).position === 'fixed' && !e.closest('header.sf-rw__head, footer.sf-rw__foot')) { e.classList.add('matrix-float'); }
        }
    });
    for (const region of ['header', 'footer']) {
        const items = first.measure.filter((m) => m.region === region);
        if (items.length === 0) {
            const there = await page.evaluate((selector) => [...document.querySelectorAll(selector)].some((e) => e.matches('[data-matrix]') || e.querySelector('[data-matrix]')), REGIONS[region]);
            if (there) { sum.faults.push({ kind: 'nothing measured', region, state, detail: `the ${region} is on the page and holds nothing to judge` }); }
            continue;
        }
        const up = state === '' || full ? 0 : await page.evaluate(() => scrollY);
        const clip = state === '' ? await page.evaluate(AREA, REGIONS[region]) : around(items, full ? await page.evaluate(() => ({ width: document.documentElement.clientWidth, height: document.documentElement.scrollHeight })) : page.viewportSize(), up);
        if (clip === null) { sum.unjudged.push({ region, state, detail: `${items.length} parts of a ${region} without a place on the page` }); continue; }
        const png = (await page.screenshot({ clip, fullPage: state === '' || full })).toString('base64');
        const judged = await page.evaluate(JUDGE, { png, origin: { x: clip.x, y: clip.y + up }, items, scale: 1 });
        sum.faults.push(...judged.found);
        sum.unjudged.push(...judged.unjudged);
    }
    await hide.evaluate((e) => e.remove());
    sum.faults = [...new Map(sum.faults.map((f) => [`${f.kind}|${f.state}|${f.detail}`, f])).values()];

    if (state !== '' && (sum.faults.length || sum.unjudged.length)) { sum.shots.push(await snap(page, `${stem}-${state}`, full)); }
    if (page.viewportSize().height !== window.height) { await page.setViewportSize(window); }
    return sum;
}

async function snap(page, name, fullPage = false) {
    const file = `shots/${name.toLowerCase().replace(/[^\p{L}\p{N}]+/gu, '-').replace(/-+$/, '')}.png`;
    await page.screenshot({ path: join(out, file), fullPage });
    return file;
}

// «Thêm», as the website says it
const MORE = { vi: 'Thêm', ja: 'その他' };
const wanted = (entry) => ({ labels: entry.menu ?? [], own: OWN, seen: SEEN });

/** The lists that hang from the rows of the header or the footer: as few passes as their panels allow. */
async function lists(page, region, stem) {
    const sum = empty();
    const { groups, faults } = await page.evaluate(LISTS, { region: REGIONS[region].split(',')[0], seen: SEEN });
    sum.faults.push(...faults.map((f) => ({ kind: 'menu', region, ...f })));
    for (const group of groups) {
        await page.evaluate(OPEN, group.map((g) => g.i));
        add(sum, await look(page, group.map((g) => [`[data-matrix-panel="${g.i}"]`, g.state]), group[0].state, { full: region === 'footer', stem }));
        sum.states.push(...group.slice(1).map((g) => g.state));
    }
    await page.evaluate(OPEN, []);
    return sum;
}

async function searchPanel(page, stem) {
    const sum = empty();
    const state = 'search panel';
    const opener = await page.evaluate((seen) => {
        seen = eval(seen);
        const e = [...document.querySelectorAll('[data-search-open]')].find(seen);
        const r = e?.getBoundingClientRect();
        return e ? { x: r.left + r.width / 2, y: r.top + r.height / 2, id: e.getAttribute('aria-controls') } : null;
    }, SEEN);
    if (!opener) { return sum; }
    const open = () => page.evaluate((id) => document.getElementById(id)?.checkVisibility() ?? false, opener.id);
    await page.mouse.click(opener.x, opener.y);
    await page.mouse.move(page.viewportSize().width - 1, page.viewportSize().height - 1);
    if (!await open()) { sum.faults.push({ kind: 'menu', region: 'header', state, detail: 'the search panel does not open' }); return sum; }
    add(sum, await look(page, [[`#${opener.id}`, state]], state, { rest: true, stem }));
    await page.keyboard.press('Escape');
    if (await open()) { await page.evaluate((id) => document.getElementById(id).querySelector('[data-search-close]')?.click(), opener.id); }
    if (await open()) { sum.faults.push({ kind: 'menu', region: 'header', state, detail: 'the search panel does not close' }); }
    await page.waitForTimeout(40); // a phone steps back in its history when the panel closes
    return sum;
}

async function phoneMenu(page, entry, button, stem) {
    const sum = empty();
    const state = 'phone menu';
    const fault = (detail) => sum.faults.push({ kind: 'menu', region: 'header', state, detail });
    if (!button.free) { fault('the menu button is covered'); }
    await page.mouse.click(button.x, button.y);
    let at = await page.evaluate(DRAWER, wanted(entry));
    for (let i = 0; i < 10 && !at.open; i++) { await page.waitForTimeout(50); at = await page.evaluate(DRAWER, wanted(entry)); }
    if (!at.open) {
        fault('the phone menu does not open');
        sum.shots.push(await snap(page, `${stem}-menu`));
        return sum;
    }
    if (at.missing.length) { fault(`not in the phone menu: ${at.missing.join(', ')}`); }
    for (let i = 0; i < 6 && at.last === 'covered' && at.wheel !== 0; i++) {
        await page.mouse.move(at.x, at.y);
        await page.mouse.wheel(0, at.wheel);
        await page.waitForTimeout(60);
        at = await page.evaluate(DRAWER, wanted(entry));
    }
    if (at.last === 'covered') { fault(`the last link «${entry.menu.at(-1)}» cannot be reached`); }
    if (at.last === 'hidden') { fault(`the last link «${entry.menu.at(-1)}» is not shown`); }
    if (sum.faults.length) { sum.shots.push(await snap(page, `${stem}-menu`)); }
    await page.mouse.move(page.viewportSize().width - 1, page.viewportSize().height - 1);

    (await page.evaluate(UNFOLD, { seen: SEEN })).forEach(fault);
    add(sum, await look(page, [['.sf-drawer:not([hidden])', state]], state, { stem }));
    sum.unjudged.push(...(await page.evaluate(CLOSED, { seen: SEEN })).map((u) => ({ ...u, state })));
    const tabs = await page.evaluate(() => [...document.querySelectorAll('.sf-drawer:not([hidden]) [role="tab"]')].map((e) => e.textContent.trim()));
    for (let i = 1; i < tabs.length; i++) {
        const tab = `${state}, tab «${tabs[i]}»`;
        await page.evaluate((n) => document.querySelectorAll('.sf-drawer:not([hidden]) [role="tab"]')[n].click(), i);
        (await page.evaluate(UNFOLD, { seen: SEEN })).forEach(fault);
        add(sum, await look(page, [['.sf-drawer:not([hidden]) [role="tablist"]', tab], ['.sf-drawer:not([hidden]) [role="tabpanel"]:not([hidden])', tab]], tab, { stem }));
    }
    // eight languages and more have a screen of their own
    const screen = await page.evaluate(() => {
        const e = document.querySelector('.sf-drawer:not([hidden]) [data-lang-back]')?.closest('[hidden]');
        if (e) { document.querySelector('[data-lang-head]').click(); document.activeElement?.blur(); e.setAttribute('data-matrix-languages', ''); }
        return e !== undefined && e !== null;
    });
    if (screen) { add(sum, await look(page, [['[data-matrix-languages]', `${state}, languages`]], `${state}, languages`, { stem })); await page.keyboard.press('Escape'); }

    await page.keyboard.press('Escape');
    if ((await page.evaluate(DRAWER, wanted(entry))).open) { fault('the phone menu does not close'); }
    return sum;
}

// A header that is the same on several pages, with the same page under it, opens the same: one page is measured for all.
const openedOf = new Map();
const twin = (entry, width) => {
    const html = readFileSync(join(dir, 'pages', entry.file), 'utf8');
    const until = html.indexOf('<footer');
    const body = html.slice(Math.max(0, html.indexOf('<body')), until === -1 ? undefined : until);
    const styles = (html.match(/<link[^>]*stylesheet[^>]*>|<style[\s\S]*?<\/style>/g) ?? []).join('');
    return createHash('sha256').update(`${width}|${JSON.stringify(entry.menu ?? [])}|${body}|${styles}|${html.slice(html.lastIndexOf('</footer>'))}`).digest('hex');
};

async function measure(page, entry, width, seen) {
    seen.console = [];
    seen.failed = [];
    const stem = `${entry.file.replace(/\.html$/, '')}-${width}`;
    await page.setViewportSize({ width, height: width >= 1000 ? 800 : 780 });
    await page.mouse.move(0, 0);
    await page.goto(`${origin}/p/${entry.file}`, { waitUntil: 'load', timeout: 30000 });
    await page.evaluate(async () => {
        for (const img of document.querySelectorAll('img')) { img.loading = 'eager'; }
        await Promise.all([...document.images].map((img) => (img.complete ? null : new Promise((ok) => { img.onload = img.onerror = ok; setTimeout(ok, 8000); }))));
        await document.fonts.ready;
    });
    await page.waitForTimeout(100);
    // a panel that is still fading out would be measured as if a visitor had opened it
    await page.evaluate(() => Promise.race([Promise.allSettled(document.getAnimations().map((a) => a.finished)), new Promise((ok) => setTimeout(ok, 1500))]));
    await page.evaluate(axeSource);
    const sum = await look(page, PAGE, '');
    sum.unjudged.push(...(await page.evaluate(CLOSED, { seen: SEEN })).map((u) => ({ ...u, state: '' })));
    const covered = await page.evaluate(LAST_LINE);
    if (covered) { sum.faults.push({ kind: 'covered', region: 'footer', state: '', detail: covered }); }

    const keep = entry.website === 'F' && entry.kind === 'home' && (width === 1280 || width === 390);
    // before anything is opened over the page
    if (sum.faults.length || sum.unjudged.length || keep) { sum.shots.push(...await shots(page, stem)); }

    const menu = await page.evaluate(MENU, wanted(entry));
    sum.faults.push(...menu.faults.map((detail) => ({ kind: 'menu', region: 'header', state: '', detail })));
    let room = null;
    if (menu.mode === 'drawer' && menu.row && width >= 1280) {
        room = await page.evaluate(ROOM, MORE[entry.lang] ?? 'More');
        if (!room.drawn || room.need <= room.room) {
            sum.faults.push({ kind: 'menu', region: 'header', state: '', detail: room.drawn ? `the menu row fits (its first links need ${room.need} of ${room.room}px) and the menu button stands in its place` : 'the menu row is not drawn on a wide screen' });
        }
    }

    // what opens: nothing moves while it is measured
    await page.addStyleTag({ content: '*, *::before, *::after { transition: none !important; animation: none !important; scroll-behavior: auto !important; }' });
    add(sum, await lists(page, 'footer', stem));
    if (await page.evaluate(() => { const all = [...document.querySelectorAll('footer.sf-rw__foot details:not(.sf-rw__pop)')].filter((e) => e.firstElementChild.checkVisibility()); all.forEach((e) => { e.open = true; }); return all.length > 0; })) {
        add(sum, await look(page, [[REGIONS.footer, 'footer unfolded']], 'footer unfolded', { full: true, stem }));
    }
    const key = twin(entry, width);
    if (!openedOf.has(key)) {
        openedOf.set(key, null);
        try {
            const opened = empty();
            add(opened, await lists(page, 'header', stem));
            add(opened, await searchPanel(page, stem));
            if (menu.button) { add(opened, await phoneMenu(page, entry, menu.button, stem)); }
            openedOf.set(key, { file: entry.file, ...opened });
        } catch (e) {
            openedOf.delete(key); // the next page with this header tries again
            throw e;
        }
    }

    if (seen.failed.length) { sum.faults.push({ kind: 'request', region: 'page', state: '', detail: seen.failed[0].slice(0, 200) }); }
    if (seen.console.length) { sum.faults.push({ kind: 'console', region: 'page', state: '', detail: seen.console[0].slice(0, 200) }); }

    return { file: entry.file, website: entry.website, header: entry.header, footer: entry.footer, kind: entry.kind, lang: entry.lang, width, menu: { mode: menu.mode, row: menu.row, ...room }, key, ...sum };
}

// what is measured first when time may run out: every template on every website on a phone and a wide screen
const order = [1280, 390, 320, 1000];
const queue = manifest.pages.filter((p) => only === '' || new RegExp(only).test(p.file))
    .flatMap((entry) => widths.filter((w) => w !== 320 || entry.kind === 'home').map((width) => ({ entry, width })))
    .sort((a, b) => (a.entry.kind === 'home' ? 0 : 1) - (b.entry.kind === 'home' ? 0 : 1) || order.indexOf(a.width) - order.indexOf(b.width));
const planned = queue.length;
if (planned === 0) {
    console.error('no page to measure: check --only and --widths');
    process.exit(2);
}
rmSync(join(out, 'shots'), { recursive: true, force: true });
mkdirSync(join(out, 'shots'), { recursive: true });

const started = Date.now();
const results = [];
const errors = [];
let next = 0;
// a browser that measures hundreds of pages outgrows its container: each part of the queue gets a fresh one
const PART = 80;

const worker = async (browser, until) => {
    const context = await browser.newContext({ bypassCSP: true, reducedMotion: 'reduce', serviceWorkers: 'block' });
    await context.route('**/*', (route) => (route.request().url().startsWith(origin) || route.request().url().startsWith('data:') ? route.continue() : route.abort()));
    const seen = { console: [], failed: [] };
    const local = (url) => url === '' || url.startsWith(origin);
    let page = null;
    const open = async () => {
        page = await context.newPage();
        page.on('console', (m) => { if (m.type() === 'error' && local(m.location().url)) { seen.console.push(m.text()); } });
        page.on('pageerror', (e) => seen.console.push(`exception: ${e.message}`));
        page.on('requestfailed', (r) => { if (local(r.url()) && r.failure()?.errorText !== 'net::ERR_ABORTED') { seen.failed.push(`${r.failure()?.errorText} ${r.url()}`); } });
        page.on('response', (r) => { if (local(r.url()) && r.status() >= 400) { seen.failed.push(`${r.status()} ${r.url()}`); } });
    };
    await open();
    while (next < until && Date.now() - started < minutes * 60000) {
        const { entry, width } = queue[next++];
        try {
            results.push(await measure(page, entry, width, seen));
        } catch (e) {
            errors.push({ file: entry.file, width, error: String(e.message).split('\n')[0] });
            await page.close().catch(() => {});
            await open();
        }
        if (next % 100 === 0) { console.log(`${next}/${planned} after ${Math.round((Date.now() - started) / 1000)} s`); }
    }
    await context.close();
};
while (next < queue.length && Date.now() - started < minutes * 60000) {
    const browser = await chromium.launch({ args: ['--no-sandbox', '--hide-scrollbars', '--disable-smooth-scrolling'] }).catch((e) => {
        console.error(`Chromium did not start: ${e.message}`);
        process.exit(2);
    });
    const until = Math.min(queue.length, next + PART);
    await Promise.all(Array.from({ length: jobs }, () => worker(browser, until)));
    await browser.close();
}
server.close();

// what was opened on one page counts for every page with the same header over the same page
const tally = (lists) => { const sum = {}; for (const names of lists) { for (const [name, n] of names) { sum[name] = (sum[name] ?? 0) + n; } } return sum; };
const passes = [...results, ...[...openedOf.values()].filter(Boolean)].map(({ states, unsure, exempt }) => ({ states: [...states], unsure: { ...unsure }, exempt: { ...exempt } }));
for (const r of results) {
    const { file, ...opened } = openedOf.get(r.key) ?? { ...empty(), unjudged: [{ region: 'header', state: 'opened', detail: 'what the header opens: the page it was to be measured on failed' }] };
    add(r, opened);
    if (file && file !== r.file) { r.openedOn = file; }
    delete r.key;
}

const skipped = queue.slice(next).map(({ entry, width }) => ({ file: entry.file, width }));
const seconds = Math.round((Date.now() - started) / 1000);
const flagged = results.filter((r) => r.faults.length).length;
const unjudged = results.reduce((n, r) => n + r.unjudged.length, 0);
const sortOf = (state) => state.replace(/ «.*/, '').replace(/,$/, '');
const states = { 'as it stands': results.length, ...Object.fromEntries(['phone menu', 'search panel', 'list', 'large panel', 'footer unfolded'].map((s) => [s, 0])), ...tally(passes.map((r) => r.states.map((s) => [sortOf(s), 1]))) };
const unsure = tally(passes.map((r) => Object.entries(r.unsure)));
const exempt = tally(passes.map((r) => Object.entries(r.exempt)));
const said = (sum) => Object.entries(sum).map(([k, n]) => `${k} ${n}`).join(', ') || 'none';
writeFileSync(join(out, 'results.json'), JSON.stringify({ planned, measured: results.length, flagged, seconds, unjudged, states, axeUndecided: unsure, notJudgedByRule: exempt, skipped, errors, results }, null, 1));

// template × website, one table per width
const columns = [...new Map(queue.map(({ entry }) => [`${entry.website}/${entry.lang}`, entry])).keys()].sort();
const templates = [...(manifest.headers ?? []).map((k) => ['header', k]), ...(manifest.footers ?? []).map((k) => ['footer', k])];
const menuOf = ({ mode, row, need, room }) => ({ row: ' · menu row', none: ' · no menu', drawer: ` · menu button${row ? '' : ', the template has no row'}${need ? `, the row needs ${need} of ${room}px` : ''}` })[mode];
const cell = (region, key, column, width) => {
    const mine = (x) => x.entry[region] === key && `${x.entry.website}/${x.entry.lang}` === column && x.width === width;
    const planned = queue.filter(mine).length;
    if (planned === 0) { return '—'; }
    const got = results.filter((r) => r[region] === key && `${r.website}/${r.lang}` === column && r.width === width);
    if (got.length === 0) { return 'not measured'; }
    const mode = region === 'header' ? [...new Set(got.map((r) => menuOf(r.menu)))].join('') : '';
    const plain = (x) => `${x.state ? `in ${x.state}: ` : ''}${x.detail}`.replace(/\|/g, '/').replace(/\s+/g, ' ').slice(0, 110);
    // a fault of the footer is not the header's: the page's own faults count for both
    const here = (x) => x.region === region || x.region === 'page';
    const faults = [...new Set(got.flatMap((r) => r.faults.filter(here).map((f) => `${f.kind}: ${plain(f)}`)))];
    if (faults.length) { return `${faults[0]}${faults.length > 1 ? ` +${faults.length - 1} more` : ''}${mode}`; }
    const open = got.flatMap((r) => r.unjudged.filter(here));
    if (open.length) { return `not judged: ${plain(open[0])}${open.length > 1 ? ` +${open.length - 1} more` : ''}${mode}`; }
    const frames = Math.max(...got.map((r) => r.frames[region]));
    return `pass${got.length < planned ? ` (${got.length} of ${planned} pages)` : ''}${frames ? ` but for ${frames} frame of another host` : ''}${mode}`;
};
const lines = [`# Header and footer templates on the made-up websites`, '',
    `${results.length} of ${planned} page × width measured in ${seconds} s; ${flagged} with a fault; ${unjudged} parts that could not be judged; ${skipped.length} left out by the ${minutes}-minute budget; ${errors.length} that failed to measure.`, '',
    ...Object.entries(manifest.websites ?? {}).map(([k, v]) => `- ${k}: ${v}`), ''];
const kinds = tally(results.map((r) => [...new Set(r.faults.map((f) => f.kind))].map((k) => [k, 1])));
lines.push(`Pages × widths with each kind of fault: ${said(kinds)}.`, '',
    `Passes: ${said(states)}. A header that is the same on several pages, with the same page under it, was opened on one of them (${openedOf.size} of ${results.length}).`, '',
    `Left undecided by axe, by rule: ${said(unsure)}.`, '',
    `Not judged by rule: ${said(exempt)}. Not measured on any page: hover and keyboard focus (but for the search field), the suggestions while typing, a header that stays while the page scrolls, letters above 1x, what a frame of another host shows.`, '');
for (const width of widths) {
    lines.push(`## ${width} px${width === 320 ? ' (home page)' : ''}`, '', `| template | ${columns.join(' | ')} |`, `|---|${columns.map(() => '---').join('|')}|`);
    for (const [region, key] of templates) {
        lines.push(`| ${region} ${key} | ${columns.map((c) => cell(region, key, c, width)).join(' | ')} |`);
    }
    lines.push('');
}
if (skipped.length) { lines.push('## Left out (time budget)', '', ...skipped.map((s) => `- ${s.file} at ${s.width}`), ''); }
if (errors.length) { lines.push('## Failed to measure', '', ...errors.map((e) => `- ${e.file} at ${e.width}: ${e.error}`), ''); }
writeFileSync(join(out, 'table.md'), lines.join('\n'));

console.log(`passes: ${said(states)}`);
console.log(`left undecided by axe: ${said(unsure)}`);
console.log(`${results.length}/${planned} measured in ${seconds} s, ${flagged} with a fault, ${unjudged} parts not judged, ${skipped.length} left out, ${errors.length} errors → ${join(out, 'table.md')}`);
process.exit(flagged || unjudged || skipped.length || errors.length ? 1 : 0);
