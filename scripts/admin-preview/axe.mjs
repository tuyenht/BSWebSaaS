#!/usr/bin/env node
/*
 * Structural WCAG 2A/2AA gate for the admin screens — labels, roles, names, alt text, headings,
 * landmarks, aria. Runs axe-core over the HTML the render tool dumps (tests/Tools/
 * RenderAdminPreviewTest.php → storage/app/admin-preview/*.html), in a jsdom DOM: no browser, no
 * chromedriver, so it is stable in CI.
 *
 * COLOR-CONTRAST is deliberately OFF here — scripts/contrast-check.mjs owns it (token values, both
 * schemes, gradient/topbar/sidebar variants), which is more precise than axe's pixel sampling and
 * needs no layout engine. This gate is the structural half; contrast-check is the color half.
 *
 * Hidden Alpine content (the modal, dropdowns) is revealed before the scan so axe evaluates it too
 * (the owner wants the gallery scanned "with the modal open"). Known, out-of-scope violations live in
 * axe-allowlist.json (rule + selector + reason + debt id) — never a whole-rule disable.
 *
 * Exit 1 on any violation not in the allowlist, and on any allowlist entry that matches nothing: the debt is
 * paid, and the entry would only hide the next fault. Remove it.
 */
import { readFileSync, existsSync } from 'node:fs';
import { JSDOM } from 'jsdom';

// axe-core binds to window/document when it loads, so hand it a DOM global before importing it.
const boot = new JSDOM('<!doctype html>', { pretendToBeVisual: true });
global.window = boot.window;
global.document = boot.window.document;
const { default: axe } = await import('axe-core');
const doc = boot.window.document; // axe validates the context against THIS window's Node class

const DIR = process.env.ADMIN_PREVIEW_DIR ?? 'storage/app/admin-preview';
const SCREENS = ['ai-console', 'ai-console-providers', 'ai-console-models', 'ai-console-routes', 'ai-console-log', 'ai-console-log-empty', 'ai-console-empty', 'ai-console-error', 'staff', 'staff-alone', 'staff-nomatch', 'staff-dialog-invite', 'staff-dialog-invite-error', 'staff-dialog-group', 'staff-dialog-remove', 'staff-toast-undo', 'staff-noperm', 'staff-accept-create', 'staff-accept-join-signed-out', 'staff-accept-join', 'staff-accept-wrong-account', 'staff-accept-closed', 'activity', 'activity-detail', 'activity-noperm', 'dashboard', 'list', 'list-tree', 'list-tree-search', 'form', 'gallery', 'editor', 'editor-prose', 'editor-prose-empty', 'editor-scheduled', 'editor-scheduled-error', 'editor-home', 'editor-shared-blocks', 'editor-templates', 'editor-revisions', 'editor-revisions-all', 'editor-revisions-view', 'editor-revisions-ask', 'editor-revisions-refused', 'editor-change-refused', 'editor-change-refused-stale', 'editor-change-refused-subpage', 'editor-change-reload-ask', 'audit', 'audit-detail', 'audit-cleanup', 'sites', 'site-detail', 'site-domains', 'site-features', 'site-features-edit', 'site-features-undo-refused', 'site-workflow', 'support-start', 'support-start-back', 'support-start-locked', 'audit-cleanup-pick', 'audit-cleanup-confirm', 'plans', 'plans-billing', 'plans-edit', 'workflows', 'domains-add', 'redirects', 'redirects-add', 'redirects-trash', 'permalinks', 'permalinks-change', 'permalinks-pending', 'permalinks-failed', 'floating-contact', 'floating-contact-bar', 'floating-contact-combo', 'integrations', 'integrations-paused', 'advanced', 'advanced-code', 'advanced-code-ask', 'advanced-ip-bad', 'advanced-ip-lock', 'advanced-ro', 'general', 'seo', 'seo-hide', 'seo-ai-ok', 'seo-ai-busy', 'seo-ai-warn', 'seo-image', 'appearance', 'langs', 'langs-ask', 'post-editor', 'post-editor-en', 'post-editor-cover-picker', 'media-picker-camera', 'post-editor-cover-removed', 'post-editor-job', 'post-new', 'product-editor', 'product-editor-en', 'product-new', 'product-editor-price', 'product-editor-price-error', 'product-new-price', 'product-editor-full', 'product-editor-readonly', 'product-editor-trash', 'product-list', 'menus', 'menus-shop', 'menus-support', 'account', 'account-security', 'account-sessions', 'account-linked', 'account-prefs', 'account-prefs-hc', 'categories', 'categories-band', 'leads', 'lead-detail', 'leads-spam', 'leads-export', 'leads-export-error', 'leads-export-done', 'leads-retention', 'leads-retention-none', 'leads-retention-saved', 'leads-trash', 'lead-trash-detail', 'lead-trashed-toast', 'form-builder', 'form-builder-edit', 'form-builder-new', 'form-builder-delete', 'leads-form-off', 'members', 'members-panel', 'members-invite', 'members-explain', 'members-stale', 'members-bulk', 'members-invitations', 'members-plan', 'roles', 'roles-view', 'roles-explain', 'roles-edit', 'roles-new', 'roles-deleted', 'error-noperm', 'error-noperm-sent', 'error-notfound', 'error-e500', 'error-rate', 'error-expired', 'error-expired-kept', 'error-expired-ask', 'error-expired-failed', 'error-expired-wiped', 'error-suspended', 'error-ipblock', 'bell', 'bell-empty', 'notifications', 'notifications-platform', 'search-start', 'search-results', 'search-empty', 'search-platform', 'search-platform-start', 'account-platform', 'account-platform-prefs', 'review-inbox', 'review-inbox-bulk', 'review-inbox-note', 'review-inbox-error', 'review-inbox-reading', 'review-inbox-changes', 'review-inbox-changes-diff', 'review-inbox-changes-approve', 'review-inbox-changes-return', 'social', 'system-social', 'email-other', 'email-other-saved', 'email-google', 'email-dns-ok', 'email-dns-pending', 'email-dns-failed', 'email-tpl', 'email-tpl-edit', 'email-tpl-system', 'media-storage-warn', 'media-storage-full', 'media-storage-full-upload', 'leads-trial-near', 'leads-trial-out', 'dashboard-trial-near', 'dashboard-trial-full'];
const THEMES = ['light', 'dark'];
const ALLOWLIST = JSON.parse(readFileSync(new URL('./axe-allowlist.json', import.meta.url), 'utf8'));

const used = new Set();

const isAllowed = (screen, rule, node) => {
    const matches = ALLOWLIST.filter((entry) =>
        entry.rule === rule
        && (!entry.screen || entry.screen === screen)
        && node.target.some((selector) => String(selector).includes(entry.selector)));
    matches.forEach((entry) => used.add(entry));
    return matches.length > 0;
};

async function scan(screen, theme, html) {
    // Parse the screen, then move its head + body into axe's own document (same realm).
    const src = new JSDOM(html).window.document;
    doc.documentElement.setAttribute('lang', src.documentElement.getAttribute('lang') ?? 'vi');
    doc.documentElement.setAttribute('data-bs-theme', theme);
    doc.head.innerHTML = src.head.innerHTML;
    doc.body.innerHTML = src.body.innerHTML;

    // Reveal Alpine-cloaked / display:none content so the modal + menus are in scope.
    doc.querySelectorAll('[x-cloak]').forEach((el) => el.removeAttribute('x-cloak'));
    doc.querySelectorAll('[style]').forEach((el) => {
        if (/display\s*:\s*none/.test(el.getAttribute('style') ?? '')) {
            el.style.display = 'block';
        }
    });

    const results = await axe.run(doc.documentElement, {
        runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa'] },
        rules: { 'color-contrast': { enabled: false } },
    });
    return results.violations;
}

const offenders = [];
let allowlisted = 0;

for (const screen of SCREENS) {
    const file = `${DIR}/${screen}.html`;
    if (!existsSync(file)) {
        console.error(`✗ missing ${file} — render first: pest tests/Tools/RenderAdminPreviewTest.php`);
        process.exit(2);
    }
    const html = readFileSync(file, 'utf8');
    for (const theme of THEMES) {
        for (const violation of await scan(screen, theme, html)) {
            for (const node of violation.nodes) {
                if (isAllowed(screen, violation.id, node)) {
                    allowlisted++;
                    continue;
                }
                offenders.push(`❌ ${screen}/${theme} · ${violation.id} (${violation.impact}) · ${node.target.join(' ')}`);
            }
        }
    }
}

console.log('### Admin axe — WCAG 2A/2AA (structural; color-contrast owned by contrast-check.mjs)');
console.log(offenders.length ? [...new Set(offenders)].join('\n') : '(không có vi phạm mới)');
console.log(`\nĐã cho phép (nợ đã biết trong allowlist): ${allowlisted} · Vi phạm MỚI: ${offenders.length}`);
const stale = ALLOWLIST.filter((entry) => !used.has(entry));
stale.forEach((entry) => console.log(`❌ allowlist entry matches nothing, remove it: ${entry.rule} · ${entry.selector}${entry.screen ? ` (screen ${entry.screen})` : ''}`));
process.exitCode = offenders.length === 0 && stale.length === 0 ? 0 : 1;
