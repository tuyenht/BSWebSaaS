// Measures the header and footer templates on the made-up websites written by
// tests/Tools/RenderChromeMatrixTest.php: every page at 1280, 1000 and 390 (the home page also at 320), text
// size 1x, in one Chromium with several pages at once. Per page and width, inside header and footer:
//
//   - the page wider than the window (the widest element is named);
//   - words cut off, broken over two lines or laid over each other; an element sticking out of its row;
//   - contrast of every text (4.5:1, large text 3:1) and of icons and form fields (3:1) against the
//     painted ground: the pixels behind it with words and icons hidden, so gradients and photographs count;
//   - targets under 24 × 24 px (a link inside a sentence is not counted);
//   - axe, WCAG 2 A and AA rules, on header and footer; a second h1, a duplicate id, an unnamed landmark;
//   - the menu: under the row's width the phone menu opens, holds every main link and its last one can be
//     reached; on a wide screen every main link is in the row or under «Thêm»;
//   - console errors and failed requests (other hosts are cut off and not counted).
//
// Writes <out>/results.json, <out>/table.md (template × website, one table per width) and <out>/shots/: header
// and footer of every template on website F at 1280 and 390, and of every page and width with a fault.
// What the time budget leaves unmeasured is listed in both files, never dropped silently.
//
//   node scripts/storefront/chrome-matrix.mjs [--dir=.preview-out/chrome-matrix] [--public=public] [--out=<dir>]
//       [--jobs=4] [--minutes=15] [--only=<regex on the file name>] [--widths=1280,1000,390,320] [--port=8249]
//
// Needs the `playwright` package: PLAYWRIGHT_DIR names the node_modules folder that holds it when it is not
// installed here. Exit 0 = everything measured and nothing found, 1 = a fault or a page left out, 2 = could not run.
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
const MEASURE = async () => {
    const REGION = 'header.sf-rw__head, .sf-rw__notice, footer.sf-rw__foot';
    const HIDDEN = '.sr-only, [hidden], [aria-hidden="true"] .sr-only, .sf-drawer, .sf-search-panel, noscript';
    const box = (e) => e.getBoundingClientRect();
    const name = (e) => e.tagName.toLowerCase() + [...e.classList].slice(0, 3).map((c) => '.' + c).join('');
    const words = (s) => s.trim().replace(/\s+/g, ' ').slice(0, 30);
    // the bait field of a form, which no visitor meets: hidden from screen readers, out of the window or cut to nothing
    const bait = (e) => { const p = e.closest('[aria-hidden="true"]'); return p !== null && p.querySelector('input') !== null; };
    const shown = (e) => e.checkVisibility({ visibilityProperty: true, opacityProperty: true }) && !e.closest(HIDDEN) && !bait(e) && box(e).width > 1 && box(e).height > 1;
    const regionOf = (e) => e?.closest?.('footer.sf-rw__foot') ? 'footer' : e?.closest?.('header.sf-rw__head, .sf-rw__notice') ? 'header' : 'page';
    const faults = [];
    const add = (kind, el, detail) => faults.push({ kind, region: regionOf(el), detail });
    const regions = [...document.querySelectorAll(REGION)];
    const all = regions.flatMap((r) => [r, ...r.querySelectorAll('*')]).filter((e) => e.tagName !== 'HEADER' && shown(e));

    // 1. sideways overflow
    const doc = document.documentElement;
    const view = doc.clientWidth;
    const scrolls = (e) => { for (let p = e.parentElement; p && p !== document.body; p = p.parentElement) { if (getComputedStyle(p).overflowX !== 'visible') { return true; } } return false; };
    const wider = [...document.querySelectorAll('body *')].filter((e) => shown(e) && getComputedStyle(e).position !== 'fixed' && (box(e).right > view + 1 || box(e).left < -1) && !scrolls(e))
        .sort((a, b) => box(b).right - box(a).right);
    if (doc.scrollWidth > view + 1 || wider.some((e) => regionOf(e) !== 'page')) {
        const e = wider[0];
        add('overflow', e, `page ${doc.scrollWidth} in ${view}px; widest ${e ? `${name(e)} ${Math.round(box(e).left)}..${Math.round(box(e).right)}` : 'unknown'}`);
    }

    // 2. words cut, broken or on top of each other; elements out of their row
    const texts = [];
    for (const region of regions) {
        const walker = document.createTreeWalker(region, NodeFilter.SHOW_TEXT);
        for (let node = walker.nextNode(); node; node = walker.nextNode()) {
            const el = node.parentElement;
            if (node.textContent.trim() === '' || !el || el.closest('option, script, style, template') || !shown(el)) { continue; }
            const range = document.createRange();
            range.selectNodeContents(node);
            const lines = [...range.getClientRects()].filter((r) => r.width > 1 && r.height > 1);
            if (lines.length === 0) { continue; }
            texts.push({ el, node, lines });
            for (const m of node.textContent.matchAll(/[^\s\-‐–—/@.,]+/g)) {
                if (m[0].length < 2 || /[぀-ヿ㐀-鿿가-힯฀-๿]/.test(m[0])) { continue; }
                range.setStart(node, m.index);
                range.setEnd(node, m.index + m[0].length);
                const rects = [...range.getClientRects()].filter((r) => r.width > 0);
                // a word wider than the place it has must break somewhere
                const place = (() => { let p = el; while (getComputedStyle(p).display === 'inline') { p = p.parentElement; } return box(p).width; })();
                const long = rects.reduce((n, q) => n + q.width, 0) > place;
                if (!long && !/[〜～]/.test(m[0]) && rects.length > 1 && rects.at(-1).top - rects[0].top > rects[0].height / 2) { add('broken word', el, `«${words(m[0])}» in ${name(el)}`); }
            }
            for (let p = el; p && p !== region; p = p.parentElement) {
                const cs = getComputedStyle(p);
                if (cs.display === 'contents' || (cs.overflowX === 'visible' && cs.overflowY === 'visible')) { continue; }
                const b = box(p);
                const cut = lines.some((r) => (cs.overflowX !== 'visible' && cs.overflowX !== 'auto' && cs.overflowX !== 'scroll' && (r.right > b.right + 1.5 || r.left < b.left - 1.5))
                    || (cs.overflowY !== 'visible' && cs.overflowY !== 'auto' && cs.overflowY !== 'scroll' && (r.bottom > b.bottom + 2.5 || r.top < b.top - 2.5)));
                if (cut) { add('cut words', el, `«${words(node.textContent)}» by ${name(p)}`); break; }
            }
        }
    }
    const pieces = texts.flatMap((t) => t.lines.map((r) => ({ el: t.el, r, label: words(t.node.textContent) })))
        .concat(all.filter((e) => e.matches('svg, img, input, select')).map((e) => ({ el: e, r: box(e), label: name(e) })));
    const laid = (e) => { for (let p = e; p; p = p.parentElement) { const pos = getComputedStyle(p).position; if (pos === 'absolute' || pos === 'fixed') { return true; } } return false; };
    for (let i = 0; i < pieces.length; i++) {
        for (let j = i + 1; j < pieces.length; j++) {
            const a = pieces[i], b = pieces[j];
            if (a.el === b.el || a.el.contains(b.el) || b.el.contains(a.el)) { continue; }
            const w = Math.min(a.r.right, b.r.right) - Math.max(a.r.left, b.r.left);
            const h = Math.min(a.r.bottom, b.r.bottom) - Math.max(a.r.top, b.r.top);
            // something placed on purpose over a field (its button, its icon) is not two texts on top of each other
            if (w > 2 && h > 3 && !(laid(a.el) !== laid(b.el) && (a.el.matches('input, select, svg, img') || b.el.matches('input, select, svg, img')))) {
                add('overlap', a.el, `«${a.label}» and «${b.label}»`);
                i = pieces.length;
                break;
            }
        }
    }
    for (const row of document.querySelectorAll('.sf-rw')) {
        if (!shown(row)) { continue; }
        const b = box(row);
        const out = [...row.querySelectorAll('*')].find((e) => {
            if (!shown(e) || getComputedStyle(e).display === 'contents' || laid(e) || (e.closest('svg') && e.tagName !== 'svg')) { return false; }
            const r = box(e);
            return r.left < b.left - 1 || r.right > b.right + 1 || r.top < b.top - 1 || r.bottom > b.bottom + 1;
        });
        const inner = row.querySelector(':scope > *');
        const pad = inner ? getComputedStyle(inner) : null;
        const edge = pad ? { left: box(inner).left + parseFloat(pad.paddingLeft), right: box(inner).right - parseFloat(pad.paddingRight) } : null;
        const over = edge && texts.find((t) => inner.contains(t.el) && !laid(t.el) && t.lines.some((l) => l.left < edge.left - 2 || l.right > edge.right + 2));
        if (over) { add('out of edge', over.el, `«${words(over.node.textContent)}» passes the edge of ${name(row)}`); }
        if (out) { add('out of row', out, `${name(out)} ${words(out.textContent)} leaves ${name(row)}`); }
    }

    // 4. targets
    for (const e of all.filter((x) => x.matches('a[href], button, input:not([type="hidden"]), select, textarea, summary'))) {
        const target = e.matches('input[type="checkbox"], input[type="radio"]') && e.closest('label') ? e.closest('label') : e;
        const inSentence = e.tagName === 'A' && getComputedStyle(e).display === 'inline' && [...e.parentElement.childNodes].some((n) => n.nodeType === 3 && n.textContent.trim() !== '');
        const r = box(target);
        if (!inSentence && (r.width < 23.5 || r.height < 23.5)) { add('small target', e, `${name(e)} «${words(e.textContent || e.getAttribute('aria-label') || '')}» ${Math.round(r.width)}×${Math.round(r.height)}`); }
    }

    // 5. document structure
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

    // what the contrast pass measures, in page coordinates
    const opacity = (e) => { let o = 1; for (let p = e; p; p = p.parentElement) { o *= Number(getComputedStyle(p).opacity); } return o; };
    const at = (r) => ({ x: r.left + scrollX, y: r.top + scrollY, w: r.width, h: r.height });
    const measure = [];
    for (const { el, node, lines } of texts) {
        if (el.closest(':disabled, [aria-disabled="true"]')) { continue; }
        const cs = getComputedStyle(el);
        const size = parseFloat(cs.fontSize);
        const large = size >= 24 || (size >= 18.66 && Number(cs.fontWeight) >= 700);
        measure.push({ kind: 'contrast', region: regionOf(el), label: `«${words(node.textContent)}» ${name(el)}`, colour: cs.color, opacity: opacity(el), need: large ? 3 : 4.5, rects: lines.map(at) });
    }
    // a scan code brings its own white ground: black squares on it, whatever lies behind
    for (const svg of all.filter((e) => e.tagName === 'svg' && !e.closest('[class*="flag"], [class*="logo"], [class*="__qr"], :disabled'))) {
        const shape = [svg, ...svg.querySelectorAll('path, circle, rect, polygon, line, polyline')].map((p) => getComputedStyle(p));
        const drawn = shape.slice(1).find((cs) => cs.fill !== 'none') ?? shape.slice(1).find((cs) => cs.stroke !== 'none') ?? shape[0];
        const colour = drawn.fill !== 'none' && !drawn.fill.startsWith('url') ? drawn.fill : drawn.stroke !== 'none' ? drawn.stroke : drawn.color;
        measure.push({ kind: 'icon contrast', region: regionOf(svg), label: `${name(svg)} in ${name(svg.parentElement)} «${words(svg.parentElement.textContent)}»`, colour, opacity: opacity(svg), need: 3, rects: [at(box(svg))] });
    }
    const clear = (c) => c === 'transparent' || /^rgba\(.*,\s*0\)$|\/\s*0\)$/.test(c);
    // A field is told by its edge; what stands inside one shares it. A button that carries words is told by them
    // (WCAG 1.4.11), and their contrast is measured above. A tick box left as the browser draws it is not judged.
    for (const e of all.filter((x) => x.matches('input:not([type="hidden"]), select, textarea') && !x.matches(':disabled') && !x.closest('.sf-sfield'))) {
        const cs = getComputedStyle(e);
        if (e.matches('[type="checkbox"], [type="radio"]') && cs.appearance !== 'none') { continue; }
        const colours = [];
        if (!clear(cs.backgroundColor)) { colours.push(cs.backgroundColor); }
        if (parseFloat(cs.borderTopWidth) > 0 && cs.borderTopStyle !== 'none' && !clear(cs.borderTopColor)) { colours.push(cs.borderTopColor); }
        if (colours.length === 0) { continue; }
        measure.push({ kind: 'shape contrast', region: regionOf(e), label: `${name(e)}[${e.getAttribute('name') ?? e.type}]`, colours, opacity: opacity(e), need: 3, ring: at(box(e)) });
    }

    return { faults, measure };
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
    const rgba = (css) => { probe.clearRect(0, 0, 1, 1); probe.fillStyle = css; probe.fillRect(0, 0, 1, 1); return [...probe.getImageData(0, 0, 1, 1).data]; };
    const lum = (c) => { const [r, g, b] = c.map((v) => { const s = v / 255; return s <= 0.04045 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4; }); return 0.2126 * r + 0.7152 * g + 0.0722 * b; };
    const ratio = (a, b) => { const x = lum(a), y = lum(b); return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05); };
    const pixel = (x, y) => {
        const px = Math.round((x - origin.x) * scale), py = Math.round((y - origin.y) * scale);
        if (px < 0 || py < 0 || px >= canvas.width || py >= canvas.height) { return null; }
        const i = (py * canvas.width + px) * 4;
        return [ground[i], ground[i + 1], ground[i + 2]];
    };
    const found = [];
    let unmeasured = 0;
    for (const item of items) {
        const points = [];
        if (item.ring) {
            const { x, y, w, h } = item.ring;
            for (let i = 0; i <= 10; i++) {
                points.push([x + (w * i) / 10, y - 3], [x + (w * i) / 10, y + h + 2], [x - 3, y + (h * i) / 10], [x + w + 2, y + (h * i) / 10]);
            }
        } else {
            for (const r of item.rects) {
                for (let i = 0; i < 24; i++) {
                    for (let j = 0; j < 6; j++) { points.push([r.x + ((i + 0.5) * r.w) / 24, r.y + ((j + 0.5) * r.h) / 6]); }
                }
            }
        }
        const pixels = points.map(([x, y]) => pixel(x, y)).filter(Boolean);
        if (pixels.length === 0) { unmeasured++; continue; }
        const against = (css) => {
            const [r, g, b, a] = rgba(css);
            const alpha = (a / 255) * item.opacity;
            const ratios = pixels.map((p) => ratio([r, g, b].map((v, i) => v * alpha + p[i] * (1 - alpha)), p)).sort((m, n) => m - n);
            // the worst ground, less the few pixels of a line or an edge crossing the box
            return ratios[Math.floor(ratios.length * 0.03)];
        };
        // a shape is seen by its fill or by its edge, whichever stands out more
        const got = item.ring ? Math.max(...item.colours.map(against)) : against(item.colour);
        if (got < item.need - 0.02) { found.push({ kind: item.kind, region: item.region, detail: `${item.label} ${got.toFixed(2)}:1, needs ${item.need}:1` }); }
    }
    return { found, unmeasured };
};

// the row's menu, when it is drawn; else the phone menu, opened and read
const MENU = async (labels) => {
    const norm = (s) => s.replace(/\s+/g, ' ').trim().toLocaleLowerCase();
    const shown = (e) => e.checkVisibility({ visibilityProperty: true, opacityProperty: true }) && e.getBoundingClientRect().width > 0;
    const says = (a, label) => norm(a.textContent) === norm(label) || norm(a.textContent).startsWith(norm(label) + ' ') && !/^\d/.test(norm(a.textContent).slice(norm(label).length + 1));
    if (labels.length === 0) { return { mode: 'none', faults: [] }; }
    const fault = (detail) => ({ kind: 'menu', region: 'header', detail });
    const nav = [...document.querySelectorAll('header .sf-rw__nav')].find(shown);
    if (nav) {
        // a link counts when its item of the row is drawn: itself, or the list it stands in («Thêm»)
        const items = [...nav.querySelectorAll(':scope > ul > li, :scope > li')].filter((li) => getComputedStyle(li).display !== 'none');
        const links = items.flatMap((li) => [...li.querySelectorAll('a, button')]);
        const missing = labels.filter((l) => !links.some((a) => says(a, l)));
        return { mode: 'row', faults: missing.length ? [fault(`not in the row or under «Thêm»: ${missing.join(', ')}`)] : [] };
    }
    const burger = [...document.querySelectorAll('[data-menu-toggle]')].find(shown);
    if (!burger) { return { mode: 'none', faults: [fault('no menu row and no menu button')] }; }
    burger.click();
    await new Promise((ok) => setTimeout(ok, 350));
    const drawer = document.getElementById(burger.getAttribute('aria-controls'));
    if (!drawer || !shown(drawer.querySelector('.sf-drawer__panel') ?? drawer)) { return { mode: 'drawer', faults: [fault('the phone menu does not open')] }; }
    const rows = [...drawer.querySelectorAll('nav a, nav button')];
    const missing = labels.filter((l) => !rows.some((a) => says(a, l)));
    const faults = missing.length ? [fault(`not in the phone menu: ${missing.join(', ')}`)] : [];
    const last = rows.find((a) => says(a, labels.at(-1)) && shown(a));
    if (last) {
        last.scrollIntoView({ block: 'center' });
        await new Promise((ok) => requestAnimationFrame(() => requestAnimationFrame(ok)));
        const r = last.getBoundingClientRect();
        const hit = document.elementFromPoint(r.left + Math.min(r.width / 2, 40), r.top + r.height / 2);
        if (!hit || !(last.contains(hit) || hit.contains(last))) { faults.push(fault(`the last link «${labels.at(-1)}» cannot be reached`)); }
    } else if (!missing.includes(labels.at(-1))) {
        faults.push(fault(`the last link «${labels.at(-1)}» is not shown`));
    }
    return { mode: 'drawer', faults };
};

// header or footer as a clip of the page; the header element itself has no box
const AREA = (selector) => {
    // a row laid over the photo has no height of its own: what it holds tells where it is
    const held = (e) => (getComputedStyle(e).display === 'contents' || e.getBoundingClientRect().height <= 1 ? [...e.children].flatMap(held) : [e]);
    const boxes = [...document.querySelectorAll(selector)].flatMap(held)
        .filter((e) => e.checkVisibility() && getComputedStyle(e).position !== 'fixed')
        .map((e) => e.getBoundingClientRect()).filter((r) => r.width > 1 && r.height > 1);
    if (boxes.length === 0) { return null; }
    const top = Math.min(...boxes.map((r) => r.top)) + scrollY;
    const bottom = Math.max(...boxes.map((r) => r.bottom)) + scrollY;
    return { x: 0, y: Math.max(0, top - 4), width: document.documentElement.clientWidth, height: Math.min(bottom - top + 8, 6000) };
};

const REGIONS = { header: 'header.sf-rw__head, .sf-rw__notice', footer: 'footer.sf-rw__foot' };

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

async function measure(page, entry, width, seen) {
    seen.console = [];
    seen.failed = [];
    await page.setViewportSize({ width, height: width >= 1000 ? 800 : 780 });
    await page.goto(`${origin}/p/${entry.file}`, { waitUntil: 'load', timeout: 30000 });
    await page.evaluate(async () => {
        for (const img of document.querySelectorAll('img')) { img.loading = 'eager'; }
        await Promise.all([...document.images].map((img) => (img.complete ? null : new Promise((ok) => { img.onload = img.onerror = ok; setTimeout(ok, 8000); }))));
        await document.fonts.ready;
    });
    await page.waitForTimeout(100);
    // a panel that is still fading out would be measured as if a visitor had opened it
    await page.evaluate(() => Promise.race([Promise.allSettled(document.getAnimations().map((a) => a.finished)), new Promise((ok) => setTimeout(ok, 1500))]));
    const first = await page.evaluate(MEASURE);
    const faults = first.faults;

    // axe sees the page as drawn, before anything is hidden for the ground shot
    await page.evaluate(axeSource);
    const axe = await page.evaluate(async () => {
        const include = ['header.sf-rw__head', '.sf-rw__notice', 'footer.sf-rw__foot'].filter((s) => document.querySelector(s)).map((s) => [s]);
        if (include.length === 0) { return []; }
        const r = await window.axe.run({ include }, { runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'] }, resultTypes: ['violations'] });
        return r.violations.flatMap((v) => v.nodes.slice(0, 3).map((n) => {
            const el = document.querySelector(n.target[0]);
            return { kind: 'axe', region: el?.closest('footer') ? 'footer' : 'header', detail: `${v.id}: ${n.target.join(' ')}` };
        }));
    });
    faults.push(...axe);

    // the ground: the same page without words and icons, and without what floats over it
    const hide = await page.addStyleTag({ content: '*, *::placeholder { color: transparent !important; -webkit-text-fill-color: transparent !important; text-shadow: none !important; text-decoration-color: transparent !important; caret-color: transparent !important; transition: none !important; animation: none !important; } svg { visibility: hidden !important; } .matrix-float { visibility: hidden !important; } img[class*="flag"] { visibility: hidden !important; }' });
    await page.evaluate(() => {
        for (const e of document.querySelectorAll('body *')) {
            if (getComputedStyle(e).position === 'fixed' && !e.closest('header.sf-rw__head, footer.sf-rw__foot')) { e.classList.add('matrix-float'); }
        }
    });
    let unmeasured = 0;
    for (const region of ['header', 'footer']) {
        const items = first.measure.filter((m) => m.region === region);
        const clip = await page.evaluate(AREA, REGIONS[region]);
        if (items.length === 0) { continue; }
        if (clip === null) { unmeasured += items.length; continue; }
        const png = (await page.screenshot({ clip, fullPage: true })).toString('base64');
        const judged = await page.evaluate(JUDGE, { png, origin: { x: clip.x, y: clip.y }, items, scale: 1 });
        faults.push(...judged.found);
        unmeasured += judged.unmeasured;
    }
    await hide.evaluate((e) => e.remove());

    if (seen.failed.length) { faults.push({ kind: 'request', region: 'page', detail: seen.failed[0].slice(0, 200) }); }
    if (seen.console.length) { faults.push({ kind: 'console', region: 'page', detail: seen.console[0].slice(0, 200) }); }

    const stem = `${entry.file.replace(/\.html$/, '')}-${width}`;
    const keep = entry.website === 'F' && entry.kind === 'home' && (width === 1280 || width === 390);
    // before the menu is opened over the page
    let files = faults.length || keep ? await shots(page, stem) : [];
    const menu = await page.evaluate(MENU, entry.menu ?? []);
    if (menu.faults.length && files.length === 0) {
        await page.screenshot({ path: join(out, 'shots', `${stem}-menu.png`) });
        files = [`shots/${stem}-menu.png`];
    }
    faults.push(...menu.faults);

    return { file: entry.file, website: entry.website, header: entry.header, footer: entry.footer, kind: entry.kind, lang: entry.lang, width, menu: menu.mode, unmeasured, faults, shots: files };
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
    const browser = await chromium.launch({ args: ['--no-sandbox', '--hide-scrollbars'] }).catch((e) => {
        console.error(`Chromium did not start: ${e.message}`);
        process.exit(2);
    });
    const until = Math.min(queue.length, next + PART);
    await Promise.all(Array.from({ length: jobs }, () => worker(browser, until)));
    await browser.close();
}
server.close();

const skipped = queue.slice(next).map(({ entry, width }) => ({ file: entry.file, width }));
const seconds = Math.round((Date.now() - started) / 1000);
const flagged = results.filter((r) => r.faults.length).length;
const unmeasured = results.reduce((n, r) => n + r.unmeasured, 0);
writeFileSync(join(out, 'results.json'), JSON.stringify({ planned, measured: results.length, flagged, seconds, unmeasuredColours: unmeasured, skipped, errors, results }, null, 1));

// template × website, one table per width
const columns = [...new Map(queue.map(({ entry }) => [`${entry.website}/${entry.lang}`, entry])).keys()].sort();
const templates = [...(manifest.headers ?? []).map((k) => ['header', k]), ...(manifest.footers ?? []).map((k) => ['footer', k])];
const cell = (region, key, column, width) => {
    const mine = (x) => x.entry[region] === key && `${x.entry.website}/${x.entry.lang}` === column && x.width === width;
    const wanted = queue.filter(mine).length;
    if (wanted === 0) { return '—'; }
    const got = results.filter((r) => r[region] === key && `${r.website}/${r.lang}` === column && r.width === width);
    // a fault of the footer is not the header's: the page's own faults count for both
    const faults = got.flatMap((r) => r.faults.filter((f) => f.region === region || f.region === 'page'));
    if (faults.length) { return `${faults[0].kind}: ${faults[0].detail}`.replace(/\|/g, '/').replace(/\s+/g, ' ').slice(0, 90); }
    if (got.length === 0) { return 'not measured'; }
    return got.length < wanted ? `pass (${got.length} of ${wanted} pages)` : 'pass';
};
const lines = [`# Header and footer templates on the made-up websites`, '',
    `${results.length} of ${planned} page × width measured in ${seconds} s; ${flagged} with a fault; ${unmeasured} colours that could not be read; ${skipped.length} left out by the ${minutes}-minute budget; ${errors.length} that failed to measure.`, '',
    ...Object.entries(manifest.websites ?? {}).map(([k, v]) => `- ${k}: ${v}`), ''];
const kinds = {};
for (const r of results) { for (const kind of new Set(r.faults.map((f) => f.kind))) { kinds[kind] = (kinds[kind] ?? 0) + 1; } }
lines.push('Pages × widths with each kind of fault: ' + (Object.entries(kinds).map(([k, n]) => `${k} ${n}`).join(', ') || 'none'), '');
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

console.log(`${results.length}/${planned} measured in ${seconds} s, ${flagged} with a fault, ${skipped.length} left out, ${errors.length} errors → ${join(out, 'table.md')}`);
process.exit(flagged || skipped.length || errors.length ? 1 : 0);
