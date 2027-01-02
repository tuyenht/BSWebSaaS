// A large picture is made smaller in the browser before it is uploaded: one wider than MAX_WIDTH becomes
// that wide, its height in proportion, which also takes a phone's 20 MB photo under the server's limit.
// The width counts because the website serves pictures by width: a tall screenshot within it keeps its
// size. The library page, the picture picker, «Chụp ảnh» (media-upload-pipeline.js) and «Thay tệp»
// (admin-media-drawer.js) send pictures through here; the server checks the file it gets as it checks any
// other. The copy carries the picture alone: what the camera wrote beside it (place, date) stays behind.
//
// Only JPEG, PNG and still WebP pictures are touched, and only when they are too wide or over the
// server's limit; an animation would lose its frames. Whatever goes wrong, the caller gets the original
// back: a picture is never lost or blocked by this step. It does wait: for its turn, as one picture is
// worked on at a time, and then LIMIT_MS at the most. Files that need no work do not wait for it.

/** The widest a picture is uploaded, in pixels, as it is seen (after its EXIF turn). */
export const MAX_WIDTH = 2560;
const MAX_SOURCE = 50 * 1048576; // a heavier picture is not decoded
const MAX_PIXELS = 100_000_000; // nor one with more: the browser decodes it full size, which can end a phone's tab
const WEBP_MAX_SIDE = 16383; // the format holds no longer side
const QUALITY = 0.85;
const LIMIT_MS = 30_000; // for one picture, from its turn on
const EXT = { 'image/jpeg': 'jpg', 'image/png': 'png', 'image/webp': 'webp' };

/**
 * The size a file may have when it is chosen: a picture that can be shrunk may be heavier than the
 * server's limit, every other file may not.
 *
 * @param {{ name?: string, type?: string }} file
 * @param {number|null} maxBytes  the server's limit
 */
export function sizeLimit(file, maxBytes) {
    const picture = file.type ? file.type in EXT : /\.(jpe?g|png|webp)$/i.test(file.name || '');

    return maxBytes && picture ? Math.max(maxBytes, MAX_SOURCE) : maxBytes;
}

/**
 * The file to upload for `blob`: a smaller copy, with the sizes before and after, or `blob` itself
 * (`unfit` then tells that it is no still picture: it moves, or its bytes are not of its type).
 * Never rejects. One picture is worked on at a time, so a batch of photos does not fill the memory.
 *
 * @param {Blob} blob
 * @param {{ name?: string, type?: string, maxBytes?: number|null, keepType?: boolean, wanted?: () => boolean,
 *           starting?: () => void, tools?: typeof browserTools, limitMs?: number }} [o]
 *   keepType: the copy must have the type of the original; wanted: false once nobody waits for the
 *   answer (the file was taken off the list, the dialog closed), which ends the work early;
 *   starting: called as the decoding begins, so only for a picture that is being made smaller
 * @returns {Promise<{ file: Blob, unfit?: boolean, before?: { size: number, width: number, height: number }, after?: { size: number, width: number, height: number } }>}
 */
export async function shrinkPicture(blob, o = {}) {
    const { type = blob.type, maxBytes = null, limitMs = LIMIT_MS } = o;
    if (!(type in EXT)) {
        return { file: blob };
    }
    try {
        const head = await within(limitMs, () => readHead(blob, type));
        if (!head || head.animated) {
            return { file: blob, unfit: true };
        }
        if (blob.size > MAX_SOURCE || head.width * head.height > MAX_PIXELS || (head.width <= MAX_WIDTH && !(maxBytes && blob.size > maxBytes))) {
            return { file: blob };
        }

        return await inTurn(() => within(limitMs, (late) => redraw(blob, head, { ...o, type, maxBytes }, late)));
    } catch {
        return { file: blob };
    }
}

let turn = Promise.resolve();

function inTurn(work) {
    const run = turn.then(work);
    turn = run.catch(() => {});

    return run;
}

/** `work`'s answer, or a rejection after `ms`; `late()` then tells the work that nobody waits for it. */
function within(ms, work) {
    let timer;
    let over = false;
    const end = new Promise((_, reject) => {
        timer = setTimeout(() => {
            over = true;
            reject(new Error('took too long'));
        }, ms);
    });

    return Promise.race([work(() => over), end]).finally(() => clearTimeout(timer));
}

async function redraw(blob, head, { name = blob.name, type, maxBytes, keepType = false, wanted = () => true, starting, tools = browserTools }, late) {
    const goOn = () => {
        if (late() || !wanted()) {
            throw new Error('no longer wanted');
        }
    };
    goOn();
    starting?.();
    const picture = await tools.decode(blob, head.width > MAX_WIDTH ? MAX_WIDTH : null);
    let width, height, sheet;
    try {
        goOn();
        if ((picture.width - picture.height) * (head.width - head.height) < 0) {
            throw new Error('turned another way than its head says');
        }
        width = Math.min(picture.width, MAX_WIDTH);
        height = Math.max(1, Math.round((picture.height * width) / picture.width));
        sheet = tools.draw(picture.image, width, height, !head.alpha);
    } finally {
        picture.close();
    }

    let out;
    try {
        // a browser that cannot write a type answers with a PNG instead: that is not the type asked for
        const write = async (as) => {
            goOn();
            if (as === 'image/webp' && Math.max(width, height) > WEBP_MAX_SIDE) {
                return null;
            }
            const made = await sheet.encode(as);

            return made?.type === as ? made : null;
        };
        out = await write(type);
        if (!keepType && type === 'image/png' && out && maxBytes && out.size > maxBytes) {
            out = await write('image/webp');
        } else if (!keepType && type === 'image/webp' && !out) {
            out = await write(head.alpha ? 'image/png' : 'image/jpeg');
        }
    } finally {
        sheet.free();
    }
    if (!out?.size || out.size >= blob.size || (maxBytes && out.size > maxBytes)) {
        return { file: blob };
    }

    return {
        file: new File([out], out.type === type ? name : rename(name, EXT[out.type]), { type: out.type, lastModified: blob.lastModified }),
        before: { size: blob.size, width: head.width, height: head.height },
        after: { size: out.size, width, height },
    };
}

function rename(name, ext) {
    const dot = name.lastIndexOf('.');

    return (dot > 0 ? name.slice(0, dot) : name) + '.' + ext;
}

// ── What the first bytes say ─────────────────────────────────────────────────

/**
 * The sides of a picture as it is seen (a JPEG's EXIF turn counted) and whether it may have transparent
 * parts, read from its head so that a picture within the limits is never decoded here. `{ animated: true }`
 * for an animation; null for a file whose bytes are not of its type.
 */
async function readHead(blob, type) {
    let from = 0;
    let bytes = new ArrayBuffer(0);
    const at = async (pos, length) => {
        if (pos < from || pos + length > from + bytes.byteLength) {
            from = pos;
            bytes = await blob.slice(pos, pos + 65536).arrayBuffer();
        }

        return new DataView(bytes, pos - from, length); // throws past the end of the file
    };

    return { 'image/jpeg': jpegHead, 'image/png': pngHead, 'image/webp': webpHead }[type](at, blob.size);
}

async function jpegHead(at, size) {
    if ((await at(0, 2)).getUint16(0) !== 0xffd8) {
        return null;
    }
    let onItsSide = false;
    for (let pos = 2; pos < size; ) {
        const part = await at(pos, 4);
        const marker = part.getUint8(1);
        if (part.getUint8(0) !== 0xff || marker === 0xda) {
            return null; // not a marker, or the picture data with no frame before it
        }
        if (marker === 0xff) {
            pos += 1; // a fill byte
            continue;
        }
        if (marker >= 0xc0 && marker <= 0xcf && ![0xc4, 0xc8, 0xcc].includes(marker)) {
            const frame = await at(pos + 5, 4);
            const sides = [frame.getUint16(2), frame.getUint16(0)];
            const [width, height] = onItsSide ? sides.reverse() : sides;

            return { width, height, alpha: false };
        }
        const length = part.getUint16(2);
        if (marker === 0xe1) {
            onItsSide ||= exifTurn(await at(pos + 4, length - 2)) >= 5; // 5 to 8 swap the sides
        }
        pos += 2 + length;
    }

    return null;
}

/** The orientation (1 to 8, 0 for none) an APP1 segment gives; 1 when it holds something else than EXIF, a damaged one or no such value. */
function exifTurn(segment) {
    if (segment.byteLength < 16 || segment.getUint32(0) !== 0x45786966) {
        return 1;
    }
    const little = segment.getUint16(6) === 0x4949;
    try {
        const list = 6 + segment.getUint32(10, little);
        for (let i = 0; i < segment.getUint16(list, little); i++) {
            const entry = list + 2 + i * 12;
            if (segment.getUint16(entry, little) === 0x0112) {
                const turn = segment.getUint16(entry + 8, little);

                return turn >= 1 && turn <= 8 ? turn : 1;
            }
        }
    } catch {
        // it points past its own end: browsers show such a picture unturned
    }

    return 1;
}

async function pngHead(at, size) {
    const head = await at(0, 26);
    if (head.getUint32(0) !== 0x89504e47 || head.getUint32(4) !== 0x0d0a1a0a) {
        return null;
    }
    const [width, height] = [head.getUint32(16), head.getUint32(20)];
    let alpha = ![0, 2].includes(head.getUint8(25)); // grey or colour with no transparency of their own
    for (let pos = 8; pos < size; ) {
        const chunk = await at(pos, 8);
        const kind = chunk.getUint32(4);
        if (kind === 0x6163544c) {
            return { animated: true }; // acTL
        }
        if (kind === 0x49444154) {
            return { width, height, alpha }; // IDAT: the picture starts
        }
        alpha ||= kind === 0x74524e53; // tRNS
        pos += 12 + chunk.getUint32(0);
    }

    return null;
}

async function webpHead(at) {
    const head = await at(0, 30);
    if (head.getUint32(0) !== 0x52494646 || head.getUint32(8) !== 0x57454250) {
        return null;
    }
    const kind = head.getUint32(12);
    if (kind === 0x56503858) { // VP8X
        const flags = head.getUint8(20);
        const side = (pos) => 1 + head.getUint16(pos, true) + head.getUint8(pos + 2) * 65536;

        return flags & 0x02 ? { animated: true } : { width: side(24), height: side(27), alpha: (flags & 0x10) !== 0 };
    }
    if (kind === 0x5650384c && head.getUint8(20) === 0x2f) { // VP8L
        const bits = head.getUint32(21, true);

        return { width: 1 + (bits & 0x3fff), height: 1 + ((bits >>> 14) & 0x3fff), alpha: ((bits >>> 28) & 1) === 1 };
    }
    if (kind === 0x56503820) { // VP8
        return { width: head.getUint16(26, true) & 0x3fff, height: head.getUint16(28, true) & 0x3fff, alpha: false };
    }

    return null;
}

// ── What the browser does ────────────────────────────────────────────────────

const browserTools = {
    /**
     * The picture turned as its EXIF says; `toWidth` has the browser bring it to that width as it decodes
     * (the height follows), so that a 45-megapixel photo is never drawn full size.
     */
    async decode(blob, toWidth) {
        try {
            const resize = toWidth ? { resizeWidth: toWidth, resizeQuality: 'high' } : {};
            const image = await createImageBitmap(blob, { imageOrientation: 'from-image', ...resize });
            if (image.width < (toWidth ?? 0)) {
                image.close(); // resized before it was turned
                throw new Error('not the width asked for');
            }

            return { image, width: image.width, height: image.height, close: () => image.close() };
        } catch {
            const url = URL.createObjectURL(blob);
            const close = () => URL.revokeObjectURL(url);
            const image = new Image();
            try {
                await new Promise((resolve, reject) => {
                    image.onload = resolve;
                    image.onerror = reject;
                    image.src = url;
                });
            } catch (e) {
                close();
                throw e;
            }

            return { image, width: image.naturalWidth, height: image.naturalHeight, close };
        }
    },

    draw(image, width, height, opaque) {
        const canvas = document.createElement('canvas');
        const free = () => {
            canvas.width = canvas.height = 0; // gives the memory back at once
        };
        try {
            canvas.width = width;
            canvas.height = height;
            const ctx = canvas.getContext('2d');
            // A canvas the browser has no memory for stays empty, and one it guards against fingerprinting
            // is read back as noise, both without an error: a known dot must come back as it was drawn.
            const dot = (x, y) => ctx.getImageData(x, y, 1, 1).data;
            ctx.fillStyle = 'rgb(40, 120, 200)';
            ctx.fillRect(0, 0, 1, 1);
            const probe = dot(0, 0);
            if ([40, 120, 200, 255].some((v, i) => Math.abs(probe[i] - v) > 4)) {
                throw new Error('the canvas cannot be used');
            }
            ctx.clearRect(0, 0, 1, 1);
            ctx.imageSmoothingQuality = 'high';
            ctx.drawImage(image, 0, 0, width, height);
            if (opaque && dot(width >> 1, height >> 1)[3] < 250) {
                throw new Error('nothing was drawn');
            }
        } catch (e) {
            free();
            throw e;
        }

        return { encode: (type) => new Promise((resolve) => canvas.toBlob(resolve, type, QUALITY)), free };
    },
};
