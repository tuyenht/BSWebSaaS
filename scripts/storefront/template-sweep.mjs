// Browser sweep of the page template library on the default theme: every page written by
// tests/Tools/RenderTemplatePagesTest.php, at 1440 × 900 and 375 × 812, in one headless Chrome driven
// over the DevTools protocol. Numbers go to <out>/sweep.json, one row per page and width:
//
//   - horizontal overflow (scrollWidth > clientWidth) and the elements wider than the page;
//   - broken images (every lazy picture is made to load first) and failed requests;
//   - console errors and uncaught exceptions;
//   - hero and slider text over the decorative part of its picture, through object-fit: cover
//     (database/page-templates/README.md: a hero picture keeps its decoration in the right 22%; a slider
//     picture keeps 13–87% across × 20–80% down plain for the centred text), every slide in turn; only
//     the drawn pictures (decorative in media.json) are checked, a photo has no decoration to keep clear of;
//   - plans priced 0: «Liên hệ» with no unit; «years» figures: this year minus the start year;
//   - empty text elements (not a live region, empty until it speaks) and text cut off by its box;
//   - the template's blocks that drew nothing, against the ones that wait for the website's own data.
//
//   node scripts/storefront/template-sweep.mjs --pages=<dir> --chrome=<path> [--out=<dir>] [--port=8247]
//       [--only=slug,slug] [--shots] [--block-shots=slug,slug]
//
// --shots saves a full-page screenshot per page and width, --block-shots one picture per block of the
// named pages. Exit 0 = nothing flagged, 1 = something flagged (see sweep.json), 2 = could not run.
import { spawn } from 'node:child_process';
import { createReadStream, existsSync, mkdirSync, mkdtempSync, readFileSync, rmSync, statSync, writeFileSync } from 'node:fs';
import { createServer } from 'node:http';
import { tmpdir } from 'node:os';
import { dirname, extname, join, normalize, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const repo = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const args = process.argv.slice(2);
const opt = (name, fallback) => (args.find((a) => a.startsWith(`--${name}=`)) ?? `=${fallback}`).split('=').slice(1).join('=');
const flag = (name) => args.includes(`--${name}`);
const pages = resolve(opt('pages', join(repo, '.preview-out/templates')));
const chromePath = opt('chrome', process.env.CHROME_PATH ?? '');
const out = resolve(opt('out', join(repo, 'storage/app/template-sweep')));
const port = Number(opt('port', '8247'));
const only = opt('only', '').split(',').filter(Boolean);
const blockShots = opt('block-shots', '').split(',').filter(Boolean);
if (chromePath === '' || !existsSync(chromePath) || !existsSync(join(pages, 'index.json'))) {
    console.error('usage: template-sweep.mjs --pages=<dir with index.json> --chrome=<path>  (run tests/Tools/RenderTemplatePagesTest.php first)');
    process.exit(2);
}
mkdirSync(out, { recursive: true });

const index = JSON.parse(readFileSync(join(pages, 'index.json'), 'utf8')).filter((p) => only.length === 0 || only.includes(p.slug));
if (index.length === 0) {
    console.error('no page to measure: check --only and index.json');
    process.exit(2);
}
const templates = Object.fromEntries(JSON.parse(readFileSync(join(repo, 'database/page-templates/templates.json'), 'utf8')).items
    .map((t) => [t.key.replace('template:', ''), t.body.vi]));
// the drawn pictures (decorative in media.json): only these have a decoration text must keep clear of
const drawn = JSON.parse(readFileSync(join(repo, 'database/page-templates/media.json'), 'utf8')).slots.filter((s) => s.decorative).map((s) => s.file.split('/').pop());
const thisYear = Number(new Intl.DateTimeFormat('en', { timeZone: 'Asia/Ho_Chi_Minh', year: 'numeric' }).format(new Date()));

// public/ at the root, the template pictures at /tpl-media/, the pages at /p/<slug>.html
const types = { '.html': 'text/html; charset=utf-8', '.css': 'text/css', '.js': 'text/javascript', '.json': 'application/json', '.svg': 'image/svg+xml',
    '.webp': 'image/webp', '.jpg': 'image/jpeg', '.png': 'image/png', '.woff2': 'font/woff2', '.ico': 'image/x-icon' };
const server = createServer((req, res) => {
    const path = normalize(decodeURIComponent(new URL(req.url, 'http://x').pathname));
    if (path === '/_view' || path.startsWith('/_view/')) { // the page-view beacons: answered as the app does, with no body
        res.writeHead(204);
        res.end();
        return;
    }
    const file = path.startsWith('/tpl-media/') ? join(repo, 'database/page-templates/media', path.slice(11))
        : path.startsWith('/p/') ? join(pages, path.slice(3))
            : join(repo, 'public', path);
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

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const profile = mkdtempSync(join(tmpdir(), 'template-sweep-'));
let chrome = null;
const cleanUp = async () => {
    if (chrome && chrome.exitCode === null && chrome.signalCode === null) {
        try {
            process.kill(-chrome.pid, 'SIGKILL');
        } catch {
            chrome.kill('SIGKILL');
        }
    }
    server.close();
    for (let i = 0; i < 20; i++) {
        try {
            rmSync(profile, { recursive: true, force: true });
            return;
        } catch {
            await sleep(200);
        }
    }
};
for (const signal of ['SIGINT', 'SIGTERM']) {
    process.on(signal, () => { cleanUp().finally(() => process.exit(2)); });
}

async function connect() {
    chrome = spawn(chromePath, ['--headless=new', '--no-sandbox', '--remote-debugging-port=0', '--hide-scrollbars',
        '--window-size=1440,900', `--user-data-dir=${profile}`, 'about:blank'], { stdio: 'ignore', detached: true });
    let devPort = 0;
    for (let i = 0; i < 50 && !devPort; i++) {
        await sleep(200);
        const file = join(profile, 'DevToolsActivePort');
        devPort = existsSync(file) ? Number(readFileSync(file, 'utf8').split('\n')[0]) : 0;
    }
    let tabs = [];
    for (let i = 0; devPort && i < 50 && !tabs.some((t) => t.type === 'page'); i++) {
        tabs = await fetch(`http://127.0.0.1:${devPort}/json`).then((r) => r.json()).catch(() => []);
        if (!tabs.some((t) => t.type === 'page')) { await sleep(200); }
    }
    const tab = tabs.find((t) => t.type === 'page');
    if (!tab) { throw new Error('Chrome did not start'); }
    const ws = new WebSocket(tab.webSocketDebuggerUrl);
    await new Promise((r, j) => { ws.onopen = r; ws.onerror = j; });
    let id = 0;
    const pending = new Map();
    const listeners = [];
    ws.onmessage = (e) => {
        const m = JSON.parse(e.data);
        if (m.id && pending.has(m.id)) {
            pending.get(m.id)(m);
            pending.delete(m.id);
        } else if (m.method) {
            listeners.forEach((l) => l(m));
        }
    };
    const send = (method, params = {}) => new Promise((ok, fail) => {
        const i = ++id;
        const timer = setTimeout(() => { pending.delete(i); fail(new Error(`${method} got no answer in 30 s`)); }, 30000);
        pending.set(i, (m) => { clearTimeout(timer); m.error ? fail(new Error(`${method}: ${m.error.message}`)) : ok(m.result); });
        ws.send(JSON.stringify({ id: i, method, params }));
    });
    const evaluate = async (expression) => {
        const r = await send('Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true });
        if (r.exceptionDetails) { throw new Error(`evaluate: ${r.exceptionDetails.exception?.description ?? r.exceptionDetails.text}`); }
        return r.result?.value;
    };
    return { send, evaluate, on: (f) => listeners.push(f) };
}

// Runs in the page: every measurement of one page at one width.
const MEASURE = String.raw`(async () => {
    const main = document.querySelector('main');
    const doc = document.documentElement;
    const r = (e) => e.getBoundingClientRect();
    const visible = (e) => e.getClientRects().length > 0 && getComputedStyle(e).visibility !== 'hidden';
    const name = (e) => e.tagName.toLowerCase() + (e.classList.length ? '.' + [...e.classList].join('.') : '');
    // pictures: load the lazy ones, then wait for all
    for (const img of document.querySelectorAll('img')) { img.loading = 'eager'; }
    await Promise.all([...document.querySelectorAll('img')].map((img) => img.complete ? null : new Promise((ok) => { img.onload = img.onerror = ok; setTimeout(ok, 8000); })));
    const broken = [...document.querySelectorAll('img')].filter((img) => img.complete && img.naturalWidth === 0).map((img) => img.getAttribute('src'));
    // overflow: the page and the elements that reach past it
    const width = doc.clientWidth;
    const wide = [...document.querySelectorAll('body *')].filter((e) => visible(e) && r(e).right > width + 1 && getComputedStyle(e).position !== 'fixed'
        && !e.closest('.sf-rail__list, .sf-slider__viewport, [hidden], .sr-only') ).slice(0, 8).map((e) => name(e) + ' ' + Math.round(r(e).right));
    // text in the decorative part of a picture (object-fit: cover)
    const picBox = (img, box) => {
        const nw = img.naturalWidth || 1600, nh = img.naturalHeight || 900;
        const s = Math.max(box.width / nw, box.height / nh);
        const [px, py] = getComputedStyle(img).objectPosition.split(' ').map((v) => v.endsWith('%') ? parseFloat(v) / 100 : 0.5);
        const dw = nw * s, dh = nh * s;
        return { x: box.left + (box.width - dw) * px, y: box.top + (box.height - dh) * py, w: dw, h: dh };
    };
    const zone = (p, x0, x1, y0, y1) => ({ left: p.x + p.w * x0, right: p.x + p.w * x1, top: p.y + p.h * y0, bottom: p.y + p.h * y1 });
    const overlap = [];
    const drawn = new Set(DRAWN);
    const isDrawn = (img) => drawn.has(decodeURIComponent(new URL(img.currentSrc || img.src).pathname.split('/').pop()));
    for (const hero of document.querySelectorAll('section.hero')) {
        const img = hero.querySelector('img.hero__bg');
        if (!img || !isDrawn(img)) { continue; }
        const d = zone(picBox(img, r(hero)), 0.78, 1, 0, 1);
        for (const t of hero.querySelectorAll('.hero__content > *')) {
            const b = r(t);
            const cut = Math.max(0, Math.min(b.right, d.right) - Math.max(b.left, d.left)) * Math.max(0, Math.min(b.bottom, d.bottom) - Math.max(b.top, d.top));
            // text that is wider than its words: measure the words, not the box
            const range = document.createRange(); range.selectNodeContents(t); const tb = range.getBoundingClientRect();
            const cutText = Math.max(0, Math.min(tb.right, d.right) - Math.max(tb.left, d.left)) * Math.max(0, Math.min(tb.bottom, d.bottom) - Math.max(tb.top, d.top));
            if (cutText > 0) { overlap.push({ block: 'hero', el: name(t), px: Math.round(cutText), decorFrom: Math.round(d.left), textRight: Math.round(tb.right) }); }
        }
    }
    for (const slider of document.querySelectorAll('section.sf-slider')) {
        const slides = [...slider.querySelectorAll('.sf-slide')];
        for (const [i, slide] of slides.entries()) {
            slides.forEach((s, j) => { s.classList.toggle('is-active', j === i); const m = s.querySelector('.sf-slide__media'); if (m) { m.hidden = j !== i; } });
            const img = slide.querySelector('img.sf-slide__img');
            await new Promise((ok) => requestAnimationFrame(() => requestAnimationFrame(ok)));
            if (!img || !isDrawn(img)) { continue; }
            if (!img.complete) { await new Promise((ok) => { img.onload = img.onerror = ok; setTimeout(ok, 8000); }); }
            const plain = zone(picBox(img, r(slide)), 0.13, 0.87, 0.2, 0.8);
            for (const t of slide.querySelectorAll('.sf-slide__title, .sf-slide__text, .sf-slide__cta')) {
                const range = document.createRange(); range.selectNodeContents(t); const tb = t.matches('.sf-slide__cta') ? r(t) : range.getBoundingClientRect();
                const out = { left: Math.max(0, plain.left - tb.left), right: Math.max(0, tb.right - plain.right), top: Math.max(0, plain.top - tb.top), bottom: Math.max(0, tb.bottom - plain.bottom) };
                if (Object.values(out).some((v) => v > 1)) { overlap.push({ block: 'hero_slider', slide: i + 1, el: name(t), out: Object.fromEntries(Object.entries(out).map(([k, v]) => [k, Math.round(v)])) }); }
            }
        }
        slides.forEach((s, j) => { s.classList.toggle('is-active', j === 0); const m = s.querySelector('.sf-slide__media'); if (m) { m.hidden = j !== 0; } });
    }
    // plans and figures
    const plans = [...document.querySelectorAll('.sf-plan')].map((p) => ({ name: p.querySelector('.sf-plan__name')?.textContent.trim(), amount: p.querySelector('.sf-plan__amount')?.textContent.trim(), unit: p.querySelector('.sf-plan__unit')?.textContent.trim() ?? null }));
    const stats = [...document.querySelectorAll('.sf-stat')].map((s) => ({ label: s.querySelector('.sf-stat__label')?.textContent.trim() ?? '', text: s.querySelector('.sr-only')?.textContent.trim() ?? '' }));
    // empty and cut-off text
    const textual = 'main h1, main h2, main h3, main h4, main p, main li, main a, main button, main figcaption, main blockquote, main dt, main dd, main label';
    const empty = [...document.querySelectorAll(textual)].filter((e) => visible(e) && e.textContent.trim() === '' && !e.querySelector('img, svg, input, select, textarea, iframe, video') && !e.getAttribute('aria-label') && !e.closest('[hidden], [aria-hidden="true"], [aria-live]:not([aria-live="off"]), [role="status"], [role="alert"]')).slice(0, 8).map(name);
    const clipped = [...document.querySelectorAll(textual + ', main span')].filter((e) => {
        if (!visible(e) || e.closest('.sr-only, [hidden], .sf-rail__list') || e.textContent.trim() === '' || r(e).width <= 1 || r(e).height <= 1) { return false; }
        const cs = getComputedStyle(e);
        const hides = cs.overflow !== 'visible' || cs.overflowX !== 'visible' || cs.overflowY !== 'visible' || cs.textOverflow === 'ellipsis' || cs.webkitLineClamp !== 'none';
        return hides && (e.scrollWidth > e.clientWidth + 1 || e.scrollHeight > e.clientHeight + 2);
    }).slice(0, 12).map((e) => name(e) + ' «' + e.textContent.trim().slice(0, 40) + '»');
    // blocks: the top-level elements of main after the breadcrumb and the page title
    // and the columns of each block's longest list: the items on the first item's row
    const cols = (block) => {
        const lists = [...block.querySelectorAll('ul, ol, div')].filter((l) => !l.closest('nav, .sf-crumbs, [hidden]') && l.children.length >= 2 && visible(l));
        const list = lists.sort((a, b) => b.children.length - a.children.length)[0];
        if (!list) { return null; }
        const items = [...list.children].filter(visible);
        const top = items.length ? r(items[0]).top : 0;
        return { list: name(list), items: items.length, cols: items.filter((i) => Math.abs(r(i).top - top) < 3).length };
    };
    const blocks = [...main.children].filter((e) => !e.matches('h1.page__title, .page__crumbs, .sr-only, script, style')).map((e) => ({ el: name(e), h: Math.round(r(e).height), grid: cols(e) }));
    return { scrollWidth: doc.scrollWidth, clientWidth: width, height: doc.scrollHeight, wide, broken, overlap, plans, stats, empty, clipped, blocks };
})()`;

const page = await connect().catch(async (e) => { console.error(String(e)); await cleanUp(); process.exit(2); });
const { send, evaluate } = page;
let current = { console: [], failed: [] };
page.on((m) => {
    if (m.method === 'Runtime.exceptionThrown') {
        current.console.push(`exception: ${m.params.exceptionDetails.exception?.description ?? m.params.exceptionDetails.text}`);
    } else if (m.method === 'Runtime.consoleAPICalled' && ['error', 'assert'].includes(m.params.type)) {
        current.console.push(`${m.params.type}: ${m.params.args.map((a) => a.value ?? a.description ?? '').join(' ')}`);
    } else if (m.method === 'Log.entryAdded' && m.params.entry.level === 'error') {
        current.console.push(`${m.params.entry.source}: ${m.params.entry.text} ${m.params.entry.url ?? ''}`.trim());
    } else if (m.method === 'Network.loadingFailed' && !m.params.canceled) {
        current.failed.push(m.params.errorText);
    } else if (m.method === 'Network.responseReceived' && m.params.response.status >= 400) {
        current.failed.push(`${m.params.response.status} ${m.params.response.url}`);
    }
});

const shot = async (file, clip) => {
    const r = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: true, ...(clip ? { clip: { ...clip, scale: 1 } } : {}) });
    writeFileSync(join(out, file), Buffer.from(r.data, 'base64'));
};

// blocks that draw nothing on a new website: it has no branches yet, and a video's link may still be empty
// (lists of posts and products always draw their section, with a line saying it is empty)
const waitsForData = (b) => b.type === 'branches' || (b.type === 'video' && !b.props.url);

const rows = [];
let flagged = 0;
const sweep = async () => {
    for (const domain of ['Page', 'Runtime', 'Log', 'Network']) { await send(`${domain}.enable`); }
    for (const { slug, blocks } of index) {
        for (const [width, height] of [[1440, 900], [375, 812]]) {
            current = { console: [], failed: [] };
            await send('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: 1, mobile: width < 768 });
            await send('Emulation.setEmulatedMedia', { features: [{ name: 'prefers-reduced-motion', value: 'reduce' }] });
            await send('Page.navigate', { url: 'about:blank' });
            await send('Page.navigate', { url: `http://127.0.0.1:${port}/p/${slug}.html` });
            for (let i = 0; i < 100 && (await evaluate('document.readyState').catch(() => '')) !== 'complete'; i++) { await sleep(100); }
            await evaluate('document.fonts.ready.then(() => true)');
            await sleep(250);
            const m = await evaluate(MEASURE.replace('DRAWN', JSON.stringify(drawn)));
            // expectations from the template itself
            const body = templates[slug] ?? [];
            const zeroPlans = body.filter((b) => b.type === 'pricing').flatMap((b) => b.props.plans ?? []).filter((p) => !(Number(p.price) > 0)).map((p) => p.name);
            const priceWrong = m.plans.filter((p) => zeroPlans.includes(p.name) && (p.amount !== 'Liên hệ' || p.unit !== null)).map((p) => p.name);
            const years = body.filter((b) => b.type === 'stats' || b.type === 'cta').flatMap((b) => b.props.items ?? b.props.side_items ?? []).filter((i) => i.kind === 'years');
            const yearsWrong = years.filter((y) => !m.stats.some((s) => s.label === y.label && s.text === `${thisYear - y.value}+`)).map((y) => `${y.label}: want ${thisYear - y.value}+ got ${m.stats.find((s) => s.label === y.label)?.text ?? 'none'}`);
            const missing = m.blocks.length < blocks.length ? blocks.length - m.blocks.length : 0;
            const row = { slug, width, overflow: m.scrollWidth > m.clientWidth, wide: m.wide, broken: m.broken, failed: current.failed, console: current.console,
                overlap: m.overlap, zeroPlans: zeroPlans.length, priceWrong, yearsChecked: years.length, yearsWrong, empty: m.empty, clipped: m.clipped,
                blocks: blocks.length, drawn: m.blocks.length, grids: m.blocks.map((b) => ({ el: b.el, ...b.grid })), missing, flatBlocks: m.blocks.filter((b) => b.h < 8).map((b) => b.el), height: m.height };
            const bad = row.overflow || row.broken.length || row.failed.length || row.console.length || row.overlap.length || row.priceWrong.length || row.yearsWrong.length || row.empty.length
                || row.clipped.length || row.flatBlocks.length || row.missing !== body.filter(waitsForData).length;
            row.flagged = Boolean(bad);
            flagged += bad ? 1 : 0;
            rows.push(row);
            if (flag('shots')) { await shot(`${slug}-${width}.png`); }
            if (blockShots.includes(slug)) {
                const boxes = await evaluate(`[...document.querySelector('main').children].filter((e) => !e.matches('h1.page__title, .page__crumbs, .sr-only, script, style')).map((e) => { const b = e.getBoundingClientRect(); return { x: 0, y: b.top + scrollY, width: innerWidth, height: Math.max(1, b.height), cls: e.className.split(' ')[0] }; })`);
                for (const [i, b] of boxes.entries()) {
                    if (b.height > 1) { await shot(`${slug}-${width}-b${String(i + 1).padStart(2, '0')}-${b.cls || 'block'}.png`, { x: b.x, y: b.y, width: b.width, height: Math.min(b.height, 3000) }); }
                }
            }
        }
    }
    writeFileSync(join(out, 'sweep.json'), JSON.stringify({ year: thisYear, pages: rows.length, flagged, rows }, null, 1));
};
await sweep().catch(async (e) => { console.error(String(e)); await cleanUp(); process.exit(2); });

console.log(`${rows.length} page×width rows, ${flagged} flagged → ${join(out, 'sweep.json')}`);
await cleanUp();
process.exit(flagged ? 1 : 0);
