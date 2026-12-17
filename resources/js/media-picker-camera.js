// Picker «Chụp ảnh» pane (board 13). Opens the camera with getUserMedia inside the board's
// viewfinder; the shutter draws the current frame to a canvas and turns it into a JPEG file, which
// is handed to the «Ảnh trong máy» uploader (the same presign → R2 → register pipeline and the same
// server-side checks as any picked file). Where no camera can be opened — permission refused, no
// camera, not a secure page — the viewfinder line says so and the shutter falls back to the
// device's own camera through `<input type="file" accept="image/*" capture>`.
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
 * @param {(file: File) => void} handOff stages the file and opens the device pane's uploader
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
        stop();
        if (!navigator.mediaDevices?.getUserMedia) {
            showFailure();

            return;
        }
        try {
            const s = await navigator.mediaDevices.getUserMedia({
                video: { facingMode: { ideal: facing }, width: { ideal: 1920 }, height: { ideal: 1080 } },
                audio: false,
            });
            if (gone) {
                s.getTracks().forEach((t) => t.stop());

                return;
            }
            stream = s;
            video.srcObject = s;
            await video.play().catch(() => {});
            failed = false;
            video.hidden = false;
            wait.hidden = true;
            live.hidden = false;
            const cams = (await navigator.mediaDevices.enumerateDevices()).filter((d) => d.kind === 'videoinput');
            switchBtn.disabled = cams.length < 2;
        } catch {
            if (!gone) {
                showFailure();
            }
        }
    }

    function shoot() {
        if (failed || !stream || !video.videoWidth) {
            input.click();

            return;
        }
        const canvas = document.createElement('canvas');
        canvas.width = video.videoWidth;
        canvas.height = video.videoHeight;
        canvas.getContext('2d').drawImage(video, 0, 0, canvas.width, canvas.height);
        canvas.toBlob((blob) => {
            if (!blob) {
                return;
            }
            const file = new File([blob], `chup-anh-${stamp(new Date())}.jpg`, { type: 'image/jpeg' });
            remember(file);
            handOff(file);
        }, 'image/jpeg', 0.9);
    }

    switchBtn.addEventListener('click', () => {
        facing = facing === 'environment' ? 'user' : 'environment';
        start();
    });
    shootBtn.addEventListener('click', shoot);
    addBtn.addEventListener('click', shoot);
    input.addEventListener('change', () => {
        const file = input.files?.[0];
        input.value = '';
        if (file) {
            remember(file);
            handOff(file);
        }
    });

    drawShots();
    start();

    return {
        destroy() {
            gone = true;
            stop();
        },
    };
}
