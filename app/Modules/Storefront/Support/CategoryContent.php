<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Support;

use App\Modules\Catalog\Support\ProductIndexLink;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Routing\SectionResolver;
use App\Modules\Cms\Support\DocumentLibrary;
use App\Modules\Cms\Support\HiddenSections;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Tenancy\Context\ContentSections;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Theme\Rendering\TemplateCatalog;

/**
 * Whether a category's page (not a tag's) has anything of its own to read in a language: an item its list
 * shows, a description, or blocks of its own around the list. A page without any of them is `noindex,follow`,
 * and the sitemap and /llms.txt leave it out, until the first item is published: the one rule for all three, and
 * for the search box, which suggests no such category (SiteSuggest).
 *
 * The items are the kept totals (CategoryPublicCounts), so none is counted here: the category's own for a list
 * of titles, its whole branch for a card layout, for the catalog root (which lists every product) and in the
 * «Văn bản» section. Products sold out and hidden for a while still count. The site's default blocks do not count: every category shows the same ones.
 *
 * While a website has no published product the branch of its products section lists posts, which the kept totals
 * do not hold: only then the posts of that branch are looked for, up to the first one.
 *
 * The categories of the document sections are read once per request: bound as scoped, so no answer outlives it.
 */
final class CategoryContent
{
    /** @var array<int, array<int, string>> the document sections' categories and their section, by website */
    private array $documents = [];

    public function __construct(
        private readonly ProductIndexLink $shop,
        private readonly HiddenSections $hidden,
        private readonly LegalDocumentSection $legal,
        private readonly SectionResolver $sections,
        private readonly ContentSections $own,
        private readonly CurrentSite $site,
    ) {}

    /** Asked for a page whose list came out empty, so the posts of a shop without products are not looked for again. */
    public function has(Taxonomy $category, string $locale, string $default): bool
    {
        [$sql, $bindings] = $this->condition('words', $default, false);

        return Taxonomy::query()->whereKey($category->id)
            ->join('taxonomy_translations as words', 'words.taxonomy_id', '=', 'taxonomies.id')
            ->whereColumn('words.site_id', 'taxonomies.site_id')->where('words.locale', $locale)
            ->whereRaw($sql, $bindings)->exists();
    }

    /**
     * The same as a condition on a row of `taxonomies` and its translation, the table or alias $words.
     *
     * @param  'words'|'taxonomy_translations'  $words
     * @param  string  $default  the site's default language, whose blocks a language without its own takes
     * @return array{0: literal-string, 1: list<int|string>}
     */
    public function sql(string $words, string $default): array
    {
        return $this->condition($words, $default, true);
    }

    /**
     * @param  'words'|'taxonomy_translations'  $words
     * @return array{0: literal-string, 1: list<int|string>}
     */
    private function condition(string $words, string $default, bool $posts): array
    {
        $any = ["{$words}.public_own_count > 0", "coalesce({$words}.description, '') ~ '[^[:space:]]'"];
        $bindings = [];
        foreach (SlotContext::LIST_SLOTS as $slot) {
            // as LayoutSlotBlocks reads them: the language's own list, an empty one too, else the default language's
            $in = "taxonomies.meta #> array['layout_blocks', '{$slot}', {$words}.locale::text, 'blocks']";
            $else = "taxonomies.meta #> array['layout_blocks', '{$slot}', ?::text, 'blocks']";
            $any[] = "coalesce(case when jsonb_typeof({$in}) = 'array' then {$in} end, case when jsonb_typeof({$else}) = 'array' then {$else} end, '[]'::jsonb) <> '[]'::jsonb";
            array_push($bindings, $default, $default);
        }

        $root = $this->shop->catalogRoot();
        $sections = $this->documents[$this->site->id()] ??= $this->sections->categoriesIn([LegalDocumentSection::KEY, DocumentLibrary::KEY]);
        [$branch, $branchBindings] = $this->listsBranch();
        $any[] = "({$words}.public_tree_count > 0 and (taxonomies.id = any(?::bigint[]) or {$branch}))";
        array_push($bindings, self::ids([...array_keys($sections), ...($root === null ? [] : [$root])]), ...$branchBindings);
        foreach (array_unique($sections) as $key) {
            $held = array_keys($sections, $key, true);
            // the section's own page lists the documents of all its categories, one beside it too
            $any[] = "(taxonomies.id = ? and exists (select 1 from taxonomy_translations filed where filed.site_id = taxonomies.site_id
                and filed.taxonomy_id = any(?::bigint[]) and filed.locale = {$words}.locale and filed.public_own_count > 0))";
            array_push($bindings, $this->own->taxonomyIdOf($key) ?? $held[0], self::ids($held));
        }

        if ($posts && $root !== null && ! $this->shop->hasPublishedProducts()) {
            [$open, $openBindings] = $this->legal->openEntry('e.id');
            [$shown, $shownBindings] = $this->hidden->postsSql();
            // one category of the branch at a time, up to its first post: as a plain join the planner reads every
            // filing of the website again for each category
            $any[] = "(taxonomies.path <@ (select top.path from taxonomies top where top.site_id = taxonomies.site_id and top.id = ?) and exists (select 1 from taxonomies below
                where below.site_id = taxonomies.site_id and below.path <@ taxonomies.path and (below.id = taxonomies.id or {$branch})
                    and cardinality(array(select 1 from entry_taxonomies et
                        join entries e on e.site_id = et.site_id and e.id = et.entry_id and e.type = 'post' and e.status = 'published' and e.deleted_at is null
                        join entry_translations t on t.site_id = e.site_id and t.entry_id = e.id and t.locale = {$words}.locale and t.status = 'published'
                        where et.site_id = below.site_id and et.taxonomy_id = below.id and et.position = 0 and {$open}{$shown} limit 1)) = 1))";
            array_push($bindings, $root, ...$branchBindings, ...$openBindings, ...$shownBindings);
        }

        return ['('.implode(' or ', $any).')', $bindings];
    }

    /**
     * Whether the category's list shows its whole branch: a card layout, its own or the one above it that it follows
     * (CategoryTemplates::list(), as a condition on the row). One step up is enough: a category on the lowest level
     * (TaxonomyRules::MAX_DEPTH, 3) has no branch but itself, and the one above a second level is at the top.
     *
     * @return array{0: literal-string, 1: list<string>}
     */
    private function listsBranch(): array
    {
        $cards = [];
        foreach ([TemplateCatalog::KIND_PRODUCT, TemplateCatalog::KIND_POST] as $kind) {
            $names = array_filter(TemplateCatalog::names(TemplateCatalog::ROLE_LIST, $kind), static fn (string $name): bool => TemplateCatalog::cards($name) !== null);
            $cards[] = '{'.implode(',', $names).'}';
        }

        return [
            "coalesce(case when taxonomies.list_template = ?
                then (select up.list_template from taxonomies up where up.site_id = taxonomies.site_id and up.id = taxonomies.parent_id)
                else taxonomies.list_template end = any(case when taxonomies.vocabulary = 'product_cat' then ?::text[] else ?::text[] end), false)",
            [TemplateCatalog::PARENT, ...$cards],
        ];
    }

    /** @param  list<int>  $ids */
    private static function ids(array $ids): string
    {
        return '{'.implode(',', $ids).'}';
    }
}
