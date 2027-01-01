<?php

declare(strict_types=1);

namespace App\Modules\Storefront\EdgeCache;

use App\Modules\Shared\Contracts\EdgeCache;
use App\Modules\Shared\Support\EdgeCachePause;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Support\Facades\DB;

/**
 * Turns a write to what a site shows into one purge of its edge-cached pages, after the write
 * commits. Fed by a query listener (StorefrontServiceProvider), so every path is covered: Eloquent
 * saves, query-builder updates and upserts (menus, the category tree, routes) and imports alike.
 * Only writes made inside a tenant context count — the site is the one the context holds — and
 * none made inside EdgeCachePause::during() (the page-view tally changes nothing a visitor sees).
 *
 * Per request or job (scoped): one purge per site and transaction. A rollback forgets what was
 * marked, so a write committed after it still purges; a write rolled back never does.
 */
final class EdgeCachePurges
{
    /**
     * Tables whose rows reach a public page (content, catalogue, menus, settings, theme, addresses,
     * the block library a page places, the words the search suggestions match, the tracking tags,
     * the consent banner's words, an official document's number, dates and state). Every tenant
     * table is here or in NOT_SHOWN (a test holds it).
     */
    public const array TABLES = [
        'consent_notices', 'content_block_translations', 'content_blocks',
        'content_section_categories', 'content_sections', 'entries', 'entry_search_words', 'entry_taxonomies', 'entry_translations', 'form_fields', 'forms',
        'legal_document_details', 'media', 'mediables', 'menu_assignments', 'menu_item_translations', 'menu_items', 'menus',
        'product_images', 'product_site_words', 'product_taxonomies', 'product_translations', 'products', 'redirects', 'routes',
        'site_features', 'site_integrations', 'site_locales', 'site_modules', 'site_profile_translations', 'site_profiles',
        'site_settings', 'taxonomies', 'taxonomy_search_words', 'taxonomy_translations',
    ];

    /** Tenant tables no public page reads: a write to them purges nothing. */
    public const array NOT_SHOWN = [
        // the website's AI words per month (the admin's «Còn N từ AI»), its AI attempts log and the
        // words its running AI parts hold
        'ai_usage_events', 'ai_usage_holds', 'ai_word_usage',
        // where a library block is placed: written with the page that places it, read by the admin
        'block_usages',
        // visitors' consent choices: written by visitors, read as proof; the banner a page prints
        // carries no stored choice (its words, consent_notices, are shown)
        'consent_records',
        // their daily tally: the admin's «Lượt chọn 30 ngày qua»
        'consent_choice_daily',
        // the contact-button click tally: written by visitors, read by the admin's statistics
        'contact_click_daily',
        // the website's page views per day: counted from the visitors' beacon, no page prints the number
        'page_view_daily',
        // who has what open in an editor, renewed every half minute: read by the admin's editors
        'edit_sessions',
        // the limits it has nearly used up: measured at night, read by the platform's console
        'site_near_limits',
        // posts AI is writing, before a person puts anything of them in a post: read by the admin's editor
        'ai_post_drafts',
        // texts AI edited or judged, before a person puts anything of them in a form
        'ai_text_runs',
        // the files a website takes its own content out with: asked for and downloaded in the admin
        'site_exports',
        // which pages show which form: written with the page that shows it, read by the admin
        'form_placements',
        // whether the header or the footer shows a form: written with that setting, read by the admin
        'form_setting_placements',
        // earlier versions of the header and footer: bringing one back writes site_settings
        'site_chrome_versions',
        // unpublished drafts and past versions: publishing one writes entries / entry_translations
        'entry_drafts', 'entry_revisions',
        // a product language's draft waiting for «Đăng»: publishing it writes product_translations
        'product_translation_drafts',
        // what visitors sent through a form, its words for the inbox search, the files sent with it
        // and where it came from, and when each member last looked at Thư rác: the admin's inbox
        'form_submission_files', 'form_submissions', 'lead_attributions', 'lead_search_terms', 'lead_spam_seen',
        // an import's own record, its runs and the pages and files each one brought: read by the admin only
        'import_items', 'import_runs',
        // the outside applications members let work in the website: read by the connection check only
        'mcp_grants',
        // admin members: invitations, their roles, the categories a member may edit
        'invitation_category_scopes', 'invitation_roles', 'invitations', 'member_category_scopes',
        // the website's mail log, its day counts and its mail templates: the admin's email settings
        'mail_daily', 'mail_logs', 'mail_templates',
        // the admin library's folders: no media address names its folder
        'media_folders',
        // the admin product search's word table (the storefront search reads its own columns)
        'product_search_words',
        // the website's running totals (stored bytes of its library): the admin's storage meter
        'site_counters',
        // notices to the website's managers
        'site_notifications',
        // the isolation self-check's rows
        'tenant_probes',
        // approval workflows and their history: a transition that publishes writes entries
        'workflow_log', 'workflow_states', 'workflow_transitions', 'workflows',
    ];

    /** @var array<int, true> */
    private array $marked = [];

    public function __construct(
        private readonly CurrentSite $current,
        private readonly EdgeCache $edge,
        private readonly EdgeCachePause $pause,
        private readonly EdgePurgeLine $line,
    ) {}

    /**
     * Whether a statement writes a table in TABLES. Runs for every query, so the first character
     * decides most of them. A statement opening with WITH (a recursive rewrite of the category
     * tree, a data-modifying CTE) counts when any write inside it names a listed table. A new
     * upload (an insert into media) shows nowhere until it is placed, and placing it writes a
     * table above, so it purges nothing by itself.
     */
    public static function writesPublicTable(string $sql): bool
    {
        $sql = ltrim($sql);
        $first = $sql[0] ?? '';
        if ($first === 'w' || $first === 'W') {
            if (preg_match('/^with\b/i', $sql) !== 1
                || preg_match_all('/\b(insert\s+into|update|delete\s+from)\s+"?([a-z_]+)"?/i', $sql, $matches, PREG_SET_ORDER) === 0) {
                return false;
            }
            foreach ($matches as $match) {
                if (self::isPublicWrite($match[1], $match[2])) {
                    return true;
                }
            }

            return false;
        }
        if ($first !== 'i' && $first !== 'u' && $first !== 'd' && $first !== 'I' && $first !== 'U' && $first !== 'D') {
            return false;
        }
        if (preg_match('/^(insert\s+into|update|delete\s+from)\s+"?([a-z_]+)"?/i', $sql, $match) !== 1) {
            return false;
        }

        return self::isPublicWrite($match[1], $match[2]);
    }

    private static function isPublicWrite(string $verb, string $table): bool
    {
        $table = strtolower($table);

        return in_array($table, self::TABLES, true) && ! ($table === 'media' && stripos($verb, 'insert') === 0);
    }

    /** A public table was written: purge the current site once this transaction commits. */
    public function written(): void
    {
        if ($this->edge instanceof NullEdgeCache || $this->pause->active() || ! $this->current->hasId()) {
            return;
        }
        $siteId = $this->current->id();
        if (isset($this->marked[$siteId])) {
            return;
        }
        $this->marked[$siteId] = true;

        DB::afterCommit(function () use ($siteId): void {
            unset($this->marked[$siteId]);
            $this->line->queue($siteId);
        });
    }

    /** A transaction (or savepoint) rolled back: its after-commit purges are gone, so mark again. */
    public function rolledBack(): void
    {
        $this->marked = [];
    }
}
