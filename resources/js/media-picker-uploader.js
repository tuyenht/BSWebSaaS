// Picker "Thiết bị của tôi" uploader (handoff screen 3). Same hardened pipeline as the library page
// (media-upload-pipeline.js) but WITHOUT Uppy's Dashboard — a custom dropzone + progress rows
// matching the design. Mounted by app.js when the device pane appears inside the picker modal;
// on a finished batch it dispatches `media-uploaded` so the Livewire picker refreshes its grid.
//
// The rows are drawn by media-upload-rows.js with the .mp-up classes of admin-upload.css (plain CSS,
// not Tailwind utilities: Tailwind's scan would not see classes made in JS).

import Uppy from '@uppy/core';
import AwsS3 from '@uppy/aws-s3';
import XHRUpload from '@uppy/xhr-upload';
import Vietnamese from '@uppy/locales/lib/vi_VN';
import '@uppy/core/css/style.min.css';
import { sizeLimit } from './media-shrink.js';
import { shrinkFirst, usePipeline } from './media-upload-pipeline.js';
import { classify, createUploadList, reasonOf } from './media-upload-rows.js';

const PRIMARY = 'var(--color-admin-primary)';

// Where «Tự thu nhỏ ảnh lớn» was turned off: the open picker dialog, or the library's upload panel. The pane
// comes and goes inside it; a newly opened one is another element, so it starts on. Nothing is stored.
const shrinkOff = new WeakSet();

export function createPickerUploader(el) {
    const cfg = el.dataset;
    const maxBytes = Number(cfg.maxBytes) || null;
    const allowed = (cfg.allowed || '').split(',').filter(Boolean);

    const dropEl = el.querySelector('[data-drop]');
    const inputEl = el.querySelector('[data-input]');
    const listEl = el.querySelector('[data-progress]');
    const headEl = el.querySelector('[data-up-head]');
    const host = el.closest('[data-picker-root], [data-upload-folder]') ?? el;
    const switchEl = el.querySelector('[data-rz]');
    const shrinking = () => !shrinkOff.has(host);
    const showSwitch = () => {
        switchEl?.setAttribute('aria-checked', String(shrinking()));
        el.querySelectorAll('[data-rz-hint]').forEach((hint) => {
            hint.hidden = (hint.dataset.rzHint === 'on') !== shrinking();
        });
    };
    switchEl?.addEventListener('click', () => {
        shrinkOff[shrinking() ? 'add' : 'delete'](host);
        showSwitch();
    });
    if (switchEl) {
        switchEl.disabled = false; // drawn shut: a press before this code is in would be lost
        switchEl.removeAttribute('aria-disabled');
    }
    showSwitch();

    // A picture that is to be made smaller has no limit here: what stays over the server's is refused
    // afterwards (shrinkFirst), which can tell a picture too large for the browser from an animation.
    const limitOf = (file, shrink) => (shrink && sizeLimit(file, maxBytes) !== maxBytes ? null : maxBytes);
    const refusal = (file, shrink) => classify(file, { maxBytes: limitOf(file, shrink), allowed });

    const uppy = new Uppy({
        locale: Vietnamese,
        autoProceed: true,
        restrictions: { maxFileSize: maxBytes, allowedFileTypes: allowed.length ? allowed : null },
    });
    // a picture that could not be brought under the limit: the same row and words as a file refused when added
    shrinkFirst(uppy, maxBytes, (file, code) => {
        kept.delete(file.id);
        list.fail(file.id, code);
    }, {
        limitFor: (file) => limitOf(file, file.meta.shrink),
        onShrink: (id, on) => list.shrinking(id, on),
    });
    const { directToStorage, registerFile } = usePipeline(uppy, cfg, AwsS3, XHRUpload);

    function addFiles(fileList) {
        for (const file of fileList) {
            const shrink = shrinking(); // the file keeps this rule, whatever the switch does later
            const code = refusal(file, shrink);
            if (code !== null) {
                const id = 'local-' + local++;
                list.add(id, { name: file.name, size: file.size });
                list.fail(id, code);
                continue;
            }
            try {
                uppy.addFile({ name: file.name, type: file.type, data: file, meta: { shrink } });
            } catch {
                // restriction-failed fires separately; ignore the duplicate throw here.
            }
        }
    }

    // ── Dropzone wiring ──────────────────────────────────────────────────────
    const openDialog = () => inputEl?.click();
    dropEl?.addEventListener('click', openDialog);
    inputEl?.addEventListener('change', () => {
        if (inputEl.files?.length) {
            addFiles(inputEl.files);
            inputEl.value = ''; // allow re-picking the same file
        }
    });
    ['dragenter', 'dragover'].forEach((evt) =>
        dropEl?.addEventListener(evt, (e) => {
            e.preventDefault();
            dropEl.style.borderColor = PRIMARY;
        }),
    );
    ['dragleave', 'drop'].forEach((evt) =>
        dropEl?.addEventListener(evt, (e) => {
            e.preventDefault();
            dropEl.style.borderColor = '';
        }),
    );
    dropEl?.addEventListener('drop', (e) => {
        if (e.dataTransfer?.files?.length) {
            addFiles(e.dataTransfer.files);
        }
    });

    // ── Upload list (design board 13) ────────────────────────────────────────
    const parse = (json, fallback) => {
        try {
            return JSON.parse(json || '') || fallback;
        } catch {
            return fallback;
        }
    };
    const icons = {};
    el.querySelectorAll('template[data-icon]').forEach((t) => {
        icons[t.dataset.icon] = t;
    });
    let local = 0; // ids for files refused before they reach Uppy
    let retrying = null; // the row a retried file takes back
    // each file's bytes as they were picked, kept by row: a failed or finished file leaves Uppy (Uppy would otherwise send
    // every failed file again with the next one, and refuse the same file picked a second time)
    const kept = new Map();
    const forget = (id) => {
        if (uppy.getFile(id)) {
            uppy.removeFile(id); // stops a running upload
        }
    };
    const follows = new Map(); // picked again while being recorded, by row: goes up next
    const addAgain = (id, file) => {
        forget(id);
        uppy.addFile(file);
    };
    const list = createUploadList({
        listEl,
        headEl,
        msgs: parse(cfg.msgs, {}),
        labels: parse(cfg.labels, {}),
        locale: document.documentElement.lang || 'vi',
        icon: (name) => icons[name]?.content.firstElementChild?.cloneNode(true) ?? null,
        // where a keyboard user goes when the list has nothing left to focus: the dropzone
        fallbackFocus: () => {
            if (dropEl && !dropEl.hasAttribute('tabindex')) dropEl.tabIndex = -1;

            return dropEl;
        },
        onRetry(id) {
            const file = kept.get(id);
            if (!file) return;
            forget(id);
            retrying = id;
            try {
                uppy.addFile(file);
            } catch {
                // restriction-failed has drawn its own row
            } finally {
                retrying = null;
            }
        },
        onRemove(id) {
            forget(id);
            kept.delete(id);
            follows.delete(id);
            list.remove(id);
        },
    });
    headEl?.querySelector('[data-up-clear]')?.addEventListener('click', () => {
        for (const id of list.clearDone()) {
            forget(id);
            kept.delete(id);
        }
    });

    // the folder the media library shows as a file is added (its slug, on the upload panel around this
    // pane, which Livewire keeps current): the file goes there, a second try included. Elsewhere
    // (an editor's picker) there is none and the file stays unsorted.
    const folderNow = () => el.closest('[data-upload-folder]')?.dataset.uploadFolder;
    uppy.on('file-added', (file) => {
        if (file.meta.folder === undefined && folderNow() !== undefined) {
            uppy.setFileMeta(file.id, { folder: folderNow() });
        }
        const { folder, shrink } = uppy.getFile(file.id)?.meta ?? {};
        kept.set(file.id, { name: file.name, type: file.type, data: file.data, meta: { shrink, ...(folder === undefined ? {} : { folder }) } });
        if (retrying !== null) {
            list.rekey(retrying, file.id);
        } else {
            list.add(file.id, { name: file.name, size: file.size });
        }
    });

    uppy.on('upload-progress', (file, progress) => {
        if (file && progress.bytesTotal) {
            list.progress(file.id, (progress.bytesUploaded / progress.bytesTotal) * 100);
        }
    });

    const done = (file) => {
        owed = true;
        list.done(file.id, { width: file.meta?.width, height: file.meta?.height, name: file.name, size: file.size, from: file.meta?.shrunkFrom });
    };
    const failed = (file, error, fallback) => {
        owed = true;
        list.fail(file.id, reasonOf(error, fallback), error?.message || '');
    };

    // the register calls still open (R2), across batches: a batch may end while another's call runs
    const pending = new Set();
    let owed = false; // a file settled since the page was last told: one batch end reports it
    const track = (promise) => {
        pending.add(promise);
        promise.finally(() => pending.delete(promise));
    };
    uppy.on('upload-success', (file) => {
        if (directToStorage) {
            list.sent(file.id); // in storage, being recorded: × no longer stops it
        }
        const row = list.rows.get(file.id);
        // × and the same picture picked again draw a new row: this answer says nothing about that one
        const ours = (settle) => {
            owed = true;
            if (list.rows.get(file.id) === row) settle();
        };
        track(
            directToStorage
                ? registerFile(file).then(
                      () => ours(() => done(uppy.getFile(file.id) ?? file)),
                      (e) => ours(() => failed(file, e, 'unexpected')),
                  ).then(() => {
                      const next = follows.get(file.id);
                      if (next) {
                          follows.delete(file.id);
                          addAgain(file.id, next);
                      }
                  })
                : Promise.resolve(done(file)),
        );
    });
    // an error with no reason never got an answer from the server: the file did not arrive
    uppy.on('upload-error', (file, error) => {
        if (!file) return;
        failed(file, error, 'upload_missing');
        // Uppy marked the file failed (its own listener ran first); clear the mark so the next upload
        // does not send it again on its own — a second try is the row's «Thử lại», and only there
        if (uppy.getFile(file.id)) {
            uppy.setFileState(file.id, { error: null });
        }
    });
    uppy.on('restriction-failed', (file) => {
        const code = file ? refusal(file, file.meta?.shrink ?? shrinking()) : null;
        if (file && code === null && pickedAnew(file)) {
            return;
        }
        // any other file Uppy already holds (picked again while it is still going up) keeps its one row
        if (code !== null) {
            const id = 'local-' + local++;
            list.add(id, { name: file.name, size: file.size });
            list.fail(id, code);
        }
    });

    // Uppy holds each file until its whole batch is over, and refuses the same one picked again meanwhile. Picked
    // after it failed, or to go up under the other rule («Tự thu nhỏ ảnh lớn» switched since), it is a new request:
    // the held one gives way. One already in storage and being recorded can no longer be taken back: the new one
    // follows once that is answered.
    const pickedAnew = (file) => {
        const row = list.rows.get(file.id);
        const held = uppy.getFile(file.id);
        if (!row || !held || (row.st !== 'err' && held.meta.shrink === file.meta?.shrink)) {
            follows.delete(file.id); // the rule it goes up under is the one asked for last
            return false;
        }
        const folder = folderNow(); // the one open as it is picked, also when it goes up later
        const again = { name: file.name, type: file.type, data: file.data, meta: { shrink: file.meta?.shrink, ...(folder === undefined ? {} : { folder }) } };
        if (row.sent && row.st === 'run') {
            follows.set(file.id, again);
        } else {
            addAgain(file.id, again);
        }

        return true;
    };

    uppy.on('complete', async () => {
        await Promise.allSettled([...pending]);
        // the batch is over: finished and failed files leave Uppy, their rows stay
        for (const [id, row] of list.rows) {
            if (row.st !== 'run') {
                forget(id);
            }
            if (row.st === 'done') {
                kept.delete(id); // nothing left to try again
            }
        }
        // a file still going up (another batch) keeps the pane: leaving it would end that upload; the
        // batch that finishes last tells the page. A failure keeps the list in view (its reason and
        // «Thử lại»); a clean finish may go to the library.
        const rows = [...list.rows.values()];
        if (!owed || rows.some((r) => r.st === 'run')) {
            return;
        }
        owed = false;
        window.Livewire?.dispatch('media-uploaded', { failed: rows.filter((r) => r.st === 'err').length });
    });

    return {
        // For files handed over from outside the pane (app.js), once this function has returned: autoProceed starts
        // them at once, and the handlers above draw their rows and tell the page.
        addFiles,
        destroy() {
            follows.clear();
            (uppy.destroy ?? uppy.close)?.call(uppy);
        },
    };
}
