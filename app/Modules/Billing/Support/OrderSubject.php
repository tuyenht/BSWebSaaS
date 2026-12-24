<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\DB;

/**
 * What an order buys, in the reader's language and in one wording for every screen: «Mua gói …»,
 * «Gia hạn gói …», «Nâng gói · …», «Mua thêm …». The names are the catalog's (QuoteCatalog::labels: the
 * reader's language where approved, else the source text), read by the items the order's lines name; a line's
 * own label is the text the customer saw when ordering, kept for the order's detail and its invoice.
 *
 *  - a plan bought, renewed or moved up to: its name, or «gói tùy chỉnh» for a plan put together from
 *    features (its order has one line per feature, or the custom plan's item);
 *  - an add-on: its one line names the custom plan, so what is added is read from the set of features it
 *    staged, less the set it was priced from (ChangeSitePlan, `composition.from.set`): both stay after it is paid;
 *  - services and AI packs: the lines, each with its quantity.
 *
 * Reads for a whole page of orders at once, a fixed number of queries. The caller has authorized its reader
 * and chosen the orders; the ids stay on the server.
 */
final class OrderSubject
{
    /**
     * @param  list<int>  $checkoutIds
     * @return array<int, array{title: string, term: string|null}> by checkout id; `term`: the period a plan's
     *                                                             order pays for (monthly|yearly), null for every other order
     */
    public static function of(array $checkoutIds, ?string $locale = null): array
    {
        if ($checkoutIds === []) {
            return [];
        }
        $locale ??= app()->getLocale();

        $orders = DB::table('billing_checkouts')->whereIn('id', $checkoutIds)->get(['id', 'purpose', 'cycle']);
        $lines = [];
        foreach (DB::table('billing_checkout_lines as l')->join('billing_items as i', 'i.id', '=', 'l.item_id')
            ->whereIn('l.checkout_id', $checkoutIds)->orderBy('l.checkout_id')->orderBy('l.id')
            ->get(['l.checkout_id', 'l.quantity', 'i.id as item_id', 'i.code', 'i.kind', 'i.is_composition']) as $line) {
            $lines[Cast::int($line->checkout_id)][] = $line;
        }
        $added = self::added(array_values($orders->where('purpose', 'addon')->map(static fn (object $o): int => Cast::int($o->id))->all()));

        $codes = [];
        foreach ([...$lines, ...$added] as $rows) {
            foreach ($rows as $row) {
                $codes[Cast::int($row->item_id ?? null)] = Cast::string($row->code ?? null);
            }
        }
        $names = QuoteCatalog::labels($codes, $locale);

        $subjects = [];
        foreach ($orders as $order) {
            $id = Cast::int($order->id);
            $purpose = Cast::string($order->purpose);
            $rows = $lines[$id] ?? [];
            $subjects[$id] = in_array($purpose, ['new', 'renew', 'upgrade'], true)
                ? ['title' => self::plan($purpose, $rows, $names, $locale), 'term' => $purpose === 'upgrade' || ! is_string($order->cycle) ? null : $order->cycle]
                : ['title' => self::more(($added[$id] ?? []) === [] ? $rows : $added[$id], $names, $locale), 'term' => null];
        }

        return $subjects;
    }

    /**
     * @param  list<object>  $rows
     * @param  array<int, string>  $names
     */
    private static function plan(string $purpose, array $rows, array $names, string $locale): string
    {
        foreach ($rows as $row) {
            if (($row->kind ?? null) === 'plan' && ! Cast::bool($row->is_composition ?? null)) {
                return __('billing.order.'.$purpose, ['plan' => $names[Cast::int($row->item_id ?? null)] ?? ''], $locale);
            }
        }

        return __('billing.order.'.$purpose.'_custom', [], $locale);
    }

    /**
     * @param  list<object>  $rows
     * @param  array<int, string>  $names
     */
    private static function more(array $rows, array $names, string $locale): string
    {
        $items = array_map(static fn (object $row): string => __('billing.order.item', [
            'n' => Cast::int($row->quantity ?? null), 'name' => $names[Cast::int($row->item_id ?? null)] ?? '',
        ], $locale), $rows);

        return __('billing.order.more', ['items' => implode(', ', $items)], $locale);
    }

    /**
     * What each add-on order adds: every feature of the set it staged that the set it was priced from lacks,
     * or holds fewer of.
     *
     * @param  list<int>  $checkoutIds
     * @return array<int, list<object>>
     */
    private static function added(array $checkoutIds): array
    {
        if ($checkoutIds === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($checkoutIds), '?'));
        $rows = [];
        foreach (DB::select(<<<SQL
            select c.id as checkout_id, f.id as item_id, f.code, n.qty - coalesce(o.qty, 0) as quantity
            from billing_checkouts c
            join subscription_item_sets s on s.checkout_id = c.id
            join subscription_items n on n.set_id = s.id
            join billing_items f on f.id = n.feature_item_id
            left join subscription_items o on o.set_id = (c.composition -> 'from' ->> 'set')::bigint and o.feature_item_id = n.feature_item_id
            where c.id in ({$marks}) and n.qty > coalesce(o.qty, 0)
            order by c.id, n.id
            SQL, $checkoutIds) as $row) {
            if (is_object($row)) {
                $rows[Cast::int($row->checkout_id ?? null)][] = $row;
            }
        }

        return $rows;
    }
}
