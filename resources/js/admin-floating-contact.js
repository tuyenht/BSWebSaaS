// The "Nút liên hệ nổi" screen's own script (window.bsFloatingContact), called from its Alpine state:
// - pickIcon: a channel's own icon picture; its code (check, upload, hand-over) loads on first use
//   only (admin-floating-contact-icon.js), so other admin pages carry none of it;
// - reopenable: after a redraw of the preview frame, the dial or the "Thêm" sheet left open is opened
//   again only when the new frame's one still shows a channel (a sheet whose every cell fits on the
//   bar is empty);
// - press: a run of «Dịch», one request per language, until the server says none is left.

/** Whether a popover of the redrawn preview (the dial or the "Thêm" sheet) has a channel to show. */
export function reopenable(el, view) {
    if (!el || !view) {
        return false;
    }

    return [...el.querySelectorAll('li')].some((li) => view.getComputedStyle(li).display !== 'none');
}

/**
 * The file input's change (see admin-floating-contact-icon.js, loaded here on first use). When that
 * code cannot be downloaded the page says so ("Chưa tải được ảnh lên…") instead of doing nothing.
 */
export async function pickIcon(event, wire, ...rest) {
    let pick;
    try {
        ({ pickIcon: pick } = await import('./admin-floating-contact-icon.js'));
    } catch {
        await wire.iconRefused('upload');
        return;
    }

    return pick(event, wire, ...rest);
}

/**
 * «Dịch» into one language ($to), or into every one with a blank label (null). The server keeps the run and
 * says what became of it; the page only asks for the next language while the answer gets shorter. Rejects
 * when an answer is lost, so the caller can say that words may have been used.
 */
export async function translate(wire, to) {
    let left = await wire.translateStart(to);
    while (Array.isArray(left) && left.length > 0) {
        const next = await wire.translateNext();
        if (!Array.isArray(next)) {
            throw new Error('no answer');
        }
        if (next.length >= left.length) {
            return;
        }
        left = next;
    }
}

/**
 * Whether a call failed so that the server may have done its part: no answer, or a fault there. A refusal
 * (signed out, page expired, right withdrawn) sent nothing to the AI, and Livewire tells it by itself.
 */
export const answerLost = (error) => !(error?.status >= 300 && error.status < 500);

/**
 * A press of a «Dịch» button. $state is the page's Alpine state: while its `aiBusy` is on, another press does
 * nothing. A faded button asks the server too: it reads the words left again and says why. $lost is told
 * when an answer was lost, not when the server refused.
 */
export async function press(state, wire, to, lost) {
    if (state.aiBusy) {
        return;
    }
    state.aiBusy = true;
    try {
        await translate(wire, to);
    } catch (error) {
        if (answerLost(error)) {
            lost();
        }
    } finally {
        state.aiBusy = false;
    }
}

if (typeof window !== 'undefined') {
    window.bsFloatingContact = { pickIcon, reopenable, press };
}
