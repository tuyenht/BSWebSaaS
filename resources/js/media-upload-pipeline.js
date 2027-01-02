// Shared DAM upload pipeline (presign → direct-to-R2 PUT → register), independent of any UI.
// Both the media library page (Uppy Dashboard, media-uppy.js) and the picker's "Thiết bị của tôi"
// tab (custom dropzone, media-picker-uploader.js) drive Uppy through THIS module, so the hardened
// server flow lives in one place. See media-uppy.js header for the security rationale.

import { shrinkPicture, sizeLimit } from './media-shrink.js';

export function csrfToken() {
    return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
}

/**
 * An image's pixel dimensions (best-effort) for the upload list; the server reads its own from the bytes.
 * Resolves {width, height} or null (non-image / unreadable).
 */
export async function imageDimensions(file) {
    if (!file.type?.startsWith('image/') || typeof createImageBitmap !== 'function') {
        return null;
    }
    try {
        const bitmap = await createImageBitmap(file.data);
        const dims = { width: bitmap.width, height: bitmap.height };
        bitmap.close?.();
        return dims;
    } catch {
        return null;
    }
}

/**
 * The error a refused request becomes: the server's plain sentence, and its reason code
 * (MediaRejectedException::REASONS) so the upload list can show the board's sentence and offer
 * «Thử lại» only when a second try can help. A 5xx is "unexpected"; 413 is "too_large".
 */
export function withReason(error, reason, status) {
    if (typeof reason === 'string' && reason !== '') {
        error.reason = reason;
    } else if (status === 413) {
        error.reason = 'too_large';
    } else if (status >= 500) {
        error.reason = 'unexpected';
    }

    return error;
}

/**
 * POSTs to one of our upload endpoints. A refusal throws with its reason (withReason) and the answer itself
 * (`res`); so does a redirect, which is the way to the sign-in page and no answer of the endpoint.
 */
export async function post(url, init, fallback) {
    const res = await fetch(url, { method: 'POST', ...init });
    // an answer under this session counts for the session dialog (admin-session.js)
    globalThis.bsSessionTouch?.(res);
    if (!res.ok || res.redirected) {
        const err = await res.json().catch(() => null) ?? {};

        throw Object.assign(withReason(new Error(err.message || fallback), err.reason, res.status), { res });
    }

    return res;
}

const jsonHeaders = () => ({ 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrfToken() });

/**
 * Asks the server for the signed PUT of one file: { url, headers, tempKey }. A refusal throws with
 * its reason (withReason).
 *
 * @param {string} presignUrl
 * @param {{ name: string, type: string, size: number }} file
 * @param {{ replaces?: string }} extra  the file it takes the place of («Thay tệp»)
 * @param {AbortSignal} [signal]
 */
export async function presign(presignUrl, file, extra = {}, signal = undefined) {
    const res = await post(presignUrl, {
        signal,
        headers: jsonHeaders(),
        body: JSON.stringify({ filename: file.name, mime: file.type, size: file.size, ...extra }),
    }, 'Không tạo được phiên tải lên.');

    const data = await res.json();

    // Forward ONLY the signed headers; drop Host (a forbidden header the browser rejects).
    const headers = {};
    for (const [name, value] of Object.entries(data.headers || {})) {
        if (name.toLowerCase() === 'host') continue;
        headers[name] = Array.isArray(value) ? value[0] : value;
    }

    return { url: data.url, headers, tempKey: data.tempKey };
}

/**
 * Records a file that is in storage (presign) in the library: there the server checks its type, size and bytes.
 * A refusal throws with its reason (withReason).
 *
 * @param {string} registerUrl
 * @param {{ tempKey: string, name: string, folder?: string|null }} file  folder: the slug of the folder it goes in
 * @param {AbortSignal} [signal]  by default a call that never answers fails instead of holding the batch
 */
export async function registerUpload(registerUrl, { tempKey, name, folder }, signal = AbortSignal.timeout(60_000)) {
    await post(registerUrl, {
        signal,
        headers: jsonHeaders(),
        body: JSON.stringify({ tempKey, filename: name, folder: folder || null }),
    }, 'Không lưu được tệp.');
}

/**
 * Large pictures are made smaller (media-shrink.js) before the upload plugin sees them: the file Uppy
 * then holds, its name, type and size included, is the one that is signed for and sent. A picture that
 * can be shrunk may be added above the server's limit; one still over it afterwards leaves Uppy and is
 * refused as any too large file is. Call it before usePipeline: it wraps the upload plugin added next.
 * A file added with `meta.shrink === false` is sent as it was picked.
 *
 * @param {import('@uppy/core').Uppy} uppy
 * @param {number|null} maxBytes  the server's limit
 * @param {(file: object, code: string) => void} [refused]  shows the refusal; by default Uppy's own sentence.
 *   code: `resize_failed` for a still picture that was to be made smaller and stayed over the limit,
 *   else `too_large`
 * @param {{ limitFor?: (file: object) => number|null, onShrink?: (id: string, on: boolean) => void }} [o]
 *   limitFor: the size a file may have as it is added; onShrink: a picture's decoding began or ended
 */
export function shrinkFirst(uppy, maxBytes, refused = (file) => uppy.info(uppy.validateSingleFile(file), 'error', 5000), {
    limitFor = (file) => sizeLimit(file, maxBytes),
    onShrink = () => {},
} = {}) {
    const made = new WeakMap(); // by the file picked: a second try does not shrink it again
    const limit = (bytes) => {
        uppy.opts.restrictions.maxFileSize = bytes; // read by Uppy each time it checks a file
    };
    const mayAdd = uppy.opts.onBeforeFileAdded;
    uppy.setOptions({
        onBeforeFileAdded(file, files) {
            limit(limitFor(file)); // Uppy checks the size right after this call

            return mayAdd(file, files);
        },
    });

    /** Makes the file ready to send; false when it left the list meanwhile or is refused. */
    async function prepare(id) {
        const file = uppy.getFile(id);
        if (!file) {
            return false;
        }
        let held = true; // until it is removed, even if it is added again
        let onRemoved;
        const removed = new Promise((resolve) => {
            onRemoved = (gone) => {
                if (gone.id === id) {
                    held = false;
                    resolve();
                }
            };
        });
        uppy.on('file-removed', onRemoved);
        const asPicked = file.meta.shrink === false;
        const shrunk = asPicked ? { file: file.data } : made.get(file.data) ?? await Promise.race([
            shrinkPicture(file.data, { name: file.name, type: file.type, maxBytes, wanted: () => held, starting: () => onShrink(id, true) }),
            removed, // nobody waits for the work on a removed file
        ]);
        uppy.off('file-removed', onRemoved);
        if (!held) {
            return false;
        }
        if (!asPicked) {
            made.set(file.data, shrunk);
            onShrink(id, false);
        }
        const { file: data, before, after } = shrunk;
        if (after) {
            uppy.setFileState(id, {
                data,
                name: data.name,
                type: data.type,
                size: data.size,
                extension: data.name.split('.').pop(),
                meta: { ...uppy.getFile(id).meta, name: data.name, type: data.type, width: after.width, height: after.height, shrunkFrom: before.size },
            });
        } else if (maxBytes && file.size > maxBytes) {
            uppy.removeFile(id);
            limit(maxBytes);
            refused(file, asPicked || shrunk.unfit ? 'too_large' : 'resize_failed');

            return false;
        }

        return true;
    }

    // Uppy hands the plugin a batch (the files of one drop) whole. Here each file goes to it on its own, once
    // ready, so none waits for another; the batch stays one, and `complete` fires when its last file is over.
    const { addUploader } = uppy;
    uppy.addUploader = (send) => addUploader.call(uppy, (ids, batch) => Promise.all(ids.map(async (id) => {
        if (await prepare(id)) {
            await send([id], batch);
        }
    })));
}

/**
 * Wire the presign/register (R2) or XHR (local dev) upload plugin onto an Uppy instance from the
 * island's data-* config. Returns { directToStorage, registerFile } — the caller calls registerFile
 * on each `upload-success` (R2 path) to finalize the row (the real magic-byte/size/hash gate).
 *
 * @param {import('@uppy/core').Uppy} uppy
 * @param {DOMStringMap} cfg  the island element's dataset (disk, presignUrl, registerUrl, uploadUrl)
 * @param {typeof import('@uppy/aws-s3').default} AwsS3
 * @param {typeof import('@uppy/xhr-upload').default} XHRUpload
 */
export function usePipeline(uppy, cfg, AwsS3, XHRUpload) {
    const directToStorage = cfg.disk !== 'local';

    if (directToStorage) {
        uppy.use(AwsS3, {
            shouldUseMultipart: false, // one signed PUT per file (≤ 10MB cap)
            // `signal`: aborted once the file leaves Uppy. The same picture picked again has the same id, so what
            // answers late for the first one must not be written on the second.
            async getUploadParameters(file, { signal } = {}) {
                // a picture made smaller here has its sides already (shrinkFirst)
                const dims = file.meta.width ? null : await imageDimensions(file);
                signal?.throwIfAborted();
                if (dims) {
                    uppy.setFileMeta(file.id, dims);
                }

                const { url, headers, tempKey } = await presign(cfg.presignUrl, file, {}, signal);
                signal?.throwIfAborted();
                uppy.setFileMeta(file.id, { tempKey });

                return { method: 'PUT', url, headers, fields: {} };
            },
        });
    } else {
        uppy.use(XHRUpload, {
            endpoint: cfg.uploadUrl,
            method: 'POST',
            fieldName: 'file',
            formData: true,
            headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrfToken() },
            // a refusal is final; only a lost connection or a server fault is sent again
            shouldRetry: (xhr) => xhr.status === 0 || xhr.status >= 500,
            // the server's answer to a refused file becomes the error Uppy reports (its reason code and
            // sentence); without this Uppy reports only the HTTP status text
            onAfterResponse(xhr) {
                globalThis.bsSessionTouch?.(xhr);
                if (xhr.status < 400) {
                    return;
                }
                let body = {};
                try {
                    body = JSON.parse(xhr.responseText) || {};
                } catch {
                    // not JSON (a proxy's page): the plain fallback below
                }

                throw withReason(new Error(body.message || 'Tải lên thất bại.'), body.reason, xhr.status);
            },
        });
    }

    // Finalize one direct-to-R2 file. Returns true on a recorded row and throws on a server rejection
    // (e.g. a spoofed file caught by the magic-byte sniff). The caller surfaces the failure.
    async function registerFile(file) {
        await registerUpload(cfg.registerUrl, { tempKey: file.meta.tempKey, name: file.name, folder: file.meta.folder });

        return true;
    }

    return { directToStorage, registerFile };
}
