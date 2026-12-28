---
paths:
  - "app/Modules/**/Livewire/**"
  - "app/Modules/**/resources/views/**"
  - "resources/views/**"
  - "resources/js/**"
---

# Livewire 4 + admin UI

- Livewire is pinned at 4 (`^4.3`): check idioms against the v4 docs (`search-docs`) — Livewire 3 habits have caused real bugs.
- Public actions are endpoints: authorize + validate in each; for new actions prefer `#[Authorize]` over a per-method `abort_unless(Gate::allows(...))`.
- Before naming a public action, check `Livewire\Component` has no method of that name (`transition` → FatalException; renamed `applyTransition`).
- A gate that decides on a field the same request can rewrite (a public property such as `categoryId`) evaluates the STORED entity, or refuses the change — never the field after persisting it.
- A per-request memo read from PHP → a private/protected property, not `#[Computed]` access via `$this->x` (Larastan `property.notFound`).
- New code may use Livewire 4 tools: `#[Computed]` for expensive derived data, `wire:show`, `wire:intersect`, form objects for new multi-step forms, islands only for a measured slowdown. Refactoring green code needs evidence and is its own gated change.
- JS ↔ Livewire:
  - `Livewire.find(id)` returns `$wire` itself — never chain `.$wire`.
  - A field the server checks as it is left takes `wire:model.blur.live.blur`: the text is copied and sent on leaving (one request, when anything in the component changed). `wire:model.blur` alone sends nothing, so its `updated…` hook waits for the next request (guard: `tests/Arch/AdminSharedPartsTest.php`). `wire:model.live.blur` copies every key, so a draft that saves itself sends half a price: in a new field, only where the text is previewed as it is typed.
  - `$wire.$set(name, value)` is live by default (one request per keystroke) — never use it for editors.
  - Third-party JS talks to Livewire only through the DOM: content out = a hidden `<input data-rich-sync wire:model>` outside `wire:ignore` + dispatch `input`; action in = `.click()` on a hidden `wire:click` button (`[data-rich-action]`). Reference: `resources/js/admin-rich-editor.js` + `rich-editor.blade.php` (the host component needs `WithMediaLibraryPicker`).
  - A PHP `dispatch()` is one bubbling DOM event — listen through ONE path (`Livewire.on` or a DOM listener), never both.
- Confirm dialogs use SweetAlert2 through the Alpine magic `$bsConfirm` (`resources/js/sweet-confirm.js`), never `wire:confirm`: `x-on:click="$bsConfirm({ text: @js(__('…')), confirm: @js(__('…')), cancel: @js(__('admin.cancel')) }).then(ok => ok && $wire.method(@js($arg)))"` — `danger` defaults to true.
- A page component that serves two planes (website and console) picks its layout in `render()` with `$view->layout(...)` and carries no class `#[Layout]`: Livewire applies the attribute after `render()`, so it silently wins (the console's «Email hệ thống» drew the website frame, #984). Test each plane's frame over HTTP.
- Tests: after `->call()`, assert rendered HTML with `assertSee`/`assertSeeHtml`, not `assertSeeInOrder` (it falls through to the JSON response with non-ASCII escaped).
- Design fidelity: port handoffs (`docs/design_handoff_*/`) 1:1 — exact icons, labels, tokens, spacing and states; never substitute an icon. Admin icons are inline SVG in `app/Modules/Admin/resources/views/components/icon.blade.php` (Remix fills live in `$fills` as `'ri-<name>' => '<d>'`); take the exact path from `https://cdn.jsdelivr.net/npm/remixicon@4.9.1/icons/<Category>/<name>.svg` (a wrong category 404s).
- Jodit:
  - `import 'jodit'` loads only the 21 core plugins; import any other from `jodit/esm/plugins/<x>/<x>.js`. A button whose plugin is missing still renders but falls back to native `execCommand` or does nothing.
  - Table cell menus need `select-cells`.
  - Always set `sourceEditor: 'area'` (the default loads ACE from a CDN at runtime — CSP/white-label).
  - `askBeforePasteHTML`/`defaultActionOnPaste` need the `paste` plugin.
  - The sanitizer must allow what resizer/indent write (`hr`, `table[style]`, `margin-left`, `padding-left`, `width`, `height`).
- Colour classes take their names from `docs/notes/design-tokens.md` §7 (`text-text`, `text-text-muted`, `text-text-strong`, `text-primary-text`, `bg-warning-soft`…), never from a neighbouring line. Before pushing Blade or CSS lines, run `node scripts/check-legacy-tokens.mjs` (CI's "No old token names in new lines").
- After any admin Blade change, run `tests/Arch` and `tests/Feature/Admin` before pushing: the shared-part, focus, control-size, page-weight, icon-size and list-row guards live there.
- Inputs and selects carry the shared `field` class written literally, with no extra height, padding or text-size classes.
- A new `role="switch"` raises the switch count in `AdminControlSizeTest` in the same commit.
- PHP values go into `<x-…>` tag attributes as `{{ \Illuminate\Support\Js::from(...) }}` (`BladeComponentAttributeJsTest`).
- Controls keep the shared `:focus-visible` outline; `outline-none` only with a ring that `AdminFaintFocusGuardTest` lists.
- A port step merges when every element of that board area is ported, or is listed to the owner as blocked with its reason.
- **A link that gives a file never uses `wire:navigate`** (nor `navigate: true`): since 4.4.13 Livewire hands any answer that is not `text/html` to the browser without `livewire:navigated`, so the loading layer of the admin (`resources/js/admin-nav-loading.js`) would stay on the page. The shared button takes `:navigate="false"`; a menu item is a plain link unless `wire:navigate` is added.
