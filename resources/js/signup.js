// The sign-up pages (steps 1–2): show or hide the password, the six code boxes, the resend countdown,
// one send per press. Every form works without this file; it only makes them easier to fill in.

// «Hiện» / «Ẩn» beside the password: shown only once this script runs.
document.querySelectorAll('[data-su-reveal]').forEach((button) => {
    const input = document.getElementById(button.getAttribute('aria-controls'));
    const label = button.querySelector('[data-su-label]');
    if (!input || !label) {
        return;
    }
    button.hidden = false;
    button.addEventListener('click', () => {
        const show = input.type === 'password';
        input.type = show ? 'text' : 'password';
        button.setAttribute('aria-pressed', String(show));
        label.textContent = show ? button.dataset.hide : button.dataset.show;
    });
});

// Six boxes, one digit each: typing moves on, a pasted or autofilled code fills them all, Backspace
// on an empty box goes back. «Xác minh» looks unavailable until all six are filled.
const boxes = [...document.querySelectorAll('[data-su-digit]')];
const verify = document.querySelector('[data-su-verify]');
if (boxes.length && verify && !boxes[0].disabled) {
    const sync = () => {
        const full = boxes.every((box) => /^\d$/.test(box.value));
        verify.classList.toggle('su-btn--dis', !full);
        verify.classList.toggle('su-btn--f', full);
        verify.setAttribute('aria-disabled', String(!full));
    };
    const spread = (from, text) => {
        const digits = text.replace(/\D/g, '').slice(0, boxes.length - from).split('');
        digits.forEach((digit, i) => {
            boxes[from + i].value = digit;
        });
        boxes[Math.min(from + digits.length, boxes.length - 1)].focus();
        sync();
    };
    boxes.forEach((box, i) => {
        box.addEventListener('focus', () => box.select());
        box.addEventListener('input', () => {
            const typed = box.value.replace(/\D/g, '');
            box.value = '';
            if (typed) {
                spread(i, typed);
            } else {
                sync();
            }
        });
        box.addEventListener('keydown', (e) => {
            if (e.key === 'Backspace' && !box.value && i > 0) {
                e.preventDefault();
                boxes[i - 1].value = '';
                boxes[i - 1].focus();
                sync();
            } else if (e.key === 'ArrowLeft' && i > 0) {
                boxes[i - 1].focus();
            } else if (e.key === 'ArrowRight' && i < boxes.length - 1) {
                boxes[i + 1].focus();
            }
        });
        box.addEventListener('paste', (e) => {
            e.preventDefault();
            spread(i, e.clipboardData?.getData('text') ?? '');
        });
    });
    verify.form.addEventListener('submit', (e) => {
        if (verify.getAttribute('aria-disabled') === 'true') {
            e.preventDefault();
            boxes.find((box) => !box.value)?.focus();
        }
    });
    sync();
}

// «Gửi lại sau 0:45» counts down, then gives way to «Gửi lại mã».
const wait = document.querySelector('[data-su-resend-in]');
const resend = document.querySelector('[data-su-resend]');
if (wait && resend) {
    const end = Date.now() + Number(wait.dataset.suResendIn) * 1000;
    const tick = () => {
        const left = Math.max(0, Math.ceil((end - Date.now()) / 1000));
        if (left === 0) {
            wait.hidden = true;
            resend.hidden = false;
            return;
        }
        wait.textContent = wait.dataset.text.replace(':time', `${Math.floor(left / 60)}:${String(left % 60).padStart(2, '0')}`);
        setTimeout(tick, 1000);
    };
    tick();
}

// «Tiếp tục» and «Xác minh» send their form once: a second press (or Enter) while the first is on its
// way is ignored, so the answer to the first press is the page that shows. Coming back to the page
// (Back, or the browser's kept copy of it) frees the button again. Nothing changes how it looks.
const once = [...document.querySelectorAll('form[data-su-once]')];
once.forEach((form) => {
    form.addEventListener('submit', (e) => {
        if (e.defaultPrevented) {
            return;
        }
        if (form.dataset.suSent) {
            e.preventDefault();
            return;
        }
        form.dataset.suSent = '1';
        form.querySelectorAll('button[type="submit"]:not(:disabled)').forEach((button) => {
            button.disabled = true;
            button.dataset.suHeld = '1';
        });
    });
});
window.addEventListener('pageshow', () => {
    once.forEach((form) => {
        delete form.dataset.suSent;
        form.querySelectorAll('[data-su-held]').forEach((button) => {
            button.disabled = false;
            delete button.dataset.suHeld;
        });
    });
});
