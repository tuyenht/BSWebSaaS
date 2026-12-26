// The arrow keys in every group of drawn choices (role="radiogroup" whose choices are buttons with
// role="radio"): ← ↑ go to the choice before, → ↓ to the next one, round the ends; Space, Enter or a
// click chooses. Native radios do this on their own. A group whose arrows also choose keeps its own
// handler, which has prevented the key by the time it gets here.

const BY = { ArrowRight: 1, ArrowDown: 1, ArrowLeft: -1, ArrowUp: -1 };

export function choiceKey(event) {
    const by = BY[event.key];
    const choice = event.target?.closest?.('[role="radio"]');
    const group = choice?.closest('[role="radiogroup"]');
    if (!by || !group || event.target !== choice || event.defaultPrevented || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) {
        return;
    }
    const all = [...group.querySelectorAll('[role="radio"]')].filter(
        (el) => el === choice || (!el.disabled && el.getAttribute('aria-disabled') !== 'true' && el.closest('[role="radiogroup"]') === group),
    );
    event.preventDefault(); // the page does not scroll under a choice, not even a lone one
    all[(all.indexOf(choice) + by + all.length) % all.length].focus();
}

if (typeof document !== 'undefined') {
    document.addEventListener('keydown', choiceKey);
}
