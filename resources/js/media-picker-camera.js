// Picker «Chụp ảnh» pane (board 13). Opens the camera with getUserMedia inside the board's
// viewfinder; the shutter draws the current frame to a canvas and turns it into a JPEG file, which
// is handed to the «Ảnh trong máy» uploader (the same presign → R2 → register pipeline and the same
// server-side checks as any picked file). Where no camera can be opened — permission refused, no
// camera, not a secure page — the viewfinder line says so and the shutter falls back to the
// device's own camera through `<input type="file" accept="image/*" capture>`.
//
// The camera is never left on: destroy() stops every track, and the island calls it when the picker
// closes, when the pane is left and before a wire:navigate. Each start() is numbered, so a stream
// that arrives after a newer start (or after destroy) is stopped at once instead of kept.
//
// The pane leaves on each shot (the upload list lives in the device pane), so the «Ảnh đã chụp» row
// keeps this page's shots in a module-level list and shows them again when the pane is reopened.

const MAX_SHOTS = 8;
const shots = [];

function stamp(d) {
    const p = (n) => String(n).padStart(2, '0');

    return `${d.getFullYear()}${p(d.getMonth() + 1)}${p(d.getDate())}-${p(d.getHours())}${p(d.getMinutes())}${p(d.getSeconds())}`;
}

function remember(file) {
    shots.push(URL.createObjectURL(file));
    while (shots.length > MAX_SHOTS) {
        URL.revokeObjectURL(shots.shift());
    }
}

/**
 * @param {HTMLElement} el the pane's island
 * @param {(files: File[]) => void} handOff stages the files and opens the device pane's uploader
 */
export function createPickerCamera(el, handOff) {
    const video = el.querySelector('[data-cam-video]');
    const wait = el.querySelector('[data-cam-wait]');
    const msg = el.querySelector('[data-cam-msg]');
    const live = el.querySelector('[data-cam-live]');
    const switchBtn = el.querySelector('[data-cam-switch]');
    const shootBtn = el.querySelector('[data-cam-shoot]');
    const addBtn = el.querySelector('[data-cam-add]');
    const shotsEl = el.querySelector('[data-cam-shots]');
    const row = el.querySelector('[data-cam-row]');
    const input = el.querySelector('[data-cam-input]');

    let stream = null;
    let facing = 'environment';
    let failed = false;
    let gone = false;
    let request = 0; // numbers each start(); only the newest may keep its stream
    let count = 0; // numbers the shots in their file names

    function drawShots() {
        row.querySelectorAll('img').forEach((img) => img.remove());
        for (const url of shots) {
            const img = document.createElement('img');
            img.src = url;
            img.alt = '';
            row.insertBefore(img, addBtn);
        }
        shotsEl.hidden = shots.length === 0;
    }

    function stop() {
        stream?.getTracks().forEach((t) => t.stop());
        stream = null;
        live.hidden = true;
    }

    function showFailure() {
        failed = true;
        stop();
        video.hidden = true;
        wait.hidden = false;
        msg.textContent = el.dataset.msgError || msg.textContent;
        switchBtn.disabled = true;
    }

    async function start() {
        const mine = ++request;
        const stale = () => gone || mine !== request;
        stop();
        switchBtn.disabled = true; // until this camera is on: a second press cannot open a second stream
        if (!navigator.mediaDevices?.getUserMedia) {
            showFailure();

            return;
        }
        try {
            const s = await navigator.mediaDevices.getUserMedia({
                video: { facingMode: { ideal: facing }, width: { ideal: 1920 }, height: { ideal: 1080 } },
                audio: false,
            });
            if (stale()) {
                s.getTracks().forEach((t) => t.stop());

                return;
            }
            stream = s;
            video.srcObject = s;
            await video.play().catch(() => {});
            if (stale()) {
                return; // a newer start() or destroy() has already stopped this stream
            }
            failed = false;
            video.hidden = false;
            wait.hidden = true;
            live.hidden = false;
            const cams = (await navigator.mediaDevices.enumerateDevices()).filter((d) => d.kind === 'videoinput');
            if (!stale()) {
                switchBtn.disabled = cams.length < 2;
            }
        } catch {
            if (!stale()) {
                showFailure();
            }
        }
    }

    // A shot is encoded and staged in the same click (toDataURL, not the async toBlob), so every shot
    // taken before the pane is swapped for the uploader is already in the staged list the uploader
    // collects: quick shots in a row are all kept, none can land after the uploader has started.
    function jpeg(canvas) {
        const data = atob(canvas.toDataURL('image/jpeg', 0.9).split(',')[1]);
        const bytes = new Uint8Array(data.length);
        for (let i = 0; i < data.length; i++) {
            bytes[i] = data.charCodeAt(i);
        }
        count++;

        return new File([bytes], `chup-anh-${stamp(new Date())}-${count}.jpg`, { type: 'image/jpeg' });
    }

    function keep(file) {
        remember(file);
        handOff([file]);
    }

    function shoot() {
        if (gone) {
            return;
        }
        if (failed) {
            input.click(); // no camera here: the device's own camera through the file input

            return;
        }
        if (!stream || !video.videoWidth) {
            return; // still opening
        }
        const canvas = document.createElement('canvas');
        canvas.width = video.videoWidth;
        canvas.height = video.videoHeight;
        canvas.getContext('2d').drawImage(video, 0, 0, canvas.width, canvas.height);
        keep(jpeg(canvas));
    }

    switchBtn.addEventListener('click', () => {
        if (switchBtn.disabled) {
            return;
        }
        facing = facing === 'environment' ? 'user' : 'environment';
        start();
    });
    shootBtn.addEventListener('click', shoot);
    addBtn.addEventListener('click', shoot);
    input.addEventListener('change', () => {
        const file = input.files?.[0];
        input.value = '';
        if (file && !gone) {
            keep(file);
        }
    });

    drawShots();
    start();

    return {
        destroy() {
            gone = true;
            request++;
            stop();
            video.srcObject = null;
        },
    };
}
