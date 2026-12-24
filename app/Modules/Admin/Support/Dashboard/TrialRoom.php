<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Dashboard;

use App\Modules\Catalog\Support\ProductCap;
use App\Modules\Cms\Support\EntryCap;
use App\Modules\Media\Support\MediaStorage;
use App\Modules\Tenancy\Entitlement\TrialRules;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use Illuminate\Support\Number;

/**
 * The «Website dùng thử sắp đầy / đã đầy» card of "Tổng quan" (design board 02): on the free trial only,
 * once a meter the member may see is at 80 % or more. Each figure comes from the rule that refuses the
 * next row: pages, posts and products counted with their Trash, never past the cap (EntryCap, ProductCap);
 * storage as the media library reads it (MediaStorage::usage(), share()). A meter without a cap is left out.
 *
 * Whether the website is on the trial, and its two row caps, ride the dashboard's read of the website
 * (expressions()), so a website off the trial costs no statement here. No lock is taken.
 */
final readonly class TrialRoom
{
    public const string ON_TRIAL = 'room_on_trial';

    private const string ENTRIES_CAP = 'room_entries_cap';

    private const string PRODUCTS_CAP = 'room_products_cap';

    private const int MB = 1048576;

    /** How far a meter counts rows (or to its cap, when that is higher); past it reads «10.000+». */
    public const int COUNTED = 10000;

    public function __construct(
        private TrialRules $trial,
        private EntryCap $entries,
        private ProductCap $products,
        private MediaStorage $storage,
    ) {}

    /**
     * The columns to read beside the website's row; card() takes what they yielded.
     *
     * @return array<string, array{0: string, 1: list<int|string>}> column => the SQL and its bindings
     */
    public function expressions(): array
    {
        return [
            self::ON_TRIAL => $this->trial->onTrialExpression(),
            self::ENTRIES_CAP => $this->trial->limitExpression(TrialRules::ENTRIES),
            self::PRODUCTS_CAP => $this->trial->limitExpression(TrialRules::PRODUCTS),
        ];
    }

    /**
     * The card for a member who may see the meters asked for, or null when nothing is to be drawn.
     *
     * @param  array<string, mixed>  $read  the website's row, expressions() included
     * @return array{full: bool, rows: list<array{key: string, state: 'ok'|'warn'|'full', pct: int, used: string, limit: string, left: string}>}|null
     */
    public function card(array $read, bool $entries, bool $products, bool $storage, string $locale): ?array
    {
        if (($read[self::ON_TRIAL] ?? null) !== true) {
            return null;
        }
        $rows = [];
        if ($entries) {
            $cap = $this->trial->limitFrom($read[self::ENTRIES_CAP] ?? null, TrialRules::ENTRIES);
            if ($cap < FeatureRegistry::LIMIT_MAX) {
                $rows[] = $this->count('entries', $this->entries->held(max($cap, self::COUNTED) + 1), $cap, $locale);
            }
        }
        if ($products) {
            $cap = $this->trial->limitFrom($read[self::PRODUCTS_CAP] ?? null, TrialRules::PRODUCTS);
            if ($cap < FeatureRegistry::LIMIT_MAX) {
                $rows[] = $this->count('products', $this->products->held(max($cap, self::COUNTED) + 1), $cap, $locale);
            }
        }
        if ($storage) {
            $usage = $this->storage->usage();
            if ($usage['limit'] < FeatureRegistry::LIMIT_MAX * self::MB) {
                $rows[] = $this->room($usage['used'], $usage['limit'], $locale);
            }
        }
        $states = array_column($rows, 'state');
        if (! in_array('warn', $states, true) && ! in_array('full', $states, true)) {
            return null;
        }

        return ['full' => in_array('full', $states, true), 'rows' => $rows];
    }

    /**
     * A meter of rows; a cap of 0 is full. What a website holds past its cap shows as it is, so each
     * row deleted for good is seen to count.
     *
     * @return array{key: string, state: 'ok'|'warn'|'full', pct: int, used: string, limit: string, left: string}
     */
    private function count(string $key, int $held, int $cap, string $locale): array
    {
        $full = $held >= $cap;
        $bound = max($cap, self::COUNTED);
        $number = static fn (int $n): string => (string) Number::format($n, locale: $locale);

        return [
            'key' => $key,
            'state' => $full ? 'full' : ($held * 100 >= $cap * MediaStorage::WARN_AT ? 'warn' : 'ok'),
            'pct' => $full ? 100 : intdiv($held * 100, $cap),
            'used' => $number(min($held, $bound)).($held > $bound ? '+' : ''),
            'limit' => $number($cap),
            'left' => $number(max(0, $cap - $held)),
        ];
    }

    /**
     * The storage meter: the library's own figures and words.
     *
     * @return array{key: string, state: 'ok'|'warn'|'full', pct: int, used: string, limit: string, left: string}
     */
    private function room(int $usedBytes, int $limitBytes, string $locale): array
    {
        $room = MediaStorage::figures($usedBytes, $limitBytes, $locale);

        return [
            'key' => 'storage',
            'state' => $room['over'] ? 'full' : ($room['warn'] ? 'warn' : 'ok'),
            'pct' => $room['pct'],
            'used' => $room['used'],
            'limit' => $room['limit'],
            'left' => $room['left'],
        ];
    }
}
