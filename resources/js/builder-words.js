// What both halves of typing on the page (admin-builder-type.js, sf-builder-type.js) hold to: small, so
// neither side loads the other's file for it.

export const CAP = 20000; // the longest text either side takes

/** Words as both sides compare them: one kind of line end, nothing around them. */
export const clean = (s) => String(s ?? '').replace(/\r\n?/g, '\n').trim();
