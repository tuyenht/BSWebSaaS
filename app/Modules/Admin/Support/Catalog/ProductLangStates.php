<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Catalog;

use App\Modules\Catalog\Models\ProductTranslation;
use App\Modules\Catalog\Models\ProductTranslationDraft;
use App\Modules\Shared\Support\Cast;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Every stored version of one product as the language bar needs it (LangBar), in one query that
 * reads no description: how many of the translatable fields are filled and when the version's
 * content last changed.
 *
 * The translatable fields are the product's own (board 09): name, link, short description, the
 * description, the Google title and the Google description. A description counts as filled when it
 * holds a word or a picture, a video or an embed; tags and spaces alone, non-breaking ones included,
 * fill no field. When the content changed is the version's content mark (TracksContentChange), or
 * its updated_at while it has none. A product is published as a whole: whether a version is on the
 * website is the product's status, which the screen knows already.
 *
 * A language with a draft waiting for «Đăng» (ProductTranslationDraft) is read from its draft, the
 * one the editor opens there: its fields and its last save. Whether the language is on the website
 * stays its visible version's, as a post's with a change waiting: a draft never hides a version
 * visitors see (one written before it by another road, which «Đăng» would replace). The website's
 * default language is always its visible version, as the editor opens it there: a draft of a language
 * that became the default stays as it is, untouched, and opens again once the language is no longer
 * the default. A second query, as small as the first.
 */
final class ProductLangStates
{
    public const int FIELDS = 6;

    /** Spaces and the invisible characters a field can hold (zero-width, joiners, direction marks, BOM, soft hyphen), as PlainText::hasVisible() reads them. */
    private const string INVISIBLE = '\\s|[\\u00a0\\u00ad\\u200b-\\u200f\\u2028-\\u202f\\u205f-\\u2064\\u3000\\ufeff]';

    /** How many of the six are filled: each plain field holds a character other than a space; the description a word or a medium. */
    private const string FILLED = "(regexp_replace(coalesce(name, ''), '".self::INVISIBLE."', '', 'g') <> '')::int"
        ." + (regexp_replace(coalesce(slug, ''), '".self::INVISIBLE."', '', 'g') <> '')::int"
        ." + (regexp_replace(coalesce(summary, ''), '".self::INVISIBLE."', '', 'g') <> '')::int"
        ." + (regexp_replace(coalesce(seo_title, ''), '".self::INVISIBLE."', '', 'g') <> '')::int"
        ." + (regexp_replace(coalesce(seo_description, ''), '".self::INVISIBLE."', '', 'g') <> '')::int"
        ." + (regexp_replace(coalesce(description, ''), '<[^>]*>|&nbsp;|&#8203;|".self::INVISIBLE."', '', 'g') <> ''"
        ." or coalesce(description, '') ~* '<(img|video|iframe)')::int";

    /**
     * @return array<string, array{done: int, mark: CarbonImmutable|null, live: bool}>
     */
    public static function read(int $productId, bool $live, string $default): array
    {
        $states = [];
        foreach (self::rows(ProductTranslation::query(), $productId, 'coalesce(content_changed_at, updated_at)') as $locale => [$done, $mark]) {
            $states[$locale] = ['done' => $done, 'mark' => $mark, 'live' => $live];
        }
        foreach (self::drafts($productId) as $locale => [$done, $mark]) {
            if ($locale !== $default) {
                $states[$locale] = ['done' => $done, 'mark' => $mark, 'live' => $live && isset($states[$locale])];
            }
        }

        return $states;
    }

    /**
     * How many of the six each language fills, by language, the version visitors see and its draft
     * counted apart, the fuller of the two kept: a language is empty only when both are (what «Dịch
     * bằng AI» may fill).
     *
     * @return array<string, int>
     */
    public static function filled(int $productId): array
    {
        $filled = [];
        foreach ([self::rows(ProductTranslation::query(), $productId), self::drafts($productId)] as $rows) {
            foreach ($rows as $locale => [$done]) {
                $filled[$locale] = max($filled[$locale] ?? 0, $done);
            }
        }

        return $filled;
    }

    /** @return array<string, array{0: int, 1: CarbonImmutable|null}> */
    private static function drafts(int $productId): array
    {
        return self::rows(ProductTranslationDraft::query(), $productId);
    }

    /**
     * @param  Builder<ProductTranslation>|Builder<ProductTranslationDraft>  $query
     * @param  literal-string  $changed  the column (or expression) of the row's last change
     * @return array<string, array{0: int, 1: CarbonImmutable|null}>
     */
    private static function rows(Builder $query, int $productId, string $changed = 'updated_at'): array
    {
        $rows = $query
            ->where('product_id', $productId)
            ->select('locale')
            ->selectRaw(self::FILLED.' as filled')
            ->selectRaw($changed.' as changed')
            ->toBase()
            ->get();

        $states = [];
        foreach ($rows as $row) {
            $at = Cast::stringOrNull($row->changed ?? null);
            $states[Cast::string($row->locale ?? null)] = [Cast::int($row->filled ?? null), $at !== null ? CarbonImmutable::parse($at) : null];
        }

        return $states;
    }
}
