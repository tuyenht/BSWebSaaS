<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Registry\FeatureRegistry;

/**
 * The «Văn bản» content section (content_sections key `legal_documents`): posts that carry the facts of
 * an official document (legal_document_details). The website has it only while its plan (or its own
 * value) turns on `sections.legal_documents`: off, the section is hidden from the admin menu and nothing
 * new is written to the facts (SaveLegalDocument refuses), while every post and its facts stay stored,
 * so turning it on again brings everything back.
 *
 * Holds no state, so it is safe to inject anywhere under Octane.
 */
final readonly class LegalDocumentSection
{
    /** The section's content_sections key. */
    public const string KEY = 'legal_documents';

    /** The plan feature that turns the section on (FeatureRegistry). */
    public const string FEATURE = 'sections.legal_documents';

    /** The column stateOfEntry() and stateOfCategory() are read into: `on`, `off`, or null outside the section. */
    public const string STATE = 'documents_section';

    /** The stored values PHP reads as «no», so that the SQL below and enabled() never disagree. */
    private const string NO = "'false'::jsonb, 'null'::jsonb, '0'::jsonb, '\"\"'::jsonb, '\"0\"'::jsonb, '[]'::jsonb, '{}'::jsonb";

    public function __construct(private Entitlement $entitlement) {}

    /** Whether the current website may use the section now. */
    public function enabled(): bool
    {
        return $this->entitlement->featureEnabled(self::FEATURE);
    }

    /**
     * Whether the section with $key is hidden from the current website: only this section, and only
     * while it is off. Every screen that lists, opens or counts a section asks this with the section's
     * key, and treats a hidden one as a section the website does not have.
     */
    public function hides(string $key): bool
    {
        return $key === self::KEY && ! $this->enabled();
    }

    /**
     * The condition every public list, menu, search and block puts on its posts: not a document of the
     * section while the website may not use it (its page answers as missing then). It rides the caller's
     * own statement, and on a website without the section it is decided once, by one probe of
     * content_sections (site_id, key), for all of the caller's rows. For whereRaw(...).
     *
     * @param  literal-string  $entry  the SQL naming the post's id, qualified by its table
     * @return array{0: literal-string, 1: list<int|string>} the SQL and its bindings
     */
    public function openEntry(string $entry): array
    {
        $site = app(CurrentSite::class);
        if (! $site->hasId()) {
            return ['true', []];   // no website: the caller reads no row
        }
        [$off, $offBindings] = $this->off();
        [$held, $heldBindings] = self::held(self::KEY);

        return [
            "(not {$off} or not exists (select 1 from entry_taxonomies filed where filed.site_id = ? and filed.entry_id = {$entry} and filed.position = 0 and filed.taxonomy_id = any ({$held})))",
            [...$offBindings, $site->id(), ...$heldBindings],
        ];
    }

    /**
     * openEntry() for a list of categories: not one of the section's while the website may not use it.
     *
     * @param  literal-string  $category  the SQL naming the category's id (never null), qualified by its table
     * @return array{0: literal-string, 1: list<int|string>} the SQL and its bindings
     */
    public function openCategory(string $category): array
    {
        $site = app(CurrentSite::class);
        if (! $site->hasId()) {
            return ['true', []];
        }
        [$off, $offBindings] = $this->off();
        [$held, $heldBindings] = self::held(self::KEY);

        return ["(not {$off} or {$category} <> all ({$held}))", [...$offBindings, ...$heldBindings]];
    }

    /**
     * Whether a category has one of the section's in its branch (itself included) while the website may not
     * use the section: a stored count of that branch holds documents its page leaves out. A select expression.
     *
     * @param  literal-string  $path  the SQL naming the category's ltree path, qualified by its table
     * @return array{0: literal-string, 1: list<int|string>} the SQL and its bindings
     */
    public function hiddenBelow(string $path): array
    {
        $site = app(CurrentSite::class);
        if (! $site->hasId()) {
            return ['false', []];
        }
        [$off, $offBindings] = $this->off();
        [$held, $heldBindings] = self::held(self::KEY);

        return [
            "({$off} and exists (select 1 from taxonomies below where below.site_id = ? and below.id = any ({$held}) and below.path <@ {$path}))",
            [...$offBindings, $site->id(), ...$heldBindings],
        ];
    }

    /**
     * Whether the current website has the section and may not use it now, as a value for the select of a
     * read the caller already makes: it tells a reader that walks the newest posts to put openEntry()
     * inside the walk too, a cost no other website needs to pay.
     *
     * @return array{0: literal-string, 1: list<int|string>} the select expression (a boolean) and its bindings
     */
    public function hiddenNow(): array
    {
        return app(CurrentSite::class)->hasId() ? $this->off() : ['false', []];
    }

    /**
     * Whether a post is a document of the section, and whether the website may use the section, as one
     * value read with the post's own row (STATE).
     *
     * @param  literal-string  $entry  the SQL naming the post's id, qualified by its table
     * @return array{0: literal-string, 1: list<int|string>} the select expression, named, and its bindings
     */
    public function stateOfEntry(string $entry): array
    {
        $site = app(CurrentSite::class);
        if (! $site->hasId()) {
            return ['null::text as '.self::STATE, []];
        }
        [$off, $offBindings] = $this->off();
        [$held, $heldBindings] = self::held(self::KEY);

        return [
            "(select case when {$off} then 'off' else 'on' end from entry_taxonomies filed where filed.site_id = ? and filed.entry_id = {$entry} and filed.position = 0 and filed.taxonomy_id = any ({$held}) limit 1) as ".self::STATE,
            [...$offBindings, $site->id(), ...$heldBindings],
        ];
    }

    /**
     * stateOfEntry() for a category's own row.
     *
     * @param  literal-string  $category  the SQL naming the category's id, qualified by its table
     * @return array{0: literal-string, 1: list<int|string>} the select expression, named, and its bindings
     */
    public function stateOfCategory(string $category): array
    {
        $site = app(CurrentSite::class);
        if (! $site->hasId()) {
            return ['null::text as '.self::STATE, []];
        }
        [$off, $offBindings] = $this->off();
        [$held, $heldBindings] = self::held(self::KEY);

        return [
            "case when {$category} = any ({$held}) then case when {$off} then 'off' else 'on' end end as ".self::STATE,
            [...$heldBindings, ...$offBindings],
        ];
    }

    /**
     * SQL: the website has the section and may not use it (enabled(), inside the caller's statement).
     * The plan is looked at only when there is a section.
     *
     * @return array{0: literal-string, 1: list<int|string>}
     */
    private function off(): array
    {
        [$stored, $bindings] = $this->entitlement->featureValueExpression(self::FEATURE);
        /** @var literal-string $value fixed text with placeholders: Entitlement binds every value */
        $value = $stored;
        $default = FeatureRegistry::default(self::FEATURE) ? 'true' : 'false';

        return [
            "(select exists (select 1 from content_sections own where own.site_id = ? and own.key = ?) and coalesce({$value}, '{$default}'::jsonb) in (".self::NO.'))',
            [app(CurrentSite::class)->id(), self::KEY, ...$bindings],
        ];
    }

    /**
     * SQL: the ids of the categories of the current website's section with $key, as an array: the ones it covers and those under them, less
     * what another section takes below (SectionResolver::categoriesOf(), read once per statement).
     *
     * @return array{0: literal-string, 1: list<int|string>}
     */
    public static function held(string $key): array
    {
        return [
            'array(with recursive held (id) as (
                select csc.taxonomy_id from content_sections cs
                    join content_section_categories csc on csc.site_id = cs.site_id and csc.content_section_id = cs.id
                    where cs.site_id = ? and cs.key = ?
                union
                select c.id from held h join taxonomies c on c.site_id = ? and c.parent_id = h.id
                    where not exists (select 1 from content_section_categories o where o.site_id = c.site_id and o.taxonomy_id = c.id)
            ) select held.id from held)',
            [app(CurrentSite::class)->id(), $key, app(CurrentSite::class)->id()],
        ];
    }
}
