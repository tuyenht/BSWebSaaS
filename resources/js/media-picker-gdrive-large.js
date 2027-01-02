// A large picture chosen in Google Drive: fetched from our server in parts, made smaller here and sent up as a
// picture from the computer is. The Drive pane (media-picker-gdrive.js) loads this only for such a picture.
// Nothing goes up once the pick was given up.

import { shrinkPicture } from './media-shrink.js';
import { csrfToken, post, presign, registerUpload } from './media-upload-pipeline.js';

const refused = (reason, size) => ({ kind: 'ok', status: 422, data: { reason, size } });

/**
 * Brings one picture in. What is done of it stays in `job`, so that a second call goes on from there.
 *
 * @param {{ name: string, type: string, folder: string, parts: Blob[], whole: number|null, made?: File, from?: number }} job
 * @param {{ cfg: DOMStringMap, part: (n: number) => Promise<object|null>, wanted: () => boolean, sending: () => void,
 *           timed: (work: (signal: AbortSignal) => Promise<object>) => Promise<object|null>, silent: (res: Response) => object|null }} o
 *   part: one part of the picture, as an answer of the pane; wanted: false once the pick was given up;
 *   sending: called as the smaller picture starts to go up; timed: runs a request the pane can stop; silent: what
 *   an answer without words of its own means to the pane
 * @returns {Promise<object|null|undefined>}  the pane's answer, null when nobody waits for it any more; undefined
 *   when the picture is to come as it is
 */
export async function bringSmaller(job, o) {
    if (!job.made) {
        for (let got = weigh(job); job.whole === null || got < job.whole; got = weigh(job)) {
            const answer = await o.part(job.parts.length);
            if (answer?.kind !== 'ok' || answer.status !== 200) {
                if (answer?.status === 422) { // the file may be another one by now: the next try begins anew
                    Object.assign(job, { parts: [], whole: null });
                }

                return answer;
            }
            const { bytes, whole } = answer.data;
            // the file was changed in Drive meanwhile: what came does not belong together
            if (!bytes?.size || got + bytes.size > whole || whole !== (job.whole ?? whole)) {
                Object.assign(job, { parts: [], whole: null });

                return refused('fetch_failed');
            }
            job.parts.push(bytes);
            job.whole = whole;
        }
        const picture = new Blob(job.parts, { type: job.type });
        const maxBytes = Number(o.cfg.maxBytes) || null;
        const { file, before, after, unfit } = await shrinkPicture(picture, { name: job.name, maxBytes, wanted: o.wanted });
        if (!o.wanted()) {
            return null;
        }
        job.parts = [];
        if (!after) {
            return maxBytes && picture.size > maxBytes ? refused(unfit ? 'too_large' : 'resize_failed', picture.size) : undefined;
        }
        Object.assign(job, { made: file, from: before.size });
    }
    o.sending();

    return o.timed(async (signal) => {
        try {
            await (o.cfg.disk === 'local' ? toServer : toStorage)(job, o.cfg, signal);
        } catch (error) {
            return (error.res && o.silent(error.res))
                || (error.reason && error.reason !== 'unexpected' ? { kind: 'ok', status: 422, data: { reason: error.reason, message: error.message } } : { kind: 'network' });
        }

        return { kind: 'ok', status: 200, data: { size: job.made.size, from: job.from } };
    });
}

const weigh = (job) => job.parts.reduce((sum, part) => sum + part.size, 0);

async function toStorage({ made, folder }, cfg, signal) {
    const { url, headers, tempKey } = await presign(cfg.presignUrl, made, {}, signal);
    const put = await fetch(url, { method: 'PUT', headers, body: made, signal });
    if (!put.ok) {
        throw new Error('not stored');
    }
    await registerUpload(cfg.registerUrl, { tempKey, name: made.name, folder }, signal);
}

/** Without direct storage (development) the file goes through the server, as the uploader sends it then. */
async function toServer({ made, folder }, cfg, signal) {
    const body = new FormData();
    body.append('file', made, made.name);
    body.append('folder', folder);
    await post(cfg.uploadUrl, { headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrfToken() }, body, signal }, 'Tải lên thất bại.');
}
