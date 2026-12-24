// The file fields of a lead form (fetched by sf-lead-form.js only when the page has one). The browser's own box stays
// what the keyboard and a screen reader use, and what is sent: here it is laid, unseen, over a drop frame, and over
// the chosen files once there are some. A file the field cannot take is refused at once, in words; the server judges
// every file again. In a form that requires a CV, the main button looks off while the CV or the consent tick is
// missing, a line says which, and a press goes to the first one missing instead of being sent.
const box = (pick) => pick.querySelector('input[type="file"]');
// true while this script itself sets the files: some browsers raise `change` for that too
let setting = false;
// the files the box held before a drop: a drop with nothing the field can take leaves them there
let former = [];

function keep(input, files) {
    setting = true;
    try {
        const list = new DataTransfer();
        files.forEach((file) => list.items.add(file));
        input.files = list.files;
    } catch {
        input.value = ''; // a browser that cannot rebuild the list keeps nothing rather than a refused file
    }
    setting = false;
}

function size(bytes) {
    const kb = Math.max(1, Math.round(bytes / 1024));

    return kb < 1024 ? `${kb} KB` : `${(bytes / 1048576).toLocaleString(document.documentElement.lang || undefined, { maximumFractionDigits: 1 })} MB`;
}

// the name as the server reads it: without the invisible marks and the signs it takes out (LeadFileKinds::cleanName)
const clean = (name) => name.replace(/[\x00-\x1F\x7F"<>|*?:\p{Cf}]+/gu, '').trim();
const ending = (name) => name.slice(name.lastIndexOf('.') + 1);

/** Why the field cannot take the file: the name of the sentence that says so, or '' when it can. */
function fault(pick, file) {
    const name = clean(file.name);
    if (name.lastIndexOf('.') < 1 || !box(pick).accept.split(',').includes(`.${ending(name).toLowerCase()}`)) {
        return 'wrong';
    }
    if (file.size === 0) {
        return 'empty';
    }

    return file.size > Number(pick.dataset.bytes) ? 'big' : '';
}

function draw(pick) {
    const files = [...box(pick).files];
    pick.querySelector('.lead-form__rows').replaceChildren(...files.map((file) => {
        const row = pick.querySelector('template').content.firstElementChild.cloneNode(true);
        const kind = ending(clean(file.name));
        row.dataset.kind = kind.toLowerCase();
        row.querySelector('.lead-form__row-name').textContent = file.name;
        row.querySelector('small').textContent = `${kind.toUpperCase()} · ${size(file.size)}`;

        return row;
    }));
    pick.querySelector('.lead-form__drop').hidden = files.length > 0;
    pick.querySelector('.lead-form__chosen').hidden = files.length === 0;
}

function describe(el, id, on) {
    const ids = (el.getAttribute('aria-describedby') ?? '').split(' ').filter((one) => one && one !== id);
    if (on) {
        ids.push(id);
    }
    if (ids.length) {
        el.setAttribute('aria-describedby', ids.join(' '));
    } else {
        el.removeAttribute('aria-describedby');
    }
}

/** Keeps the files the field can take, shows them, and says why the others were left out. */
function take(pick) {
    const input = box(pick);
    const files = [...input.files];
    const said = [];
    let good = files.filter((file) => {
        const why = fault(pick, file);
        if (why) {
            said.push(pick.dataset[why].replace(':name', () => file.name));
        }

        return !why;
    });
    if (good.length > Number(pick.dataset.max)) {
        good.length = Number(pick.dataset.max);
        said.unshift(pick.dataset.many); // first, so the cut below never leaves it out
    }
    const back = !good.length && former.length > 0;
    if (back) {
        good = former;
    }
    if (back || good.length < files.length) {
        keep(input, good);
    }
    draw(pick);

    const line = document.getElementById(`${input.id}--wrong`);
    line.lastElementChild.textContent = said.slice(0, 3).join(' ');
    line.setAttribute('role', 'alert');
    line.hidden = said.length === 0;
    describe(input, line.id, said.length > 0);
    // what the server said about the last send is answered by a new choice
    if (files.length) {
        for (const id of [`${input.id}--error`, `${input.id}--lost`]) {
            describe(input, id, false);
            document.getElementById(id)?.setAttribute('hidden', '');
        }
    }
    if (said.length && !back) {
        input.setAttribute('aria-invalid', 'true');
    } else if (back || (document.getElementById(`${input.id}--error`)?.hidden ?? true)) {
        input.removeAttribute('aria-invalid');
    }
}

/** What a form that requires a CV still waits for: the first empty CV box, the consent box not ticked. */
function missing(form) {
    return {
        cv: [...form.querySelectorAll('.lead-form__pick[data-cv]')].map(box).find((input) => input.required && !input.files.length),
        consent: form.querySelector('input[type="checkbox"][name="consent"][required]:not(:checked)'),
    };
}

/** Shows the main button on or off, and the line under it. Left alone while a send is going (data-label). */
export function refresh(form) {
    const line = form.querySelector('.lead-form__need');
    const send = form.querySelector('.lead-form__submit');
    if (!line || !send || 'label' in send.dataset) {
        return;
    }
    const { cv, consent } = missing(form);
    const words = cv || consent ? line.dataset[cv && consent ? 'both' : cv ? 'cv' : 'consent'] : '';
    if (line.textContent !== words) {
        line.textContent = words;
    }
    line.removeAttribute('role'); // written quietly; read out only after a press, below
    describe(send, line.id, words !== '');
    if (words) {
        send.setAttribute('aria-disabled', 'true');
    } else {
        send.removeAttribute('aria-disabled');
    }
}

// On window, so it is asked before the offline line and the anti-spam check. What is missing is looked up at the
// press, never read from the button's look, so a fault here lets the send go out.
window.addEventListener('submit', (e) => {
    const line = e.target.querySelector?.('.lead-form__need');
    if (!line || e.target.querySelector('.lead-form__submit[data-label]')) {
        return;
    }
    const { cv, consent } = missing(e.target);
    if (!cv && !consent) {
        return;
    }
    e.preventDefault();
    e.stopImmediatePropagation();
    (cv ?? consent).focus({ focusVisible: true });
    refresh(e.target);
    line.setAttribute('role', 'status');
    setTimeout(() => line.replaceChildren(line.textContent), 100); // written anew, so it is read out at every press
}, true);

document.addEventListener('change', (e) => {
    const form = e.target.form;
    if (setting || !form) {
        return;
    }
    const pick = e.target.closest('.lead-form__pick--on');
    if (pick) {
        take(pick);
    }
    refresh(form);
});

// Dropping. Outside a frame a file is refused, or the browser would leave the page and what was typed to open it.
let over = null;
function mark(pick) {
    if (pick !== over) {
        over?.classList.remove('lead-form__pick--over');
        pick?.classList.add('lead-form__pick--over');
        over = pick;
    }
}
function drag(e) {
    const pick = e.target.closest?.('.lead-form__pick--on') ?? null;
    // a drag of text, or a plain file box this script did not dress: the browser's own
    if (![...(e.dataTransfer?.types ?? [])].includes('Files') || (!pick && e.target.closest?.('input[type="file"]'))) {
        return null;
    }
    e.preventDefault();

    return { pick };
}
document.addEventListener('dragover', (e) => {
    const at = drag(e);
    if (at) {
        e.dataTransfer.dropEffect = at.pick ? 'copy' : 'none';
        mark(at.pick);
    }
});
document.addEventListener('dragleave', (e) => {
    if (!e.relatedTarget) {
        mark(null);
    }
});
document.addEventListener('drop', (e) => {
    const at = drag(e);
    mark(null);
    if (at?.pick && e.dataTransfer.files.length) {
        const input = box(at.pick);
        former = [...input.files];
        setting = true;
        input.files = e.dataTransfer.files;
        setting = false;
        input.dispatchEvent(new Event('change', { bubbles: true }));
        former = [];
    }
});

const forms = new Set();
for (const pick of document.querySelectorAll('.lead-form__form[action] .lead-form__pick')) {
    // files chosen before this script ran are looked at like any other
    if (box(pick).files.length) {
        take(pick);
    } else {
        draw(pick);
    }
    pick.classList.add('lead-form__pick--on');
    forms.add(box(pick).form);
}
forms.forEach(refresh);

// A page the browser brings back may have its ticks and files put back after this ran.
window.addEventListener('pageshow', () => {
    for (const pick of document.querySelectorAll('.lead-form__pick--on')) {
        if (box(pick).files.length !== pick.querySelectorAll('.lead-form__row').length) {
            take(pick);
        }
    }
    forms.forEach(refresh);
});
