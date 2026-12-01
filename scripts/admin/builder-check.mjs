// Browser check of the full-screen page builder over the content editor, on the admin preview copy
// (RenderAdminPreviewTest renders it, scripts/admin-preview/serve.mjs serves it and answers the frame's
// form with the frame page saved beside it). One headless Chrome, driven over the DevTools protocol with
// real key presses and clicks:
//
//   - opens at ?builder=1 and draws the page in the frame, at 1366 / 1024 / 768 / 390 / 320;
//   - no horizontal scroll (page, layer, toolbar, middle column: scrollWidth = clientWidth);
//   - the frame keeps the device width (innerWidth 1080 / 834 / 390) and is scaled into the column;
//   - Tab runs toolbar → left panel → middle → right panel in that order, stays in the layer and wraps,
//     every stop with a visible focus ring;
//   - at 1023px and below each panel is a drawer: its close button takes the focus, Escape closes it
//     and the focus goes back to the button that opened it;
//   - «Thu nhỏ» on live content with changes asks «Còn thay đổi chưa lưu» (three answers), Escape stays;
//   - the frame's buttons: «Chèn khối vào đây» and each block's own button, then «Thêm khối vào cuối trang»,
//     all on Tab; a click on a block chooses it and shows its toolbar; Enter on «Chèn khối vào đây» opens
//     «Chọn khối để chèn» at that place, Escape closes it;
//   - «Khối dùng chung» opens «Chèn khối dùng chung» over the layer;
//   - a block action pressed again while the first is on its way (the editor's updates held back) sends
//     one removal, not two; «Nhân bản» gives the focus back to the button pressed; a block the editor
//     answers without a place for (as a full page does) chooses no block; at 900px «Sửa nội dung» and
//     «Thêm khối» in the editor open the builder with the matching drawer;
//   - text sizes Lớn and Cực lớn, the dark theme, and axe (WCAG 2 A/AA, contrast included) on the open
//     layer and each dialog; a clean console all along.
//
//   node scripts/admin/builder-check.mjs --chrome=<path> [--out=<dir>] [--port=8097]
//
// Needs `pnpm run build` and the rendered screens (ADMIN_PREVIEW_DIR, as serve.mjs; in a worktree without
// vendor/, LIVEWIRE_DIST names another tree's vendor/livewire/livewire/dist). Screenshots go to
// --out (default storage/app/admin-preview/builder-check), numbers to its results.json.
// Exit 0 = every check passed, 1 = a check failed, 2 = could not run.
import { spawn } from 'node:child_process';
import { existsSync, mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const repo = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const args = process.argv.slice(2);
const opt = (name, fallback) => (args.find((a) => a.startsWith(`--${name}=`)) ?? `=${fallback}`).split('=').slice(1).join('=');
const chromePath = opt('chrome', process.env.CHROME_PATH ?? '');
const out = resolve(opt('out', join(repo, 'storage/app/admin-preview/builder-check')));
const port = Number(opt('port', '8097'));
const screens = process.env.ADMIN_PREVIEW_DIR || join(repo, 'storage/app/admin-preview');
if (chromePath === '' || !existsSync(join(screens, 'editor.html')) || !existsSync(join(screens, 'editor-builder-frame.html'))) {
    console.error('usage: builder-check.mjs --chrome=<path> [--out=<dir>]  (render the admin preview first)');
    process.exit(2);
}
mkdirSync(out, { recursive: true });

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const results = { checks: [], console: [], axe: [] };
let failed = false;
const check = (name, ok, detail = {}) => {
    results.checks.push({ name, ok, ...detail });
    if (!ok) {
        failed = true;
        console.log(`✗ ${name} ${JSON.stringify(detail)}`);
    }
};

const server = spawn(process.execPath, [join(repo, 'scripts/admin-preview/serve.mjs')], { env: { ...process.env, PORT: String(port), ADMIN_PREVIEW_DIR: screens }, stdio: 'ignore' });
const profile = mkdtempSync(join(tmpdir(), 'builder-check-'));
let chrome = null;
// Chrome runs in its own process group (its helpers too): stop the whole group, then remove the profile
// once nothing writes to it any more.
const cleanUp = async () => {
    if (chrome && chrome.exitCode === null && chrome.signalCode === null) {
        try {
            process.kill(-chrome.pid, 'SIGKILL');
        } catch {
            chrome.kill('SIGKILL');
        }
    }
    server.kill('SIGKILL');
    for (let i = 0; i < 20; i++) {
        try {
            rmSync(profile, { recursive: true, force: true });
            return;
        } catch {
            await sleep(200);
        }
    }
    console.error(`could not remove ${profile}`);
};
for (const signal of ['SIGINT', 'SIGTERM']) {
    process.on(signal, () => { cleanUp().finally(() => process.exit(2)); });
}

const base = `http://127.0.0.1:${port}`;
const EDITOR = `${base}/screens/editor.html?builder=1`;

// One page session: calls with a 20 s limit, and the events this check listens to.
async function connect() {
    chrome = spawn(chromePath, ['--headless=new', '--no-sandbox', '--remote-debugging-port=0', '--hide-scrollbars=false',
        '--window-size=1366,900', `--user-data-dir=${profile}`, 'about:blank'], { stdio: 'ignore', detached: true });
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
        const timer = setTimeout(() => { pending.delete(i); fail(new Error(`${method} got no answer in 20 s`)); }, 20000);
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

const page = await connect().catch(async (e) => { console.error(String(e)); await cleanUp(); process.exit(2); });
const { send, evaluate } = page;
await send('Page.enable');
await send('Runtime.enable');
await send('Log.enable');
let stage = 'start';
page.on((m) => {
    if (m.method === 'Runtime.exceptionThrown') {
        results.console.push({ stage, kind: 'exception', text: m.params.exceptionDetails.exception?.description ?? m.params.exceptionDetails.text });
    } else if (m.method === 'Runtime.consoleAPICalled' && ['error', 'warning', 'assert'].includes(m.params.type)) {
        results.console.push({ stage, kind: m.params.type, text: m.params.args.map((a) => a.value ?? a.description ?? '').join(' ') });
    } else if (m.method === 'Log.entryAdded' && ['error', 'warning'].includes(m.params.entry.level)) {
        results.console.push({ stage, kind: m.params.entry.source, text: `${m.params.entry.text} ${m.params.entry.url ?? ''}`.trim() });
    }
});

const until = async (expression, what, tries = 60) => {
    for (let i = 0; i < tries; i++) {
        if (await evaluate(expression).catch(() => false)) { return true; }
        await sleep(150);
    }
    const state = await evaluate(`(()=>{const h=document.querySelector('[data-pb-host]');const d=h&&window.Alpine?Alpine.$data(h):{};return JSON.stringify({open:d.open,view:d.view,shown:d.shown,err:d.err,preview:d.preview,frames:[...document.querySelectorAll('.pb-fr')].map(f=>{try{return [f.name,f.dataset.on,f.contentDocument&&f.contentDocument.location.href,f.contentDocument&&f.contentDocument.querySelectorAll('[data-pb-i]').length]}catch(e){return [f.name,String(e)]}})})})()`).catch((e) => String(e));
    throw new Error(`timed out waiting for ${what}: ${state}`);
};
const center = (selector) => evaluate(`(()=>{const e=document.querySelector(${JSON.stringify(selector)});if(!e)return null;e.scrollIntoView({block:'nearest'});const r=e.getBoundingClientRect();return {x:r.x+r.width/2,y:r.y+r.height/2}})()`);
const click = async (selector) => {
    const p = await center(selector);
    if (!p) { throw new Error(`nothing to click at ${selector}`); }
    for (const type of ['mouseMoved', 'mousePressed', 'mouseReleased']) {
        await send('Input.dispatchMouseEvent', { type, x: p.x, y: p.y, button: 'left', clickCount: 1 });
    }
};
const KEYS = { Tab: 9, Escape: 27, Enter: 13 };
const press = async (key, shift = false) => {
    const common = { key, code: key, windowsVirtualKeyCode: KEYS[key], nativeVirtualKeyCode: KEYS[key], modifiers: shift ? 8 : 0 };
    // Enter presses a button through its keypress: a key down that carries the text, as a real key does
    await send('Input.dispatchKeyEvent', key === 'Enter' ? { type: 'keyDown', text: '\r', unmodifiedText: '\r', ...common } : { type: 'rawKeyDown', ...common });
    await send('Input.dispatchKeyEvent', { type: 'keyUp', ...common });
    await sleep(40);
};
const shot = async (name) => {
    const r = await send('Page.captureScreenshot', { format: 'png' });
    writeFileSync(join(out, `${name}.png`), Buffer.from(r.data, 'base64'));
};

const shown = 'e => !!e && e.getClientRects().length > 0 && getComputedStyle(e).visibility !== "hidden"';
const frameReady = `(()=>{const f=[...document.querySelectorAll('.pb-fr')].find(f=>f.dataset.on==='true');try{return !!f && f.contentDocument.querySelectorAll('[data-pb-i]').length===5}catch{return false}})()`;

async function open(width, height, { theme = 'light', size = '', screen = 'editor' } = {}) {
    stage = `${width}${theme === 'dark' ? '-dark' : ''}${size ? '-' + size : ''}`;
    await send('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: 1, mobile: false });
    await send('Emulation.setEmulatedMedia', { features: [{ name: 'prefers-color-scheme', value: theme }] });
    await send('Page.navigate', { url: 'about:blank' });
    await send('Page.navigate', { url: screen === 'editor' ? EDITOR : `${base}/screens/${screen}.html?builder=1` });
    await until('document.readyState === "complete"', 'the editor page');
    await evaluate(`(()=>{const h=document.documentElement;h.setAttribute('data-bs-theme',${JSON.stringify(theme)});${size ? `h.setAttribute('data-text-size',${JSON.stringify(size)});` : `h.removeAttribute('data-text-size');`}window.dispatchEvent(new Event('resize'));return true})()`);
    await until(`(${shown})(document.querySelector('.pb-ov'))`, 'the builder layer');
    await until(frameReady, 'the page in the frame');
    await sleep(350); // the frame swap and the scale settle
}

const axeSource = readFileSync(join(repo, 'node_modules/axe-core/axe.min.js'), 'utf8');
async function axe(name, selector) {
    if (!(await evaluate('typeof window.axe === "object"'))) {
        await evaluate(`${axeSource};true`);
    }
    const found = await evaluate(`axe.run(document.querySelector(${JSON.stringify(selector)}), { runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa'] } })
        .then(r => r.violations.map(v => ({ id: v.id, impact: v.impact, nodes: v.nodes.slice(0, 5).map(n => n.target.join(' ')) })))`);
    results.axe.push({ name, violations: found });
    check(`axe ${name}`, found.length === 0, found.length ? { violations: found } : {});
}

const noScroll = async (where) => {
    const m = await evaluate(`(()=>{const r={};const q=(k,s)=>{const e=document.querySelector(s);if(e&&e.getClientRects().length)r[k]=[e.scrollWidth,e.clientWidth]};r.page=[document.documentElement.scrollWidth,document.documentElement.clientWidth];q('layer','.pb-ov');q('toolbar','.pb-tb');q('middle','.pb-center');q('left','#pb-left');q('right','#pb-right');return r})()`);
    const bad = Object.entries(m).filter(([, [s, c]]) => s > c);
    check(`no horizontal scroll ${where}`, bad.length === 0, { sizes: m });
};

const region = `(()=>{const a=document.activeElement;if(!a||!a.closest('.pb-ov'))return 'outside';if(a.closest('.pb-tb, .pb-ctx'))return 'top';if(a.closest('#pb-left'))return 'left';if(a.closest('.pb-center'))return 'middle';if(a.closest('#pb-right'))return 'right';return 'other'})()`;
// A visible ring on the stop: its own outline or shadow, or that of the part it draws (the «+» pill of
// «Chèn khối vào đây»); inside the frame, on the page's focused element.
const ring = `(()=>{let a=document.activeElement;if(a&&a.tagName==='IFRAME'){try{a=a.contentDocument.activeElement}catch{return true}if(!a||a.tagName==='BODY')return true}const v=a.ownerDocument.defaultView;const on=(e)=>{const s=v.getComputedStyle(e);return (s.outlineStyle!=='none'&&parseFloat(s.outlineWidth)>0)||(s.boxShadow&&s.boxShadow!=='none')};return on(a)||[...a.children].some(on)||[a.parentElement,a.parentElement?.parentElement].some(e=>e&&e.matches(':focus-within')&&on(e))})()`;
const label = `(()=>{let a=document.activeElement;if(!a)return '';let w='';if(a.tagName==='IFRAME'){try{a=a.contentDocument.activeElement;w='frame: '}catch{}}return w+(a.getAttribute('aria-label')||a.textContent||a.id||a.tagName).trim().replace(/\\s+/g,' ').slice(0,40)+' .'+String(a.className).split(' ')[0]})()`;

// On the layer's first stop, then Tab and Shift+Tab back to it (real keys, so the ring shows as for a
// keyboard user); then Tab on until it comes back there, noting the regions passed in order.
async function tabOrder(where, expect) {
    await evaluate(`(Alpine.$data(document.querySelector('[data-pb-host]')).stops()[0].focus(), true)`);
    await press('Tab');
    await press('Tab', true);
    const first = await evaluate(label);
    const startsTop = (await evaluate(region)) === 'top';
    const seen = [];
    const noRing = [];
    let wrapped = false;
    for (let i = 0; i < 600; i++) {
        const r = await evaluate(region);
        if (seen[seen.length - 1] !== r) { seen.push(r); }
        if (!(await evaluate(ring))) { noRing.push(await evaluate(label)); }
        await press('Tab');
        if ((await evaluate(label)) === first && (await evaluate(region)) === 'top') { wrapped = true; break; }
    }
    check(`Tab order ${where}`, startsTop && JSON.stringify(seen) === JSON.stringify(expect) && wrapped, { seen, wrapped, first });
    check(`focus ring on every stop ${where}`, noRing.length === 0, { noRing: [...new Set(noRing)].slice(0, 8) });
}

async function drawer(where, side, opener) {
    await click(opener);
    await sleep(250);
    const inside = await evaluate(`document.activeElement === document.querySelector(${JSON.stringify(side === 'left' ? '#pb-left .pb-dclose button' : '#pb-right .pb-dclose button')})`);
    const isOpen = await evaluate(`document.querySelector('.pb-ov').dataset.drawer === ${JSON.stringify(side)}`);
    await shot(`drawer-${side}-${where}`);
    await press('Escape');
    await sleep(250);
    const closed = await evaluate(`!document.querySelector('.pb-ov').dataset.drawer`);
    const back = await evaluate(`document.activeElement === document.querySelector(${JSON.stringify(opener)})`);
    check(`${side} drawer ${where}`, inside && isOpen && closed && back, { focusInside: inside, opened: isOpen, escapeCloses: closed, focusBack: back });
}

const widthOf = `(()=>{const f=[...document.querySelectorAll('.pb-fr')].find(f=>f.dataset.on==='true');return f.contentWindow.innerWidth})()`;
const setDevice = (d) => evaluate(`(Alpine.$data(document.querySelector('[data-pb-host]')).setDevice(${JSON.stringify(d)}), true)`);

try {
    for (const [w, h] of [[1366, 900], [1024, 800], [768, 1024], [390, 844], [320, 640]]) {
        await open(w, h);
        await noScroll(`at ${w}`);
        const sizes = {};
        for (const [device, want] of [['desktop', 1080], ['tablet', 834], ['phone', 390]]) {
            await setDevice(device);
            await sleep(250);
            sizes[device] = { inner: await evaluate(widthOf), middle: await evaluate(`[document.querySelector('.pb-center').scrollWidth, document.querySelector('.pb-center').clientWidth]`), want };
        }
        check(`frame keeps the device width at ${w}`, Object.values(sizes).every((s) => s.inner === s.want && s.middle[0] === s.middle[1]), { sizes });
        await setDevice('desktop');
        if (w >= 1024) {
            await tabOrder(`at ${w}`, ['top', 'left', 'middle', 'right']);
        } else {
            await tabOrder(`at ${w}`, ['top', 'middle']);
            await drawer(`at ${w}`, 'left', '.pb-tb button[x-on\\:click^="openDrawer(\'left\'"]');
            await drawer(`at ${w}`, 'right', '.pb-tb button[x-on\\:click^="openDrawer(\'right\'"]');
        }
    }

    // the board's widths and the admin's 768, each with the device that fits it
    for (const [w, h, device] of [[1080, 880, 'desktop'], [834, 1024, 'tablet'], [768, 1024, 'tablet'], [390, 844, 'phone']]) {
        await open(w, h);
        await setDevice(device);
        await sleep(300);
        await shot(`builder-${w}`);
    }

    await open(1366, 900);
    await axe('builder 1366 light', '.pb-ov');
    await shot('builder-1366');
    await open(1366, 900, { theme: 'dark' });
    await noScroll('at 1366 dark');
    await axe('builder 1366 dark', '.pb-ov');
    await shot('builder-1366-dark');
    for (const size of ['lg', 'xxl']) {
        for (const [w, h] of [[1366, 900], [390, 844]]) {
            await open(w, h, { size });
            await noScroll(`at ${w} text ${size}`);
            await shot(`builder-${w}-${size}`);
        }
    }
    await open(390, 844, { theme: 'dark' });
    await click('.pb-tb button[x-on\\:click^="openDrawer(\'right\'"]');
    await sleep(250);
    await axe('builder 390 dark, right drawer', '.pb-ov');

    // «Còn thay đổi chưa lưu»: live content with changes (the editor's redraw would carry both)
    for (const theme of ['light', 'dark']) {
        await open(1366, 900, { theme });
        await evaluate(`(()=>{const s=document.querySelector('[data-pb-host] [x-ref=live]');s.dataset.pbChanges='2';s.dataset.pbLive='1';return true})()`);
        await click('[x-ref=shrink]');
        await until(`(${shown})(document.querySelector('.swal2-popup'))`, 'the leave question');
        await sleep(400);
        const buttons = await evaluate(`[...document.querySelectorAll('.swal2-actions button')].filter(b=>b.getClientRects().length).map(b=>b.textContent.trim())`);
        check(`leave question ${theme}`, buttons.length === 3, { buttons });
        await axe(`leave question ${theme}`, '.swal2-container');
        await shot(`leave-1366-${theme}`);
        await press('Escape');
        await sleep(400);
        check(`Escape on the leave question stays ${theme}`, await evaluate(`(${shown})(document.querySelector('.pb-ov')) && !document.querySelector('.swal2-popup')`));
    }
    await open(390, 844);
    await evaluate(`(()=>{const s=document.querySelector('[data-pb-host] [x-ref=live]');s.dataset.pbChanges='2';s.dataset.pbLive='1';return true})()`);
    await click('[x-ref=shrink]');
    await until(`(${shown})(document.querySelector('.swal2-popup'))`, 'the leave question');
    await sleep(400);
    await noScroll('at 390 leave question');
    await shot('leave-390');
    await press('Escape');

    // The frame's own buttons: «Chèn khối vào đây» and the block's button for each block that can be
    // chosen, then «Thêm khối vào cuối trang»; all of them on Tab, in that order.
    for (const [w, h] of [[1366, 900], [390, 844]]) {
        await open(w, h);
        const layer = await evaluate(`(()=>{const f=[...document.querySelectorAll('.pb-fr')].find(f=>f.dataset.on==='true');const d=f.contentDocument;const names=Alpine.$data(document.querySelector('[data-pb-host]')).names;const b=[...d.querySelectorAll('.pbx button')].filter(e=>!e.hidden);b[0].focus();return {names:names.length,picks:names.filter(n=>typeof n==='string').length,buttons:b.map(e=>e.className.split(' ').pop()+':'+e.dataset.i)}})()`);
        const stops = [await evaluate(label)];
        for (let i = 0; i < 40; i++) {
            await press('Tab');
            const inFrame = await evaluate(`(()=>{const a=document.activeElement;return !!a&&a.tagName==='IFRAME'&&!!a.contentDocument.activeElement.closest('.pbx')})()`);
            if (!inFrame) { break; }
            stops.push(await evaluate(label));
        }
        const want = layer.names + layer.picks + 1;
        check(`frame buttons on Tab at ${w}`, layer.buttons.length === want && stops.length === want, { want, buttons: layer.buttons, stops });
    }

    // a click on a block in the frame chooses it, and its toolbar shows (board 27): with the page drawn
    // smaller (1366), at its real size over the frame's top right corner with the block's name (.pb3-sctb);
    // at full size (390), its buttons alone in the block's top right corner, 6px in (.pb3-itb), going
    // with the block when the page scrolls it out of view
    const FRAME = `[...document.querySelectorAll('.pb-fr')].find(f=>f.dataset.on==='true')`;
    const clickBlock = async (i) => {
        const at = await evaluate(`(()=>{const f=${FRAME};const e=f.contentDocument.querySelector('.pbx-pick[data-i="${i}"]');e.scrollIntoView({block:'start',behavior:'instant'});const fr=f.getBoundingClientRect();const k=fr.width/f.contentWindow.innerWidth;const r=e.getBoundingClientRect();return {x:fr.x+(r.x+r.width/2)*k,y:fr.y+(r.y+Math.min(r.height/2,60))*k}})()`);
        for (const type of ['mouseMoved', 'mousePressed', 'mouseReleased']) {
            await send('Input.dispatchMouseEvent', { type, x: at.x, y: at.y, button: 'left', clickCount: 1 });
        }
    };
    await open(1366, 900);
    await evaluate(`(()=>{Alpine.$data(document.querySelector('[data-pb-host]')).setDevice('phone');return true})()`);
    await until(`(()=>{const d=Alpine.$data(document.querySelector('[data-pb-host]'));return d.scale===1&&d.state==='ready'&&d.loading===null})()`, 'the phone frame at full size');
    await sleep(300);
    await clickBlock(1);
    await until(`(${shown})(document.querySelector('[data-pb-bar]'))`, 'the block toolbar at full size');
    await sleep(200);
    const inBlock = await evaluate(`(()=>{const f=${FRAME};const d=Alpine.$data(document.querySelector('[data-pb-host]'));const bar=document.querySelector('[data-pb-bar]');const b=bar.getBoundingClientRect();const fr=f.getBoundingClientRect();const k=fr.width/f.contentWindow.innerWidth;const blk=f.contentDocument.querySelector('.pbx-pick[data-i="1"]').getBoundingClientRect();const top=fr.top+blk.top*k;const right=fr.left+blk.right*k;const name=bar.querySelector('.pb-btb__n');return {scale:d.scale,inner:bar.classList.contains('pb-btb--in'),dTop:Math.round(b.top-top),dRight:Math.round(right-b.right),nameShown:!!name&&name.getClientRects().length>0}})()`);
    check('at full size the toolbar sits in the chosen block\'s top right corner, its buttons alone', inBlock.scale === 1 && inBlock.inner && Math.abs(inBlock.dTop - 6) <= 2 && Math.abs(inBlock.dRight - 6) <= 2 && !inBlock.nameShown, inBlock);
    await shot('chosen-phone-full');
    await evaluate(`(()=>{const f=${FRAME};f.contentWindow.scrollTo({top:f.contentDocument.documentElement.scrollHeight,behavior:'instant'});return true})()`);
    await sleep(400);
    const away = await evaluate(`(()=>{const f=${FRAME};const blk=f.contentDocument.querySelector('.pbx-pick[data-i="1"]').getBoundingClientRect();return {out:blk.bottom<=0||blk.top>=f.contentWindow.innerHeight,bar:(${shown})(document.querySelector('[data-pb-bar]'))}})()`);
    check('the toolbar goes with its block out of view', away.out && !away.bar, away);

    // «Chèn khối» shows on the line only with the pointer over it (board 27:29-32); the end box is always there
    const pills = await evaluate(`(()=>{const f=${FRAME};f.contentWindow.scrollTo({top:0,behavior:'instant'});const d=f.contentDocument;const o=(e)=>Number(f.contentWindow.getComputedStyle(e).opacity);const ins=[...d.querySelectorAll('.pbx-ins:not(.pbx-end) .pbx-pill')];const end=d.querySelector('.pbx-end');return {shown:ins.filter(e=>o(e)>0).length,text:ins[0]?.textContent,tip:ins[0]?.parentElement.title,endDashed:f.contentWindow.getComputedStyle(end,'::before').borderTopStyle,endText:end.textContent}})()`);
    check('«Chèn khối» hidden until pointed at, the end box shown', pills.shown === 0 && pills.text === 'Chèn khối' && pills.tip === 'Chèn khối vào đây' && pills.endDashed === 'dashed' && pills.endText === 'Thêm khối vào cuối trang', pills);
    const hover = await evaluate(`(()=>{const f=${FRAME};const e=f.contentDocument.querySelector('.pbx-pick[data-i="1"]');e.scrollIntoView({block:'start',behavior:'instant'});f.contentWindow.scrollBy({top:-120,behavior:'instant'});const fr=f.getBoundingClientRect();const k=fr.width/f.contentWindow.innerWidth;const r=f.contentDocument.querySelector('.pbx-ins[data-i="1"] .pbx-pill').getBoundingClientRect();return {x:fr.x+(r.x+r.width/2)*k,y:fr.y+(r.y+r.height/2)*k}})()`);
    // the pill sits on the line between the two blocks, centred, over the blocks' own buttons (27:29, z 6)
    const onLine = await evaluate(`(()=>{const f=${FRAME};const d=f.contentDocument;const pill=d.querySelector('.pbx-ins[data-i="1"] .pbx-pill');const p=pill.getBoundingClientRect();const blk=d.querySelector('.pbx-pick[data-i="1"]').getBoundingClientRect();const cx=p.x+p.width/2,cy=p.y+p.height/2;const top=d.elementFromPoint(cx,cy);return {onTop:!!top&&!!top.closest('.pbx-ins[data-i="1"]'),dy:Math.round(cy-blk.top),dx:Math.round(cx-(blk.left+blk.width/2))}})()`);
    check('«Chèn khối» sits centred on the line between the blocks, over them', onLine.onTop && Math.abs(onLine.dy) <= 2 && Math.abs(onLine.dx) <= 2, onLine);
    await send('Input.dispatchMouseEvent', { type: 'mouseMoved', x: hover.x, y: hover.y });
    await sleep(300);
    const lit = await evaluate(`(()=>{const f=${FRAME};return Number(f.contentWindow.getComputedStyle(f.contentDocument.querySelector('.pbx-ins[data-i="1"] .pbx-pill')).opacity)})()`);
    check('«Chèn khối» shows with the pointer over it', lit === 1, { opacity: lit });
    await shot('insert-hover-phone-full');
    // on a screen with no pointer to rest (touch) every «Chèn khối» shows: nothing to tap that nobody sees
    await send('Emulation.setTouchEmulationEnabled', { enabled: true, maxTouchPoints: 5 });
    await sleep(300);
    const coarse = await evaluate(`${FRAME}.contentWindow.matchMedia('(any-pointer: coarse)').matches`);
    const touch = await evaluate(`(()=>{const f=${FRAME};return [...f.contentDocument.querySelectorAll('.pbx-ins:not(.pbx-end):not([hidden]) .pbx-pill')].map(e=>Number(f.contentWindow.getComputedStyle(e).opacity))})()`);
    await send('Emulation.setTouchEmulationEnabled', { enabled: false });
    check('on touch every «Chèn khối» shows', coarse && touch.length > 0 && touch.every((o) => o === 1), { coarse, touch });
    // at full size Enter on a block's own button chooses it and the focus goes to its toolbar
    await evaluate(`(()=>{const f=${FRAME};f.contentWindow.scrollTo({top:0,behavior:'instant'});f.focus();f.contentDocument.querySelector('.pbx-pick[data-i="0"]').focus();return true})()`);
    await press('Enter');
    await sleep(600);
    const kb = await evaluate(`(()=>{const a=document.activeElement;return {inBar:!!a&&!!a.closest('[data-pb-bar]'),sel:Alpine.$data(document.querySelector('[data-pb-host]')).sel,label:a?.getAttribute('aria-label')??a?.textContent?.trim()}})()`);
    check('at full size Enter on a block chooses it and focuses its toolbar', kb.inBar && kb.sel === 0, kb);
    // the device is kept in the browser: back to the computer for what follows
    await evaluate(`(()=>{Alpine.$data(document.querySelector('[data-pb-host]')).setDevice('desktop');return true})()`);

    await open(1366, 900);
    await clickBlock(1);
    await until(`(${shown})(document.querySelector('[data-pb-bar]'))`, 'the block toolbar');
    const chosen = await evaluate(`(()=>{const f=[...document.querySelectorAll('.pb-fr')].find(f=>f.dataset.on==='true');const bar=document.querySelector('[data-pb-bar]').getBoundingClientRect();const fr=(f.closest('.pb-box')??f).getBoundingClientRect();return {scale:Alpine.$data(document.querySelector('[data-pb-host]')).scale,named:document.querySelector('[data-pb-bar] .pb-btb__n').getClientRects().length>0,sel:Alpine.$data(document.querySelector('[data-pb-host]')).sel,pressed:f.contentDocument.querySelector('.pbx-pick[data-i="1"]').getAttribute('aria-pressed'),barInside:bar.right<=fr.right+1&&bar.left>=fr.left-1&&bar.top<=fr.top+40&&bar.bottom>fr.top,bar:[bar.left,bar.top,bar.right,bar.bottom].map(Math.round),frame:[fr.left,fr.top,fr.right].map(Math.round)}})()`);
    check('drawn smaller, a click chooses the block; its toolbar with its name over the frame\'s top right', chosen.scale < 1 && chosen.named && chosen.sel === 1 && chosen.pressed === 'true' && chosen.barInside, chosen);
    await axe('builder 1366, block chosen', '.pb-ov');
    await shot('chosen-1366');

    // Enter on «Chèn khối vào đây» opens «Chọn khối để chèn» for that place; Escape closes it, the builder
    // stays. The dialog is drawn once the builder is open: the copy with it drawn (RenderAdminPreviewTest)
    for (const [w, h] of [[1366, 900], [390, 844]]) {
        await open(w, h, { screen: 'editor-insert' });
        await evaluate(`(()=>{const f=[...document.querySelectorAll('.pb-fr')].find(f=>f.dataset.on==='true');f.focus();f.contentDocument.querySelector('.pbx-ins[data-i="1"]').focus();return true})()`);
        await press('Enter');
        await until(`(${shown})(document.querySelector('[data-ins-picker] [role=dialog]'))`, 'the insert dialog');
        await sleep(400);
        const place = await evaluate(`Alpine.$data(document.querySelector('[data-ins-picker]')).at`);
        check(`Enter on «Chèn khối vào đây» opens the insert dialog at ${w}`, place === 1, { place });
        await noScroll(`at ${w} insert dialog`);
        const cols = await evaluate(`getComputedStyle(document.querySelector('[data-ins-picker] .ins-pick__grid')).gridTemplateColumns.split(' ').length`);
        check(`the insert dialog has two cards a row at ${w} (board 27:937)`, cols === 2, { cols });
        await axe(`insert dialog ${w}`, '[data-ins-picker] [role=dialog]');
        await shot(`insert-${w}`);
        await press('Escape');
        await sleep(300);
        check(`Escape closes the insert dialog at ${w}`, await evaluate(`(${shown})(document.querySelector('.pb-ov')) && !(${shown})(document.querySelector('[data-ins-picker] [role=dialog]'))`));
    }

    // «Chèn khối dùng chung» over the layer, from «Khối dùng chung» in «Thêm Khối»
    await open(1366, 900);
    await click('#pb-tab-lib');
    await sleep(200);
    await click('[data-ref-open="rail"]');
    await until(`(${shown})(document.querySelector('[data-ref-picker] [role=dialog]'))`, 'the shared block picker');
    await sleep(500);
    const onTop = await evaluate(`(()=>{const d=document.querySelector('[data-ref-picker] [role=dialog]');const r=d.getBoundingClientRect();const e=document.elementFromPoint(r.x+r.width/2,r.y+20);return d.contains(e)})()`);
    check('shared block picker sits over the layer', onTop);
    await axe('shared block picker', '[data-ref-picker] [role=dialog]');
    await shot('shared-picker-1366');
    await press('Escape');
    await sleep(300);
    check('Escape closes the picker, the builder stays', await evaluate(`(${shown})(document.querySelector('.pb-ov')) && !(${shown})(document.querySelector('[data-ref-picker] [role=dialog]'))`));

    // The block actions, with real clicks. The static copy answers every call of the editor with nothing
    // (null), as the editor answers a block it refused (a page of 100 blocks).
    const host = `Alpine.$data(document.querySelector('[data-pb-host]'))`;
    await open(1366, 900);
    await click('#pb-tab-lib');
    await sleep(200);
    const before = await evaluate(`${host}.sel`);
    await click('#pb-pane-lib button.pb-lib[x-on\\:click^="add("]');
    await sleep(800);
    const added = await evaluate(`({sel:${host}.sel,busy:${host}.busy})`);
    check('a block the editor gives no place for (a full page) chooses no block', before === null && added.sel === null && added.busy === false, { before, ...added });

    // «Nhân bản» in «Bố cục» and on the toolbar: the button pressed has the focus again once the copy is made
    // a row's buttons show while the pointer is over the row (or the row holds the focus), as for a member
    const hoverRow = async (i) => {
        const p = await center(`li.pb-row[wire\\:key="pb-row-${i}"] .pb-row__b`);
        if (!p) {
            throw new Error(`no row ${i} in «Bố cục»`);
        }
        await send('Input.dispatchMouseEvent', { type: 'mouseMoved', x: p.x, y: p.y });
        await sleep(150);
    };
    await click('#pb-tab-outline');
    await sleep(200);
    await hoverRow(1);
    await click('[data-pb-dup="1"]');
    await sleep(800);
    const railDup = await evaluate(`(()=>{const a=document.activeElement;const b=document.querySelector('[data-pb-dup="1"]');return {on:a===b,label:a?.getAttribute('aria-label')??a?.tagName,busy:${host}.busy,disabled:b.disabled,sel:${host}.sel}})()`);
    check('«Nhân bản» in «Bố cục» keeps the focus on the button pressed', railDup.on, railDup);
    await clickBlock(1);
    await until(`(${shown})(document.querySelector('[data-pb-bar]'))`, 'the block toolbar');
    await click('[data-pb-bar-dup]');
    await sleep(800);
    const barDup = await evaluate(`(()=>{const a=document.activeElement;return {on:a===document.querySelector('[data-pb-bar-dup]'),label:a?.getAttribute('aria-label')??a?.tagName}})()`);
    check('«Nhân bản» on the toolbar keeps the focus on the button pressed', barDup.on, barDup);

    // a removal confirmed, then the same row's «Xóa» pressed twice more while it is on its way (the
    // editor's update held back): the editor hears one removal, so no other block goes with it
    const calls = [];
    const held = [];
    let hold = true;
    page.on((m) => {
        if (m.method !== 'Fetch.requestPaused') {
            return;
        }
        try {
            for (const c of JSON.parse(m.params.request.postData ?? '{}').components ?? []) {
                calls.push(...(c.calls ?? []).map((x) => x.method));
            }
        } catch {
            // not an update of the editor
        }
        if (hold) {
            held.push(m.params.requestId);
        } else {
            send('Fetch.continueRequest', { requestId: m.params.requestId }).catch(() => {});
        }
    });
    await send('Fetch.enable', { patterns: [{ urlPattern: '*', resourceType: 'Fetch', requestStage: 'Request' }] });
    const del = 'li.pb-row[wire\\:key="pb-row-2"] .pb-mini--del';
    const confirmIfAsked = async () => {
        if (await evaluate(`(${shown})(document.querySelector('.swal2-popup'))`).catch(() => false)) {
            await sleep(300);
            await click('.swal2-confirm');
            await sleep(300);
        }
    };
    await hoverRow(2);
    await click(del);
    await until(`(${shown})(document.querySelector('.swal2-popup'))`, 'the delete question');
    await confirmIfAsked();
    await until(`${host}.busy === true`, 'the removal on its way');
    await hoverRow(2);
    const twice = await center(del);
    for (const clickCount of [1, 2]) {
        for (const type of ['mousePressed', 'mouseReleased']) {
            await send('Input.dispatchMouseEvent', { type, x: twice.x, y: twice.y, button: 'left', clickCount });
        }
    }
    await sleep(600);
    await confirmIfAsked();
    hold = false;
    for (const requestId of held.splice(0)) {
        await send('Fetch.continueRequest', { requestId }).catch(() => {});
    }
    await sleep(1500);
    await send('Fetch.disable');
    const removals = calls.filter((c) => c === 'removeBlock').length;
    check('a removal pressed again while one is on its way sends one, not two', removals === 1, { removals, calls });

    // at 900px (the panels are drawers) «Sửa nội dung» on a block of the editor opens the builder with the
    // panel holding its form, «Thêm khối» with the panel holding the blocks
    for (const [opener, side] of [['[data-block-edit="1"]', 'right'], ['[data-block-add-open]', 'left']]) {
        stage = `900-${side}`;
        await send('Emulation.setDeviceMetricsOverride', { width: 900, height: 1000, deviceScaleFactor: 1, mobile: false });
        await send('Page.navigate', { url: 'about:blank' });
        await send('Page.navigate', { url: `${base}/screens/editor.html` });
        await until('document.readyState === "complete" && !!window.Alpine', 'the editor page');
        await sleep(400);
        // the editor's «Trình dựng» tab holds the block list; each button is scrolled to the middle first, as
        // a member scrolls, clear of the editor's bar along the bottom
        const middle = (sel) => evaluate(`(document.querySelector(${JSON.stringify(sel)})?.scrollIntoView({ block: 'center' }), true)`);
        const tabBuilder = `button[aria-pressed][x-on\\:click="tab = 'builder'"]`;
        await middle(tabBuilder);
        await click(tabBuilder);
        await sleep(300);
        await middle(opener);
        await click(opener);
        await until(`(${shown})(document.querySelector('.pb-ov'))`, 'the builder layer');
        await sleep(500);
        const got = await evaluate(`(()=>{const ov=document.querySelector('.pb-ov');const close=document.querySelector(${JSON.stringify(side === 'left' ? '#pb-left .pb-dclose button' : '#pb-right .pb-dclose button')});return {drawer:ov.dataset.drawer??null,focus:document.activeElement===close,active:document.activeElement?.getAttribute('aria-label')??document.activeElement?.tagName,panel:(${shown})(document.querySelector(${JSON.stringify(side === 'left' ? '#pb-left' : '#pb-right')})),sel:${host}.sel,tab:${host}.tab}})()`);
        check(`at 900 ${opener} opens the ${side} drawer`, got.drawer === side && got.focus && got.panel && (side === 'right' ? got.sel === 1 : got.tab === 'lib'), got);
        await shot(`open-900-${side}`);
    }
} catch (e) {
    console.error(`could not finish: ${e.message}`);
    results.error = e.message;
    failed = true;
} finally {
    // the static copy answers Livewire with nothing and has no shared block list: those are the copy's,
    // not the builder's
    results.console = results.console.filter((c) => !/sharedBlockChoices|livewire\/update/.test(c.text));
    check('console clean', results.console.length === 0, { messages: results.console.slice(0, 10) });
    writeFileSync(join(out, 'results.json'), JSON.stringify(results, null, 2));
    await cleanUp();
}
console.log(`${results.checks.filter((c) => c.ok).length}/${results.checks.length} checks passed · ${out}/results.json`);
process.exit(failed ? 1 : 0);
