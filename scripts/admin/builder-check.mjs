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
//   - in «Bố cục» a row dragged by its handle, with the mouse and with a finger, sends one sortBlocks(from,
//     to) and leaves a «Thả vào đây» gap while dragged; dragged onto the end slot (there only while a row
//     is dragged) it goes last and the slot says «Thả vào cuối trang»; the handle is 44 × 44 on touch;
//     «Sao chép khối» then «Dán khối đã sao chép» (editor-clip) send copyBlock and pasteBlock, and nothing
//     is written to the browser's storage;
//   - «Mẫu trang dựng sẵn» on a page that has blocks: «Áp nhầm? …» under the cards; a card asks first
//     (alertdialog, the focus on «Hủy», three answers), Escape sends nothing and gives the focus back to
//     the card that opened the dialog; «Thay toàn bộ N khối» and «Thêm vào cuối trang» each send the
//     template with their mode and the layout's version the question was asked on, and Ctrl+Z then sends
//     the layout as it was before it (editor-clip); while an answer is on its way (the editor's update
//     held back) the three buttons are aria-busy and aria-disabled, «Đang chèn mẫu…» shows and Escape
//     leaves the question open; at 390 one answer goes through too;
//   - typing on the page (editor-type), at 1366 and at 390 with touch-size text: words of a block not chosen yet
//     only choose it; then a heading opens as a text box in its place (name, outline, the field marked), letters
//     put together by an input method and Vietnamese words land in the panel's own field once, the page is not
//     drawn again and nothing is sent while typing, Enter ends and sends the field once; Escape puts the old
//     words back and sends nothing; a button's text is typed without its link opening; words two
//     items say are typed each in its own field; when the page draws only one of them, no text box opens and
//     every field stays as it was; the words the theme says for a missing price open the price's own field; a double click opens the text it was on; a text of several lines keeps its lines and ends when left; a space in
//     a question types a space and folds nothing; a button's words have their small bar (a heading none), «Xong»
//     and «Liên kết tới…» (to the button's control in the right panel) keep the words as one step, at 1366, 390
//     and 320 with the largest text; it stands under a block's own button and over a slide's; Tab goes from the
//     words to its buttons and back, Enter presses one, Escape on it puts the old words back; the second press of
//     a double click or a double tap on it does nothing, a later one does what it is on; a second button left with
//     no words and no address leads to its words' own field; pasted formatting comes in as plain words; a card of a list
//     the website fills says «Nội dung lấy tự động», «Đổi nguồn lấy bài» goes to its field;
//   - on a page like a member's own (editor-builder-panel) at 1536 with touch, 1366, 1024 and 390, at the
//     default and the largest text size: the frame fits its column before and after the editor is drawn
//     again, nothing in either panel is wider than it or cut, every name of «Bố cục» shows whole and the
//     chosen row alone has its buttons; the frame leaves out the website's contact buttons and preview band,
//     its header scrolls with the page, and a block's ring ends where the block drawn over it begins; a
//     double-click on a row chooses it and presses none of its buttons;
//   - text sizes Lớn and Cực lớn, the dark theme, and axe (WCAG 2 A/AA, contrast included) on the open
//     layer and each dialog; a clean console all along.
//
//   node scripts/admin/builder-check.mjs --chrome=<path> [--out=<dir>] [--port=8097] [--only=<part>[,<part>]]
//
// --only runs some of the parts (PARTS names them; default all). Parts do not depend on each other, so several
// runs can go side by side, each with its own --port and --out; `speed` measures time, so run it with nothing beside it.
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
const NAMES = ['layout', 'page', 'steps', 'speed', 'blocks', 'drag', 'templates', 'typing', 'bar', 'words', 'panels', 'adding', 'rows'];
const only = NAMES.filter((n) => opt('only', NAMES.join(',')).split(',').includes(n));
const unknown = opt('only', '').split(',').filter((n) => n !== '' && !NAMES.includes(n));
const chromePath = opt('chrome', process.env.CHROME_PATH ?? '');
const out = resolve(opt('out', join(repo, 'storage/app/admin-preview/builder-check')));
const port = Number(opt('port', '8097'));
const screens = process.env.ADMIN_PREVIEW_DIR || join(repo, 'storage/app/admin-preview');
if (unknown.length > 0 || only.length === 0) {
    console.error(`--only takes ${NAMES.join(', ')}${unknown.length > 0 ? `; not ${unknown.join(', ')}` : ''}`);
    process.exit(2);
}
if (chromePath === '' || !existsSync(join(screens, 'editor.html')) || !existsSync(join(screens, 'editor-builder-frame.html'))) {
    console.error('usage: builder-check.mjs --chrome=<path> [--out=<dir>]  (render the admin preview first)');
    process.exit(2);
}
mkdirSync(out, { recursive: true });

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const results = { checks: [], console: [], axe: [] };
let failed = false;
let part = 'all';
const check = (name, ok, detail = {}) => {
    results.checks.push({ ...detail, name, ok, part });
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
    if (m.method === 'Page.javascriptDialogOpening' && m.params.type === 'beforeunload') {
        // a case that leaves words typed but not saved: the editor asks before the next page opens
        send('Page.handleJavaScriptDialog', { accept: true }).catch(() => {});

        return;
    }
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
const center = (selector) => evaluate(`(()=>{const e=document.querySelector(${JSON.stringify(selector)});if(!e)return null;e.scrollIntoView({block:'nearest',behavior:'instant'});const r=e.getBoundingClientRect();return {x:r.x+r.width/2,y:r.y+r.height/2}})()`);
const click = async (selector) => {
    const p = await center(selector);
    if (!p) { throw new Error(`nothing to click at ${selector}`); }
    for (const type of ['mouseMoved', 'mousePressed', 'mouseReleased']) {
        await send('Input.dispatchMouseEvent', { type, x: p.x, y: p.y, button: 'left', clickCount: 1 });
    }
};
const KEYS = { Tab: 9, Escape: 27, Enter: 13, Delete: 46, Backspace: 8, z: 90, y: 89, d: 68 };
const MOD = { alt: 1, ctrl: 2, meta: 4, shift: 8 };
// a key with Ctrl / ⌘ / Shift held, as a real keyboard sends it
const chord = async (key, mods = []) => {
    const modifiers = mods.reduce((n, m) => n | MOD[m], 0);
    const code = key.length === 1 ? `Key${key.toUpperCase()}` : key;
    const common = { key: mods.includes('shift') && key.length === 1 ? key.toUpperCase() : key, code, windowsVirtualKeyCode: KEYS[key], nativeVirtualKeyCode: KEYS[key], modifiers };
    await send('Input.dispatchKeyEvent', { type: 'rawKeyDown', ...common });
    await send('Input.dispatchKeyEvent', { type: 'keyUp', ...common });
    await sleep(60);
};
// a key held down: the key goes down, the browser repeats it (autoRepeat, KeyboardEvent.repeat) `repeats`
// times `gap` ms apart, then it comes up
const holdKey = async (key, repeats, mods = [], gap = 500) => {
    const modifiers = mods.reduce((n, m) => n | MOD[m], 0);
    const code = key.length === 1 ? `Key${key.toUpperCase()}` : key;
    const common = { key, code, windowsVirtualKeyCode: KEYS[key], nativeVirtualKeyCode: KEYS[key], modifiers };
    await send('Input.dispatchKeyEvent', { type: 'rawKeyDown', ...common });
    for (let n = 0; n < repeats; n++) {
        await sleep(gap);
        await send('Input.dispatchKeyEvent', { type: 'rawKeyDown', autoRepeat: true, ...common });
    }
    await send('Input.dispatchKeyEvent', { type: 'keyUp', ...common });
    await sleep(60);
};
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
const frameReady = (n = 7) => `(()=>{const f=[...document.querySelectorAll('.pb-fr')].find(f=>f.dataset.on==='true');try{return !!f && f.contentDocument.querySelectorAll('[data-pb-i]').length===${n}}catch{return false}})()`;

async function open(width, height, { theme = 'light', size = '', screen = 'editor', blocks = 7 } = {}) {
    stage = `${width}${theme === 'dark' ? '-dark' : ''}${size ? '-' + size : ''}`;
    await send('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: 1, mobile: false });
    await send('Emulation.setEmulatedMedia', { features: [{ name: 'prefers-color-scheme', value: theme }] });
    await send('Page.navigate', { url: 'about:blank' });
    await until('location.href === "about:blank"', 'the page before to close');
    await send('Page.navigate', { url: screen === 'editor' ? EDITOR : `${base}/screens/${screen}.html?builder=1` });
    await until('document.readyState === "complete"', 'the editor page');
    await evaluate(`(()=>{const h=document.documentElement;h.setAttribute('data-bs-theme',${JSON.stringify(theme)});${size ? `h.setAttribute('data-text-size',${JSON.stringify(size)});` : `h.removeAttribute('data-text-size');`}window.dispatchEvent(new Event('resize'));return true})()`);
    await until(`(${shown})(document.querySelector('.pb-ov'))`, 'the builder layer');
    await until(frameReady(blocks), 'the page in the frame');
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

// What several parts use: the page on screen in the builder, the calls and updates the editor sends, words typed
// on the page
const FRAME = `[...document.querySelectorAll('.pb-fr')].find(f=>f.dataset.on==='true')`;
const clickBlock = async (i) => {
    const at = await evaluate(`(()=>{const f=${FRAME};const e=f.contentDocument.querySelector('.pbx-pick[data-i="${i}"]');e.scrollIntoView({block:'start',behavior:'instant'});const fr=f.getBoundingClientRect();const k=fr.width/f.contentWindow.innerWidth;const r=e.getBoundingClientRect();return {x:fr.x+(r.x+r.width/2)*k,y:fr.y+(r.y+Math.min(r.height/2,60))*k}})()`);
    for (const type of ['mouseMoved', 'mousePressed', 'mouseReleased']) {
        await send('Input.dispatchMouseEvent', { type, x: at.x, y: at.y, button: 'left', clickCount: 1 });
    }
};
const HOST = `Alpine.$data(document.querySelector('[data-pb-host]'))`;
const watchCalls = `(()=>{if(!window.__calls){window.__calls=[];const of=window.fetch;window.fetch=function(u,o){try{if(String(u).includes('/livewire')&&o&&typeof o.body==='string'){for(const c of JSON.parse(o.body).components||[]){for(const x of c.calls||[]){if(x.method!=='autosave')window.__calls.push([x.method,x.params])}}}}catch(e){}return of.apply(this,arguments)}}window.__calls.length=0;return true})()`;
const calls = async () => JSON.parse(await evaluate('JSON.stringify(window.__calls)'));
const idle = () => until(`(()=>{const d=${HOST};return !d.busy&&d.state==='ready'&&d.loading===null&&d.typeCurrent(d.frames[d.shown],d.rev)})()`, 'the builder at rest');
const toastNow = `(()=>{const t=document.querySelector('.pb-ov [data-toast-spot] [data-tone]');if(!t)return null;const r=t.getBoundingClientRect();const top=document.elementFromPoint(r.x+r.width/2,r.y+r.height/2);const u=t.querySelector('[data-toast-undo]');return {text:t.textContent.replace(/\s+/g,' ').trim(),tone:t.dataset.tone,undo:!!u&&(${shown})(u),onTop:!!top&&t.contains(top)}})()`;
// typing on the page itself (board 27, .pb3-ie). The frame's saved page is answered whatever is typed, so
// each case opens the page again; what is typed is read off the panel's own fields and the updates sent
// (the editor's own autosave, which runs on a clock, is not one of them)
const watchUpdates = `(()=>{window.__ups=[];const of=window.fetch;window.fetch=function(u,o){try{if(String(u).includes('/livewire')&&typeof o?.body==='string'){for(const c of JSON.parse(o.body).components||[]){if(!(c.calls?.length>0&&c.calls.every(x=>x.method==='autosave')&&Object.keys(c.updates??{}).length===0))window.__ups.push(c.updates??{})}}}catch{}return of.apply(this,arguments)};return true})()`;
const ups = async () => JSON.parse(await evaluate('JSON.stringify(window.__ups)'));
const field = (path) => evaluate(`(()=>{const e=[...document.querySelectorAll('#pb-right input, #pb-right textarea')].find(x=>[...x.attributes].some(a=>a.name.startsWith('wire:model')&&a.value===${JSON.stringify(path)}));return e?e.value:null})()`);
// the middle of the nth element of block i whose own words are `text`, on the editor's screen
const spot = (i, text, n = 0) => evaluate(`(()=>{const f=${FRAME};const d=f.contentDocument;const out=[];for(const r of d.querySelectorAll('[data-pb-i="${i}"]')){const w=d.createTreeWalker(r,4);while(w.nextNode()){if(w.currentNode.data.trim()===${JSON.stringify(text)})out.push(w.currentNode)}}const node=out[${n}];if(!node)return null;node.parentElement.scrollIntoView({block:'center',behavior:'instant'});const g=d.createRange();g.selectNodeContents(node);const r=g.getBoundingClientRect();const fr=f.getBoundingClientRect();const k=fr.width/f.contentWindow.innerWidth;return {x:fr.x+(r.x+r.width/2)*k,y:fr.y+(r.y+r.height/2)*k,of:out.length}})()`);
const tapAt = async (at) => {
    for (const type of ['mouseMoved', 'mousePressed', 'mouseReleased']) {
        await send('Input.dispatchMouseEvent', { type, x: at.x, y: at.y, button: 'left', clickCount: 1 });
    }
};
const box = () => evaluate(`(()=>{const f=${FRAME};const e=f.contentDocument.querySelector('.pbx-type');if(!e)return null;const s=f.contentWindow.getComputedStyle(e);return {text:e.textContent,focus:f.contentDocument.activeElement===e&&document.activeElement===f,role:e.getAttribute('role'),name:e.getAttribute('aria-label'),multi:e.getAttribute('aria-multiline'),line:s.boxShadow,edit:e.isContentEditable}})()`);
const selectAll = () => evaluate(`(()=>{const d=(${FRAME}).contentDocument;d.getSelection().selectAllChildren(d.querySelector('.pbx-type'));return true})()`);
const typed = async (i, text, n = 0) => {
    const at = await spot(i, text, n);
    if (!at) { throw new Error(`no words «${text}» (${n}) in block ${i}`); }
    await tapAt(at);
    await until(`!!(${FRAME}).contentDocument.querySelector('.pbx-type')`, `the text box on «${text}»`, 20);
    await sleep(80);
};
const over = () => until(`!(${FRAME}).contentDocument.querySelector('.pbx-type')&&${HOST}.typing===null`, 'the typing to end', 20);
// the page of these cases open, block i chosen from the list on the left (or, on a phone, from the page)
const typePage = async (w, h, i, opts = {}) => {
    await open(w, h, { screen: 'editor-type', blocks: 5, ...opts });
    await evaluate(watchUpdates);
    await evaluate(`(()=>{${HOST}.pick(${i});return true})()`);
    await until(`${HOST}.sel===${i}`, `block ${i} chosen`);
    await idle();
    await sleep(450);
    await evaluate(`(()=>{(${FRAME}).contentWindow.__same=true;window.__ups.length=0;return true})()`);
};
// the small bar over a button's words while they are typed (board 27 .pb3-iebar), in real pixels
const barIn = () => evaluate(`(()=>{const f=${FRAME};const d=f.contentDocument;const b=d.querySelector('.pbx-bar');const t=d.querySelector('.pbx-type');if(!b||!t)return null;const k=f.getBoundingClientRect().width/f.contentWindow.innerWidth;const fr=f.getBoundingClientRect();const box=(e)=>{const r=e.getBoundingClientRect();return {x:fr.x+r.x*k,y:fr.y+r.y*k,w:r.width*k,h:r.height*k,left:r.left,right:r.right,top:r.top,bottom:r.bottom}};const r=box(b);const w=box(t);const buttons=[...b.querySelectorAll('button')].map((e)=>({...box(e),text:e.textContent,name:e.getAttribute('aria-label'),cut:e.scrollWidth>e.clientWidth+1}));return {role:b.getAttribute('role'),name:b.getAttribute('aria-label'),inside:r.left>=0&&r.right<=d.documentElement.clientWidth+1,side:r.bottom<=w.top+1?'over':r.top>=w.bottom-1?'under':'on the words',buttons}})()`);
const middle = (b) => ({ x: b.x + b.w / 2, y: b.y + b.h / 2 });
const press2 = (b) => tapAt(middle(b));
const H = 'Gia công cơ khí chính xác';
const pb = (js) => evaluate(`(Alpine.$data(document.querySelector('[data-pb-host]')).${js}, true)`);

// updates of the editor on their way out (Fetch.enable), held back while `hold`, and the calls they carry
const heldCalls = [];
const held = [];
let hold = false;
page.on((m) => {
    // an answer held (it has a status) is another check's: only updates on their way out are held here
    if (m.method !== 'Fetch.requestPaused' || m.params.responseStatusCode !== undefined) {
        return;
    }
    try {
        for (const c of JSON.parse(m.params.request.postData ?? '{}').components ?? []) {
            heldCalls.push(...(c.calls ?? []).map((x) => x.method));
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

async function layoutPart() {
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
    // a group's head in «Thêm Khối» is one line: name, how many beside it, chevron at the right end
    const heads = await evaluate(`(()=>[...document.querySelectorAll('#pb-pane-lib [aria-controls^="pb-grp-"]')].filter(${shown}).map(b=>{const r=b.getBoundingClientRect();const [n,k,c]=[...b.children].map(e=>e.getBoundingClientRect());const mid=e=>e.y+e.height/2;return {line:Math.abs(mid(c)-mid(n))<=3&&Math.abs(mid(k)-mid(n))<=3,start:Math.round(n.x-r.x),count:Math.round(k.x-n.right),end:Math.round(r.right-c.right)}}))()`);
    check('the group heads of «Thêm Khối» are one line each', heads.length > 0 && heads.every((h) => h.line && h.start <= 10 && h.count >= 0 && h.count <= 10 && h.end <= 10), heads);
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
}

async function pagePart() {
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
    // at full size (390), its buttons alone in the block's top right corner, 6px in (.pb3-itb) or, where it
    // would cover «Chèn khối» of the block's top line, right under that; going with the block when the page
    // scrolls it out of view
    await open(1366, 900);
    await evaluate(`(()=>{Alpine.$data(document.querySelector('[data-pb-host]')).setDevice('phone');return true})()`);
    await until(`(()=>{const d=Alpine.$data(document.querySelector('[data-pb-host]'));return d.scale===1&&d.state==='ready'&&d.loading===null})()`, 'the phone frame at full size');
    await sleep(300);
    await clickBlock(1);
    await until(`(${shown})(document.querySelector('[data-pb-bar]'))`, 'the block toolbar at full size');
    await sleep(200);
    const inBlock = await evaluate(`(()=>{const f=${FRAME};const d=Alpine.$data(document.querySelector('[data-pb-host]'));const bar=document.querySelector('[data-pb-bar]');const b=bar.getBoundingClientRect();const fr=f.getBoundingClientRect();const k=fr.width/f.contentWindow.innerWidth;const blk=f.contentDocument.querySelector('.pbx-pick[data-i="1"]').getBoundingClientRect();const top=fr.top+blk.top*k;const right=fr.left+blk.right*k;const name=bar.querySelector('.pb-btb__n');const p=f.contentDocument.querySelector('.pbx-ins[data-i="1"] .pbx-pill').getBoundingClientRect();const meets=fr.left+p.right*k>b.left;const want=meets?Math.max(6,Math.round((p.bottom-blk.top)*k)):6;return {meets,want,over:meets&&fr.top+p.bottom*k>b.top+1,scale:d.scale,inner:bar.classList.contains('pb-btb--in'),dTop:Math.round(b.top-top),dRight:Math.round(right-b.right),nameShown:!!name&&name.getClientRects().length>0}})()`);
    check('at full size the toolbar sits in the chosen block\'s top right corner, its buttons alone, never over «Chèn khối»', inBlock.scale === 1 && inBlock.inner && !inBlock.over && Math.abs(inBlock.dTop - inBlock.want) <= 2 && Math.abs(inBlock.dRight - 6) <= 2 && !inBlock.nameShown, inBlock);
    await shot('chosen-phone-full');
    await evaluate(`(()=>{const f=${FRAME};f.contentWindow.scrollTo({top:f.contentDocument.documentElement.scrollHeight,behavior:'instant'});return true})()`);
    await sleep(400);
    const away = await evaluate(`(()=>{const f=${FRAME};const blk=f.contentDocument.querySelector('.pbx-pick[data-i="1"]').getBoundingClientRect();return {out:blk.bottom<=0||blk.top>=f.contentWindow.innerHeight,bar:(${shown})(document.querySelector('[data-pb-bar]'))}})()`);
    check('the toolbar goes with its block out of view', away.out && !away.bar, away);

    // the opacity moves over time, longer on a busy machine: wait for it, and let the check below judge it
    const pillsAt = (opacity) => until(`(()=>{const f=${FRAME};return [...f.contentDocument.querySelectorAll('.pbx-ins:not(.pbx-end):not([hidden])${opacity === 0 ? ':not(.is-on)' : ''} .pbx-pill')].every(e=>Number(f.contentWindow.getComputedStyle(e).opacity)===${opacity})})()`, 'the insert buttons', 20).catch(() => false);
    // «Chèn khối» shows on the line only with the pointer near it (board 27:29-32) and at the top and bottom of
    // the chosen block (the second here); the end box is always there
    // the pointer rests outside the page, and a pill that was lit has faded, before anything is read
    await evaluate(`(()=>{${FRAME}.contentWindow.scrollTo({top:0,behavior:'instant'});return true})()`);
    await send('Input.dispatchMouseEvent', { type: 'mouseMoved', x: 2, y: 2 });
    await pillsAt(0);
    const pills = await evaluate(`(()=>{const f=${FRAME};const d=f.contentDocument;const o=(e)=>Number(f.contentWindow.getComputedStyle(e).opacity);const ins=[...d.querySelectorAll('.pbx-ins:not(.pbx-end) .pbx-pill')];const end=d.querySelector('.pbx-end');return {shown:ins.filter(e=>o(e)>0).map(e=>e.parentElement.dataset.i).join(),taps:ins.filter(e=>f.contentWindow.getComputedStyle(e).pointerEvents!=='none').map(e=>e.parentElement.dataset.i).join(),text:ins[0]?.textContent,tip:ins[0]?.parentElement.title,endDashed:f.contentWindow.getComputedStyle(end,'::before').borderTopStyle,endText:end.textContent}})()`);
    check('«Chèn khối» at the chosen block\'s top and bottom alone until another is pointed at, none unseen to press, the end box shown', pills.shown === '1,2' && pills.taps === '1,2' && pills.text === 'Chèn khối' && pills.tip === 'Chèn khối vào đây' && pills.endDashed === 'dashed' && pills.endText === 'Thêm khối vào cuối trang', pills);
    // the end box sits in room under the last block, never over the page's footer (board 27; L16)
    const endRoom = await evaluate(`(()=>{const f=${FRAME};const d=f.contentDocument;const end=d.querySelector('.pbx-end').getBoundingClientRect();const gap=d.querySelector('.pbx-gap');const g=gap?.getBoundingClientRect();const foot=d.querySelector('footer');const ft=foot?foot.getBoundingClientRect():null;const blocks=[...d.querySelectorAll('[data-pb-i]')];const lb=blocks.at(-1).getBoundingClientRect();return {gap:!!gap,dTop:g?Math.round(end.top-g.top):null,dH:g?Math.round(end.height-g.height):null,afterBlock:Math.round(end.top-lb.bottom)>=-1,overFoot:ft?Math.round(end.bottom-ft.top):null}})()`);
    check('the end box has its own room under the last block, the footer below it', endRoom.gap && Math.abs(endRoom.dTop) <= 1 && Math.abs(endRoom.dH) <= 1 && endRoom.afterBlock && (endRoom.overFoot === null || endRoom.overFoot <= 0), endRoom);
    await evaluate(`(()=>{const f=${FRAME};f.contentDocument.querySelector('.pbx-end').scrollIntoView({block:'center',behavior:'instant'});return true})()`);
    await sleep(300);
    await shot('end-room-phone');
    await evaluate(`(()=>{const f=${FRAME};f.contentWindow.scrollTo({top:0,behavior:'instant'});return true})()`);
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
    await pillsAt(1);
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
        const cols = await evaluate(`getComputedStyle(document.querySelector('[data-ins-picker] .pick-grid')).gridTemplateColumns.split(' ').length`);
        check(`the insert dialog has ${w < 1024 ? 'two' : 'three'} cards a row at ${w}`, cols === (w < 1024 ? 2 : 3), { cols });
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
}

async function stepsPart() {
    // «Hoàn tác» / «Làm lại», Ctrl/⌘ + Z, + Shift + Z, + Y, + D and Delete (board 27, L13, L19), with real key
    // presses. The static copy has no back end (each call comes back as it went, nothing changes), so what
    // is checked is what the builder sends, read off the page's own requests: the method and its arguments.
    await open(1366, 900);
    await evaluate(watchCalls);
    const nav = await evaluate(`(()=>{const u=document.querySelector('[data-pb-undo]'),r=document.querySelector('[data-pb-redo]');return {u:u.getAttribute('aria-disabled'),r:r.getAttribute('aria-disabled'),tip:u.title,label:u.getAttribute('aria-label'),rlabel:r.getAttribute('aria-label'),size:[u.offsetWidth,u.offsetHeight]}})()`);
    check('«Hoàn tác» and «Làm lại» on the bar (board 27:450), off with a tip saying why until there is a step', nav.u === 'true' && nav.r === 'true' && nav.label === 'Hoàn tác (Ctrl+Z)' && nav.rlabel === 'Làm lại (Ctrl+Shift+Z)' && /Chưa có thay đổi/.test(nav.tip) && nav.size[0] >= 40 && nav.size[1] >= 40, nav);
    await click('[data-pb-undo]');
    await sleep(250);
    check('«Hoàn tác» with nothing to undo sends nothing', (await calls()).length === 0, { sent: await calls() });

    // on the page: Ctrl+D copies the chosen block; Delete on a block's own button takes it away, no question
    await clickBlock(1);
    await until(`(${shown})(document.querySelector('[data-pb-bar]'))`, 'the block toolbar');
    await evaluate(`(()=>{window.__calls.length=0;const f=${FRAME};f.focus();f.contentDocument.querySelector('.pbx-pick[data-i="1"]').focus();return true})()`);
    await chord('d', ['ctrl']);
    await sleep(300);
    await idle();
    let sent = await calls();
    check('Ctrl+D on the page copies the chosen block (L19)', sent.some(([m, a]) => m === 'duplicateBlock' && a[0] === 1), { sent });
    // the page is drawn anew with the copy: until it is, a key on its old blocks names nothing
    await sleep(300);
    await idle();
    await evaluate(`(()=>{window.__calls.length=0;const f=${FRAME};f.focus();f.contentDocument.querySelector('.pbx-pick[data-i="1"]').focus();return true})()`);
    await chord('Delete');
    await sleep(400);
    sent = await calls();
    const asked = await evaluate(`(${shown})(document.querySelector('.swal2-popup'))`);
    const gone = await evaluate(toastNow);
    check('Delete on a block\'s button in the page takes it away without a question: «Đã xóa khối “…”» with «Hoàn tác»',
        sent.some(([m, a]) => m === 'removeBlock' && a[0] === 1 && a[1] === null && a[2] === true) && !asked && !!gone && /^Đã xóa khối “.+”/.test(gone.text) && gone.undo && gone.tone === 'success' && gone.onTop, { sent, asked, gone });
    await axe('builder 1366, a block deleted (message with «Hoàn tác»)', '.pb-ov');
    await shot('deleted-1366');
    await idle();

    // in «Bố cục»: Delete on a block's row button or a button of its row; nowhere else, never while typing
    await click('#pb-tab-outline');
    await sleep(250);
    await evaluate(`(()=>{window.__calls.length=0;document.querySelector('[data-pb-pick="0"]').focus();return true})()`);
    await chord('Delete');
    await sleep(300);
    await idle();
    await sleep(300);
    // the chosen row's buttons follow its name with Tab, as a keyboard gets there; another row has none to stop at
    const rowStops = await evaluate(`(async()=>{const h=Alpine.$data(document.querySelector('[data-pb-host]'));h.sel=1;await new Promise(r=>setTimeout(r,150));return [...document.querySelectorAll('.pb-rows .pb-row')].map(r=>[...r.querySelectorAll('button:not(:disabled)')].filter(b=>!b.matches('.pb-kid')&&b.getClientRects().length).length).join()})()`);
    check('in «Bố cục» only the chosen row\'s buttons are Tab stops (its parts, listed under it, stay there)', rowStops === '1,5,1,1,1,1,1', { rowStops });
    await evaluate(`(()=>{document.querySelector('[data-pb-pick="1"]').focus();document.querySelector('[data-pb-move="1:-1"]').focus();return true})()`);
    await chord('Backspace');
    await sleep(300);
    await idle();
    await evaluate(`(()=>{document.querySelector('.pb-status').focus();return true})()`);
    await chord('Delete');
    await sleep(200);
    await evaluate(`(()=>{const q=document.querySelector('#pb-tab-lib');q.click();return true})()`);
    await sleep(200);
    await evaluate(`(()=>{const q=document.querySelector('.pb-ov input[type=search]');q.focus();q.value='ab';return true})()`);
    await chord('Backspace');
    await chord('z', ['ctrl']);
    await sleep(200);
    sent = await calls();
    check('Delete / Backspace act on a block\'s row in «Bố cục» only; nothing from a field or elsewhere', JSON.stringify(sent.filter(([m]) => m !== 'openBuilder')) === JSON.stringify([['removeBlock', [0, null, true]], ['removeBlock', [1, null, true]]]), { sent });

    // a step to go back and one forward (the copy changes nothing: each is refused, so each stays)
    await evaluate(`(()=>{window.__calls.length=0;const d=${HOST};d.toast=null;d.hist.past.push({json:'[]',v:d.hist.now.v,sel:null});d.hist.future.push({json:'[{"type":"cta","props":{"heading":"Làm lại"}}]',v:d.hist.now.v,sel:null});document.querySelector('.pb-status').focus();return true})()`);
    const navOn = await evaluate(`[document.querySelector('[data-pb-undo]').getAttribute('aria-disabled'),document.querySelector('[data-pb-redo]').getAttribute('aria-disabled')]`);
    await chord('z', ['ctrl']);
    await sleep(300);
    await idle();
    await chord('z', ['ctrl', 'shift']);
    await sleep(300);
    await idle();
    await chord('y', ['meta']);
    await sleep(300);
    await idle();
    await click('[data-pb-undo]');
    await sleep(300);
    await idle();
    const restores = (await calls()).filter(([m]) => m === 'restoreLayout').map(([, a]) => a[0]);
    const refused = await evaluate(toastNow);
    const fwd = '[{"type":"cta","props":{"heading":"Làm lại"}}]';
    check('Ctrl+Z, Ctrl+Shift+Z, ⌘+Y and the «Hoàn tác» button each send one step back or forward',
        navOn.join() === 'false,false' && JSON.stringify(restores) === JSON.stringify(['[]', fwd, fwd, '[]']), { navOn, restores });
    check('a step the page does not take says why and stays until closed', !!refused && refused.tone === 'error' && /Không đưa được bố cục/.test(refused.text), { refused });
    await shot('refused-1366');
    await evaluate(`(()=>{const d=${HOST};d.toast=null;d.hist.past.length=0;d.hist.future.length=0;return true})()`);

    // A key held down acts once (an older person's key resting on Delete): the browser repeats it every half
    // second, longer than a call takes, so only the repeat rule keeps the block that took the place.
    await evaluate(`(()=>{if(!window.__rep){window.__rep={n:0};document.addEventListener('keydown',(e)=>{if(e.repeat)window.__rep.n++},true)}window.__rep.n=0;return true})()`);
    await click('#pb-tab-outline');
    await sleep(250);
    await evaluate(`(()=>{window.__calls.length=0;const d=${HOST};d.toast=null;d.sel=1;return true})()`);
    await sleep(200);
    await evaluate(`(()=>{document.querySelector('[data-pb-pick="1"]').focus();return true})()`);
    await holdKey('d', 3, ['ctrl']);
    await sleep(400);
    await idle();
    await holdKey('Delete', 3);
    await sleep(400);
    await idle();
    sent = await calls();
    const repeats = await evaluate('window.__rep.n');
    check('Delete held down on a block\'s row deletes one block, Ctrl+D held down makes one copy',
        repeats >= 6 && sent.filter(([m]) => m === 'removeBlock').length === 1 && sent.filter(([m]) => m === 'duplicateBlock').length === 1, { repeats, sent });
    // on the page too
    await evaluate(`(()=>{window.__calls.length=0;const f=${FRAME};f.focus();f.contentDocument.querySelector('.pbx-pick[data-i="1"]').focus();return true})()`);
    await holdKey('Delete', 3);
    await sleep(400);
    await idle();
    sent = await calls();
    check('Delete held down on a block\'s button in the page deletes one block', sent.filter(([m]) => m === 'removeBlock').length === 1, { sent });
    await idle();

    // «Thêm khối» pressed with the mouse, then Ctrl+Z with no focus set by hand: the step is sent. The button
    // is off while its call is out, which drops the focus; a step is put in the history first, so there is
    // one to go back to whatever the static copy's answer records.
    await click('#pb-tab-lib');
    await sleep(250);
    // the search left empty by the steps before, so the first block of the list is in view
    await evaluate(`(()=>{window.__calls.length=0;const d=${HOST};d.q='';d.toast=null;d.hist.past.push({json:'[]',v:d.hist.now.v,sel:null});return true})()`);
    await sleep(250);
    await click('#pb-pane-lib button.pb-lib[x-on\\:click^="add("]');
    await sleep(800);
    await idle();
    const afterAdd = await evaluate(`(()=>{const a=document.activeElement;return {body:a===document.body,inLayer:!!a&&document.querySelector('.pb-ov').contains(a),what:a?.getAttribute('aria-label')??a?.className??a?.tagName}})()`);
    await chord('z', ['ctrl']);
    await sleep(400);
    await idle();
    sent = await calls();
    check('«Thêm khối» then Ctrl+Z, no focus set by hand: the step back is sent, the focus never left on the page\'s body',
        sent.findIndex(([m]) => m === 'addBlock') === 0 && sent.findIndex(([m]) => m === 'restoreLayout') === 1 && !afterAdd.body && afterAdd.inLayer, { afterAdd, sent });

    // a step that takes away the row with the focus (here the focus is let go, as the browser does when its
    // element leaves the page): Ctrl+Shift+Z still works, and Tab stays inside the builder
    await evaluate(`(()=>{window.__calls.length=0;const d=${HOST};d.toast=null;d.hist.future.push({json:'[{"type":"cta","props":{"heading":"Làm lại"}}]',v:d.hist.now.v,sel:null});document.activeElement?.blur();return document.activeElement===document.body})()`);
    await chord('z', ['ctrl', 'shift']);
    await sleep(400);
    await idle();
    sent = await calls();
    await evaluate(`(()=>{document.activeElement?.blur();return true})()`);
    const stops = [];
    for (const shift of [false, false, false, true, true, true, true]) {
        await press('Tab', shift);
        stops.push(await evaluate(`(()=>{const a=document.activeElement;return !!a&&a!==document.body&&document.querySelector('.pb-ov').contains(a)})()`));
    }
    check('after a step with the focus gone, Ctrl+Shift+Z is heard and Tab / Shift+Tab stay inside the builder',
        sent.some(([m]) => m === 'restoreLayout') && stops.every(Boolean), { sent, stops });
    await evaluate(`(()=>{const d=${HOST};d.toast=null;d.hist.past.length=0;d.hist.future.length=0;return true})()`);
}

async function speedPart() {
    // Each press answers on screen within 200 ms (spec 2.6), measured from the press (pointerdown) to the
    // first frame drawn with its answer, the processor 4 times slower and every request 120 ms on its way,
    // on pages of 20 and 100 blocks. Three presses each; the slowest counts.
    const timing = [];
    const timeIt = async (cond, act) => {
        await evaluate(`(()=>{window.__m=new Promise((done)=>{document.addEventListener('pointerdown',(ev)=>{window.__hit=(ev.target.closest('button')??ev.target).outerHTML.slice(0,160);const t0=performance.now();const tick=()=>{let ok=false;try{ok=!!(${cond})}catch(e){ok=false}if(ok){done(Math.round(performance.now()-t0))}else if(performance.now()-t0>3000){done(-1)}else{requestAnimationFrame(tick)}};requestAnimationFrame(tick)},{capture:true,once:true})});return true})()`);
        await act();
        return evaluate('window.__m');
    };
    // the place to press, once the list has stopped moving (choosing a block scrolls its row into view):
    // a row's name on its left, where its buttons are not
    const tap = async (selector, left = false) => {
        await evaluate(`(()=>{document.querySelector(${JSON.stringify(selector)}).scrollIntoView({block:'center',behavior:'instant'});return true})()`);
        await sleep(250);
        const row = await evaluate(`(()=>{const e=document.querySelector(${JSON.stringify(selector)});const r=(e.closest('.pb-row')??e).getBoundingClientRect();return {x:r.x+12,y:r.y+r.height/2}})()`);
        await send('Input.dispatchMouseEvent', { type: 'mouseMoved', x: row.x, y: row.y });
        await sleep(100);
        const p = await evaluate(`(()=>{const r=document.querySelector(${JSON.stringify(selector)}).getBoundingClientRect();return {x:${left ? 'r.x+24' : 'r.x+r.width/2'},y:r.y+r.height/2}})()`);
        for (const type of ['mouseMoved', 'mousePressed', 'mouseReleased']) {
            await send('Input.dispatchMouseEvent', { type, x: p.x, y: p.y, button: 'left', clickCount: 1 });
        }
    };
    const busyShown = `document.querySelector('[data-pb-dup="0"]').disabled`;
    for (const n of [20, 100]) {
        await open(1366, 900, { screen: `editor-${n}`, blocks: n });
        await send('Network.enable');
        await send('Network.emulateNetworkConditions', { offline: false, latency: 120, downloadThroughput: -1, uploadThroughput: -1 });
        await send('Emulation.setCPUThrottlingRate', { rate: 4 });
        const m = Math.floor(n / 2);
        const acts = [
            ['Chọn khối', `document.querySelector('[data-pb-pick="${m}"]').getAttribute('aria-pressed')==='true'`, async () => { await evaluate(`(()=>{${HOST}.sel=null;return true})()`); await tap(`[data-pb-pick="${m}"]`, true); }, 'outline'],
            ['Lên', busyShown, () => tap(`[data-pb-move="${m}:-1"]`), 'outline'],
            ['Xuống', busyShown, () => tap(`[data-pb-move="${m}:1"]`), 'outline'],
            ['Nhân bản', busyShown, () => tap(`[data-pb-dup="${m}"]`), 'outline'],
            ['Xóa', busyShown, () => tap(`[data-pb-del="${m}"]`), 'outline'],
            ['Hoàn tác', `document.querySelector('[data-pb-undo]').getAttribute('aria-busy')==='true'`, async () => { await evaluate(`(()=>{const d=${HOST};d.toast=null;d.hist.past.push({json:d.hist.now.json,v:d.hist.now.v,sel:null});return true})()`); await sleep(150); await click('[data-pb-undo]'); }, 'outline'],
            ['Thêm khối', `document.querySelector('.pb-lib:not(.pb-lib--tpl):not(.pb-lib--ref)').disabled`, () => tap('.pb-lib:not(.pb-lib--tpl):not(.pb-lib--ref)'), 'lib'],
            ['Đổi khổ', `document.querySelector('.pb-devseg button:nth-child(2)').getAttribute('aria-pressed')==='true'`, async () => { await evaluate(`(()=>{${HOST}.setDevice('desktop');return true})()`); await sleep(300); await click('.pb-devseg button:nth-child(2)'); }, 'outline'],
        ];
        for (const [name, cond, act, tab] of acts) {
            const ms = [];
            for (let k = 0; k < 3; k++) {
                await evaluate(`(()=>{${HOST}.toast=null;return true})()`);
                if (await evaluate(`(${shown})(document.querySelector('[data-ref-picker] [role=dialog]'))||(${shown})(document.querySelector('[data-tpl-picker] [role=dialog]'))`)) { await press('Escape'); await sleep(300); }
                await evaluate(`(()=>{document.querySelector('#pb-tab-${tab}').click();return true})()`);
                // a row's buttons are there on the chosen row alone
                if (['Lên', 'Xuống', 'Nhân bản', 'Xóa'].includes(name)) { await evaluate(`(()=>{${HOST}.sel=${m};return true})()`); }
                await sleep(250);
                const took = await timeIt(cond, act);
                ms.push(took);
                if (took < 0) { results.missed = [...(results.missed ?? []), { blocks: n, press: name, hit: await evaluate('window.__hit') }]; }
                await idle();
                await sleep(300);
            }
            timing.push({ blocks: n, press: name, ms, worst: ms.some((v) => v < 0) ? -1 : Math.max(...ms) });
        }
        await send('Emulation.setCPUThrottlingRate', { rate: 1 });
        await send('Network.emulateNetworkConditions', { offline: false, latency: 0, downloadThroughput: -1, uploadThroughput: -1 });
        await evaluate(`(()=>{${HOST}.setDevice('desktop');return true})()`);
    }
    results.timing = timing;
    console.log(timing.map((t) => `${t.blocks} khối · ${t.press}: ${t.ms.join(' / ')} ms`).join('\n'));
    check('every press answers on screen within 200 ms (CPU ×4, 20 and 100 blocks)', timing.every((t) => t.worst >= 0 && t.worst <= 200), { slow: timing.filter((t) => t.worst < 0 || t.worst > 200) });
}

async function blocksPart() {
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

    // «Nhân bản» in «Bố cục» and on the toolbar, a copy the editor refused (this static copy answers null):
    // the button pressed has the focus again. After a copy that went through the focus goes to the copy's own
    // button, which only the script's own tests can show. A row's buttons are there on the chosen row alone
    const chooseRow = async (i) => {
        await evaluate(`(()=>{${host}.sel=${i};return true})()`);
        await sleep(150);
    };
    await click('#pb-tab-outline');
    await sleep(200);
    await chooseRow(1);
    await click('[data-pb-dup="1"]');
    await sleep(800);
    const railDup = await evaluate(`(()=>{const a=document.activeElement;const b=document.querySelector('[data-pb-dup="1"]');return {on:a===b,label:a?.getAttribute('aria-label')??a?.tagName,busy:${host}.busy,disabled:b.disabled,sel:${host}.sel}})()`);
    check('«Nhân bản» in «Bố cục», refused, keeps the focus on the button pressed', railDup.on, railDup);
    // (a click on the block already chosen would let it go)
    await chooseRow(null);
    await until(`(()=>{const d=${host};return !d.busy&&d.loading===null&&d.typeCurrent(d.frames[d.shown],d.rev)})()`, 'the page drawn anew');
    await clickBlock(1);
    await until(`(${shown})(document.querySelector('[data-pb-bar]'))`, 'the block toolbar');
    await click('[data-pb-bar-dup]');
    await sleep(800);
    const barDup = await evaluate(`(()=>{const a=document.activeElement;return {on:a===document.querySelector('[data-pb-bar-dup]'),label:a?.getAttribute('aria-label')??a?.tagName}})()`);
    check('«Nhân bản» on the toolbar, refused, keeps the focus on the button pressed', barDup.on, barDup);

    // a removal (no question in the builder), then the same row's «Xóa» pressed twice more while it is on
    // its way (the editor's update held back): the editor hears one removal, so no other block goes with it
    hold = true;
    await send('Fetch.enable', { patterns: [{ urlPattern: '*', resourceType: 'Fetch', requestStage: 'Request' }] });
    const del = 'li.pb-row[wire\\:key="pb-row-2"] .pb-mini--del';
    const confirmIfAsked = async () => {
        if (await evaluate(`(${shown})(document.querySelector('.swal2-popup'))`).catch(() => false)) {
            await sleep(300);
            await click('.swal2-confirm');
            await sleep(300);
        }
    };
    await chooseRow(2);
    await click(del);
    await confirmIfAsked();
    await until(`${host}.busy === true`, 'the removal on its way');
    await chooseRow(2);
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
    const removals = heldCalls.filter((c) => c === 'removeBlock').length;
    check('a removal pressed again while one is on its way sends one, not two', removals === 1, { removals, calls: heldCalls });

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
}

async function dragPart() {
    // «Bố cục»: a row dragged by its handle, with the mouse and with a finger, is one sortBlocks(from, to);
    // the gap it leaves while dragged says «Thả vào đây». «Sao chép khối» on the chosen block and «Dán khối
    // đã sao chép» (shown while something is copied: editor-clip) are one call each, and the page writes
    // nothing to the browser's storage for them. The static copy answers no call: the calls are what is checked.
    stage = 'sort-copy';
    await open(1366, 900, { screen: 'editor-clip' });
    // a field group's head in the panel: its name beside its icon, the summary under the name
    await clickBlock(0);
    await until(`(()=>{const b=document.querySelector('.pb-grp__h');return !!b&&(${shown})(b)})()`, 'the panel of the chosen block', 40).catch(() => false);
    const names = await evaluate(`(()=>[...document.querySelectorAll('.pb-grp__h')].filter(${shown}).map(b=>{const i=b.querySelector('.pb-grp__ic').getBoundingClientRect();const text=(e)=>{const g=document.createRange();g.selectNodeContents(e);return g.getBoundingClientRect()};const n=text(b.querySelector('.pb-grp__n'));const t=b.querySelector('.pb-grp__s');const s=t&&t.textContent.trim()!==''&&(${shown})(t)?text(t):null;return {gap:Math.round(n.x-i.right),under:s?Math.round(s.x-n.x):0}}))()`);
    check('the field groups of the panel start at their icon', names.length > 0 && names.every((n) => n.gap >= 4 && n.gap <= 14 && Math.abs(n.under) <= 2), names);
    await evaluate(watchCalls);
    const storeBefore = await evaluate('JSON.stringify([Object.keys(localStorage).sort(),Object.keys(sessionStorage).sort()])');
    await evaluate(`(()=>{${HOST}.tab='outline';return true})()`);
    await until(`(${shown})(document.querySelector('[data-pb-pick="0"]'))`, 'the layout rows');
    const handleAt = (i) => evaluate(`(()=>{const h=document.querySelectorAll('.pb-rows > .pb-row')[${i}].querySelector('.pb-row__h');h.scrollIntoView({block:'nearest',behavior:'instant'});const r=h.getBoundingClientRect();return {x:r.x+r.width/2,y:r.y+r.height/2,w:r.width,h:r.height}})()`);
    const rowAt = (i) => evaluate(`(()=>{const r=document.querySelectorAll('.pb-rows > .pb-row')[${i}].getBoundingClientRect();return {x:r.x+r.width/2,y:r.y+r.height/2,h:r.height}})()`);
    const sortCalls = async () => (await calls()).filter((c) => c[0] === 'sortBlocks');
    {
        // a mouse drag is the browser's own drag and drop: the protocol hands it over (setInterceptDrags) and
        // the drag is then carried to the drop as a real one is (dragEnter / dragOver / drop)
        const from = await handleAt(0);
        let to = await rowAt(2);
        let dragData = null;
        page.on((m) => { if (m.method === 'Input.dragIntercepted') { dragData = m.params.data; } });
        await send('Input.setInterceptDrags', { enabled: true });
        await send('Input.dispatchMouseEvent', { type: 'mouseMoved', x: from.x, y: from.y });
        await send('Input.dispatchMouseEvent', { type: 'mousePressed', x: from.x, y: from.y, button: 'left', buttons: 1, clickCount: 1 });
        for (let k = 1; k <= 6 && !dragData; k++) {
            await send('Input.dispatchMouseEvent', { type: 'mouseMoved', x: from.x, y: from.y + 4 * k, button: 'left', buttons: 1 });
            await sleep(40);
        }
        // the blocks' parts fold away as the drag starts: the row is where it stands now
        if (dragData) {
            to = await rowAt(2);
        }
        const drop = { x: to.x, y: to.y + to.h * 0.3 };
        if (dragData) {
            await send('Input.dispatchDragEvent', { type: 'dragEnter', x: drop.x, y: drop.y, data: dragData });
            for (let k = 0; k < 4; k++) {
                await send('Input.dispatchDragEvent', { type: 'dragOver', x: drop.x, y: drop.y - 2 + k, data: dragData });
                await sleep(60);
            }
        }
        const gap = await evaluate(`(()=>{const g=document.querySelector('.pb-rows .sortable-ghost');if(!g)return null;const r=g.getBoundingClientRect();const cs=getComputedStyle(g);return {text:getComputedStyle(g,'::after').content,border:cs.borderTopStyle,h:Math.round(r.height)}})()`);
        await shot('drag-mouse-1366');
        if (dragData) {
            await send('Input.dispatchDragEvent', { type: 'drop', x: drop.x, y: drop.y, data: dragData });
        }
        await send('Input.dispatchMouseEvent', { type: 'mouseReleased', x: drop.x, y: drop.y, button: 'left', buttons: 0, clickCount: 1 });
        await send('Input.setInterceptDrags', { enabled: false });
        await sleep(600);
        const sent = await sortCalls();
        check('a row dragged with the mouse by its handle is one sortBlocks(from, to)', sent.length === 1 && sent[0][1][0] === 0 && sent[0][1][1] >= 1, { sent, handle: from, dragged: !!dragData });
        check('while dragged, the gap says «Thả vào đây» in a dashed frame the size of a row', !!gap && /Thả vào đây/.test(gap.text) && gap.border === 'dashed' && gap.h >= 30, { gap });
    }
    // dragged onto the slot after the last row (27:538-541): there only while a row is dragged, it lights up
    // with «Thả vào cuối trang» and the row goes last
    await open(1366, 900, { screen: 'editor-clip' });
    await evaluate(watchCalls);
    await evaluate(`(()=>{${HOST}.tab='outline';return true})()`);
    await until(`(${shown})(document.querySelector('[data-pb-pick="0"]'))`, 'the layout rows');
    {
        const rows = await evaluate(`document.querySelectorAll('.pb-rows > .pb-row').length`);
        const endShown = () => evaluate(`(()=>{const e=document.querySelector('.pb-rows__end');if(!e)return null;const r=e.getBoundingClientRect();const cs=getComputedStyle(e);return {display:cs.display,x:r.x+r.width/2,y:r.y+r.height/2,h:Math.round(r.height),border:cs.borderTopStyle,borderColor:cs.borderTopColor,text:e.textContent.trim(),color:cs.color}})()`);
        const idle = await endShown();
        const from = await handleAt(0);
        let dragData = null;
        page.on((m) => { if (m.method === 'Input.dragIntercepted') { dragData = m.params.data; } });
        await send('Input.setInterceptDrags', { enabled: true });
        await send('Input.dispatchMouseEvent', { type: 'mouseMoved', x: from.x, y: from.y });
        await send('Input.dispatchMouseEvent', { type: 'mousePressed', x: from.x, y: from.y, button: 'left', buttons: 1, clickCount: 1 });
        for (let k = 1; k <= 6 && !dragData; k++) {
            await send('Input.dispatchMouseEvent', { type: 'mouseMoved', x: from.x, y: from.y + 4 * k, button: 'left', buttons: 1 });
            await sleep(40);
        }
        const slot = await endShown();
        let lit = null;
        if (dragData && slot) {
            await send('Input.dispatchDragEvent', { type: 'dragEnter', x: slot.x, y: slot.y, data: dragData });
            for (let k = 0; k < 4; k++) {
                const at = await endShown();
                await send('Input.dispatchDragEvent', { type: 'dragOver', x: at.x, y: at.y - 2 + k, data: dragData });
                await sleep(60);
            }
            lit = await endShown();
            await shot('drag-end-1366');
            await send('Input.dispatchDragEvent', { type: 'drop', x: lit.x, y: lit.y, data: dragData });
        }
        await send('Input.dispatchMouseEvent', { type: 'mouseReleased', x: from.x, y: from.y, button: 'left', buttons: 0, clickCount: 1 });
        await send('Input.setInterceptDrags', { enabled: false });
        await sleep(600);
        const after = await endShown();
        const sent = await sortCalls();
        check('the end slot shows only while a row is dragged', idle?.display === 'none' && slot?.display === 'flex' && slot.h >= 34 && after?.display === 'none', { idle, slot, after });
        check('a row dragged onto the end slot lights it with «Thả vào cuối trang» and goes last', !!lit && lit.text === 'Thả vào cuối trang' && lit.border === 'dashed' && lit.color !== 'rgba(0, 0, 0, 0)' && sent.length === 1 && sent[0][1][0] === 0 && sent[0][1][1] === rows - 1, { lit, sent, rows, dragged: !!dragData });
    }
    // with a finger (touch events, as a phone sends them), at phone width
    await open(390, 844, { screen: 'editor-clip' });
    await evaluate(watchCalls);
    await evaluate(`(()=>{${HOST}.tab='outline';return true})()`);
    // the rows are in the left drawer at this width
    await click('.pb-tb button[x-on\\:click^="openDrawer(\'left\'"]');
    const leftOpen = await evaluate(`document.querySelector('.pb-ov').dataset.drawer ?? null`);
    await until(`(${shown})(document.querySelector('[data-pb-pick="0"]'))`, 'the layout rows at 390', 40);
    await sleep(400);
    {
        await send('Emulation.setTouchEmulationEnabled', { enabled: true, maxTouchPoints: 5 });
        await sleep(200);
        const from = await handleAt(3);
        // the handle's whole 44 × 44 area is the handle's (its hit area reaches over the row's edges)
        const hits = await evaluate(`(()=>{const h=document.querySelectorAll('.pb-rows > .pb-row')[3].querySelector('.pb-row__h');const r=h.getBoundingClientRect();const cx=r.x+r.width/2,cy=r.y+r.height/2;return [[-21.5,0],[21.5,0],[0,-21.5],[0,21.5],[-21.5,-21.5],[21.5,21.5]].map(([dx,dy])=>document.elementFromPoint(cx+dx,cy+dy)?.closest('.pb-row__h')===h)})()`);
        const to = await rowAt(0);
        await send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x: from.x, y: from.y }] });
        for (let k = 1; k <= 12; k++) {
            await send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x: from.x, y: from.y + ((to.y - to.h * 0.2 - from.y) * k) / 12 }] });
            await sleep(40);
        }
        await shot('drag-touch-390');
        await send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
        await sleep(600);
        await send('Emulation.setTouchEmulationEnabled', { enabled: false });
        const sent = await sortCalls();
        check('a row dragged with a finger by its handle is one sortBlocks(from, to)', sent.length === 1 && sent[0][1][0] === 3 && sent[0][1][1] < 3, { sent, leftOpen, handle: from });
        check('the drag handle takes a 44 × 44 touch', from.w >= 44 && hits.every(Boolean), { handle: from, hits });
    }
    // «Sao chép khối» on the chosen block, then «Dán khối đã sao chép»
    await open(1366, 900, { screen: 'editor-clip' });
    await evaluate(watchCalls);
    await evaluate(`(()=>{${HOST}.sel=2;return true})()`);
    await until(`(${shown})(document.querySelector('[data-pb-copy="2"]'))`, 'the copy button of the chosen block');
    const copyBtn = await evaluate(`(()=>{const b=document.querySelector('[data-pb-copy="2"]');return {label:b.getAttribute('aria-label'),w:b.offsetWidth,h:b.offsetHeight}})()`);
    await click('[data-pb-copy="2"]');
    await sleep(500);
    await evaluate(`(()=>{${HOST}.tab='lib';return true})()`);
    await until(`(${shown})(document.querySelector('[data-pb-paste]'))`, 'the paste card');
    const card = await evaluate(`(()=>{const b=document.querySelector('[data-pb-paste]');return {text:b.textContent.replace(/\\s+/g,' ').trim(),h:b.offsetHeight}})()`);
    await shot('paste-card-1366');
    await axe('paste card in «Thêm Khối»', '#pb-pane-lib');
    await click('[data-pb-paste]');
    await sleep(500);
    const clipSent = (await calls()).filter((c) => ['copyBlock', 'pasteBlock'].includes(c[0]));
    check('«Sao chép khối» then «Dán khối đã sao chép» are copyBlock(2) and pasteBlock()', clipSent.length === 2 && clipSent[0][0] === 'copyBlock' && clipSent[0][1][0] === 2 && clipSent[1][0] === 'pasteBlock', { clipSent });
    check('«Sao chép khối» named on its button, 30px or more', copyBtn.label === 'Sao chép khối' && copyBtn.w >= 30 && copyBtn.h >= 30, copyBtn);
    check('«Dán khối đã sao chép» shows the copied block\'s name', /Dán khối đã sao chép/.test(card.text) && /Kêu gọi/.test(card.text) && card.h >= 44, card);
    const storeAfter = await evaluate('JSON.stringify([Object.keys(localStorage).sort(),Object.keys(sessionStorage).sort()])');
    check('nothing of the copy kept in the browser\'s storage', storeAfter === storeBefore, { storeBefore, storeAfter });
}

async function templatesPart() {
    // «Mẫu trang dựng sẵn» on a page that has blocks (board 27), with real clicks and keys. The
    // static copy answers applyPageTemplate(key) on a page with blocks with the editor's question and an
    // answer with { at: 0 }, one change (serve.mjs): what is checked is the dialogs, the focus and the calls.
    const askBox = `document.querySelector('[data-tpl-ask] [role=alertdialog]')`;
    const tplBox = `document.querySelector('[data-tpl-picker] [role=dialog]')`;
    // a real click on the shown button of the question whose words match
    const clickAsk = async (words) => {
        const p = await evaluate(`(()=>{const b=[...${askBox}.querySelectorAll('button')].find(b=>(${shown})(b)&&b.textContent.replace(/\\s+/g,' ').trim().startsWith(${JSON.stringify(words)}));if(!b)return null;const r=b.getBoundingClientRect();return {x:r.x+r.width/2,y:r.y+r.height/2}})()`);
        if (!p) { throw new Error(`no «${words}» in the question`); }
        for (const type of ['mouseMoved', 'mousePressed', 'mouseReleased']) {
            await send('Input.dispatchMouseEvent', { type, x: p.x, y: p.y, button: 'left', clickCount: 1 });
        }
    };
    // the first card, scrolled to the middle of the dialog first (clear of the search box held at its top)
    const pickCard = async () => {
        await evaluate(`(document.querySelector('[data-tpl-picker] .tpl-pick__card').scrollIntoView({ block: 'center' }), true)`);
        await sleep(150);
        await click('[data-tpl-picker] .tpl-pick__card');
    };
    // the page drawn afresh, «Thêm Khối» on the template card (the left drawer first below 1024)
    const toTemplates = async (w, h) => {
        await open(w, h, { screen: 'editor-clip' });
        await evaluate(watchCalls);
        await idle();
        if (w < 1024) {
            await click('.pb-tb button[x-on\\:click^="openDrawer(\'left\'"]');
            await sleep(400);
        }
        await evaluate(`(()=>{${HOST}.tab='lib';return true})()`);
        await until(`(${shown})(document.querySelector('[data-tpl-open]'))`, 'the template card in «Thêm Khối»');
        await sleep(300);
    };
    const TPL = `Alpine.$data(document.querySelector('[data-tpl-picker]'))`;
    // the version the open question was asked on, as the dialog keeps it to send back
    const askedOn = () => evaluate(`${TPL}.ask?.v ?? null`);
    const openAsk = async () => {
        await click('[data-tpl-open]');
        await until(`(${shown})(${tplBox})`, 'the template dialog');
        await sleep(400);
        await pickCard();
        await until(`(${shown})(${askBox})`, 'the question');
        await sleep(500);
    };
    for (const [w, h] of [[1366, 900], [390, 844]]) {
        await toTemplates(w, h);
        const before = await evaluate(`${HOST}.snapNow()`);
        const blocks = JSON.parse(before).length;
        const key = await evaluate(`document.querySelector('[data-tpl-picker] .tpl-pick__card').dataset.tpl`);
        await click('[data-tpl-open]');
        await until(`(${shown})(${tplBox})`, 'the template dialog');
        await sleep(400);
        const hint = await evaluate(`(()=>{const e=document.querySelector('[data-tpl-undo-hint]');e?.scrollIntoView({block:'nearest'});return e&&(${shown})(e)?{text:e.textContent.replace(/\\s+/g,' ').trim(),icon:!!e.querySelector('svg')}:null})()`);
        check(`«Áp nhầm? …» with its icon under the templates at ${w} (board 27)`, !!hint && hint.icon && hint.text === 'Áp nhầm? Bấm Hoàn tác (↶ trên thanh công cụ hoặc Ctrl+Z) để bỏ mẫu vừa áp.', { hint });
        await shot(`templates-hint-${w}`);
        await pickCard();
        await until(`(${shown})(${askBox})`, 'the question');
        await sleep(500);
        const q = await evaluate(`(()=>{const d=${askBox};const a=document.activeElement;const said=document.getElementById(d.getAttribute('aria-describedby'));return {title:d.querySelector('h2').textContent.trim(),labelled:document.getElementById(d.getAttribute('aria-labelledby'))?.textContent.trim(),text:said?said.textContent.replace(/\\s+/g,' ').trim():'',focus:a?a.textContent.trim():null,inside:d.contains(a),buttons:[...d.querySelectorAll('button')].filter(b=>(${shown})(b)).map(b=>b.textContent.replace(/\\s+/g,' ').trim()),picker:(${shown})(${tplBox}),modal:d.getAttribute('aria-modal')}})()`);
        check(`a card on a page that has blocks asks first, in place of the template dialog, the focus on «Hủy» at ${w}`,
            /^Áp mẫu “.+” cho trang Dịch vụ\?$/.test(q.title) && q.labelled === q.title && q.modal === 'true' && q.text.startsWith(`Trang đang có ${blocks} khối. “Thay toàn bộ” sẽ bỏ ${blocks} khối này và đặt 3 khối của mẫu vào chỗ đó;`)
            && q.inside && q.focus === 'Hủy' && !q.picker && JSON.stringify(q.buttons) === JSON.stringify(['Hủy', 'Thêm vào cuối trang', `Thay toàn bộ ${blocks} khối`]), q);
        const rows = await evaluate(`new Set([...${askBox}.querySelectorAll('button')].filter(${shown}).map(b=>Math.round(b.getBoundingClientRect().y))).size`);
        check(`the three buttons ${w > 600 ? 'stand on one line' : 'are stacked'} at ${w} (board 27)`, rows === (w > 600 ? 1 : 3), { rows });
        await noScroll(`at ${w} template question`);
        await axe(`template question ${w}`, '[data-tpl-ask] [role=alertdialog]');
        await shot(`template-ask-${w}`);
        await press('Escape');
        await sleep(400);
        const esc = await evaluate(`(()=>{const a=document.activeElement;return {open:(${shown})(${askBox}),back:a===document.querySelector('[data-tpl-open]'),on:a?.className??a?.tagName}})()`);
        let sent = (await calls()).filter(([m]) => m === 'applyPageTemplate');
        check(`Escape closes the question, sends nothing more and gives the focus back to «Mẫu trang» at ${w}`, !esc.open && esc.back && JSON.stringify(sent) === JSON.stringify([['applyPageTemplate', [key, null, null]]]), { esc, sent });
        // «Thay toàn bộ … khối» (1366) / «Thêm vào cuối trang» (390): the template goes once with its mode and
        // the version asked on, the question closes, the focus back on «Mẫu trang»; Ctrl+Z puts back the step before
        const answers = w < 1024 ? [['Thêm vào cuối trang', 'append']] : [['Thay toàn bộ', 'replace'], ['Thêm vào cuối trang', 'append']];
        for (const [words, mode] of answers) {
            if (mode === 'append' && w >= 1024) {
                await toTemplates(w, h);
            }
            const was = await evaluate(`${HOST}.snapNow()`);
            await evaluate(`(()=>{window.__calls.length=0;return true})()`);
            await openAsk();
            const v = await askedOn();
            await clickAsk(words);
            await until(`!(${shown})(${askBox})`, 'the question closing');
            await sleep(300);
            await idle();
            const after = await evaluate(`(()=>{const a=document.activeElement;return {back:a===document.querySelector('[data-tpl-open]'),undo:document.querySelector('[data-pb-undo]').getAttribute('aria-disabled'),sel:${HOST}.sel}})()`);
            sent = (await calls()).filter(([m]) => m === 'applyPageTemplate');
            check(`«${words}» sends the template once with '${mode}' and the version asked on, the focus back on «Mẫu trang», «Hoàn tác» on, no block chosen at ${w}`,
                Number.isInteger(v) && JSON.stringify(sent) === JSON.stringify([['applyPageTemplate', [key, null, null]], ['applyPageTemplate', [key, mode, v]]]) && after.back && after.undo === 'false' && after.sel === null, { v, sent, after });
            await evaluate(`(()=>{window.__calls.length=0;${HOST}.toast=null;return true})()`);
            await chord('z', ['ctrl']);
            await sleep(300);
            await idle();
            const restores = (await calls()).filter(([m]) => m === 'restoreLayout').map(([, a]) => a[0]);
            check(`Ctrl+Z after «${words}» puts back the layout from before it at ${w}`, restores.length === 1 && restores[0] === was && was === before, { restores: restores.map((r) => r.slice(0, 80)), was: was.slice(0, 80) });
        }
        if (w < 1024) {
            continue;
        }
        // an answer on its way (the editor's update held back): the three buttons say they are busy, Escape
        // leaves the question open with «Đang chèn mẫu…»; once the answer is back the question closes
        await toTemplates(w, h);
        await openAsk();
        hold = true;
        await send('Fetch.enable', { patterns: [{ urlPattern: '*', resourceType: 'Fetch', requestStage: 'Request' }] });
        await clickAsk('Thêm vào cuối trang');
        await until(`${TPL}.busy !== null`, 'the answer on its way');
        await sleep(200);
        const busyNow = await evaluate(`(()=>{const d=${askBox};return {buttons:[...d.querySelectorAll('button')].filter(b=>(${shown})(b)).map(b=>[b.textContent.replace(/\\s+/g,' ').trim(),b.getAttribute('aria-busy'),b.getAttribute('aria-disabled'),getComputedStyle(b).opacity]),going:(${shown})(d.querySelector('[data-tpl-going]'))}})()`);
        await press('Escape');
        await sleep(300);
        const stays = await evaluate(`(${shown})(${askBox})`);
        check('while an answer is on its way the three buttons are aria-busy and aria-disabled (faded), «Đang chèn mẫu…» shows and Escape leaves the question open',
            busyNow.buttons.length === 3 && busyNow.buttons.every(([, b, d, o]) => b === 'true' && d === 'true' && Number(o) < 1) && busyNow.going && stays, { busyNow, stays });
        await shot('template-ask-busy-1366');
        hold = false;
        for (const requestId of held.splice(0)) {
            await send('Fetch.continueRequest', { requestId }).catch(() => {});
        }
        await until(`!(${shown})(${askBox})`, 'the question closing once the answer is back');
        await send('Fetch.disable');
        await idle();
        const freed = await evaluate(`(()=>{const b=[...document.querySelectorAll('[data-tpl-ask] button')];return b.map(x=>[x.getAttribute('aria-busy'),x.getAttribute('aria-disabled')])})()`);
        sent = (await calls()).filter(([m]) => m === 'applyPageTemplate');
        check('the held answer goes once, and the buttons are free again after it', sent.filter(([, a]) => a[1] === 'append').length === 1 && freed.every(([b, d]) => b !== 'true' && d !== 'true'), { sent, freed });
    }
}

async function typingPart() {
    const NEW = 'Đường ống chuẩn Việt Nam';
    const compose = async (steps, last) => {
        for (const text of steps) {
            await send('Input.imeSetComposition', { text, selectionStart: text.length, selectionEnd: text.length });
            await sleep(30);
        }
        await send('Input.insertText', { text: last });
        await sleep(60);
    };
    const HEAD = 'blocks.0.props.heading';
    for (const [w, h, opts] of [[1366, 900, {}], [390, 844, {}], [1536, 730, { size: 'xxl', theme: 'dark' }]]) {
        await open(w, h, { screen: 'editor-type', blocks: 5, ...opts });
        await evaluate(watchUpdates);
        await sleep(300);
        await tapAt(await spot(0, H));
        await until(`${HOST}.sel===0`, 'the block chosen');
        await sleep(300);
        check(`at ${stage} a first press on words chooses the block and opens no text box`, await box() === null);
        await typePage(w, h, 0, opts);
        if (w < 1024) {
            await evaluate(`(()=>{const d=${HOST};d.closeDrawer?.();return true})()`);
            await sleep(300);
        }
        await typed(0, H);
        const at = await box();
        check(`at ${stage} the heading of the chosen block is a text box in its place, focused, named, outlined`,
            at.focus && at.edit && at.role === 'textbox' && !!at.name && at.multi === 'false' && at.line !== 'none' && at.text === H, at);
        await shot(`type-heading-${stage}`);
        await selectAll();
        await compose(['Đ', 'Đu', 'Đươ', 'Đường'], 'Đường');
        await compose([' ô', ' ông', ' ống'], ' ống');
        await send('Input.insertText', { text: ' chuẩn Việt Nam' });
        await sleep(1200);
        const mid = { box: await box(), field: await field(HEAD), sent: (await ups()).length, same: await evaluate(`(${FRAME}).contentWindow.__same===true`) };
        check(`at ${stage} composed Vietnamese letters land once in the page and in the field; nothing is sent and the page is not drawn again`,
            mid.box?.text === NEW && mid.box.focus && mid.field === NEW && mid.sent === 0 && mid.same, mid);
        await shot(`type-letters-${stage}`);
        await press('Enter');
        await over();
        await until('window.__ups.length>0', 'the field sent', 20);
        await idle();
        const sent = await ups();
        const heads = sent.filter((u) => HEAD in u);
        check(`at ${stage} Enter ends the typing and sends that field once, and no other`,
            heads.length === 1 && heads[0][HEAD] === NEW && sent.every((u) => Object.keys(u).every((k) => k === HEAD || !k.startsWith('blocks.'))), { sent });
        await until(`${HOST}.hist.past.length>0`, 'the step recorded', 20).catch(() => {});
        const steps = await evaluate(`${HOST}.hist.past.length`);
        check(`at ${stage} the whole edit is one step of «Hoàn tác»`, steps === 1, { steps });
        const wide = await evaluate(`document.documentElement.scrollWidth<=document.documentElement.clientWidth`);
        check(`at ${stage} no sideways scroll after typing`, wide);
    }

    await typePage(1366, 900, 0);
    await typed(0, H);
    await selectAll();
    await send('Input.insertText', { text: 'Bỏ đi' });
    await sleep(100);
    await press('Escape');
    await over();
    await sleep(900);
    check('Escape puts the old words back in the page and the field, sends nothing, keeps the builder open and leaves nothing to save',
        await field(HEAD) === H && !!(await spot(0, H)) && (await ups()).length === 0 && await evaluate(`${HOST}.open===true&&!${HOST}.dirty`), { field: await field(HEAD), ups: await ups() });

    await typed(0, 'Nhận báo giá');
    const btn = await box();
    const where = await evaluate(`(${FRAME}).contentWindow.location.href`);
    await selectAll();
    await compose(['Gọi nga'], 'Gọi ngay');
    await shot('type-button-1366');
    await tapAt(await spot(0, 'Gọi ngay'));
    await sleep(150);
    check('a button’s text is typed in its place and its link does not open', btn.text === 'Nhận báo giá' && await field('blocks.0.props.cta_label') === 'Gọi ngay' && (await box())?.focus === true
        && await evaluate(`(${FRAME}).contentWindow.location.href`) === where && await field('blocks.0.props.cta_url') !== 'Gọi ngay', { btn });
    await evaluate(`(()=>{const f=${FRAME};f.contentDocument.getSelection().selectAllChildren(f.contentDocument.querySelector('.pbx-type'));f.contentDocument.getSelection().collapseToEnd();return true})()`);
    await send('Input.insertText', { text: ' nhé' });
    await press('Enter');
    await over();
    await until('window.__ups.length>0', 'the button text sent', 20);
    check('the button’s words are sent whole, once', (await ups()).filter((u) => 'blocks.0.props.cta_label' in u).map((u) => u['blocks.0.props.cta_label']).join('|') === 'Gọi ngay nhé', { ups: await ups() });
}

async function barPart() {
    const barRight = (bar, side) => !!bar && bar.role === 'toolbar' && bar.name === 'Định dạng chữ' && bar.inside && bar.side === side
        && bar.buttons.map((b) => b.name ?? b.text).join('|') === 'Liên kết tới…|Biểu tượng|Xong' && bar.buttons.every((b) => b.w >= 43.5 && b.h >= 43.5 && !b.cut);
    const shut = async () => {
        await evaluate(`(()=>{const d=${HOST};d.closeDrawer?.();return true})()`);
        await sleep(300);
    };
    for (const [w, h, opts] of [[1366, 900, {}], [390, 844, {}], [320, 700, { size: 'xxl', theme: 'dark' }]]) {
        for (const which of ['done', 'link']) {
            await typePage(w, h, 0, opts);
            if (w < 1024) {
                await shut();
            }
            await typed(0, H);
            check(`at ${stage} a heading has no bar`, await barIn() === null);
            await press('Escape');
            await over();
            await typed(0, 'Nhận báo giá');
            const bar = await barIn();
            check(`at ${stage} a button's words have the bar under them: three named buttons of 44px, inside the page, nothing cut`, barRight(bar, 'under'), bar);
            await shot(`type-bar-${which}-${stage}`);
            await selectAll();
            await send('Input.insertText', { text: 'Gọi ngay' });
            await sleep(100);
            await press2((await barIn()).buttons[which === 'done' ? 2 : 0]);
            await over();
            await until('window.__ups.length>0', 'the button text sent', 20);
            await idle();
            await sleep(500);
            const after = await evaluate(`(()=>{const a=document.activeElement;return {cur:!!a?.matches('[data-pb-btn="0.props.cta_url"] :is(.btn-act__cur, .btn-act__go)'),seen:(${shown})(a),frame:a?.tagName==='IFRAME',steps:${HOST}.hist.past.length,bar:!!(${FRAME}).contentDocument.querySelector('.pbx-bar')}})()`);
            const kept = await field('blocks.0.props.cta_label') === 'Gọi ngay';
            check(which === 'done' ? `at ${stage} «Xong» keeps the words as one step and leaves the focus on the page` : `at ${stage} «Liên kết tới…» keeps the words as one step and puts the focus on the button's control`,
                kept && after.steps === 1 && !after.bar && (which === 'done' ? after.frame : after.cur && after.seen), { ...after, kept });
        }
    }

    // «Biểu tượng»: the words kept, then the icon dialog for that button (board 27 iconPopOpen with `btn`)
    const watchIcon = `(()=>{window.__calls=[];const of=window.fetch;window.fetch=function(u,o){try{if(String(u).includes('/livewire')&&typeof o?.body==='string'){for(const c of JSON.parse(o.body).components||[]){for(const x of c.calls||[]){if(x.method!=='autosave')window.__calls.push([x.method,x.params])}}}}catch(e){}return of.apply(this,arguments)};return true})()`;
    const dialog = `document.querySelector('[data-icon-dialog=button] [role=dialog]')`;
    const inDialog = () => evaluate(`(()=>{const d=${dialog};if(!(${shown})(d))return null;const at=(s)=>d.querySelector(s);const box=(e)=>{const r=e.getBoundingClientRect();return {x:r.x+r.width/2,y:r.y+r.height/2,w:r.width,h:r.height}};const pos=[...d.querySelectorAll('[data-icon-pos]')].map((e)=>({...box(e),text:e.textContent.trim(),on:e.getAttribute('aria-pressed')}));const off=at('[data-icon-remove]');const icon=[...d.querySelectorAll('[data-icon]')].find((e)=>(${shown})(e));const x=at('h2').parentElement.parentElement.querySelector('button');const line=document.createRange();line.selectNodeContents(at('h2'));const t=line.getBoundingClientRect();return {title:at('h2').textContent.trim(),shut:x.getAttribute('aria-label'),apart:Math.abs(t.y+t.height/2-box(x).y),fills:[...d.querySelectorAll('[data-icon-pos]')].map((e)=>getComputedStyle(e).backgroundColor),search:document.activeElement===at('[data-icon-search]'),pos,off:off&&{...box(off),text:off.textContent.trim()},icon:icon&&box(icon)}})()`);
    const iconCalls = async () => JSON.parse(await evaluate(`JSON.stringify(window.__calls.filter(([m])=>m==='setButtonIcon'))`));
    for (const [w, h, opts] of [[1366, 900, {}], [320, 700, { size: 'xxl', theme: 'dark' }]]) {
        await typePage(w, h, 0, opts);
        if (w < 1024) {
            await shut();
        }
        await evaluate(watchIcon);
        const openIt = async () => {
            await typed(0, 'Nhận báo giá');
            await press2((await barIn()).buttons[1]);
            await over();
            await until(`(${shown})(${dialog})`, 'the icon dialog of a button', 40);
            await sleep(300);

            return inDialog();
        };
        let at = await openIt();
        check(`at ${stage} «Biểu tượng» opens the dialog for the button: its title, the two places (after pressed) and «Bỏ biểu tượng», 44px on a phone`,
            at.title === 'Biểu tượng trên nút' && at.pos.map((p) => `${p.text}:${p.on}`).join('|') === 'Trước chữ:false|Sau chữ:true' && at.off?.text === 'Bỏ biểu tượng'
                && (w >= 1024 || [...at.pos, at.off].every((b) => b.h >= 43.5)), at);
        check(`at ${stage} the ✕ of a button's icon dialog says its title and stands on one line with it, the search has the focus, the place in use is filled`,
            at.shut === 'Đóng hộp Biểu tượng trên nút' && at.apart <= 1.5 && at.search && at.fills[0] !== at.fills[1], at);
        await shot(`type-bar-icon-${stage}`);
        await noScroll(`at ${stage} the icon dialog of a button`);
        await axe(`icon dialog of a button ${stage}`, '[data-icon-dialog=button] [role=dialog]');
        await tapAt(at.pos[0]);
        await sleep(300);
        const placed = await inDialog();
        check(`at ${stage} a place is written at once and the dialog stays`, placed?.pos[0].on === 'true'
            && JSON.stringify(await iconCalls()) === JSON.stringify([['setButtonIcon', ['0.props.cta_url', 'pos', 'before']]]), { placed, calls: await iconCalls() });
        await evaluate('(()=>{window.__calls.length=0;return true})()');
        await press('Escape');
        await sleep(600);
        check(`at ${stage} Escape closes the dialog, writes nothing, the focus on the page`, await inDialog() === null && (await iconCalls()).length === 0
            && await evaluate(`document.activeElement?.tagName==='IFRAME'`), { calls: await iconCalls() });
        at = await openIt();
        await tapAt(at.icon);
        await sleep(600);
        const chosen = await iconCalls();
        check(`at ${stage} an icon is written and the dialog closes, the focus on the page`, await inDialog() === null && chosen.length === 1 && chosen[0][1][1] === 'icon' && chosen[0][1][2] !== ''
            && await evaluate(`document.activeElement?.tagName==='IFRAME'`), { chosen });
    }

    // where the focus is: a button of the bar, the text box, the button's control in the panel, …
    const focusAt = (path = '0.props.cta_url') => evaluate(`(()=>{const a=document.activeElement;if(a?.tagName!=='IFRAME')return a?.matches('[data-pb-btn="${path}"] :is(.btn-act__cur, .btn-act__go)')?'control':(a?.getAttribute('wire:model')??a?.className??'');const e=a.contentDocument.activeElement;return e.closest('.pbx-bar')?(e.getAttribute('aria-label')??e.textContent):e.matches('.pbx-type')?'words':e.className||e.tagName})()`);
    for (const [w, h] of [[1366, 900], [390, 844]]) {
        // a slide's button: the bar over it
        await typePage(w, h, 1, { screen: 'editor-add', blocks: 8 });
        if (w < 1024) {
            await shut();
        }
        await evaluate(`(${FRAME}).contentDocument.querySelector('.pbx-sl-next').click()`);
        await sleep(400);
        await typed(1, 'Xem máy');
        const onSlide = await barIn();
        check(`at ${stage} a slide's button has the bar over it`, barRight(onSlide, 'over'), onSlide);
        await shot(`type-bar-slide-${stage}`);
        await press2(onSlide.buttons[0]);
        await over();
        await sleep(900);
        check(`at ${stage} «Liên kết tới…» on a slide goes to that slide's button`, await focusAt('1.props.slides.1.cta_url') === 'control', { focus: await focusAt() });

        // the keyboard alone
        await typePage(w, h, 0);
        if (w < 1024) {
            await shut();
        }
        await typed(0, 'Nhận báo giá');
        await selectAll();
        await send('Input.insertText', { text: 'Gọi' });
        const way = [];
        for (const back of [false, false, false, true, true, true]) {
            await press('Tab', back);
            way.push([await focusAt(), await evaluate(ring)]);
            if (way.length === 1) {
                await shot(`type-bar-focus-${stage}`);
            }
        }
        await send('Input.insertText', { text: ' ngay' });
        const words = (await box())?.text;
        check(`at ${stage} Tab goes from the words to each button of the bar, with a ring, and back to where the letters go on`,
            way.map(([at]) => at).join('|') === 'Liên kết tới…|Biểu tượng|Xong|Biểu tượng|Liên kết tới…|words' && way.every(([, on]) => on) && words === 'Gọi ngay', { way, words });
        await press('Tab');
        await press('Enter');
        await over();
        await sleep(900);
        check(`at ${stage} Enter on «Liên kết tới…» keeps the words and goes to the control`, await focusAt() === 'control' && await field('blocks.0.props.cta_label') === 'Gọi ngay', { focus: await focusAt() });
        await typePage(w, h, 0);
        if (w < 1024) {
            await shut();
        }
        for (const [keys, words, kept] of [[['Tab', 'Escape'], 'Bỏ đi', 'Nhận báo giá'], [['Tab', 'Tab', 'Tab', 'Tab'], 'Gọi nhé', 'Gọi nhé']]) {
            await typed(0, 'Nhận báo giá');
            await selectAll();
            await send('Input.insertText', { text: words });
            for (const k of keys) {
                await press(k);
            }
            await over();
            await sleep(700); // the page with the new words has taken its place
            check(`at ${stage} ${keys.join(', ')} from the words ends with «${kept}», the focus on the block's button`, await field('blocks.0.props.cta_label') === kept && /pbx-pick/.test(await focusAt()), { focus: await focusAt(), field: await field('blocks.0.props.cta_label') });
        }

        // a double click, a triple one and quick taps on it; then a press of its own at the same place
        for (const how of w < 1024 ? ['mouse', 'finger'] : ['mouse']) {
            await send('Emulation.setTouchEmulationEnabled', { enabled: how === 'finger', ...(how === 'finger' ? { maxTouchPoints: 5 } : {}) });
            const down = async (at, n) => {
                if (how === 'finger') {
                    await send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [at] });
                    await send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
                } else {
                    for (const type of ['mousePressed', 'mouseReleased']) {
                        await send('Input.dispatchMouseEvent', { type, x: at.x, y: at.y, button: 'left', clickCount: n });
                    }
                }
            };
            for (const which of ['link', 'done']) {
                await typePage(w, h, 0);
                if (w < 1024) {
                    await shut();
                }
                await typed(0, 'Nhận báo giá');
                const at = middle((await barIn()).buttons[which === 'done' ? 2 : 0]);
                for (const n of [1, 2, 3]) {
                    await down(at, n);
                    await sleep(150);
                }
                await over();
                await sleep(900);
                const now = await evaluate(`(()=>{const d=${HOST};return {drawer:d.drawer,sel:d.sel,typing:!!d.typing}})()`);
                const focus = await focusAt();
                check(`at ${stage} the second and third quick press (${how}) on «${which === 'done' ? 'Xong' : 'Liên kết tới…'}» do nothing`,
                    now.sel === 0 && !now.typing && (which === 'done' ? !now.drawer && /pbx-pick/.test(focus) : focus === 'control' && (w >= 1024 || now.drawer === 'right')), { ...now, focus });
                if (which === 'link' && w < 1024) {
                    // the scrim is where the bar was, or the drawer: a press on the scrim closes it
                    const scrim = await evaluate(`(()=>{const x=8;const y=${at.y};return document.elementFromPoint(x,y)?.className})()`);
                    await down({ x: 8, y: at.y }, 1);
                    await sleep(400);
                    check(`at ${stage} a later press (${how}) beside the drawer closes it`, scrim === 'pb-scrim' && await evaluate(`!${HOST}.drawer`), { scrim });
                }
            }
        }
        await send('Emulation.setTouchEmulationEnabled', { enabled: false });
    }
}

async function wordsPart() {
    await typePage(1366, 900, 1);
    const none = async (i, text, n = 0) => {
        const at = await spot(i, text, n);
        await tapAt(at);
        await sleep(700);

        return { of: at?.of ?? 0, box: await box(), sel: await evaluate(`${HOST}.sel`), typing: await evaluate(`${HOST}.typing===null`), sent: (await ups()).length };
    };
    // two items say the same: the second one's words are the second one's field
    const twins = async () => [await field('blocks.1.props.items.0.title'), await field('blocks.1.props.items.1.title')];
    await typed(1, 'Xem thêm', 1);
    await selectAll();
    await send('Input.insertText', { text: 'Xem máy' });
    await sleep(100);
    await press('Enter');
    await over();
    await until('window.__ups.length>0', 'the second item sent', 20);
    await idle();
    const second = await twins();
    check('equal words of two items are typed each in its own field', second.join('|') === 'Xem thêm|Xem máy', { second });
    // one of the two is not on the page: which one is left is not certain
    await typePage(1366, 900, 1);
    const first = await spot(1, 'Xem thêm', 0);
    await evaluate(`(()=>{const d=(${FRAME}).contentDocument;const w=d.createTreeWalker(d.querySelector('[data-pb-i="1"]'),4);while(w.nextNode()){if(w.currentNode.data.trim()==='Xem thêm'){w.currentNode.data='';break}}return true})()`);
    const two = await none(1, 'Xem thêm');
    check('equal words of which the page draws not all open no text box: the block stays chosen, no field changes', first?.of === 2 && two.of === 1 && two.box === null && two.sel === 1 && two.typing && two.sent === 0
        && (await twins()).join('|') === 'Xem thêm|Xem thêm', two);

    await typePage(1366, 900, 4);
    const price = await none(4, 'Liên hệ');
    check('the words the theme says for a missing price open the price itself, though a label holds the same words; nothing is sent', price.box?.name === 'Giá (đồng)' && price.sel === 4 && price.sent === 0
        && await field('blocks.4.props.plans.0.cta_label') === 'Liên hệ', price);
    check('no mark of a field is left in the page', await evaluate(`!(${FRAME}).contentDocument.documentElement.outerHTML.includes(String.fromCharCode(0x2063))`));

    await typePage(1366, 900, 0);
    const quick = await spot(0, 'Giao đúng hẹn');
    for (const clickCount of [1, 2]) {
        for (const type of ['mousePressed', 'mouseReleased']) {
            await send('Input.dispatchMouseEvent', { type, x: quick.x, y: quick.y, button: 'left', clickCount });
        }
    }
    await until(`!!(${FRAME}).contentDocument.querySelector('.pbx-type')`, 'the text box of a double click', 20);
    await sleep(600);
    const dbl = await box();
    check('a double click opens the text it was on, and it stays open', dbl?.text === 'Giao đúng hẹn' && dbl.focus, dbl ?? {});
    await press('Escape');
    await over();

    await typePage(1366, 900, 1);
    await typed(1, 'Hàn TIG');
    const multi = await box();
    await selectAll();
    await send('Input.insertText', { text: 'Hàn TIG' });
    await press('Enter');
    await send('Input.insertText', { text: 'Hàn MIG' });
    await sleep(80);
    await evaluate(`(()=>{const d=(${FRAME}).contentDocument;const t=new DataTransfer();t.setData('text/plain',' <b>đậm</b>');t.setData('text/html','<b>đậm</b>');d.querySelector('.pbx-type').dispatchEvent(new ClipboardEvent('paste',{clipboardData:t,bubbles:true,cancelable:true}));return true})()`);
    await sleep(80);
    const tags = await evaluate(`(${FRAME}).contentDocument.querySelectorAll('.pbx-type b').length`);
    await shot('type-lines-1366');
    await click('#pb-sel-1');
    await over();
    await idle();
    check('a text of several lines keeps its lines, a paste comes in as plain words, and leaving it ends the typing',
        multi.multi === 'true' && tags === 0 && await field('blocks.1.props.items.1.text') === 'Hàn TIG\nHàn MIG <b>đậm</b>', { multi, tags, field: await field('blocks.1.props.items.1.text') });

    await typePage(1366, 900, 2);
    const folded = `(()=>{const d=(${FRAME}).contentDocument.querySelector('[data-pb-i="2"] details');return d?d.open:null})()`;
    const wasOpen = await evaluate(folded);
    await typed(2, 'Bao lâu có báo giá?');
    await selectAll();
    await send('Input.insertText', { text: 'Bao' });
    await send('Input.dispatchKeyEvent', { type: 'keyDown', key: ' ', code: 'Space', text: ' ', unmodifiedText: ' ', windowsVirtualKeyCode: 32, nativeVirtualKeyCode: 32 });
    await send('Input.dispatchKeyEvent', { type: 'keyUp', key: ' ', code: 'Space', windowsVirtualKeyCode: 32, nativeVirtualKeyCode: 32 });
    await send('Input.insertText', { text: 'lâu?' });
    await sleep(80);
    const q = { field: await field('blocks.2.props.items.0.q'), was: wasOpen, now: await evaluate(folded) };
    check('a space typed in a question is a space and folds nothing', q.field === 'Bao lâu?' && q.was === q.now, q);
    await press('Escape');
    await over();

    for (const [w, h] of [[1366, 900], [390, 844]]) {
        await typePage(w, h, 3);
        if (w < 1024) {
            await evaluate(`(()=>{const d=${HOST};d.closeDrawer?.();return true})()`);
            await sleep(300);
        }
        const card = await evaluate(`(()=>{const f=${FRAME};const d=f.contentDocument;const t=d.querySelector('[data-pb-i="3"] li :is(h3,h2,a,p)');if(!t)return null;t.scrollIntoView({block:'center',behavior:'instant'});const r=t.getBoundingClientRect();const fr=f.getBoundingClientRect();const k=fr.width/f.contentWindow.innerWidth;return {x:fr.x+(r.x+Math.min(r.width/2,40))*k,y:fr.y+(r.y+r.height/2)*k}})()`);
        if (!card) {
            check(`at ${w} the list has a card to press`, false);
            continue;
        }
        await tapAt(card);
        await until(`(${shown})(document.querySelector('[data-pb-pop]'))`, '«Nội dung lấy tự động»', 20);
        await sleep(200);
        const pop = await evaluate(`(()=>{const p=document.querySelector('[data-pb-pop]');const r=p.getBoundingClientRect();const x=p.querySelector('[data-pb-pop-x]').getBoundingClientRect();return {text:p.textContent.replace(/\s+/g,' ').trim(),name:p.getAttribute('aria-label'),focus:p.contains(document.activeElement),inside:r.left>=0&&r.right<=innerWidth&&r.top>=0&&r.bottom<=innerHeight,x:[x.width,x.height]}})()`);
        check(`at ${w} a card of a list the website fills says where it comes from, inside the screen, the focus in it`, pop.name === 'Nội dung lấy tự động' && pop.focus && pop.inside && await box() === null, pop);
        await shot(`type-source-${w}`);
        await axe(`type-source-${w}`, '[data-pb-pop]');
        await press('Escape');
        await until(`${HOST}.pop===null`, 'the note closing', 20);
        check(`at ${w} Escape closes the note only`, await evaluate(`${HOST}.open===true&&${HOST}.sel===3`));
        await tapAt(card);
        await until(`(${shown})(document.querySelector('[data-pb-pop]'))`, '«Nội dung lấy tự động» again', 20);
        await click('[data-pb-pop-source]');
        await sleep(500);
        const goes = await evaluate(`(()=>{const e=document.activeElement;return [...e.attributes].filter(a=>a.name.startsWith('wire:model')).map(a=>a.value).join()+'|'+((${shown})(e))})()`);
        check(`at ${w} «Đổi nguồn lấy bài» goes to the block's own field`, goes === 'blocks.3.props.taxonomy_key|true', { goes });
    }
}

async function panelsPart() {
    // The two panels and the page's frame on a page like a member's own (editor-builder-panel), each form of
    // the right panel in turn, at the default and the largest text size; the frame again after the editor
    // is drawn anew: a real Livewire answer that carries the editor's own markup
    const redraw = `(async()=>{
        const root=document.querySelector('.pb-center').closest('[wire\\\\:id]');const id=root.getAttribute('wire:id');
        const page=new DOMParser().parseFromString(await (await fetch(location.href)).text(),'text/html');
        const html=page.querySelector('[wire\\\\:id="'+id+'"]').outerHTML;
        const real=window.fetch;
        window.fetch=async(...a)=>{const r=await real(...a);if(!r.url.includes('/livewire'))return r;const j=await r.json();
            for(const c of j.components){if(JSON.parse(c.snapshot).memo.id===id)c.effects.html=html}
            return new Response(JSON.stringify(j),{status:200,headers:{'content-type':'application/json'}})};
        document.querySelector('.pb-scl').setAttribute('data-before','1');
        await window.Livewire.find(id).$refresh();
        await new Promise(r=>setTimeout(r,300));
        window.fetch=real;
        return !document.querySelector('.pb-scl').hasAttribute('data-before')})()`;
    const clip = `(()=>{const c=document.querySelector('.pb-center'),s=getComputedStyle(c);
        return {clip:Math.round(document.querySelector('.pb-clip').getBoundingClientRect().width),room:Math.round(c.clientWidth-parseFloat(s.paddingLeft)-parseFloat(s.paddingRight)),scale:c.style.getPropertyValue('--pb-s')}})()`;
    const panel = (side) => `(()=>{const p=document.querySelector('.pb-${side}'),b=p.getBoundingClientRect(),bad=[];
        for(const e of p.querySelectorAll('*')){
            const r=e.getBoundingClientRect(),s=getComputedStyle(e);
            if(!e.getClientRects().length||e.closest('.pb-vh,.sr-only,svg')||s.position==='absolute')continue;
            const what=(e.className&&typeof e.className==='string'?'.'+e.className.split(' ')[0]:e.tagName)+' «'+e.textContent.trim().slice(0,30)+'»';
            if(r.left<b.left-1||r.right>b.right+1)bad.push('outside '+what);
            // (the group card's one-line peek at what it holds is cut on the board as well)
            if(e.clientWidth>0&&e.scrollWidth>e.clientWidth+1&&!e.matches('input,textarea,select,.pb-lib__d--one,.pb-grp__s'))bad.push('wide '+what);
            if(${side === 'right'}&&s.textTransform==='uppercase'&&[...e.childNodes].some(n=>n.nodeType===3&&n.data.trim())&&!e.closest('.pb-grph'))bad.push('capitals '+what);
        }
        if(p.scrollWidth>p.clientWidth+1)bad.push('the panel itself');
        return [...new Set(bad)].slice(0,8)})()`;
    for (const [w, h, touch] of [[1536, 730, true], [1366, 768, false], [1024, 800, false], [390, 844, true]]) {
        for (const size of ['', 'xxl']) {
            await send('Emulation.setTouchEmulationEnabled', { enabled: touch, ...(touch ? { maxTouchPoints: 5 } : {}) });
            await open(w, h, { screen: 'editor-builder-panel', blocks: 8, size });
            const at = `${w}${size ? ' ' + size : ''}`;
            const before = await evaluate(clip);
            check(`panel ${at}: the frame fits its column`, before.clip > 0 && before.clip <= before.room + 1, before);
            check(`panel ${at}: the editor was drawn again`, await evaluate(redraw));
            const after = await evaluate(clip);
            check(`panel ${at}: the frame keeps its scale when the editor is drawn again`, after.clip === before.clip && after.scale === before.scale && after.scale !== '', after);
            await pb('tab = "outline"');
            const bad = [];
            for (let i = 0; i < 8; i++) {
                await pb(`sel = ${i}`);
                await sleep(120);
                bad.push(...(await evaluate(panel('right'))).map((x) => `${i}: ${x}`));
                const rows = await evaluate(`(()=>{const rows=[...document.querySelectorAll('.pb-rows .pb-row')];
                    return {cut:rows.map(r=>r.querySelector('.pb-row__b > span')).filter(n=>!(n.clientWidth>0&&n.scrollWidth<=n.clientWidth&&n.scrollHeight<=n.clientHeight+1)).map(n=>n.textContent),
                        acts:rows.map((r,k)=>r.querySelector('.pb-act').getClientRects().length?k:-1).filter(k=>k>=0),
                        under:(()=>{const r=rows[${i}],n=r.querySelector('.pb-row__b').getBoundingClientRect(),a=r.querySelector('.pb-act').getBoundingClientRect();return a.top>=n.bottom-1})()}})()`);
                if (rows.cut.length || rows.acts.join() !== String(i) || !rows.under) { bad.push(`row ${i}: ${JSON.stringify(rows)}`); }
            }
            bad.push(...(await evaluate(panel('left'))).map((x) => `left: ${x}`));
            check(`panel ${at}: nothing cut in the panels, whole names, buttons on the chosen row alone`, bad.length === 0, { bad: bad.slice(0, 12) });
            if (!size) { await pb('sel = 1'); await sleep(300); await shot(`panel-${w}`); }
        }
    }
    await send('Emulation.setTouchEmulationEnabled', { enabled: false });

    // the page in the frame: what floats or sticks over a visitor's page is not over the block being edited
    stage = 'panel-frame';
    await open(1366, 768, { screen: 'editor-builder-panel', blocks: 8 });
    const left = await evaluate(`(()=>{const f=${FRAME};const d=f.contentDocument;const w=f.contentWindow;const boxes=(q)=>[...d.querySelectorAll(q)].map(e=>e.getClientRects().length);
        const own=w.getComputedStyle(d.querySelector('.site-header')).position;const rich=d.createElement('header');rich.className='sf-header sf-header--sticky';d.body.append(rich);const richPos=w.getComputedStyle(rich).position;rich.remove();
        w.scrollTo({top:600,behavior:'instant'});const head=d.querySelector('.site-header').getBoundingClientRect();const out={contact:boxes('[data-fc-root]'),bar:boxes('.sf-fc-bar'),ghost:boxes('.sf-fc-ghost'),band:boxes('.sf-preview'),own,richPos,scrolled:w.scrollY,headBottom:Math.round(head.bottom)};w.scrollTo({top:0,behavior:'instant'});return out})()`);
    check('the frame leaves out the contact buttons, the phone bar and the preview band', [left.contact, left.bar, left.ghost, left.band].every((b) => b.length > 0 && b.every((n) => n === 0)), left);
    check('the website\'s header scrolls away with the page in the frame', left.own !== 'sticky' && left.richPos !== 'sticky' && left.scrolled > 100 && left.headBottom <= 0, left);
    for (const device of ['desktop', 'phone']) {
        await setDevice(device);
        await sleep(500);
        await pb('sel = 0');
        await sleep(300);
        const ringed = await evaluate(`(()=>{const f=${FRAME};const d=f.contentDocument;const box=(q)=>d.querySelector(q).getBoundingClientRect();const a=box('[data-pb-i="0"]'),b=box('[data-pb-i="1"]'),r=box('.pbx-pick[data-i="0"]');return {overlap:Math.round(a.bottom-b.top),ringEnd:Math.round(r.bottom*10)/10,nextTop:Math.round(b.top*10)/10,pressed:d.querySelector('.pbx-pick[data-i="0"]').getAttribute('aria-pressed'),h:Math.round(r.height)}})()`);
        check(`the ring of a block ends where the figures drawn over it begin (${device})`, ringed.overlap > 0 && ringed.pressed === 'true' && ringed.h >= 44 && ringed.ringEnd <= ringed.nextTop + 1, ringed);
    }
    await setDevice('desktop');

    // a colour set under the mouse, then under the keyboard's focus, shows on the chosen block of the page
    // and goes again when it is left (board 27); the editor is not asked
    stage = 'panel-colour-set';
    await open(1366, 768, { screen: 'editor-builder-panel', blocks: 8 });
    await pb('sel = 1');
    await until(`(${shown})(document.querySelector('#pb-itab-look-1'))`, 'the block\'s tabs');
    await click('#pb-itab-look-1');
    await sleep(300);
    const card = (set) => `[data-pb-look="1"][data-pb-set="${set}"]`;
    const wears = `(()=>{const e=${FRAME}.contentDocument.querySelector('[data-pb-i="1"]');return ['light','soft','brand','dark'].filter(s=>e.classList.contains('sf-s--sch-'+s)).join()})()`;
    const rest = await evaluate(wears);
    await evaluate(watchCalls);
    const over = await center(card('dark'));
    await send('Input.dispatchMouseEvent', { type: 'mouseMoved', x: over.x, y: over.y });
    await sleep(300);
    const hovered = await evaluate(wears);
    await shot('colour-set-hover');
    await send('Input.dispatchMouseEvent', { type: 'mouseMoved', x: 2, y: 2 });
    await sleep(300);
    const left2 = await evaluate(wears);
    check('a colour set under the mouse shows on the chosen block, and leaving restores it', hovered === 'dark' && left2 === rest && (await calls()).length === 0, { rest, hovered, left: left2 });
    await evaluate(`(()=>{document.querySelector(${JSON.stringify(card('soft'))}).focus();return true})()`);
    await press('Tab');
    await press('Tab', true);
    await sleep(300);
    const focused = await evaluate(wears);
    await evaluate(`(()=>{document.activeElement.blur();return true})()`);
    await sleep(300);
    const blurred = await evaluate(wears);
    check('the keyboard\'s focus on a colour set shows it, and leaving restores it', focused === 'soft' && blurred === rest && (await calls()).length === 0, { rest, focused, blurred });

    // a block without a wrapper of its own gets one while a set is tried, and is back in its place when it ends:
    // the same box, parent and neighbour, the page scrolled where it was
    await open(1366, 768, { screen: 'editor-add', blocks: 8 });
    const plain = 2;
    check('the page band has no wrapper of its own', await evaluate(`!${FRAME}.contentDocument.querySelector('[data-pb-i="${plain}"]').classList.contains('sf-s')`));
    const tile = `[data-pb-look="${plain}"][data-pb-set="dark"]`;
    const away = () => send('Input.dispatchMouseEvent', { type: 'mouseMoved', x: 2, y: 2 });
    const point = async () => {
        const p = await center(tile);
        await send('Input.dispatchMouseEvent', { type: 'mouseMoved', x: p.x, y: p.y });
        await sleep(300);
    };
    const stands = `(()=>{const f=${FRAME},w=f.contentWindow,e=f.contentDocument.querySelector('[data-pb-i="${plain}"]'),r=e.getBoundingClientRect();const name=(x)=>x?x.tagName+'.'+x.className:null;return {rect:[r.x,r.y,r.width,r.height].map(v=>Math.round(v*10)/10),self:name(e),room:e.style.marginTop,parent:name(e.parentElement),next:name(e.nextElementSibling),kids:e.parentElement.children.length,scroll:[w.scrollX,w.scrollY]}})()`;
    const dressed = `${FRAME}.contentDocument.querySelector('[data-pb-i="${plain}"]').classList.contains('sf-s--sch-dark')`;
    await pb(`sel = ${plain}`);
    await until(`(${shown})(document.querySelector('#pb-itab-look-${plain}'))`, 'the tabs of the block without a wrapper');
    await click(`#pb-itab-look-${plain}`);
    await until(`(${shown})(document.querySelector('${tile}'))`, 'the colour sets of the block without a wrapper');
    await away();
    await sleep(400);
    const before = await evaluate(stands);
    await point();
    const tried = await evaluate(stands);
    const worn = await evaluate(dressed);
    await away();
    await sleep(300);
    const after = await evaluate(stands);
    check('a set tried on a block without a wrapper leaves it exactly where it stood', worn && tried.rect.join() === before.rect.join() && JSON.stringify(after) === JSON.stringify(before), { before, tried, after });

    // the same with the block's top scrolled past, in a browser that does not hold the page still by itself
    // (Safari has no scroll anchoring): the page does not creep, however often a set is tried
    const scrolled = `${FRAME}.contentWindow.scrollY`;
    await evaluate(`(()=>{const f=${FRAME},d=f.contentDocument;d.documentElement.style.overflowAnchor='none';d.body.style.overflowAnchor='none';const r=d.querySelector('[data-pb-i="${plain}"]').getBoundingClientRect();f.contentWindow.scrollTo({top:f.contentWindow.scrollY+r.top+r.height/2,behavior:'instant'});return true})()`);
    await sleep(300);
    const still = [await evaluate(scrolled)];
    let on = 0;
    for (let k = 0; k < 2; k++) {
        await point();
        on += (await evaluate(dressed)) ? 1 : 0;
        still.push(await evaluate(scrolled));
        await away();
        await sleep(300);
        still.push(await evaluate(scrolled));
    }
    check('a set tried on a block scrolled partly past does not move the page', on === 2 && still[0] > 0 && still.every((y) => y === still[0]), { on, still });

    // pressed: every frame drawn from the press until the next page is on screen shows the pressed set, also
    // once the pointer has left. The static copy changes no colour, so the block's own field is changed with
    // the press, as the editor does, and the page that then comes in ends the watch
    await point();
    await evaluate(`(()=>{const f=${FRAME};window.__old=0;window.__drawn=0;window.__next=false;const tick=()=>{if(${FRAME}!==f){window.__next=true;return}window.__drawn++;if(!f.contentDocument.querySelector('[data-pb-i="${plain}"]').classList.contains('sf-s--sch-dark'))window.__old++;requestAnimationFrame(tick)};document.querySelector('${tile}').addEventListener('click',()=>{const h=document.querySelector('[data-pb-host]');Alpine.$data(h).$wire.$set('blocks.${plain}.props.scheme','dark');requestAnimationFrame(tick)},{once:true});return true})()`);
    const spot2 = await center(tile);
    for (const type of ['mousePressed', 'mouseReleased']) {
        await send('Input.dispatchMouseEvent', { type, x: spot2.x, y: spot2.y, button: 'left', clickCount: 1 });
    }
    await away();
    await until('window.__next', 'the page drawn after the press');
    const seen = await evaluate('({old:window.__old,drawn:window.__drawn})');
    check('a pressed colour set never gives way to the old one before the new page is in', seen.old === 0 && seen.drawn > 0, seen);
}

async function addingPart() {
    // adding on the page itself (board 27, .pb3-addbtn and .pb3-bgchip): the second button, a plan's line, an empty
    // picture's place, a banner's picture. The saved page is answered whatever is added, so what a press does is
    // read off the updates and calls sent
    // (several new fields of one block go as the block's props whole)
    const wroteTo = async (i, name) => (await ups()).map((u) => u[`blocks.${i}.props`] ?? Object.fromEntries(Object.entries(u).filter(([k]) => k.startsWith(`blocks.${i}.props.`)).map(([k, v]) => [k.slice(`blocks.${i}.props.`.length), v]))).filter((p) => name in p);
    const adds = () => evaluate(`(()=>{const f=${FRAME};const w=f.contentWindow;const d=f.contentDocument;const s=${HOST}.scale;const words=[];const t=d.createTreeWalker(d.body,4);while(t.nextNode()){const n=t.currentNode;if(!n.data.trim()||n.parentElement.closest('.pbx,script,style,.sr-only,.sf-member__photo,.sf-quote__avatar')||w.getComputedStyle(n.parentElement).visibility==='hidden')continue;const r=d.createRange();r.selectNodeContents(n);words.push(...[...r.getClientRects()].filter(q=>q.width>1&&q.height>1))}return [...d.querySelectorAll('.pbx-add')].filter(b=>!b.hidden).map(b=>{const r=b.getBoundingClientRect();const hit=words.find(q=>Math.min(q.right,r.right)-Math.max(q.left,r.left)>1&&Math.min(q.bottom,r.bottom)-Math.max(q.top,r.top)>1);const ink=w.getComputedStyle(b).color;return {path:b.dataset.path,ink,name:b.textContent||b.title,said:b.getAttribute('aria-label'),w:Math.round(r.width*s),h:Math.round(r.height*s),x:Math.round(r.left*s),y:Math.round(r.top*s),inside:r.left>=-1&&r.right<=d.documentElement.clientWidth+1,over:!!hit}})})()`);
    // the first block's second button in the page answered, when the blocks sent have one: after the first, its
    // words marked as the server marks them (WordMarks)
    const markOf = (path) => `\u2063${Buffer.from(path).toString('hex').replace(/./g, (c) => String.fromCharCode(0xfe00 + Number.parseInt(c, 16)))}\u2063`;
    let drawnLate = 0;
    page.on(async (m) => {
        if (m.method !== 'Fetch.requestPaused' || m.params.responseStatusCode === undefined || !m.params.request.url.includes('/builder-preview')) {
            return;
        }
        const { requestId } = m.params;
        try {
            const { body, base64Encoded } = await send('Fetch.getResponseBody', { requestId });
            let html = Buffer.from(body, base64Encoded ? 'base64' : 'utf8').toString('utf8');
            if (await evaluate(`!!${HOST}.blocksNow()[0]?.props?.cta2_label`)) {
                await sleep(drawnLate);
                html = html.replace(/<a class="hero__cta"[^>]*>[^<]*<\/a>/, (a) => `${a}<a class="hero__cta hero__cta--secondary" href="/lien-he">Nút phụ${markOf('cta2_label')}</a>`);
            }
            await send('Fetch.fulfillRequest', { requestId, responseCode: 200, responseHeaders: [{ name: 'Content-Type', value: 'text/html; charset=utf-8' }], body: Buffer.from(html).toString('base64') });
        } catch {
            // the page it was for is gone
        }
    });
    const addAt = (path) => evaluate(`(()=>{const f=${FRAME};const b=f.contentDocument.querySelector('.pbx-add[data-path="${path}"]');b.scrollIntoView({block:'center',behavior:'instant'});const r=b.getBoundingClientRect();const o=f.getBoundingClientRect();const s=o.width/f.contentWindow.innerWidth;return {x:o.x+(r.x+r.width/2)*s,y:o.y+(r.y+r.height/2)*s}})()`);
    const addOn = async (i) => {
        await evaluate(`(()=>{const h=${HOST};if(h.sel!==${i})h.pick(${i});return true})()`);
        await until(`${HOST}.sel===${i}`, `block ${i} chosen`);
        await idle();
        await sleep(500);

        return adds();
    };
    const OFFERS = [
        [0, 'a banner', { image_url: 'Thêm ảnh nền', cta2_label: 'Thêm nút phụ' }],
        [1, 'a slider', { 'slides.0.image_url': 'Đổi ảnh 1', 'slides.0.cta_label': 'Thêm nút', 'slides.0.cta2_label': 'Thêm nút phụ' }],
        [2, 'a page band', { image_url: 'Thêm ảnh nền' }],
        [3, 'an empty picture’s place', { image_url: 'Bấm để sửa ảnh' }],
        [4, 'people without a photo', { 'members.0.photo': 'Bấm để thêm ảnh', 'members.1.photo': 'Bấm để thêm ảnh' }],
        [5, 'a quote without a portrait', { 'items.0.avatar': 'Bấm để thêm ảnh đại diện' }],
        [6, 'plans', { 'plans.0.features': 'Thêm hạng mục', 'plans.1.features': 'Thêm hạng mục' }],
        [7, 'a block hidden from visitors', {}],
    ];
    // on a phone the page may be shown at a computer's width too: a third of its size, its buttons at theirs
    for (const [w, h, device] of [[390, 844, 'phone'], [390, 844, 'desktop'], [1366, 900, 'desktop']]) {
        await open(w, h, { screen: 'editor-add', blocks: 8 });
        await setDevice(device);
        await idle();
        await sleep(400);
        await evaluate(watchCalls);
        await evaluate(watchUpdates);
        stage = `add-${w}-${device}`;
        for (const [i, what, want] of OFFERS) {
            const got = await addOn(i);
            check(`at ${w} (${device}) ${what}: what can be added stands on the page, inside it, over none of its words`, JSON.stringify(Object.fromEntries(got.map((a) => [a.path, a.name]))) === JSON.stringify(want) && got.every((a) => a.inside && !a.over && a.w >= 24 && a.h >= 24)
                && got.every((a, n) => got.every((b, m) => m <= n || Math.max(b.x - a.x - a.w, a.x - b.x - b.w, b.y - a.y - a.h, a.y - b.y - b.h) >= 5)), { got });
            await shot(`add-${i}-${w}-${device}`);
        }
        const said = [...await addOn(4), ...await addOn(5), ...await addOn(6)].map((a) => a.said);
        check(`at ${w} where several say the same, the name read out says whose it is`, JSON.stringify(said) === JSON.stringify(['Bấm để thêm ảnh: Nguyễn Lan', 'Bấm để thêm ảnh: Trần Minh', 'Bấm để thêm ảnh đại diện: Anh Hải', 'Thêm hạng mục: Gói lẻ', 'Thêm hạng mục: Gói lô']), { said });
        const ink = await evaluate(`(()=>{const f=${FRAME};const h=f.contentDocument.querySelector('[data-pb-i="0"] h1, [data-pb-i="0"] h2');return f.contentWindow.getComputedStyle(h).color})()`);
        check(`at ${w} the button on a banner is written in the ink of the banner’s words`, (await addOn(0)).find((a) => a.path === 'cta2_label')?.ink === ink, { ink });
        await addOn(1);
        await evaluate(`(${FRAME}).contentDocument.querySelector('.pbx-sl-next').click()`);
        await sleep(300);
        check(`at ${w} the next slide has its own`, (await adds()).map((a) => `${a.path}=${a.name}`).join() === 'slides.1.image_url=Đổi ảnh 2,slides.1.cta2_label=Thêm nút phụ', { got: await adds() });

        // a picture: the library of that field, nothing written
        for (const [i, path] of [[3, 'image_url'], [0, 'image_url']]) {
            await addOn(i);
            await evaluate('(()=>{window.__calls.length=0;return true})()');
            await tapAt(await addAt(path));
            await sleep(600);
            const asked = (await calls()).filter(([m]) => m === 'openBlockImagePicker');
            check(`at ${w} a press on block ${i}’s picture opens the library for that field, once`, asked.length === 1 && asked[0][1][0] === `${i}.props.${path}`, { asked });
        }

        // from the press to typing: the page answered next has the new button, as the website draws it; its first
        // words are chosen, so typing takes their place. The panel's field has the focus when that page
        // comes: it keeps it
        await send('Fetch.enable', { patterns: [{ urlPattern: '*/builder-preview*', requestStage: 'Response' }] });
        drawnLate = 0;
        await open(w, h, { screen: 'editor-add', blocks: 8 });
        await addOn(0);
        await tapAt(await addAt('cta2_label'));
        await until(`!!(${FRAME}).contentDocument.querySelector('.pbx-type')`, 'typing at the words added', 40);
        const begun = await box();
        const chosenWords = await evaluate(`String((${FRAME}).contentDocument.getSelection())`);
        check(`at ${w} (${device}) typing starts at the words just added, all of them chosen`, begun.text === 'Nút phụ' && begun.focus && chosenWords === 'Nút phụ', { begun, chosenWords });
        await shot(`add-typing-${w}`);
        await press('Escape');
        await over();
        if (device !== 'desktop' || w > 1023) {
            // a second button with no address, its words emptied: its control goes, the words' field has the focus
            await open(w, h, { screen: 'editor-add', blocks: 8 });
            await addOn(0);
            await tapAt(await addAt('cta2_label'));
            await until(`!!(${FRAME}).contentDocument.querySelector('.pbx-type')`, 'typing at the words added', 40);
            // its address taken away between two typings: a block that changes under an open text box is left alone
            await press('Escape');
            await over();
            await evaluate(`(()=>{const w=${HOST}.$wire;w.$set('blocks.0.props.cta2_url','',false);w.$set('blocks.0.props.cta2_url_do',{},false);return true})()`);
            await sleep(400);
            await tapAt(await spot(0, 'Nút phụ'));
            await until(`!!(${FRAME}).contentDocument.querySelector('.pbx-type')`, 'typing at the same words again', 40);
            await selectAll();
            await press('Backspace');
            await sleep(100);
            await press2((await barIn()).buttons[0]);
            await until(`!(${FRAME}).contentDocument.querySelector('.pbx-type')`, 'the typing to end', 20);
            await sleep(900);
            const emptied = await evaluate(`(()=>{const a=document.activeElement;return {on:a?.getAttribute('wire:model')??a?.className,seen:(${shown})(a),value:a?.value,control:(${shown})(document.querySelector('[data-pb-btn="0.props.cta2_url"]'))}})()`);
            check(`at ${w} «Liên kết tới…» on a second button left with no words and no address goes to its words' field`, emptied.on === 'blocks.0.props.cta2_label' && emptied.seen && emptied.value === '' && !emptied.control, emptied);
        }
        if (w > 1023) {
            drawnLate = 1200;
            await open(w, h, { screen: 'editor-add', blocks: 8 });
            await addOn(0);
            await tapAt(await addAt('cta2_label'));
            await until(`${HOST}.loading!==null`, 'the page with the button on its way', 20);
            await evaluate(`(()=>{document.querySelector('#pb-right input[type="text"]').focus();return true})()`);
            await idle();
            await sleep(500);
            const kept = await evaluate(`(()=>({panel:!!document.activeElement.closest('#pb-right'),typing:!!(${FRAME}).contentDocument.querySelector('.pbx-type'),drawn:(${FRAME}).contentDocument.querySelectorAll('.hero__cta').length}))()`);
            check(`at ${w} a member who went to a field of the panel meanwhile stays there`, kept.panel && !kept.typing && kept.drawn === 2, kept);
        }
        await send('Fetch.disable');
        await open(w, h, { screen: 'editor-add', blocks: 8 });
        await addOn(0);

        // the keyboard: from the block's own button to each one, Escape back, Enter presses
        await evaluate(watchUpdates);
        await evaluate(`(()=>{const f=${FRAME};f.focus();f.contentDocument.querySelector('.pbx-pick[data-i="0"]').focus();return true})()`);
        const at = () => evaluate(`(()=>{const e=(${FRAME}).contentDocument.activeElement;const s=(${FRAME}).contentWindow.getComputedStyle(e);return {path:e.dataset.path??e.className,ring:s.outlineStyle!=='none'&&parseFloat(s.outlineWidth)>=2}})()`);
        await press('Tab');
        const first = await at();
        await press('Tab');
        const second = await at();
        await shot(`add-focus-${w}`);
        await press('Escape');
        const backAt = await at();
        await press('Tab');
        await press('Tab');
        await press('Enter');
        await press('Enter');
        await sleep(700);
        const wrote = await wroteTo(0, 'cta2_label');
        check(`at ${w} the keyboard reaches each one after its block, with a ring; Escape goes back; two presses write once`, first.path === 'image_url' && first.ring && second.path === 'cta2_label' && second.ring && backAt.path === 'pbx-pick' && await evaluate(`${HOST}.sel===0`)
            && wrote.length === 1 && wrote[0].cta2_label === 'Nút phụ' && wrote[0].cta2_url === '/lien-he', { first, second, backAt, wrote });

        await open(w, h, { screen: 'editor-add', blocks: 8 });
        await evaluate(watchUpdates);
        await addOn(6);
        const plan = await addAt('plans.0.features');
        await tapAt(plan);
        await tapAt(plan);
        await sleep(700);
        const lined = await wroteTo(6, 'plans.0.features');
        check(`at ${w} two quick presses on a plan’s «Thêm hạng mục» add one line after the last`, lined.length === 1 && lined[0]['plans.0.features'] === 'Một chi tiết\nBáo giá trong ngày\nHạng mục mới', { lined });
    }
}

async function rowsPart() {
    // «Bố cục»: the row below the chosen one moves up when it is chosen, and its buttons then lie under the pointer
    stage = 'double-click';
    await open(1366, 900, { screen: 'editor-builder-panel', blocks: 8 });
    await evaluate(watchCalls);
    await pb('tab = "outline"');
    const mouse = async (p, clickCount) => {
        for (const type of ['mousePressed', 'mouseReleased']) {
            await send('Input.dispatchMouseEvent', { type, x: p.x, y: p.y, button: 'left', clickCount });
        }
    };
    const landed = [];
    for (const name of ['dup', 'del']) {
        await pb('sel = 0');
        await sleep(200);
        const p = await evaluate(`(()=>{const row=document.querySelector('[data-pb-pick="5"]').getBoundingClientRect();const b=document.querySelector('[data-pb-${name}="0"]').getBoundingClientRect();return {x:b.x+b.width/2,y:row.y+row.height/2}})()`);
        await send('Input.dispatchMouseEvent', { type: 'mouseMoved', x: p.x, y: p.y });
        await mouse(p, 1);
        await sleep(120);
        const under = await evaluate(`document.elementFromPoint(${p.x},${p.y})?.closest('button')?.getAttribute('data-pb-${name}') ?? null`);
        await mouse(p, 2);
        await sleep(400);
        landed.push({ name, under, sel: await evaluate(`${HOST}.sel`), sent: await calls() });
    }
    check('a double-click on a row chooses it and presses none of the buttons that came under the pointer', landed.every((l) => l.under === '5' && l.sel === 5 && l.sent.length === 0), { landed });
    // one press on a button of the row straight after choosing it: heard
    await pb('sel = 0');
    await sleep(200);
    const nameAt = await evaluate(`(()=>{const r=document.querySelector('[data-pb-pick="3"]').getBoundingClientRect();return {x:r.x+30,y:r.y+r.height/2}})()`);
    await send('Input.dispatchMouseEvent', { type: 'mouseMoved', x: nameAt.x, y: nameAt.y });
    const pressedAt = Date.now();
    await mouse(nameAt, 1);
    await until(`(${shown})(document.querySelector('[data-pb-dup="3"]'))`, 'the buttons of the chosen row');
    await click('[data-pb-dup="3"]');
    const soon = Date.now() - pressedAt;
    await sleep(500);
    const heard = (await calls()).filter((c) => c[0] === 'duplicateBlock');
    check('one press on a button straight after choosing its row is heard', heard.length === 1 && heard[0][1][0] === 3, { heard, ms: soon });
}

// The parts, in order. None needs another to have run: each opens its own pages, and starts with the device the
// builder keeps in the browser as named here
const PARTS = {
    layout: [layoutPart, 'desktop'],
    page: [pagePart, 'phone'],
    steps: [stepsPart, 'desktop'],
    speed: [speedPart, 'desktop'],
    blocks: [blocksPart, 'desktop'],
    drag: [dragPart, 'desktop'],
    templates: [templatesPart, 'desktop'],
    typing: [typingPart, 'desktop'],
    bar: [barPart, 'desktop'],
    words: [wordsPart, 'desktop'],
    panels: [panelsPart, 'desktop'],
    adding: [addingPart, 'desktop'],
    rows: [rowsPart, 'desktop'],
};
try {
    for (const name of only) {
        const [run, device] = PARTS[name];
        part = name;
        await send('Page.navigate', { url: EDITOR });
        await until('document.readyState === "complete"', 'the editor page');
        await evaluate(`(()=>{localStorage.setItem('bswebsaas:pb:device', ${JSON.stringify(device)});return true})()`);
        await run();
    }
} catch (e) {
    console.error(`could not finish (${part}): ${e.message}`);
    results.error = e.message;
    failed = true;
} finally {
    // the static copy answers Livewire with nothing and has no shared block list: those are the copy's,
    // not the builder's
    part = 'all';
    results.console = results.console.filter((c) => !/sharedBlockChoices|livewire\/update/.test(c.text));
    check('console clean', results.console.length === 0, { messages: results.console.slice(0, 10) });
    writeFileSync(join(out, 'results.json'), JSON.stringify(results, null, 2));
    await cleanUp();
}
for (const name of [...only, 'all']) {
    const mine = results.checks.filter((c) => c.part === name);
    console.log(`${name === 'all' ? 'whole run' : name}: ${mine.filter((c) => c.ok).length}/${mine.length}`);
}
console.log(`${results.checks.filter((c) => c.ok).length}/${results.checks.length} checks passed · ${out}/results.json`);
process.exit(failed ? 1 : 0);
