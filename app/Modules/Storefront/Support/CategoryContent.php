<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Support;

use App\Modules\Catalog\Support\ProductIndexLink;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\HiddenSections;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Storefront\Legal\LegalDocumentPages;
use App\Modules\Theme\Rendering\TemplateCatalog;

/**
 * Whether a category's page (not a tag's) has anything of its own to read in a language: an item its list
 * shows, a description, or blocks of its own around the list. A page without any of them is `noindex,follow`,
 * and the sitemap and /llms.txt leave it out, until the first item is published: the one rule for all three.
 *
 * The items are the kept totals (CategoryPublicCounts), so none is counted here: the category's own for a list
 * of titles, its whole branch for a card layout, for the catalog root (which lists every product) and in the
 * «Văn bản» section. The site's default blocks do not count: every category shows the same ones.
 *
 * While a website has no published product the branch of its products section lists posts, which the kept totals
 * do not hold: only then the posts of that branch are looked for, up to the first one.
 */
final readonly class CategoryContent
{
    public function __construct(
        private ProductIndexLink $shop,
        private HiddenSections $hidden,
        private LegalDocumentSection $legal,
        private LegalDocumentPages $documents,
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
        $documents = $this->documents->categories();
        [$branch, $branchBindings] = $this->listsBranch();
        $any[] = "({$words}.public_tree_count > 0 and (taxonomies.id = any(?::bigint[]) or {$branch}))";
        array_push($bindings, self::ids([...$documents, ...($root === null ? [] : [$root])]), ...$branchBindings);
        if ($documents !== []) {
            // the section's own page lists the documents of all its categories, one beside it too
            $any[] = "(taxonomies.id = ? and exists (select 1 from taxonomy_translations filed where filed.site_id = taxonomies.site_id
                and filed.taxonomy_id = any(?::bigint[]) and filed.locale = {$words}.locale and filed.public_own_count > 0))";
            array_push($bindings, $this->documents->root() ?? 0, self::ids($documents));
        }

        if ($posts && $root !== null && ! $this->shop->hasPublishedProducts()) {
            [$open, $openBindings] = $this->legal->openEntry('e.id');
            [$shown, $shownBindings] = $this->hidden->postsSql();
            // one category of the branch at a time, up to its first post: as a plain join the planner reads every
            // filing of the website again for each category
            $any[] = "(taxonomies.path <@ (select top.path from taxonomies top where top.id = ?) and exists (select 1 from taxonomies below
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
     * Whether the category's list shows its whole branch: a card layout, its own or, where it follows the category
     * above, the nearest one above that fits it (CategoryTemplates::list(), as a condition on the row).
     *
     * @return array{0: literal-string, 1: list<string>}
     */
    private function listsBranch(): array
    {
        $kinds = [];
        foreach ([TemplateCatalog::KIND_PRODUCT, TemplateCatalog::KIND_POST] as $kind) {
            $fits = TemplateCatalog::names(TemplateCatalog::ROLE_LIST, $kind);
            $kinds[] = [self::names($fits), self::names(array_values(array_filter($fits, static fn (string $name): bool => TemplateCatalog::cards($name) !== null)))];
        }
        $of = "case when taxonomies.vocabulary = 'product_cat' then ?::text[] else ?::text[] end";

        return [
            "coalesce(case when taxonomies.list_template = ? then (select coalesce(
                    case when up1.list_template = any({$of}) then up1.list_template end,
                    case when up2.list_template = any({$of}) then up2.list_template end,
                    case when up3.list_template = any({$of}) then up3.list_template end)
                from taxonomies up1 left join taxonomies up2 on up2.site_id = up1.site_id and up2.id = up1.parent_id
                    left join taxonomies up3 on up3.site_id = up2.site_id and up3.id = up2.parent_id
                where up1.site_id = taxonomies.site_id and up1.id = taxonomies.parent_id)
                else taxonomies.list_template end = any({$of}), false)",
            [TemplateCatalog::PARENT, $kinds[0][0], $kinds[1][0], $kinds[0][0], $kinds[1][0], $kinds[0][0], $kinds[1][0], $kinds[0][1], $kinds[1][1]],
        ];
    }

    /** @param  list<int>  $ids */
    private static function ids(array $ids): string
    {
        return '{'.implode(',', $ids).'}';
    }

    /** @param  list<string>  $names  names of layouts: letters and hyphens */
    private static function names(array $names): string
    {
        return '{'.implode(',', $names).'}';
    }
}
