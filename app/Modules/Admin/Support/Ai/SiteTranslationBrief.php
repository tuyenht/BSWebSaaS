<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Cms\Models\Entry;
use App\Modules\Shared\Ai\Content\TranslationRules;
use App\Modules\Tenancy\Context\SiteIdentity;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * What the AI is told about the website when it translates one of its posts, pages or products, read
 * cheaply: the brand in both languages, the tagline and short description from «Thông tin chung»
 * (site() — SiteIdentity, one query per language, the two the brand already took), and the fixed
 * terms: the item's own categories whose name the website already shows in the target language,
 * as source → target pairs (terms() — one query). Nothing else of the profile (no address, phone,
 * e-mail or representative) and nothing personal.
 *
 * Reads in the current site's tenant context; every table is filtered by site_id explicitly on top of
 * RLS. Holds no state.
 */
final readonly class SiteTranslationBrief
{
    public function __construct(private SiteIdentity $identity) {}

    /**
     * The brand in the source language and, when the target language has its own name (SiteIdentity
     * falls back to the default language's), that one; the tagline and short description in the target
     * language, else as the source language shows them.
     *
     * @return array{brand: string|null, targetBrand: string|null, tagline: string|null, about: string|null}
     */
    public function site(string $from, string $to): array
    {
        $source = $this->identity->for($from) ?? [];
        $target = $this->identity->for($to) ?? [];
        $brand = self::text($source['name'] ?? null);
        $own = self::text($target['name'] ?? null);

        return [
            'brand' => $brand,
            'targetBrand' => $own !== $brand ? $own : null,
            'tagline' => self::text($target['tagline'] ?? null) ?? self::text($source['tagline'] ?? null),
            'about' => self::text($target['description'] ?? null) ?? self::text($source['description'] ?? null),
        ];
    }

    /**
     * The fixed terms of a post or page: its categories (not its tags or other facet terms) named in
     * both languages.
     *
     * @return list<array{string, string}>
     */
    public function entryTerms(int $siteId, int $entryId, string $from, string $to): array
    {
        return $this->terms('entry_taxonomies', 'entry_id', $siteId, $entryId, $from, $to);
    }

    /**
     * The fixed terms of a product: its categories named in both languages.
     *
     * @return list<array{string, string}>
     */
    public function productTerms(int $siteId, int $productId, string $from, string $to): array
    {
        return $this->terms('product_taxonomies', 'product_id', $siteId, $productId, $from, $to);
    }

    /**
     * One query: the item's categories in pivot order (the main one first), each with its name in both
     * languages, at most TranslationRules::FIXED_TERMS; a name that reads the same in both is left out.
     *
     * @return list<array{string, string}>
     */
    private function terms(string $pivot, string $owner, int $siteId, int $id, string $from, string $to): array
    {
        $rows = DB::table($pivot.' as p')
            ->join('taxonomy_translations as s', static fn (JoinClause $join) => $join->on('s.taxonomy_id', '=', 'p.taxonomy_id')
                ->on('s.site_id', '=', 'p.site_id')->where('s.locale', '=', $from))
            ->join('taxonomy_translations as t', static fn (JoinClause $join) => $join->on('t.taxonomy_id', '=', 'p.taxonomy_id')
                ->on('t.site_id', '=', 'p.site_id')->where('t.locale', '=', $to))
            ->where('p.site_id', $siteId)
            ->where('p.'.$owner, $id)
            ->where('p.position', '<', Entry::FACET_POSITION_BASE)
            ->orderBy('p.position')
            ->orderBy('p.taxonomy_id')
            ->limit(TranslationRules::FIXED_TERMS)
            ->get(['s.name as source', 't.name as target']);

        $terms = [];
        foreach ($rows as $row) {
            $source = self::text($row->source ?? null);
            $target = self::text($row->target ?? null);
            if ($source !== null && $target !== null && $source !== $target) {
                $terms[$source] = [$source, $target];
            }
        }

        return array_values($terms);
    }

    private static function text(mixed $value): ?string
    {
        $text = is_string($value) ? trim($value) : '';

        return $text !== '' ? $text : null;
    }
}
