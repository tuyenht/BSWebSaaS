#!/usr/bin/env node
/*
 * Static server for the admin-preview screenshots. Serves the rendered admin HTML
 * (storage/app/admin-preview/*.html) with its real assets so a headless browser can shoot it:
 *   /screens/<name>.html  → storage/app/admin-preview/<name>.html (preview host rewritten to relative)
 *   /livewire-<hash>/*    → the installed livewire dist, so Alpine/Livewire boot (tabs, modal work)
 *   POST /livewire/update → each component sent back as it came, with no effects (no back end behind
 *                            this static copy): nothing redraws, and a script awaiting the call goes on;
 *                            a call that changes a page's blocks counts one change (layoutVersion + 1),
 *                            as the editor does, so the builder's «Hoàn tác» sees a step; a template
 *                            sent without an answer onto a page that has blocks comes back with the
 *                            editor's question (applyPageTemplate's `ask`) and changes nothing
 *   POST …/builder-preview → the builder frame's page saved by the render (editor-builder-frame.html),
 *                            carrying the nonce the form sent, so the full-screen builder draws its page
 *   everything else       → public/ (the built assets live under public/build)
 *
 * Not shipped to any environment — a local dev helper driven by run.sh. Port via PORT (default 8098).
 */
import { createServer } from 'node:http';
import { existsSync } from 'node:fs';
import { readFile } from 'node:fs/promises';
import { dirname, extname, join, normalize, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const repo = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const SCREENS = process.env.ADMIN_PREVIEW_DIR || join(repo, 'storage/app/admin-preview');
const PUBLIC = join(repo, 'public');
const LIVEWIRE_DIST = process.env.LIVEWIRE_DIST || join(repo, 'vendor/livewire/livewire/dist'); // a worktree without vendor/ names another tree's
const HOST_TOKEN = 'preview.platform.test';
const PORT = Number(process.env.PORT || 8098);
const TYPES = { '.html': 'text/html; charset=utf-8', '.css': 'text/css', '.js': 'text/javascript', '.mjs': 'text/javascript', '.svg': 'image/svg+xml', '.png': 'image/png', '.jpg': 'image/jpeg', '.jpeg': 'image/jpeg', '.webp': 'image/webp', '.woff2': 'font/woff2', '.woff': 'font/woff', '.ico': 'image/x-icon', '.json': 'application/json', '.map': 'application/json' };

// Livewire prints its <script> and its styles (which hide wire:loading parts until a request runs)
// only once per app instance; a multi-page render leaves them on the first page only. Borrow the
// dashboard's for any page that lacks them, so Alpine boots and loading parts stay hidden everywhere.
const CHANGES = new Set(['addBlock', 'duplicateBlock', 'moveUp', 'moveDown', 'removeBlock', 'insertBlockPreset', 'applyPageTemplate']);
// a snapshot's value, Livewire's [value, meta] pair for an array
const plain = (v) => (Array.isArray(v) && v.length === 2 && v[1] !== null && typeof v[1] === 'object' && !Array.isArray(v[1]) && 's' in v[1] ? v[0] : v);
// applyPageTemplate(key) with no answer on a page that has blocks: the editor's question, as AppliesPageTemplates
// asks it, with the layout's version to answer on (the static copy holds no template, so it names the key and
// three blocks); an answer goes through whatever version it names
function asked(c, x) {
    if (x.method !== 'applyPageTemplate' || (x.params?.[1] ?? null) !== null) {
        return null;
    }
    try {
        const data = JSON.parse(c.snapshot).data ?? {};
        const blocks = plain(data.blocks);
        const n = Array.isArray(blocks) ? blocks.length : 0;
        const title = String(plain(data.title) ?? '').trim();

        const v = Number(plain(data.layoutVersion) ?? 0);

        return n > 0 ? { ask: { n, m: 3, name: String(x.params?.[0] ?? ''), page: title, v: Number.isInteger(v) ? v : 0 } } : null;
    } catch {
        return null;
    }
}
// a field of a block sent with the update (wire:model, `blocks.0.props.heading`) is kept, as the editor keeps it
function kept(data, updates) {
    let changed = false;
    for (const [path, value] of Object.entries(updates ?? {})) {
        const keys = path.split('.');
        const last = keys.pop();
        const box = keys[0] === 'blocks' ? keys.reduce((v, k) => (v !== null && typeof v === 'object' && Object.hasOwn(v, k) ? plain(v[k]) : null), data) : null;
        if (box !== null && typeof box === 'object' && box[last] !== value) {
            box[last] = value;
            changed = true;
        }
    }

    return changed;
}
function counted(c) {
    try {
        const snap = JSON.parse(c.snapshot);
        const called = (c.calls ?? []).some((x) => CHANGES.has(x.method) && asked(c, x) === null);
        if (!kept(snap.data ?? {}, c.updates) && !called) {
            return c.snapshot;
        }
        if (Number.isInteger(snap.data?.layoutVersion)) {
            snap.data.layoutVersion++;
            // no editor here makes the change asked for: the first block carries it, as a step of «Hoàn tác»
            // is taken only of a layout that differs from the one before
            const first = called ? plain(plain(snap.data.blocks)?.[0]) : null;
            if (first !== null && typeof first === 'object') {
                first.changed = snap.data.layoutVersion;
            }

            return JSON.stringify(snap);
        }
    } catch {
        // not a snapshot this copy knows: back as it came
    }

    return c.snapshot;
}

async function livewireTag(pattern) {
    try {
        const dashboard = await readFile(join(SCREENS, 'dashboard.html'), 'utf8');
        return (dashboard.match(pattern) || [''])[0]
            .replace(new RegExp(`https?://${HOST_TOKEN}/`, 'g'), '/');
    } catch {
        return '';
    }
}
const LIVEWIRE_SCRIPT = /<script src="https?:\/\/[^"]*\/livewire-[^>]*><\/script>/;
const LIVEWIRE_STYLES = /<!-- Livewire Styles --><style[^>]*>[\s\S]*?<\/style>/;

const send = (res, code, type, body) => { res.writeHead(code, { 'content-type': type }); res.end(body); };
// The preview host made relative, also where a script reads it with its slashes escaped (http:\/\/…\/,
// or http:\\\/… inside @js's JSON.parse('…')): the slash after the host keeps its own escaping.
const unhost = (html) => html.replace(new RegExp(`https?:(?:\\\\*/){2}${HOST_TOKEN.replaceAll('.', '\\.')}(\\\\*/)`, 'g'), '$1');

createServer(async (req, res) => {
    const url = new URL(req.url, 'http://localhost');
    try {
        if (req.method === 'POST' && url.pathname.endsWith('/builder-preview')) {
            let body = '';
            for await (const chunk of req) {
                body += chunk;
            }
            const nonce = (body.match(/name="nonce"\r\n\r\n([0-9a-f]{32})\r\n/) ?? [])[1] ?? '';
            // a page of its own for an entry that has one (editor-builder-frame-{ulid}.html), else the editor's
            const ulid = (url.pathname.match(/\/content\/([0-9A-Za-z]{26})\/builder-preview$/) ?? [])[1];
            const own = ulid ? join(SCREENS, `editor-builder-frame-${ulid}.html`) : null;
            const page = (await readFile(own && existsSync(own) ? own : join(SCREENS, 'editor-builder-frame.html'), 'utf8')).replaceAll('0'.repeat(32), nonce);

            return send(res, 200, TYPES['.html'], unhost(page));
        }
        if (req.method === 'POST') {
            let body = '';
            for await (const chunk of req) {
                body += chunk;
            }
            let sent = [];
            try {
                sent = JSON.parse(body).components ?? [];
            } catch {
                sent = [];
            }
            const components = sent.map((c) => ({ snapshot: counted(c), effects: { returns: (c.calls ?? []).map((x) => asked(c, x) ?? (x.method === 'applyPageTemplate' ? { at: 0 } : null)) } }));

            return send(res, 200, TYPES['.json'], JSON.stringify({ components, assets: [] }));
        }
        if (url.pathname.startsWith('/screens/')) {
            let html = unhost(await readFile(join(SCREENS, normalize(url.pathname.slice('/screens/'.length))), 'utf8'));
            if (!html.includes('/livewire.js') && !/\/livewire-[0-9a-f]+\//.test(html)) {
                html = html.replace('</body>', `${await livewireTag(LIVEWIRE_SCRIPT)}\n</body>`);
            }
            if (!html.includes('<!-- Livewire Styles -->')) {
                html = html.replace('</head>', `${await livewireTag(LIVEWIRE_STYLES)}\n</head>`);
            }
            return send(res, 200, TYPES['.html'], html);
        }
        const livewire = url.pathname.match(/^\/livewire-[0-9a-f]+\/(.+)$/);
        const file = livewire ? join(LIVEWIRE_DIST, normalize(livewire[1])) : join(PUBLIC, normalize(url.pathname));
        return send(res, 200, TYPES[extname(file)] || 'application/octet-stream', await readFile(file));
    } catch {
        return send(res, 404, 'text/plain', 'not found');
    }
}).listen(PORT, '127.0.0.1', () => console.log(`admin-preview server on http://127.0.0.1:${PORT}`));
