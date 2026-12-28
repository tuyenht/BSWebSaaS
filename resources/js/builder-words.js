// What both halves of typing on the page (admin-builder-type.js, sf-builder-type.js) hold to: small, so
// neither side loads the other's file for it.

export const CAP = 20000; // the longest text either side takes
export const TWINS = 50; // the most texts of a block that say the same and are still told apart

/**
 * Whether the fields `page` names, in the order the page draws them, are the block's own fields `ours`, in the
 * order the block holds them: as many, each once, and those of one list in the list's order. Fields that are not
 * of one list have no order of their own (a block's keys are stored in any).
 */
export function sameFields(ours, page) {
    const by = (paths) => {
        const out = new Map();
        for (const path of paths) {
            const field = path.replace(/\.\d+(?=\.|$)/g, '.*');
            out.set(field, [...(out.get(field) ?? []), path]);
        }

        return out;
    };
    const want = by(ours);
    const got = by(page);

    return ours.length === page.length && Array.from(want).every(([field, paths]) => paths.join() === got.get(field)?.join());
}

/** Words as both sides compare them: one kind of line end, nothing around them. */
export const clean = (s) => String(s ?? '').replace(/\r\n?/g, '\n').trim();
