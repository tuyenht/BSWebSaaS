<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Shared\Support\Cast;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The website plans a customer may be shown, as public facts only: the name and what the plan suits in the
 * reader's language (the approved text, else the source text), the AI it includes each month and the list
 * price a new buyer pays now, before tax. Never a cost, a floor price, a tier or what anyone paid.
 *
 * A plan is listed while it is on sale (plans.is_active, its one source) or announced (`soon`). A paid plan
 * with no price in force is left out: there would be nothing to say. The website's own plan is named by the
 * same text whether it is listed or not, so one plan never has two names on a screen. Four queries, whatever
 * the catalog holds.
 *
 * @phpstan-type PlanOnSale array{plan_id: int, name: string, fit: string, words: int, images: int, vnd: int, yearly_months: int|null, taxed: bool, free: bool, soon: bool}
 */
final class PlansOnSale
{
    /**
     * The plans listed, and `own`: the name of the plan $current in $locale (null: no such plan, or the
     * catalog has no item for it).
     *
     * @return array{plans: list<PlanOnSale>, own: string|null}
     */
    public static function read(string $locale, ?int $current): array
    {
        $items = DB::table('billing_items as i')
            ->join('plans as p', 'p.id', '=', 'i.plan_id')
            ->where('i.kind', 'plan')
            ->where(fn (Builder $q): Builder => $q
                ->where(fn (Builder $q): Builder => $q->where('i.is_composition', false)
                    ->where(fn (Builder $q): Builder => $q->where('p.is_active', true)->orWhere('i.is_coming_soon', true)))
                // the website's own plan too, for its name: listed below only when it is on sale like any other
                ->when($current !== null, fn (Builder $q): Builder => $q->orWhere('i.plan_id', $current)))
            ->orderBy('i.sort_order')->orderBy('i.id')
            ->get(['i.id', 'i.plan_id', 'i.is_coming_soon', 'i.is_composition', 'i.ai_words_monthly', 'i.ai_images_monthly', 'p.name', 'p.is_free', 'p.is_active']);

        $ids = [];
        foreach ($items as $item) {
            $ids[] = Cast::int(((array) $item)['id']);
        }
        $prices = QuoteCatalog::prices($ids, Catalog::now());
        $texts = self::texts($ids, $locale);

        $plans = [];
        $own = null;
        foreach ($items as $item) {
            $r = (array) $item;
            $id = Cast::int($r['id']);
            $name = $texts[$id]['name'] ?? trim(Cast::string($r['name']));
            if ($current !== null && Cast::int($r['plan_id']) === $current) {
                $own = $name === '' ? null : $name;
            }
            if (Cast::bool($r['is_composition']) || ! (Cast::bool($r['is_active']) || Cast::bool($r['is_coming_soon']))) {
                continue;
            }
            $free = Cast::bool($r['is_free']);
            $price = $free ? null : ($prices[$id] ?? null); // a free plan has no price, whatever the catalog holds
            if ($price === null && ! $free) {
                continue;
            }
            $months = $price['yearly_months'] ?? null;
            $plans[] = [
                'plan_id' => Cast::int($r['plan_id']),
                'name' => $name,
                'fit' => $texts[$id]['fit'] ?? '',
                'words' => Cast::int($r['ai_words_monthly']),
                'images' => Cast::int($r['ai_images_monthly']),
                'vnd' => $price['vnd'] ?? 0,
                'yearly_months' => $months !== null && $months > 0 && $months < 12 ? $months : null,
                'taxed' => ($price['vat_rate_bp'] ?? 0) > 0,
                'free' => $free,
                'soon' => Cast::bool($r['is_coming_soon']),
            ];
        }

        return ['plans' => $plans, 'own' => $own];
    }

    /**
     * Each item's name and fit in $locale when that text is the source or approved (never an AI draft),
     * else in the source language. An item with no text is absent.
     *
     * @param  list<int>  $ids
     * @return array<int, array{name: string, fit: string}>
     */
    private static function texts(array $ids, string $locale): array
    {
        $rows = DB::table('billing_item_translations')
            ->whereIn('item_id', $ids)
            ->where(fn (Builder $q): Builder => $q->where('status', 'source')->orWhere(fn (Builder $q): Builder => $q->where('locale', $locale)->where('status', 'approved')))
            // the reader's language last, so it is the one kept
            ->orderByRaw('locale = ?', [$locale])
            ->get(['item_id', 'name', 'fit']);

        $texts = [];
        foreach ($rows as $row) {
            $r = (array) $row;
            $name = QuoteCatalog::tidy(Cast::string($r['name']));
            if ($name !== '') {
                $texts[Cast::int($r['item_id'])] = ['name' => $name, 'fit' => QuoteCatalog::tidy(Cast::string($r['fit']))];
            }
        }

        return $texts;
    }
}
