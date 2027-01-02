// DAM uploader (lazy chunk, loaded only on the media library page — see app.js).
//
// Flow (R2/S3 disk): browser asks the server for a short-lived presigned PUT (admin.media.presign),
// PUTs the bytes STRAIGHT to R2 (no PHP upload limit / Livewire-temp / reverse-proxy), then asks the
// server to finalize the row (admin.media.register — the REAL gate: magic-byte sniff + size + hash +
// dedup). On a `local` disk (dev) it falls back to a normal multipart POST through Laravel
// (admin.media.upload). On a finished batch it dispatches `media-uploaded` so the Livewire grid
// refreshes. presign/register/upload are same-origin and CSRF-protected (X-CSRF-TOKEN from the
// <meta> tag); the cross-origin PUT to R2 carries only the signed headers, never cookies/CSRF.

import Uppy from '@uppy/core';
import Dashboard from '@uppy/dashboard';
import AwsS3 from '@uppy/aws-s3';
import XHRUpload from '@uppy/xhr-upload';
import Vietnamese from '@uppy/locales/lib/vi_VN';
import { shrinkFirst, usePipeline } from './media-upload-pipeline.js';

import '@uppy/core/css/style.min.css';
import '@uppy/dashboard/css/style.min.css';

export function createMediaUploader(el) {
    const cfg = el.dataset;
    const maxBytes = Number(cfg.maxBytes) || null;
    const allowed = (cfg.allowed || '').split(',').filter(Boolean);

    const uppy = new Uppy({
        locale: Vietnamese,
        autoProceed: true,
        restrictions: {
            maxFileSize: maxBytes,
            allowedFileTypes: allowed.length ? allowed : null,
        },
    });

    uppy.use(Dashboard, {
        inline: true,
        target: el,
        height: 300,
        width: '100%',
        proudlyDisplayPoweredByUppy: false,
        showProgressDetails: true,
        hidePauseResumeButton: true, // one short send per file: a pause would not hold a picture still being made smaller
    });

    shrinkFirst(uppy, maxBytes);
    const { directToStorage, registerFile } = usePipeline(uppy, cfg, AwsS3, XHRUpload);
    const pending = new Set(); // the register calls still open, across batches
    let recorded = false; // a file was recorded since the page was last told

    uppy.on('upload-success', (file) => {
        // R2 path: the bytes are at the temp key — finalize the row (surfacing a server rejection as
        // a toast, never a crash). Local path: the upload endpoint already created it.
        const call = (directToStorage ? registerFile(file) : Promise.resolve())
            .then(
                () => { recorded = true; },
                (e) => uppy.info(e.message || 'Không lưu được tệp.', 'error', 5000),
            )
            .finally(() => pending.delete(call));
        pending.add(call);
    });

    // The page is told once, when nothing is left shrinking or uploading. Not on `complete`: that fires for
    // each batch, and never for the Dashboard's own second try of one file.
    const idle = ({ currentUploads }) => Object.keys(currentUploads).length === 0;
    uppy.on('state-update', async (before, now) => {
        if (idle(before) || !idle(now)) {
            return;
        }
        await Promise.allSettled([...pending]);
        await new Promise((resolve) => { setTimeout(resolve); }); // Uppy sends a failed file again first, in a batch of its own
        if (recorded && !pending.size && idle(uppy.getState())) {
            recorded = false;
            window.Livewire?.dispatch('media-uploaded');
        }
    });

    return uppy;
}
