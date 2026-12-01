---
paths:
  - "plans/design-canvas/**"
  - "plans/design-rules/**"
  - "plans/tools/canvas-*"
  - "plans/tools/hooks/publish-gate.mjs"
  - ".claude/skills/bs-design-*/**"
  - "docs/design-briefs/**"
---

# Design canvas: read before every write

The owner's design canvas (link: skill `bs-design-canvas`) is the source. `plans/design-canvas/admin/project/` is only a mirror, and several sessions write to the canvas. A file published whole from an old mirror erases what another session published in between, and nothing warns about it.

Before **every** publish, for **each** file sent (a board, shared CSS or JS, `canvas.json`):

1. **Keep the base.** When you start editing, read the file from the canvas (Artifact `read`, path `project/<file>`), save those bytes as the base and note their sha256. Edit a copy of that base. If the mirror's sha256 differs from the canvas, the mirror is stale: refresh it from the canvas before editing.
2. **Read again right before publishing**, after the measuring runs, in the same step as the publish. Compare sha256 of the canvas's current bytes with the base (not with the mirror, not with your edited file).
3. **Equal** → publish only the files you changed.
4. **Different** → someone published in between. Merge your change into the version you just read (three-way: base, yours, the one just read; `git merge-file -p <yours> <base> <just read>`), read both sides of every conflict, re-measure the merged file, then start again at 2. The merged file is the new edit and the version just read is the new base.
5. **Never** publish a whole file from an old copy: the mirror, `history/`, `pending-*/`, a scratch folder, an export, another session's copy or your own earlier read. A whole-file publish is allowed only for bytes whose base was verified at step 2.
6. **Never** use `force` or `overwrite_unread` to get past a conflict refusal: the refusal hands back the live version; merge into that one. A file that is new to the canvas: check the file listing first that it is not already there.
7. **After publishing**, read the file back, check its sha256 equals what you sent, then write those bytes to the mirror, so the next base is the canvas and not a copy of it.

If a rewrite of the same file is needed by two sessions, the second one starts from a fresh read after the first one's publish; tell the other session which files you are editing before you start.

Restoring a lost version follows the same steps: build the merge from the canvas's current bytes and the lost text, never send the old file back whole. Keep the bytes you replace in `plans/design-canvas/history/` first.
