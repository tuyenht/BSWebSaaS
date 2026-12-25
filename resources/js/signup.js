// The sign-up pages (steps 1–4): show or hide the password, the six code boxes, the resend countdown,
// one send per press, the address check of step 3 and the progress of step 4. Every form works without
// this file; it only makes them easier to fill in.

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
// (Back, or the browser's kept copy of it), or 8 seconds without an answer, allows a new press.
// Nothing changes how it looks.
const once = [...document.querySelectorAll('form[data-su-once]')];
once.forEach((form) => {
    let timer;
    form.addEventListener('submit', (e) => {
        if (e.defaultPrevented) {
            return;
        }
        if (form.dataset.suSent) {
            e.preventDefault();
            return;
        }
        form.dataset.suSent = '1';
        // The button itself stays enabled: a stopped or failed send must never leave it dead, and a
        // greyed button is not on the board. Stop or Esc can be followed by a fresh press after a moment.
        // Counted from the newest send: one the bot check held first (sf-turnstile.js) starts the wait again.
        window.clearTimeout(timer);
        timer = window.setTimeout(() => delete form.dataset.suSent, 8000);
    });
});
window.addEventListener('pageshow', () => {
    once.forEach((form) => delete form.dataset.suSent);
});

// Step 3 «Địa chỉ xem thử» (and «Thử lại» when the address must change): suggested from the website's
// name until the person edits it, and checked a moment after the typing stops («Dùng được», or why
// not). Only an answer to the newest check is shown; no answer shows nothing, and the form is checked
// again when it is sent.
const slug = document.querySelector('[data-su-slug]');
const slugMsg = document.querySelector('[data-su-slug-msg]');
if (slug && slugMsg) {
    const box = slug.closest('[data-su-address]');
    const okTpl = document.querySelector('[data-su-slug-ok]');
    const badTpl = document.querySelector('[data-su-slug-bad]');
    const siteName = document.querySelector('[data-su-site-name]');
    const max = slug.maxLength > 0 ? slug.maxLength : 40;
    // lower case without Vietnamese marks, words joined by dashes, as the admin's address names
    const fold = (s) => String(s ?? '').normalize('NFC').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/đ/g, 'd');
    const suggest = (text) => fold(text).replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, max).replace(/-+$/g, '');
    let edited = slug.value !== '' && (!siteName || suggest(siteName.value) !== slug.value);
    let timer = null;
    let asked = 0;
    const show = (tpl, text, bad) => {
        slugMsg.replaceChildren();
        if (tpl) {
            const line = tpl.content.firstElementChild.cloneNode(true);
            line.querySelector('span').textContent = text;
            slugMsg.append(line);
        }
        box?.classList.toggle('bad', bad);
        if (bad) {
            slug.setAttribute('aria-invalid', 'true');
        } else {
            slug.removeAttribute('aria-invalid');
        }
    };
    const check = () => {
        const value = slug.value.trim();
        const mine = ++asked;
        if (value === '') {
            show(null, '', false);
            return;
        }
        fetch(`${slug.dataset.check}?slug=${encodeURIComponent(value)}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            .then((response) => (response.status === 200 ? response.json() : null))
            .then((answer) => {
                if (mine === asked && answer && typeof answer.ok === 'boolean') {
                    show(answer.ok ? okTpl : badTpl, String(answer.message ?? ''), !answer.ok);
                }
            })
            .catch(() => {});
    };
    const later = () => {
        window.clearTimeout(timer);
        timer = window.setTimeout(check, 500);
    };
    slug.addEventListener('input', () => {
        edited = slug.value !== '';
        later();
    });
    siteName?.addEventListener('input', () => {
        if (!edited) {
            slug.value = suggest(siteName.value);
            later();
        }
    });
}

// Step 4a: asks for the state of the website being made until the run ends (ready or failed, or lost
// on the way), then draws the page again. No time limit: it keeps asking, every 2 to 5 seconds, for as
// long as the page is open. A lost connection is said under the bar, and the asking goes on.
const poll = document.querySelector('[data-su-poll]');
if (poll) {
    const offline = poll.querySelector('[data-su-offline]');
    let wait = 2000;
    const ask = () => {
        fetch(poll.dataset.suPoll, { headers: { Accept: 'application/json' }, credentials: 'same-origin', cache: 'no-store' })
            .then((response) => {
                if (response.status === 404) {
                    window.location.reload();
                    return null;
                }
                if (!response.ok) {
                    throw new Error(String(response.status));
                }
                return response.json();
            })
            .then((answer) => {
                if (!answer) {
                    return;
                }
                if (offline) {
                    offline.textContent = '';
                }
                if (!['queued', 'running'].includes(answer.state) || answer.stale) {
                    window.location.reload();
                    return;
                }
                wait = Math.min(wait + 1000, 5000);
                window.setTimeout(ask, wait);
            })
            .catch(() => {
                if (offline) {
                    offline.textContent = offline.dataset.text;
                }
                wait = Math.min(wait * 2, 15000);
                window.setTimeout(ask, wait);
            });
    };
    window.setTimeout(ask, wait);
}
