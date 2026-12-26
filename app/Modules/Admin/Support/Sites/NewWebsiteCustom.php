<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Sites;

use App\Modules\Admin\Support\Billing\OrderText;
use App\Modules\Admin\Support\Pricing\PricingBoard;
use App\Modules\Billing\Support\CustomPlanOffer;
use App\Modules\Billing\Support\Quote;
use App\Modules\Billing\Support\QuoteCatalog;
use App\Modules\Shared\Support\Cast;

/**
 * «Tùy chỉnh gói» of a further website in words: the features a customer adds to a ready plan or leaves out, and
 * what the choice costs. Every amount is CustomPlanOffer's or the quote's; a feature's code is a key of the form,
 * never a word. The base (one page or several) is no feature to tick: the plan brings it.
 *
 * In the form a code is written with a colon for its dot, which Livewire reads as a step into an array.
 *
 * @phpstan-import-type Figures from CustomPlanOffer
 * @phpstan-import-type OfferRow from CustomPlanOffer
 *
 * @phpstan-type CustomRow array{key: string, name: string, note: string, price: string, per: string, max: int, count: int}
 * @phpstan-type CustomBlock array{onePage: string|null, rows: list<CustomRow>, own: bool, refusal: string|null, figures: array{retail: string, saved: string, savedLabel: string, price: string, priceLabel: string}|null, hint: string, live: string, tip: string|null}
 */
final readonly class NewWebsiteCustom
{
    /**
     * $choice as the browser wrote it, in shape: known features, whole numbers from 1 to the most of each.
     *
     * @return array<string, int> feature code → quantity
     */
    public static function shaped(CustomPlanOffer $offer, mixed $choice): array
    {
        $given = is_array($choice) ? $choice : [];
        $shaped = [];
        foreach ($offer->features as $row) {
            $quantity = $given[self::key($row['code'])] ?? null;
            if (is_int($quantity) && $quantity > 0) {
                $shaped[$row['code']] = min($quantity, $row['max']);
            }
        }

        return $shaped;
    }

    /**
     * $features with the base of several pages in place of the one of one page, when one of them needs it.
     *
     * @param  array<string, int>  $features
     * @return array<string, int>
     */
    public static function onItsBase(CustomPlanOffer $offer, array $features): array
    {
        if ($offer->severalPagesBase === null || ! $offer->isOnePage($features)
            || ! array_any($offer->features, static fn (array $row): bool => $row['needs_pages'] && isset($features[$row['code']]))) {
            return $features;
        }

        return [...array_diff_key($features, array_flip($offer->onePageBases)), $offer->severalPagesBase => 1];
    }

    /**
     * $features as the form holds them: a number for every feature on sale, the bases too, 0 for one that is not
     * among them, always in the catalog's order. With the same keys in every answer the browser takes over each
     * number on its own, so a feature ticked while a price is on its way back stays ticked.
     *
     * @param  array<string, int>  $features
     * @return array<string, int>
     */
    public static function keyed(CustomPlanOffer $offer, array $features): array
    {
        $keyed = [];
        foreach ($offer->features as $row) {
            $keyed[self::key($row['code'])] = $features[$row['code']] ?? 0;
        }

        return $keyed;
    }

    /**
     * The block under the plans.
     *
     * @param  array<string, int>  $features  what is ticked
     * @param  bool  $own  that is a plan of the customer's own, not the ready plan picked
     * @return CustomBlock
     */
    public static function block(CustomPlanOffer $offer, array $features, bool $own): array
    {
        $onePage = $offer->isOnePage($features);
        $quote = $offer->quote($features);
        $figures = $quote['figures'];
        $tip = $quote['tip'];

        $told = null;
        if ($figures !== null) {
            $told = [
                'retail' => OrderText::inline($figures['retail']),
                'saved' => $figures['saved'] > 0
                    ? '−'.OrderText::inline($figures['saved']).' ('.intdiv($figures['saved'] * 100, $figures['retail']).'%)' : self::t('own_no_saving'),
                'savedLabel' => self::t($own ? 'own_saved' : 'own_saved_plan'),
                'price' => self::t('per_month', ['price' => OrderText::inline($figures['price'])]),
                'priceLabel' => self::t($own ? 'own_price' : 'own_price_plan'),
            ];
        }

        return [
            'onePage' => $onePage ? self::onePage($offer) : null,
            'rows' => self::rows($offer, $features, $onePage),
            'own' => $own,
            'refusal' => $quote['refusal'],
            'figures' => $told,
            'hint' => $figures === null ? '' : self::hint($figures),
            'live' => $told === null ? '' : self::t('own_retail').': '.$told['retail'].'. '.$told['savedLabel'].': '.$told['saved'].'. '.$told['priceLabel'].': '.$told['price'].'.',
            'tip' => $tip === null ? null : self::t($tip['saved'] > 0 ? 'own_tip_less' : 'own_tip_same', [
                'price' => OrderText::inline($tip['saved'] > 0 ? $tip['saved'] : $tip['price']), 'items' => implode(', ', array_map(QuoteCatalog::short(...), $tip['adds'])), 'plan' => $tip['plan']['name'],
            ]),
        ];
    }

    /**
     * What a plan of the customer's own is made of, line by line, and what the whole is under its features bought
     * one by one.
     *
     * @param  Figures  $figures  of the same features at the same price
     * @param  string  $planName  the ready plan it was started from; empty when that is on sale no more
     * @return list<array{0: string, 1: string}>
     */
    public static function lines(Quote $quote, array $figures, string $name, string $planName): array
    {
        $lines = [[$planName === '' ? $name : self::t('own_from', ['name' => $name, 'plan' => $planName]), '']];
        foreach ($quote->lines as $line) {
            $quantity = $line->line->quantity;
            $lines[] = [QuoteCatalog::short($line->line->label).($quantity > 1 ? ' × '.$quantity : ''), OrderText::vnd($line->line->unitPriceVnd * $quantity - $line->tierSavingVnd)];
        }
        if ($figures['saved'] > 0) {
            $lines[] = [match (true) {
                $figures['via'] !== null => self::t('own_line_via', ['plan' => $figures['via']['name']]),
                $figures['step_bp'] > 0 => self::t('own_line_step', ['rate' => OrderText::rate($figures['step_bp']), 'n' => $figures['tasks']]),
                default => self::t('own_saved'),
            }, '−'.OrderText::vnd($figures['saved'])];
        }

        return $lines;
    }

    /** What turns it into a website of several pages, by two of the features that do. */
    private static function onePage(CustomPlanOffer $offer): ?string
    {
        $base = array_find($offer->features, static fn (array $row): bool => $row['code'] === $offer->severalPagesBase);
        $needing = array_map(QuoteCatalog::short(...), array_column(array_filter($offer->features, static fn (array $row): bool => $row['needs_pages'] && $row['max'] === 1), 'name'));

        return $base === null || $needing === [] ? null : self::t('own_one_page', ['items' => implode(', ', array_slice($needing, 0, 2)), 'base' => QuoteCatalog::short($base['name'])]);
    }

    /**
     * @param  array<string, int>  $features
     * @return list<CustomRow>
     */
    private static function rows(CustomPlanOffer $offer, array $features, bool $onePage): array
    {
        $rows = [];
        foreach ($offer->features as $row) {
            // more pages are no thing to add to a website of one
            if ($row['base'] || ($onePage && ($row['unit']['key'] ?? null) === 'site.pages_max')) {
                continue;
            }
            $rows[] = [
                'key' => self::key($row['code']),
                'name' => QuoteCatalog::short($row['name']),
                'note' => implode(' · ', array_filter([$row['note'] ?? '', $onePage && $row['needs_pages'] ? self::t('own_needs_pages') : ''])),
                'price' => '+'.OrderText::inline($row['price']),
                'per' => self::per($row),
                'max' => $row['max'],
                'count' => $features[$row['code']] ?? 0,
            ];
        }

        return $rows;
    }

    /** @param  OfferRow  $row */
    private static function per(array $row): string
    {
        if ($row['max'] === 1) {
            return self::t('own_per_month');
        }
        $unit = PricingBoard::unitWord($row['code']);

        return self::t('own_per_unit', ['unit' => $unit])
            .($row['second'] === null ? '' : self::t('own_per_second', ['unit' => $unit, 'price' => OrderText::inline($row['second'])]));
    }

    /**
     * Which reduction the price has and what the next one takes. The rounding is told only with a step reached or
     * to come: a price that no step gave is not always rounded down.
     *
     * @param  Figures  $figures
     */
    private static function hint(array $figures): string
    {
        if ($figures['exact'] !== null) {
            return self::t($figures['best'] ? 'own_hint_plan' : 'own_hint_plan_only', ['plan' => $figures['exact']['name']]);
        }
        $rate = OrderText::rate($figures['step_bp']);
        $words = [];
        if ($figures['via'] !== null) {
            $words[] = self::t($figures['step_bp'] > 0 ? 'own_hint_via_step' : 'own_hint_via', ['plan' => $figures['via']['name'], 'rate' => $rate]);
        } elseif ($figures['step_bp'] > 0) {
            $words[] = self::t('own_hint_step', ['rate' => $rate, 'n' => $figures['tasks']]);
        }
        if ($figures['next'] !== null) {
            $words[] = self::t('own_hint_next', ['n' => $figures['next']['tasks'] - $figures['tasks'], 'rate' => OrderText::rate($figures['next']['bp'])]);
        }
        if ($figures['step_bp'] > 0 || $figures['next'] !== null) {
            $words[] = self::t('own_hint_round');
        }

        return implode(' ', $words);
    }

    private static function key(string $code): string
    {
        return str_replace('.', ':', $code);
    }

    /** @param  array<string, string|int>  $with */
    private static function t(string $key, array $with = []): string
    {
        return Cast::string(__('admin.nw.'.$key, $with));
    }
}
