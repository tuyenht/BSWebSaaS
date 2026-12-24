<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Dashboard;

use App\Modules\Catalog\Support\ProductCounts;
use App\Modules\Cms\Support\EntryCounts;
use App\Modules\Forms\Support\LeadCounts;
use App\Modules\Tenancy\Services\SiteCounters;
use Illuminate\Support\Number;

/**
 * The figure cards of "Tổng quan" (design board 02): «Trang», «Bài viết», «Sản phẩm» and «Khách liên
 * hệ · 7 ngày», read from the website's running totals (site_counters: EntryCounts, ProductCounts,
 * LeadCounts) in ONE statement, never by counting the content (§3.1). Only the totals of the cards
 * the member sees are read.
 *
 * Numbers are written short on the card as the board writes them (compact(): «1,3K», «12,5K») and in
 * full in what a screen reader says.
 */
final readonly class StatCards
{
    public function __construct(private SiteCounters $counters, private LeadCounts $leads) {}

    /**
     * @return array{pages: int, pages_public: int, posts: int, posts_public: int, products: int, products_public: int, leads: int, leads_before: int}
     */
    public function read(bool $entries, bool $products, bool $leads): array
    {
        $metrics = [];
        if ($entries) {
            array_push($metrics, EntryCounts::PAGES, EntryCounts::PAGES_PUBLIC, EntryCounts::POSTS, EntryCounts::POSTS_PUBLIC);
        }
        if ($products) {
            array_push($metrics, ProductCounts::TOTAL, ProductCounts::PUBLIC);
        }
        $read = $this->counters->read($metrics, $leads ? $this->leads->windowSql() : null);
        $values = $read['values'];
        $window = $leads ? LeadCounts::window($read['also']) : ['last' => 0, 'before' => 0];

        return [
            'pages' => $values[EntryCounts::PAGES] ?? 0,
            'pages_public' => $values[EntryCounts::PAGES_PUBLIC] ?? 0,
            'posts' => $values[EntryCounts::POSTS] ?? 0,
            'posts_public' => $values[EntryCounts::POSTS_PUBLIC] ?? 0,
            'products' => $values[ProductCounts::TOTAL] ?? 0,
            'products_public' => $values[ProductCounts::PUBLIC] ?? 0,
            'leads' => $window['last'],
            'leads_before' => $window['before'],
        ];
    }

    /**
     * A number written short, as the board's fmtCompact: under a thousand in full; above, one
     * decimal and the unit of the language (vi K / Tr / Tỷ, en K / M / B, ja 万 / 億, zh 万 / 亿;
     * ja and zh count in ten-thousands, so they shorten from 万). A number that rounds up to the next
     * unit is said in it: 999 950 is «1Tr», not «1.000K».
     */
    public static function compact(int $n, string $locale): string
    {
        $bigger = null;
        foreach (self::units($locale) as $div => $unit) {
            if (abs($n) >= $div) {
                $short = round($n / $div, 1);
                // rounded up to the next unit (999 950 → 1.000K): said in that unit (1Tr)
                if ($bigger !== null && abs($short) * $div >= $bigger[0]) {
                    [$div, $unit] = $bigger;
                    $short = round($n / $div, 1);
                }

                return (string) Number::format($short, maxPrecision: 1, locale: $locale).$unit;
            }
            $bigger = [$div, $unit];
        }

        return self::full($n, $locale);
    }

    /**
     * The units a language shortens numbers in, the largest first.
     *
     * @return non-empty-array<int, string>
     */
    public static function units(string $locale): array
    {
        return match (substr($locale, 0, 2)) {
            'en' => [1_000_000_000 => 'B', 1_000_000 => 'M', 1_000 => 'K'],
            'ja' => [100_000_000 => '億', 10_000 => '万'],
            'zh' => [100_000_000 => '亿', 10_000 => '万'],
            default => [1_000_000_000 => 'Tỷ', 1_000_000 => 'Tr', 1_000 => 'K'],
        };
    }

    public static function full(int $n, string $locale): string
    {
        return (string) Number::format($n, locale: $locale);
    }
}
