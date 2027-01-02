// Admin entry bundle. The only heavyweight admin feature is the DAM uploader (Uppy), so it is
// lazy-loaded as a separate chunk and mounted ONLY on the media library page — every other admin
// page ships none of it. Re-runs on each Livewire SPA navigation (`livewire:navigated` fires on the
// initial page load too), tearing down a leftover instance from a previous visit first.

// Branded confirm dialog (SweetAlert2) replacing the native window.confirm — registers the
// $bsConfirm Alpine magic + window.bsConfirm; SweetAlert2 itself lazy-loads on first use.
import './sweet-confirm.js';

// Branded success toast (SweetAlert2 toast mode) — registers $bsToast + a DOM listener for the
// `bs-toast` event Livewire dispatches after an action. Lazy-loads SweetAlert2 on first use.
import './sweet-toast.js';

// The approval-workflow screen's staged picks and switches (Alpine.data 'workflowSettings').
import './admin-workflow-settings.js';

// The shared admin tree: collapse, the one drag rule and the keyboard moves (Alpine.data 'bsTree').
import './admin-tree.js';

// The Trang list's page tree: dragging a page by its grip and «Chuyển đến…» (Alpine.data 'bsPageMove').
import './admin-page-tree.js';

// The shared "Hiện thế nào trên Google" part: length meters + Google preview (Alpine.data 'bsSeoFields').
import './admin-seo-fields.js';

// The one lazy loader for screen-only Alpine parts too big for this file (the Chuyên mục screen…).
import './admin-lazy.js';

// The shared name-column rule of table-style lists (window.bsListFold): side columns fold under the name.
import './admin-list-fold.js';
import './admin-list-tools.js';

// A shared list's states (Alpine.data 'bsListState'): a list request that did not come back gives way to
// «Chưa tải được danh sách … Thử lại».
import './admin-list-state.js';

// Where the focus goes back to after a row's ⋮ pick or status change (window.bsListFocus).
import './admin-list-focus.js';

// Text typed while the server answers stays in the field: the answer does not replace it.
import './admin-typed-text.js';

// A long list's row menus, sent once per list and built on their first opening (window.bsListMenu).
import './admin-list-menu.js';

// A wire:click is sent once: a second click on the same element while the first is on its way is dropped,
// and the element is aria-busy meanwhile ([data-repeat] buttons may be pressed again). Before the picker's.
import './admin-click-guard.js';

// `x-trap="$drawn(open)"`: a focus trap starts once its box is drawn.
import './admin-drawn-trap.js';

// What a dialog gives the focus back to, though the button that opened it was turned off meanwhile
// (window.bsOpener).
import './admin-opener.js';

// «Đang mở trang…» while a wire:navigate page is on its way: the bar at once, the layer after 0.4 s, the
// slow-connection line after 8 s (<x-bs-admin::nav-loading>).
import './admin-nav-loading.js';

// The «Chọn ảnh» picker: its frame shows the moment an opener is clicked, and no picker click is sent twice.
import './admin-picker-wait.js';

// The picker's grid and list as one listbox: arrow keys, one Tab stop (Alpine.data 'bsPickList').
import './admin-pick-list.js';

// The arrow keys in every group of drawn choices (role="radio" buttons).
import './admin-choice-keys.js';

// Where a toast stands while a dialog is open, so it never covers the dialog's buttons (window.bsToastSpot).
import './admin-toast-spot.js';

// The "Nút liên hệ nổi" screen (window.bsFloatingContact): a channel's own icon picture, uploaded to the
// media library, and the preview frame's reopening of the dial or the "Thêm" sheet.
import './admin-floating-contact.js';

// The admin's error pages (wait countdown, copy the reference) + the session-ending dialog and the
// offline strip of the frame (Alpine.data 'bsSession'); a Livewire 419 opens "Phiên đã hết hạn".
import './admin-session.js';

// «Khóa màn hình»: the cover over every open tab while the session is locked (Alpine.data 'bsScreenLock').
import './admin-screen-lock.js';

// The topbar search box: the placeholder that fits, the phone-width magnifier (Alpine.data 'bsTopSearch').
import './admin-top-search.js';
import './admin-nav.js';
import './admin-menu-layouts.js';
// The settings frame's section menu: its search box and the phone list page (Alpine.data 'bsSetNav').
import './admin-settings-nav.js';
// the brand colour: one block per page change, and its preview on the console
import './admin-brand.js';
// A button that brings a switch further down the page into view and focuses it (window.bsShowSwitch).
import './admin-show-switch.js';

// A link to another screen opens the exact place its fragment names (data-jump).
import './admin-jump.js';

// Whether the post editor's text is empty (window.bsBlankText).
import './admin-writer-start.js';
// The sums of the box «Nâng cấp bài viết / trang» (window.bsUpgrade).
import './admin-ai-upgrade.js';

// A screen's «Hướng dẫn» (x-bs-admin::guide): its drawer and cards download on the first press.
document.addEventListener('click', (e) => {
    const btn = e.target instanceof Element ? e.target.closest('[data-guide-open]') : null;
    if (btn) {
        e.preventDefault();
        // A chunk that no longer loads (a deploy replaced its hash) needs the page's new asset list: reload.
        import('./admin-guide.js').then((m) => m.openPanel(btn), () => window.location.reload());
    }
});
// Entering a screen whose guide this member has not been offered yet (remembered per member, website,
// screen and scenario, as admin-guide.js keeps it) downloads the guide to offer it in a bubble.
document.addEventListener('livewire:navigated', () => {
    const s = document.querySelector('script[data-guide-ctx]');
    if (!s || s.dataset.offered) {
        return;
    }
    s.dataset.offered = '1';
    try {
        const c = JSON.parse(s.textContent || '{}');
        if (JSON.parse(localStorage.getItem('bs-guide-seen:' + c.member) || '{}')[c.screen + '|' + c.scenario]) {
            return;
        }
    } catch {
        return; // no memory to keep an answer in: the bubble would come back on every visit
    }
    import('./admin-guide.js').then((m) => m.offer(), () => {});
});

// The background bot check of the sign-in page and the reset request (page-check.js): fetched only where its field is.
// Also when a link inside the admin ends on the sign-in page (the session was over): that opens it without a load.
let checkField;
const mountCheck = () => {
    const field = document.querySelector('[data-bs-check]');
    if (field && field !== checkField) {
        checkField = field;
        import('./page-check.js').then((m) => m.signIn(field)).catch(() => {});
    }
};
mountCheck();
document.addEventListener('livewire:navigated', mountCheck);

let uploader = null;

function teardown() {
    if (uploader) {
        // Uppy v4 teardown is destroy(); guard for the older close() alias.
        (uploader.destroy ?? uploader.close)?.call(uploader);
        uploader = null;
    }
}

async function mountMediaUploader() {
    teardown();

    const el = document.querySelector('[data-media-uploader]');
    if (!el) {
        return; // not on the media library page
    }

    const { createMediaUploader } = await import('./media-uppy.js');
    uploader = createMediaUploader(el);
}

document.addEventListener('livewire:navigated', mountMediaUploader);

// Admin rich-text editor (Jodit) — same lazy-island contract as the uploader: the chunk loads
// on ANY admin page carrying a [data-rich-editor] textarea (one shared module, zero per-page
// config) and remounts across Livewire SPA navigations.
let richEditors = null;

async function mountRichEditors() {
    if (richEditors) {
        richEditors.destroy();
        richEditors = null;
    }

    if (!document.querySelector('[data-rich-editor]')) {
        return; // no rich-text fields on this page
    }

    const { createRichEditors } = await import('./admin-rich-editor.js');
    richEditors = createRichEditors(document);
}

document.addEventListener('livewire:navigated', mountRichEditors);
// A form that brings its writing area onto the page without a navigation (the post/page editor, when
// removing a block leaves only written text) asks for the editors to be started again.
document.addEventListener('bs-rich-editors-remount', mountRichEditors);
// The page builder's «Soạn thảo» asks for its writing areas on the same engine (proseAreas): loaded
// here, so the builder's own chunk stays free of it; the answer goes to detail.done.
document.addEventListener('bs-prose-areas', ({ detail }) => import('./admin-rich-editor.js').then((m) => detail.done(m.proseAreas(detail.root))));

// Quick-upload dropzone on the picker's source-select screen: drag-drop or "browse files" stages
// the File objects on window.__pendingPickerFiles and opens the device pane, whose island drains
// them on init (a File can't survive a Livewire round-trip, so it's handed over client-side).
// window.bsStagePickerFiles does the staging (`type` 'image/': pictures only), beside files not collected yet:
// a second drop while the first one's uploader is on its way.
window.bsStagePickerFiles = (files, type = '') => {
    const list = Array.from(files ?? []).filter((f) => f.type.startsWith(type));
    const all = [...(window.__pendingPickerFiles ?? []), ...list];
    window.__pendingPickerFiles = all.length ? all : null;

    return list.length;
};

// Files no uploader will collect leave the staged list, or the next one to open would send them up unasked.
// Only these: another hand-off may still be on its way.
function unstage(files) {
    const left = (window.__pendingPickerFiles ?? []).filter((f) => !files.includes(f));
    window.__pendingPickerFiles = left.length ? left : null;

    return false;
}

// Opens the uploader for files just staged, by the call that draws it; one call serves the files staged while it
// is on its way (a second one would draw the uploader anew and end the first uploads). False when it did not
// open: no answer, an answer that draws no uploader (the storage is full), or a page left before the answer came.
// `open`: the page's own call, which opens the picker too; without it the picker, open already, changes its pane.
// Another kind of call, or another component's, is sent beside it. The picker of the first may be closed by then: its
// uploader takes nothing, the files dropped in it are let go, and the others wait for the uploader of their own call.
let opening = null;
let collect = null; // the uploader on screen takes what is staged
const closed = (pane) => Boolean(window.Alpine.$data?.(pane)?.shut);
function openStaged(wire, files, open = null) {
    const byPage = open !== null;
    if (opening?.on !== wire.$el || opening.byPage !== byPage) {
        const call = { on: wire.$el, byPage, files: [], answer: Promise.resolve(byPage ? open() : wire.openPickerSource('device')) };
        const over = () => { opening = opening === call ? null : opening; };
        call.answer.then(over, over);
        opening = call;
    }
    opening.files.push(...files);

    return opening.answer.then(
        () => {
            const pane = wire.$el.isConnected && wire.$el.querySelector('[data-picker-uploader]');
            if (!pane || closed(pane)) {
                return unstage(files);
            }
            collect?.(); // one open already has been through the list

            return true;
        },
        () => unstage(files),
    );
}
// staged files belong to the page they were given on
document.addEventListener('livewire:navigating', () => {
    window.__pendingPickerFiles = null;
    opening = null;
});

// Files dropped outside the picker (the library page, the post editor's cover box): staged, then opened by `open`.
window.bsOpenPickerFiles = (wire, dropped, open, type = '') => {
    const files = Array.from(dropped ?? []); // the drop's own list is emptied once the event is over

    return window.bsStagePickerFiles(files, type) ? openStaged(wire, files, open) : Promise.resolve(false);
};

document.addEventListener('alpine:init', () => {
    window.Alpine.data('pickerQuickUpload', () => ({
        onDrop(event) {
            this.stage(event.dataTransfer?.files);
        },
        stage(files) {
            if (!files?.length) {
                return;
            }
            const list = Array.from(files); // the drop's own list is emptied once the event is over
            window.bsStagePickerFiles(list);
            openStaged(this.$wire, list);
        },
    }));
});

// Picker "Thiết bị của tôi" uploader. The device pane appears/disappears inside a Livewire modal
// (no page navigation), so it mounts via an Alpine component: init() when the pane renders,
// destroy() when it's removed (tab/source change or modal close). The pane carries wire:ignore so
// Livewire never morphs the DOM Uppy builds inside it.
document.addEventListener('alpine:init', () => {
    window.Alpine.data('pickerUploader', () => ({
        _uploader: null,
        async init() {
            const files = window.__pendingPickerFiles ?? [];
            const letGo = () => unstage(files.filter((f) => !opening?.files.includes(f))); // a call on its way keeps its own
            if (this.$el.closest('[data-picker-root]')) { // closed before the code is in: the next picker may open first
                this.$watch('shut', (shut) => {
                    if (shut) {
                        letGo();
                    }
                });
            }
            const { createPickerUploader } = await import('./media-picker-uploader.js').catch((error) => {
                letGo();
                throw error;
            });
            if (this.$el.isConnected && !this.shut) {
                this._uploader = createPickerUploader(this.$el);
                collect = this._uploader.collect;
            } else if (![...document.querySelectorAll('[data-picker-uploader]')].some((pane) => pane !== this.$el)) {
                letGo(); // left during the import, and not opened again since
            }
        },
        destroy() {
            if (collect === this._uploader?.collect) {
                collect = null;
            }
            this._uploader?.destroy();
            this._uploader = null;
        },
    }));
});

// Picker «Chụp ảnh» pane: loaded only when the pane renders; a used photo is staged like dropped files
// and handed to the «Ảnh trong máy» uploader, so they go up through the same pipeline.
// The camera goes off whenever the pane stops being seen: the picker's ✕, «Hủy», Escape and backdrop
// only hide it (`shut` on the picker root, no redraw; the library page has none), so that is watched here; leaving the pane
// (another source, «Nguồn») removes it and runs destroy(); a wire:navigate stops it before the swap.
document.addEventListener('alpine:init', () => {
    window.Alpine.data('pickerCamera', () => ({
        _camera: null,
        _off: null,
        async init() {
            this._off = () => this.destroy();
            document.addEventListener('livewire:navigating', this._off);
            if (this.$el.closest('[data-picker-root]')) {
                this.$watch('shut', (shut) => {
                    if (shut) {
                        this.destroy();
                    }
                });
            }
            const { createPickerCamera } = await import('./media-picker-camera.js');
            // the pane may have been removed, or the picker closed, during the import
            if (this.$el.isConnected && !this.shut && this._off) {
                this._camera = createPickerCamera(this.$el, (files) => {
                    window.bsStagePickerFiles(files, 'image/');

                    return openStaged(this.$wire, files);
                });
            }
        },
        destroy() {
            if (this._off) {
                document.removeEventListener('livewire:navigating', this._off);
                this._off = null;
            }
            this._camera?.destroy();
            this._camera = null;
        },
    }));
});

// Picker «Google Drive» pane: loaded only when the pane renders. Leaving the pane removes it (destroy);
// the picker dialog's ✕, «Hủy», Escape and backdrop only hide it (`shut`, the library page has none), and
// that ends the pick too, as does a wire:navigate.
document.addEventListener('alpine:init', () => {
    window.Alpine.data('pickerGdrive', () => ({
        _pane: null,
        _off: null,
        async init() {
            this._off = () => this.destroy();
            document.addEventListener('livewire:navigating', this._off);
            if (this.$el.closest('[data-picker-root]')) {
                this.$watch('shut', (shut) => {
                    if (shut) {
                        this.destroy();
                    }
                });
            }
            const { createPickerGdrive } = await import('./media-picker-gdrive.js');
            // the pane may have been removed, or the picker closed, during the import
            if (this.$el.isConnected && !this.shut && this._off) {
                this._pane = createPickerGdrive(this.$el);
            }
        },
        destroy() {
            if (this._off) {
                document.removeEventListener('livewire:navigating', this._off);
                this._off = null;
            }
            this._pane?.destroy();
            this._pane = null;
        },
    }));
});

// Release any modal scroll-lock before a wire:navigate swap, so an open modal that morphs
// away can never leave the body scroll-locked.
document.addEventListener('livewire:navigating', () => {
    document.body.style.overflow = '';
});

// ── Theme Customizer store ───────────────────────────────────────────────────
// Global Alpine store (registered on the Livewire-bundled Alpine via alpine:init —
// never `import Alpine`) so the launcher state survives wire:navigate morphs.
// A toggle applies instantly to <html>, is buffered in localStorage as a PENDING
// write (theme-boot re-applies it pre-paint if the user reloads mid-save), then
// persists per-user through the plane's endpoint; the buffer clears once saved.
// The DB stays the source of truth — only unsaved changes ever live client-side.

const THEME_PENDING_KEY = 'bs-admin-theme-pending';

function themeConfig() {
    return window.__adminTheme ?? { axes: {}, saveUrl: null, resetUrl: null };
}

function readPendingTheme() {
    try {
        const pending = JSON.parse(localStorage.getItem(THEME_PENDING_KEY) || '{}');
        return pending && typeof pending === 'object' ? pending : {};
    } catch {
        return {};
    }
}

function writePendingTheme(pending) {
    if (Object.keys(pending).length) {
        localStorage.setItem(THEME_PENDING_KEY, JSON.stringify(pending));
    } else {
        localStorage.removeItem(THEME_PENDING_KEY);
    }
}

function readThemeFromHtml() {
    const state = {};
    const { axes } = themeConfig();
    for (const [field, spec] of Object.entries(axes)) {
        const value = document.documentElement.getAttribute(spec.attr);
        state[field] = spec.values.includes(value) ? value : spec.values[0];
    }
    return state;
}

function applyThemeAttributes(attributes) {
    const { axes } = themeConfig();
    for (const spec of Object.values(axes)) {
        if (typeof attributes[spec.attr] === 'string') {
            document.documentElement.setAttribute(spec.attr, attributes[spec.attr]);
        }
    }
    // "Theo máy" travels as its own flag: present → the device decides light/dark;
    // absent from a full attribute set → the member's scheme is fixed again.
    if ('data-bs-theme' in attributes) { // legacy-token-ok: AdminChromeResolver still writes this attribute
        document.documentElement.toggleAttribute('data-scheme-auto', 'data-scheme-auto' in attributes);
        window.__adminSchemeAuto?.();
    }
    // The contrast the same way: no choice of the member's own → the device decides.
    if ('data-contrast' in attributes) {
        document.documentElement.toggleAttribute('data-contrast-auto', 'data-contrast-auto' in attributes);
        window.__adminContrastAuto?.();
    }
}

// A choice made while a reset was on its way is newer than the reset's answer: its axis stays.
function withoutPending(attributes) {
    const { axes } = themeConfig();
    const kept = { ...attributes };
    for (const field of Object.keys(readPendingTheme())) {
        delete kept[axes[field]?.attr];
    }
    return kept;
}

async function postTheme(url, method, body) {
    const token = document.querySelector('meta[name="csrf-token"]')?.content ?? '';
    const response = await fetch(url, {
        method,
        headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token, Accept: 'application/json' },
        body: body ? JSON.stringify(body) : undefined,
        // a network that hangs must not hold up the choices after this one
        signal: AbortSignal.timeout(15000),
    });
    // an answer under this session counts for the session dialog (admin-session.js)
    window.bsSessionTouch?.(response);
    return response;
}

document.addEventListener('alpine:init', () => {
    window.Alpine.store('adminTheme', {
        open: false,
        state: readThemeFromHtml(),
        // "Theo máy": the device decides light/dark (state.scheme is what it chose)
        schemeAuto: document.documentElement.hasAttribute('data-scheme-auto'),
        // the member chose a text size of their own (else the website's applies)
        ownTextSize: themeConfig().ownTextSize === true || readPendingTheme().text_size !== undefined,
        // the website's text size (the platform's on the console)
        siteTextSize: themeConfig().siteTextSize ?? 'md',

        // The size in use is not the website's: the only time «Về mặc định» has something to do.
        // Without a size of their own a member has the website's, whatever was read last.
        get textSizeDiffers() {
            return this.ownTextSize && this.state.text_size !== this.siteTextSize;
        },
        // «Về mặc định» could not reach the server: the panel says so, until the next choice.
        resetFailed: false,
        _queue: Promise.resolve(),

        set(field, value) {
            this.resetFailed = false;
            const { axes } = themeConfig();
            const spec = axes[field];
            const auto = field === 'scheme' && value === 'auto';
            if (!spec || !(auto || spec.values.includes(value))) {
                return;
            }
            if (field === 'scheme') {
                // An explicit light/dark pick ends "Theo máy" (the saved value replaces 'auto').
                document.documentElement.toggleAttribute('data-scheme-auto', auto);
                this.schemeAuto = auto;
            }
            if (field === 'text_size') {
                this.ownTextSize = true;
            }
            if (field === 'contrast') {
                // A contrast picked here is the member's own: the device no longer decides.
                document.documentElement.removeAttribute('data-contrast-auto');
            }
            if (auto) {
                window.__adminSchemeAuto?.();
                this.state.scheme = readThemeFromHtml().scheme;
            } else {
                this.state[field] = value;
                document.documentElement.setAttribute(spec.attr, value);
            }
            if (field === 'sidebar_size') {
                // A size chosen on a settings page shows at once instead of under the fold.
                this.unfolded = this.onSettings && value !== 'sm';
            }
            this._applyFold();

            const pending = readPendingTheme();
            pending[field] = value;
            writePendingTheme(pending);
            // Send the WHOLE buffer, not just this field: an axis whose earlier save
            // failed rides along on the next successful request instead of being lost.
            this._persist(pending);
        },

        // A settings page (its column, [data-set-shell]) folds a wide menu to the icon rail for
        // that page only: [data-sidebar-fold] on <html>, printed by the server on a full load and
        // kept here across wire:navigate. The menu button opens it again while the member stays
        // in Settings (`unfolded`, never saved); leaving Settings ends both.
        onSettings: document.querySelector('[data-set-shell]') !== null,
        unfolded: false,

        // From 1024px the horizontal menu has no side column to size, colour or fill with a picture.
        desk: window.matchMedia?.('(min-width: 64rem)').matches ?? true,

        get sideHeld() {
            return this.desk && this.state.layout === 'horizontal';
        },

        get folded() {
            return this.state.sidebar_size === 'sm' || (this.onSettings && !this.unfolded);
        },

        toggleSidebar() {
            if (this.onSettings && this.state.sidebar_size !== 'sm') {
                this.unfolded = !this.unfolded;
                this._applyFold();
                return;
            }
            this.set('sidebar_size', this.state.sidebar_size === 'sm' ? 'lg' : 'sm');
        },

        _applyFold() {
            document.documentElement.toggleAttribute('data-sidebar-fold', this.onSettings && !this.unfolded && this.state.sidebar_size !== 'sm');
        },

        // After the size came from elsewhere (reset, the server, the Appearance page): a new size
        // shows at once on a settings page, as one chosen in the Customizer does.
        _refold(previousSize) {
            if (this.state.sidebar_size !== previousSize) {
                this.unfolded = this.onSettings && this.state.sidebar_size !== 'sm';
            }
            this._applyFold();
        },

        reset() {
            const { resetUrl } = themeConfig();
            localStorage.removeItem(THEME_PENDING_KEY);
            this._enqueueReset(async () => {
                const response = await postTheme(resetUrl, 'DELETE');
                if (response.ok) {
                    const { attributes } = await response.json();
                    const size = this.state.sidebar_size;
                    applyThemeAttributes(withoutPending(attributes));
                    this.siteTextSize = attributes[themeConfig().axes.text_size?.attr] ?? this.siteTextSize;
                    this.ownTextSize = readPendingTheme().text_size !== undefined;
                    this._read();
                    this._refold(size);
                    window.Livewire?.dispatch('admin-look-saved');
                }
                return response.ok;
            });
        },

        // "Về mặc định" under the text size: only that choice is given back.
        resetTextSize() {
            const { resetUrl, axes } = themeConfig();
            const pending = readPendingTheme();
            delete pending.text_size;
            writePendingTheme(pending);
            this._enqueueReset(async () => {
                const response = await postTheme(resetUrl, 'DELETE', { axis: 'text_size' });
                if (response.ok) {
                    const { attributes } = await response.json();
                    // a size picked since the press stays
                    const newer = readPendingTheme().text_size !== undefined;
                    if (!newer) {
                        document.documentElement.setAttribute(axes.text_size.attr, attributes[axes.text_size.attr]);
                    }
                    this.ownTextSize = newer;
                    // with the own size gone, the answer's size is the website's
                    this.siteTextSize = attributes[axes.text_size.attr];
                    this._read();
                    window.Livewire?.dispatch('admin-look-saved');
                }
                return response.ok;
            });
        },

        // The screen changes only with the server's answer: without one the panel says so. The last reset decides.
        _enqueueReset(task) {
            this.resetFailed = false;
            this._enqueue(async () => {
                this.resetFailed = !(await task().catch(() => false));
            });
        },

        // what <html> shows now
        _read() {
            this.state = readThemeFromHtml();
            this.schemeAuto = document.documentElement.hasAttribute('data-scheme-auto');
        },

        retryPending() {
            const pending = readPendingTheme();
            if (Object.keys(pending).length) {
                this._persist(pending);
            }
        },

        // One in-flight save at a time: two quick toggles serialize instead of racing
        // last-write-wins over the whole preference blob.
        _persist(fields) {
            const { saveUrl, axes } = themeConfig();
            this._enqueue(async () => {
                const response = await postTheme(saveUrl, 'POST', fields);
                if (!response.ok && response.status !== 422) {
                    return; // network/5xx: keep the buffer; retryPending() retries next load
                }

                // Settle ONLY what this request carried — a toggle made while it was in
                // flight re-buffered a newer value and must survive for the next request.
                const pending = readPendingTheme();
                for (const [field, value] of Object.entries(fields)) {
                    if (pending[field] === value || response.status === 422) {
                        delete pending[field];
                    }
                }
                writePendingTheme(pending);

                if (response.ok) {
                    // a saved size is the member's own, also after a reset answered in between
                    if (fields.text_size !== undefined) {
                        this.ownTextSize = true;
                    }
                    // Adopt the server's resolved attributes (heals site-default drift),
                    // except on axes that still have a newer unsaved change.
                    const { attributes } = await response.json();
                    const size = this.state.sidebar_size;
                    for (const [field, spec] of Object.entries(axes)) {
                        if (!(field in pending) && typeof attributes[spec.attr] === 'string') {
                            document.documentElement.setAttribute(spec.attr, attributes[spec.attr]);
                        }
                    }
                    // "Theo máy" is a flag of its own: the device decides again over the server's scheme.
                    if (!('scheme' in pending)) {
                        document.documentElement.toggleAttribute('data-scheme-auto', 'data-scheme-auto' in attributes);
                    }
                    window.__adminSchemeAuto?.();
                    window.__adminContrastAuto?.();
                    this._read();
                    this._refold(size);
                    window.Livewire?.dispatch('admin-look-saved');
                }
            });
        },

        _enqueue(task) {
            this._queue = this._queue.then(task).catch(() => {
                /* keep the queue alive after a network failure */
            });
        },
    });

    window.Alpine.store('adminTheme').retryPending();

    const desk = window.matchMedia?.('(min-width: 64rem)');
    desk?.addEventListener('change', () => (window.Alpine.store('adminTheme').desk = desk.matches));

    // "Theo máy": theme-boot repaints <html> on a device switch (its listener is the earlier one);
    // the store reads it again, so the top bar's light/dark button shows what the page shows.
    window.matchMedia?.('(prefers-color-scheme: dark)').addEventListener('change', () => window.Alpine.store('adminTheme')._read());
});

// A page from Livewire's own copy (Back and Forward) brings back the look <html> had when the reader left it:
// a choice made on a later page would be undone. What <html> shows just before the swap goes back over it.
const lookAttributes = () => [...Object.values(themeConfig().axes).map((spec) => spec.attr), 'data-scheme-auto', 'data-contrast-auto'];
let fromCopy = false;
let lookBefore = null;
document.addEventListener('livewire:navigate', (event) => {
    fromCopy = event.detail?.cached === true;
    lookBefore = null;
});
document.addEventListener('livewire:navigating', () => {
    const html = document.documentElement;
    lookBefore = fromCopy ? lookAttributes().map((name) => [name, html.getAttribute(name)]) : null;
});

// The page wire:navigate brings in (also fires on the first load) writes the server's attributes on
// <html>: a choice still being saved goes back over them, the device decides its two again, the store
// reads what shows, and the settings fold follows.
document.addEventListener('livewire:navigated', () => {
    for (const [name, value] of lookBefore ?? []) {
        if (value === null) {
            document.documentElement.removeAttribute(name);
        } else {
            document.documentElement.setAttribute(name, value);
        }
    }
    lookBefore = null;
    window.__adminPendingLook?.();
    window.__adminSchemeAuto?.();
    window.__adminContrastAuto?.();
    const theme = window.Alpine?.store('adminTheme');
    if (!theme) {
        return;
    }
    theme._read();
    // the website's text size and whether the member has their own, as the new page knows them. Read once:
    // the copy Livewire keeps for Back, or a link to a place on this page, must not say it again later.
    const textSize = document.querySelector('meta[name="bs-text-size"]');
    if (textSize) {
        theme.siteTextSize = textSize.dataset.site;
        theme.ownTextSize = textSize.dataset.own === '1' || readPendingTheme().text_size !== undefined;
        textSize.remove();
    }
    theme.onSettings = document.querySelector('[data-set-shell]') !== null;
    if (!theme.onSettings) {
        theme.unfolded = false;
    }
    theme._applyFold();
});

// The Appearance Settings page saved a new SITE default — repaint this tab immediately
// (the resolver already folded the user's own override back in). LW4's dispatch() emits a
// real bubbling CustomEvent (detail = the named params), so a plain DOM listener works here
// at bundle top-level, before window.Livewire exists.
document.addEventListener('admin-chrome-changed', (event) => {
    const attributes = event.detail?.attributes;
    if (attributes) {
        applyThemeAttributes(attributes);
        const store = window.Alpine?.store('adminTheme');
        if (store) {
            const size = store.state.sidebar_size;
            if (typeof event.detail.ownTextSize === 'boolean') {
                store.ownTextSize = event.detail.ownTextSize;
            }
            if (typeof event.detail.siteTextSize === 'string') {
                store.siteTextSize = event.detail.siteTextSize;
            }
            store._read();
            store._refold(size);
        }
    }
});
