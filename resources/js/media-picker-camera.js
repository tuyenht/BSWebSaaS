// Picker «Chụp ảnh» pane (board 13). One of four states is shown at a time ([data-cam-state]):
//   live    the viewfinder, opened with getUserMedia; the shutter draws the current frame to a JPEG file
//   shot    the photo just taken: «Chụp lại» drops it, «Dùng ảnh này» hands it to the «Ảnh trong máy»
//           uploader (the same presign → R2 → register pipeline and the same server-side checks);
//           when that hand-off fails the photo stays and a one-line alert sits above the buttons
//   denied  the browser keeps the camera from this page (refused, not a secure page)
//   busy    another app holds the camera, or it is not ready (NotReadableError / TrackStartError)
//   none    the device has no camera
//
// The camera is never left on: it goes off as soon as a photo is taken («Chụp lại» opens it again) and
// destroy() stops every track; the island calls that when the picker closes, when the pane is left and
// before a wire:navigate. It is also off while nobody sees the page (the locked screen or the «session ended»
// dialog covers it, another tab is in front), and comes back with it.
// Each start() is numbered, so a stream that arrives after a newer start (or
// after destroy) is stopped at once instead of kept.
//
// The pane leaves when a photo is used (the upload list lives in the device pane), so the «Ảnh đã chụp»
// row keeps this page's used photos in a module-level list and shows them again when the pane is reopened.

const MAX_SHOTS = 8;
const shots = [];
// on <html> while the locked screen (admin-screen-lock.js) or the «session ended» dialog (admin-session.js) covers the tab
const COVERS = ['data-bs-covered', 'data-bs-session-ended'];
const unseen = () => document.hidden || COVERS.some((name) => document.documentElement.hasAttribute(name));
const BUSY = new Set(['NotReadableError', 'TrackStartError']); // held by another app, or not ready

function stamp(d) {
    const p = (n) => String(n).padStart(2, '0');

    return `${d.getFullYear()}${p(d.getMonth() + 1)}${p(d.getDate())}-${p(d.getHours())}${p(d.getMinutes())}${p(d.getSeconds())}`;
}

function forget() {
    shots.splice(0).forEach((url) => URL.revokeObjectURL(url));
}

function remember(file) {
    if (shots.length === 0) {
        document.addEventListener('livewire:navigating', forget, { once: true }); // another page starts with none
    }
    shots.push(URL.createObjectURL(file));
    while (shots.length > MAX_SHOTS) {
        URL.revokeObjectURL(shots.shift());
    }
}

/**
 * @param {HTMLElement} el the pane's island
 * @param {(files: File[]) => Promise<boolean>} handOff hands the files over and opens the device pane's
 *   uploader; false when that did not work (the photo then stays here, to be used again)
 */
export function createPickerCamera(el, handOff) {
    const find = (name) => el.querySelector(`[data-cam-${name}]`);
    const video = find('video');
    const wait = find('wait');
    const live = find('live');
    const switchBtn = find('switch');
    const shootBtn = find('shoot');
    const addBtn = find('add');
    const shotsEl = find('shots');
    const row = find('row');
    const photo = find('photo');
    const retakeBtn = find('retake');
    const useBtn = find('use');
    const retryBtns = [...el.querySelectorAll('[data-cam-retry]')];
    const sendErr = find('send-err');
    const panes = [...el.querySelectorAll('[data-cam-state]')];
    // where the keyboard goes on when the button it was on leaves with its state
    const main = { live: shootBtn, shot: useBtn, denied: el.querySelector('[data-cam-state="denied"] [data-cam-retry]'), busy: el.querySelector('[data-cam-state="busy"] [data-cam-retry]'), none: find('device') };

    let stream = null;
    let facing = 'environment';
    let gone = false;
    let request = 0; // numbers each start(); only the newest may keep its stream
    let file = null; // the photo just taken, not used yet
    let fileUrl = null;
    let locked = false; // the viewfinder was open when the page went out of sight

    function show(state) {
        const focused = panes.some((p) => p.dataset.camState !== state && p.contains(document.activeElement));
        panes.forEach((p) => {
            p.hidden = p.dataset.camState !== state;
        });
        if (focused) {
            main[state].focus();
        }
    }

    function stop() {
        stream?.getTracks().forEach((t) => t.stop());
        stream = null;
        video.srcObject = null;
        video.hidden = true;
        live.hidden = true;
        wait.hidden = false;
        switchBtn.disabled = true;
    }

    function dropPhoto() {
        if (fileUrl) {
            URL.revokeObjectURL(fileUrl);
        }
        file = null;
        fileUrl = null;
        photo.removeAttribute('src');
    }

    async function start() {
        const mine = ++request;
        const stale = () => gone || mine !== request;
        stop(); // «Đổi camera» stays off until this camera is on: a second press cannot open a second stream
        show('live');
        const reopened = locked;
        locked = unseen();
        if (locked) {
            return; // opens once the page shows again
        }
        if (!navigator.mediaDevices?.getUserMedia) {
            show('denied'); // not a secure page: the browser gives it no camera at all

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
                return; // a newer start(), a shot or destroy() has already stopped this stream
            }
            video.hidden = false;
            wait.hidden = true;
            live.hidden = false;
            if (reopened && document.activeElement === document.body) {
                shootBtn.focus({ preventScroll: true }); // the button the keyboard was on may still be off
            }
            const cams = (await navigator.mediaDevices.enumerateDevices()).filter((d) => d.kind === 'videoinput');
            if (!stale()) {
                switchBtn.disabled = cams.length < 2;
            }
        } catch (e) {
            if (!stale()) {
                stop();
                show(e?.name === 'NotFoundError' ? 'none' : BUSY.has(e?.name) ? 'busy' : 'denied');
            }
        }
    }

    function jpeg(canvas) {
        const data = atob(canvas.toDataURL('image/jpeg', 0.9).split(',')[1]);
        const bytes = new Uint8Array(data.length);
        for (let i = 0; i < data.length; i++) {
            bytes[i] = data.charCodeAt(i);
        }

        return new File([bytes], `chup-anh-${stamp(new Date())}.jpg`, { type: 'image/jpeg' });
    }

    function shoot() {
        if (gone || !stream || !video.videoWidth) {
            return; // closed, or still opening
        }
        const canvas = document.createElement('canvas');
        canvas.width = video.videoWidth;
        canvas.height = video.videoHeight;
        canvas.getContext('2d').drawImage(video, 0, 0, canvas.width, canvas.height);
        sendErr.hidden = true;
        file = jpeg(canvas);
        fileUrl = URL.createObjectURL(file);
        photo.src = fileUrl;
        request++; // a start() still finishing must not touch the pane any more
        stop();
        show('shot');
    }

    function retake() {
        if (gone || !file) {
            return;
        }
        dropPhoto();
        start();
    }

    async function use() {
        if (gone || !file || useBtn.disabled) {
            return;
        }
        const used = file;
        useBtn.disabled = retakeBtn.disabled = true; // one photo is handed over once
        sendErr.hidden = true; // a new try clears the old alert
        if (await handOff([used])) {
            remember(used);
        } else if (!gone) {
            useBtn.disabled = retakeBtn.disabled = false;
            sendErr.hidden = false;
            useBtn.focus();
        }
    }

    switchBtn.addEventListener('click', () => {
        if (gone || switchBtn.disabled) {
            return;
        }
        facing = facing === 'environment' ? 'user' : 'environment';
        start();
    });
    shootBtn.addEventListener('click', shoot);
    addBtn.addEventListener('click', shoot);
    retakeBtn.addEventListener('click', retake);
    useBtn.addEventListener('click', use);
    retryBtns.forEach((btn) => btn.addEventListener('click', () => {
        if (!gone) {
            start();
        }
    }));

    for (const url of shots) {
        const img = document.createElement('img');
        img.src = url;
        img.alt = '';
        row.insertBefore(img, addBtn);
    }
    shotsEl.hidden = shots.length === 0;
    const look = () => {
        if (unseen() ? !live.closest('[data-cam-state]').hidden && !locked : locked) {
            start();
        }
    };
    const lock = new window.MutationObserver(look);
    lock.observe(document.documentElement, { attributes: true, attributeFilter: COVERS });
    document.addEventListener('visibilitychange', look);
    start();

    return {
        destroy() {
            gone = true;
            lock.disconnect();
            document.removeEventListener('visibilitychange', look);
            request++;
            stop();
            dropPhoto();
        },
    };
}
