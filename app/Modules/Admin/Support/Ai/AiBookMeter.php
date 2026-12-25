<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Billing\Support\AiTopupAccess;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Contracts\AiUsageBook;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Entitlement\Entitlement;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * What the current website's customer has of one AI book (`words`, `images`) in a month, read in ONE
 * statement: the month's allowance (Entitlement::featureValueExpression(), the sum over the customer's
 * websites), the pooled use and the live credit lots (ai_usage_pool(), which takes the customer from the
 * tenant context). The one arithmetic behind the figure that stops the AI jobs (AiWordQuota::state()) and
 * the figure «Gói & mức dùng» shows, so the two cannot differ.
 *
 * The figures are the customer's, all its websites together: nothing here says which website used what.
 * The units a running part holds are not «used» here: AiGateway::reserve() checks them. Without a tenant
 * context every method but leftOfCustomers() throws. Resolves its request-scoped collaborators at each
 * call; holds no state.
 */
final readonly class AiBookMeter
{
    /**
     * `used` by the customer's websites together, `from_lots` the part of it credit lots paid, `limit` the
     * month's allowance (never the lots), `lots_left` what the live lots still hold, `left` of both.
     *
     * @param  string|null  $period  the month to read (AiUsageBook::period()); the running one when null
     * @return array{used: int, limit: int, left: int, from_lots: int, lots_left: int}
     */
    public function pool(string $book, ?string $period = null): array
    {
        return self::figures($this->row($book, $period), $book);
    }

    /**
     * pool() of the running month and `lots_total`: the units the customer's unexpired lots of the book
     * were bought with, spent ones included (0: nothing bought, or all of it expired).
     *
     * @return array{used: int, limit: int, left: int, from_lots: int, lots_left: int, lots_total: int}
     */
    public function meter(string $book): array
    {
        // ai_credit_lots has no row-level security: the customer is the current website's, never a parameter
        $row = $this->row($book, null, ', (SELECT coalesce(sum(l.units_total), 0) FROM public.ai_credit_lots l
            WHERE l.tenant_id = (SELECT s.tenant_id FROM public.sites s WHERE s.id = ?) AND l.book = ? AND l.expires_at > clock_timestamp()) AS lots_total',
            [app(CurrentSite::class)->id(), $book]);
        $figures = self::figures($row, $book);

        return [...$figures, 'lots_total' => max($figures['lots_left'], Cast::int($row['lots_total'] ?? 0))];
    }

    /**
     * What each customer named in $ulids has left of $book in the running month (pool()'s `left`), by ulid, in
     * one statement. For the staff who handle customers' requests for more, on the console: no website's context
     * is read. The tables it reads are platform-wide ones with no row-level security, so it asks for $staff's
     * right itself.
     *
     * @param  list<string>  $ulids
     * @return array<string, int>
     *
     * @throws AuthorizationException without the right to handle the requests (AiTopupAccess)
     */
    public function leftOfCustomers(User $staff, string $book, array $ulids): array
    {
        app(AiTopupAccess::class)->authorize($staff);
        if ($ulids === []) {
            return [];
        }
        [$limitSql, $bindings] = app(Entitlement::class)->pooledValueExpression(self::feature($book), 'c.id');
        $of = $book === 'images' ? 'images' : 'words';
        $in = implode(', ', array_fill(0, count($ulids), '?'));
        $rows = DB::select(
            "SELECT c.ulid, ({$limitSql}) AS lim, m.{$of}_used AS used, m.{$of}_from_lots AS from_lots,
                (SELECT coalesce(sum(l.units_left), 0) FROM public.ai_credit_lots l
                    WHERE l.tenant_id = c.id AND l.book = ? AND l.units_left > 0 AND l.expires_at > clock_timestamp()) AS lots_left
            FROM public.tenants c LEFT JOIN public.ai_usage_monthly m ON m.tenant_id = c.id AND m.period = ?::date
            WHERE c.ulid IN ({$in})",
            [...$bindings, $book, app(AiUsageBook::class)->period(), ...$ulids],
        );
        $left = [];
        foreach ($rows as $row) {
            $row = (array) $row;
            $left[Cast::string($row['ulid'] ?? '')] = self::figures($row, $book)['left'];
        }

        return $left;
    }

    /** What is left to use: what the allowance has not paid yet, plus the lots. The allowance pays first. */
    public static function left(int $limit, int $used, int $fromLots, int $lotsLeft): int
    {
        return max(0, $limit - ($used - $fromLots)) + $lotsLeft;
    }

    /**
     * @param  list<int|string>  $extraBindings
     * @return array<mixed>
     */
    private function row(string $book, ?string $period, string $extra = '', array $extraBindings = []): array
    {
        [$limitSql, $limitBindings] = app(Entitlement::class)->featureValueExpression(self::feature($book));

        return (array) DB::selectOne(
            "SELECT ({$limitSql}) AS lim, p.used, p.from_lots, p.lots_left{$extra} FROM public.ai_usage_pool(?::date, ?) AS p",
            [...$limitBindings, ...$extraBindings, $period ?? app(AiUsageBook::class)->period(), $book],
        );
    }

    /**
     * @param  array<mixed>  $row
     * @return array{used: int, limit: int, left: int, from_lots: int, lots_left: int}
     */
    private static function figures(array $row, string $book): array
    {
        $used = Cast::int($row['used'] ?? 0);
        $fromLots = Cast::int($row['from_lots'] ?? 0);
        $lotsLeft = Cast::int($row['lots_left'] ?? 0);
        $limit = max(0, Cast::int(app(Entitlement::class)->valueFrom($row['lim'] ?? null, self::feature($book))));

        return [
            'used' => $used,
            'limit' => $limit,
            'left' => self::left($limit, $used, $fromLots, $lotsLeft),
            'from_lots' => $fromLots,
            'lots_left' => $lotsLeft,
        ];
    }

    private static function feature(string $book): string
    {
        return AiQuotaBook::LIMIT_FEATURES[$book] ?? throw new LogicException("No AI allowance for the book {$book}.");
    }
}
