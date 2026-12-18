---
paths:
  - "resources/js/**"
  - "resources/css/**"
  - "public/assets/css/**"
  - "app/Modules/**/resources/views/**"
  - "themes/**"
  - "vite.config.js"
  - "package.json"
  - "scripts/asset-budget.*"
---

# Shared scripts and styles, small downloads

Goal: one copy of each pattern, and a page downloads only what it uses. The CI `frontend` job enforces the sizes with `scripts/asset-budget.mjs` (gzipped, per page entry and per lazy chunk, +3% allowed over `scripts/asset-budget.json`).

- **One shared part per repeated pattern.** It is a Blade component in `app/Modules/Admin/resources/views/components/`, plus at most one JS module in `resources/js/admin-<part>.js` and one CSS file `resources/css/admin-<part>.css` imported once from `app.js` / `app.css`.
  - A second screen that needs the pattern uses that part (with props or slots). It never copies the markup, the Alpine object or the CSS.
  - Before writing a new part, grep `components/` and `resources/js/` for an existing one.
- **No per-screen `<style>` or `<script>` in Blade.** Classes and tokens go in the shared CSS. Behaviour goes in a registered Alpine data object (`Alpine.data('bsX', …)` in its module), not a long inline `x-data="{…}"`.
  - Allowed exceptions, already in place: the theme boot before first paint, the per-site brand tokens, Turnstile, and the storefront head, header and form partials.
  - On the storefront, an inline script runs only as fixed bytes held in a PHP constant whose sha256 the storefront CSP allows (no 'unsafe-inline'); per-page values ride the script tag's attributes. In place: the text-size boot (`StorefrontChrome::TEXT_SIZE_BOOT`, in the head) and the consent-bar boot (`StorefrontChrome::CONSENT_BAR_BOOT`, in `theme::partials.consent-bar`), both hashed in `Theme\Chrome\StorefrontCsp`, and the Google tag's init (`GoogleTag::INIT`, hashed by `GoogleTag::initHash()`).
- **Heavy code loads only where a screen needs it.** A library over about 10 KB gzipped, used by some screens only (editor, uploader, charts, dialogs), is reached with `await import('./x.js')` on first use, as `app.js` does for the rich editor, Uppy and SweetAlert2. Never import it statically from `app.js`.
- **A small screen-only Alpine module stays in `app.js`.** Measured 05/11, gzipped: `app.js` 11.3 KB = shared core about 3.7 KB + tree 5.2 KB + approval workflow 1.8 KB + SEO part 0.6 KB. On 13/11 it had reached 22.9 KB; the Trình đơn part (8.5 KB) moved to the lazy loader, leaving 14.9 KB. The admin navigates without full reloads, so `app.js` is fetched once per visit, while a split chunk costs the screen that needs it one more round trip (about 50–150 ms on a phone network) to save a few KB elsewhere.
  - Split a screen-only module into a lazy chunk once it passes about 10 KB gzipped, or once `app.js` passes 20 KB.
  - When that day comes, build one shared lazy loader for Alpine parts. Never add a loader per screen.
- **Storefront:**
  - the base `storefront.js` stays tiny;
  - each section's script is its own Vite entry (`sf-<section>.js`), loaded only by a page that renders that section;
  - the CWV job keeps the storefront under its 30 KB JS gate.
  - `storefront.css` holds only what every page needs; each kind of block or layout has its own `sf-<kind>.css` entry, linked by `Theme\Rendering\BlockStyles` only when the drawn page has one of the file's class roots. A new rule goes in the file of the root it needs, at the place it would have had in the single file (the files load in `BlockStyles::FILES` order, so moving a rule to another file can change which rule wins); a new root goes in `FILES` and its file's header;
  - a changed font gets a new file name or a Cloudflare purge (fonts are cached 30 days at the edge).
  - Layers: an element that covers its parent (a stretched link `::after`, a shade, a hover panel) stays inside a parent that is its own stacking layer (`isolation: isolate`, as `.sf-card` has). A control drawn over another element (rail and rotator arrows, slider controls) gets a z-index above every layer inside that element. A new section with controls over content goes on a CI tap-check page (`/do-kiem`, seeded by `SeedMeasurementSite`).
  - Check taps on a live site or a fix before it ships: `node scripts/storefront/tap-check.mjs --chrome=<path> --widths=320,390 [--add-css='<css>'] <url>…` (exit 1 = a control covered at its centre, or an arrow tap that opened a card).
- **Sign-in page Turnstile box** (`public/assets/css/auth.css` `.auth-turnstile` + `partials/turnstile-field.blade.php`): the page draws the frame and clips Cloudflare's own border, because Cloudflare's lost its right edge at fractional widths (Windows display scaling 125%/150%). After touching either file, run `node scripts/admin/turnstile-frame-check.mjs --chrome=<path> <login url>` (exit 1 = an edge missing or the frame off the widget). It needs a drawn widget: a live site, or a local copy of the page with Cloudflare's test key `1x00000000000000000000AA`.
- **Dependencies:** before adding a package, check its gzipped size and its licence (no GPL), and whether a few lines of our own code do the job. A new entry or lazy chunk needs its budget line: `node scripts/asset-budget.mjs --update`, committed with the change, and the PR says why it grew.
- **CSS:** Tailwind 4 utilities and the design tokens first. A screen-specific CSS file is a smell: keep it only for a shared part's own styles.
- A change that adds bytes to `app.js` or a lazy chunk: build, run `node scripts/asset-budget.mjs` before pushing, and raise the line of every chunk that imports it. A local over-budget line is real.
- Name a performance cause or gain only after measuring it (live response headers, a re-simulated Lighthouse artifact).
- An override block goes after the base rule of equal specificity; confirm the computed value on the built page.
- After changing `resources/js/sf-*.js`, run every `scripts/storefront/*-check.mjs`.
