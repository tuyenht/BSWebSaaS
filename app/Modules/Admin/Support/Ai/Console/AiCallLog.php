<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai\Console;

use App\Modules\Admin\Models\Ai\AiModelChannel;
use App\Modules\Admin\Support\Ai\AiQuotaBook;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\BoundedRead;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\VietnameseFold;
use App\Modules\Tenancy\Models\Site;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The AI calls of every website, newest first, for the console. A website's calls are closed to the others
 * by row-level security, so they are read through the database's own functions (ai_usage_log_*), which know
 * no staff: whether $user may read the log, and whether they may see what a call cost, is asked here again
 * before each one. The costs are read apart and never for the staff who may not see them.
 *
 * The list goes back DAYS days, today included, in the time AI is metered by (AiQuotaBook::TIMEZONE). It
 * pages by the ulid of the row at its edge; no database id leaves this class.
 */
final readonly class AiCallLog
{
    public const int PER_PAGE = 20;

    public const int DAYS = 7;

    public function __construct(private BoundedRead $bounded, private AiConsoleAccess $access) {}

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} the time the log covers now */
    public function range(): array
    {
        $now = CarbonImmutable::now(AiQuotaBook::TIMEZONE);

        return [$now->startOfDay()->subDays(self::DAYS - 1), $now];
    }

    /**
     * One page: the calls older than $after, else newer than $before, else the newest. An edge that is no
     * longer in the log, or a step past its newest call, gives the first page.
     *
     * @return array{rows: list<AiCall>, newer: string|null, older: string|null} the edge to page from, null at the end
     */
    public function page(User $user, AiCallFilter $filter, string $after = '', string $before = ''): array
    {
        [$from, $until] = $this->range();

        return $this->bounded->run(function () use ($user, $filter, $from, $until, $after, $before): array {
            $size = self::PER_PAGE;
            if ($before !== '') {
                $rows = $this->rows($user, $filter, $from, $until, $before, true, $size + 1);
                if (count($rows) > $size) {
                    $rows = array_slice($rows, 1);

                    return ['rows' => $this->calls($user, $rows, $from, $until), 'newer' => $rows[0]['ulid'], 'older' => $rows[$size - 1]['ulid']];
                }
            }
            $rows = $before === '' && $after !== '' ? $this->rows($user, $filter, $from, $until, $after, false, $size + 1) : [];
            $first = $rows === [];
            if ($first) {
                $rows = $this->rows($user, $filter, $from, $until, null, false, $size + 1);
            }
            $more = count($rows) > $size;
            $rows = array_slice($rows, 0, $size);

            return [
                'rows' => $this->calls($user, $rows, $from, $until),
                'newer' => $first ? null : $rows[0]['ulid'],
                'older' => $more ? $rows[$size - 1]['ulid'] : null,
            ];
        });
    }

    /**
     * The next calls of a file: older than $after, or from the newest.
     *
     * @return list<AiCall>
     */
    public function chunk(User $user, AiCallFilter $filter, CarbonImmutable $from, CarbonImmutable $until, ?string $after, int $limit): array
    {
        return $this->bounded->run(fn (): array => $this->calls($user, $this->rows($user, $filter, $from, $until, $after, false, $limit), $from, $until));
    }

    /**
     * How many calls of the websites searched for ended in each way, '' for all of them. Null when there are
     * too many to count within the time limit: the list does not wait for its counts.
     *
     * @return array<string, int>|null
     */
    public function counts(User $user, AiCallFilter $filter): ?array
    {
        [$from, $until] = $this->range();
        [$sites, $name] = self::sites($filter);

        return $this->unlessTooSlow(function () use ($user, $from, $until, $sites, $name): array {
            $this->mayRead($user);
            $counts = ['' => 0] + array_fill_keys(array_keys(AiCallFilter::RESULTS), 0);
            foreach (self::read("select * from public.ai_usage_log_counts(?::timestamptz, ?::timestamptz, {$sites})", [self::at($from), self::at($until), ...$name]) as $row) {
                $calls = Cast::int($row['calls']);
                $counts[AiCallFilter::resultOf(Cast::string($row['status']))] += $calls;
                $counts[''] += $calls;
            }

            return $counts;
        });
    }

    /**
     * «Hôm nay», from midnight where AI is metered: the calls, how many ended in each way, and how long half
     * and 95% of them waited, in milliseconds (null: none was timed). Null when it takes too long to add up.
     *
     * @return array{calls: int, ok: int, fallback: int, refused: int, half: int|null, most: int|null}|null
     */
    public function today(User $user): ?array
    {
        $now = CarbonImmutable::now(AiQuotaBook::TIMEZONE);

        return $this->unlessTooSlow(function () use ($user, $now): array {
            $this->mayRead($user);
            $row = self::read('select * from public.ai_usage_log_waits(?::timestamptz, ?::timestamptz)', [self::at($now->startOfDay()), self::at($now)])[0] ?? [];

            return [
                'calls' => Cast::int($row['calls'] ?? 0), 'ok' => Cast::int($row['ok'] ?? 0),
                'fallback' => Cast::int($row['fallback'] ?? 0), 'refused' => Cast::int($row['refused'] ?? 0),
                'half' => isset($row['half_ms']) ? Cast::int($row['half_ms']) : null,
                'most' => isset($row['most_ms']) ? Cast::int($row['most_ms']) : null,
            ];
        });
    }

    private function mayRead(User $user): void
    {
        abort_unless($this->access->maySeeLog($user), 403);
    }

    /**
     * @return list<array{ulid: string, at: string, site: int, task: string, channel: int, status: string, book: string|null, units: int}>
     */
    private function rows(User $user, AiCallFilter $filter, CarbonImmutable $from, CarbonImmutable $until, ?string $anchor, bool $newer, int $limit): array
    {
        $this->mayRead($user);
        [$sites, $name] = self::sites($filter);
        $statuses = $filter->result === '' ? null : '{'.implode(',', AiCallFilter::RESULTS[$filter->result]).'}';
        $rows = self::read(
            "select * from public.ai_usage_log_page(?::timestamptz, ?::timestamptz, {$sites}, ?::text[], ?::text, ".($newer ? 'true' : 'false').', ?::integer)',
            [self::at($from), self::at($until), ...$name, $statuses, $anchor, $limit],
        );

        return array_map(fn (array $row): array => [
            'ulid' => Cast::string($row['ulid']),
            'at' => Cast::string($row['created_at']),
            'site' => Cast::int($row['site_id']),
            'task' => Cast::string($row['task']),
            'channel' => Cast::int($row['channel_id']),
            'status' => Cast::string($row['status']),
            'book' => Cast::stringOrNull($row['book']),
            'units' => Cast::int($row['units_charged']),
        ], $rows);
    }

    /**
     * The rows with the names of their websites (a deleted one keeps its name) and models, and their costs
     * for whoever may see them.
     *
     * @param  list<array{ulid: string, at: string, site: int, task: string, channel: int, status: string, book: string|null, units: int}>  $rows
     * @return list<AiCall>
     */
    private function calls(User $user, array $rows, CarbonImmutable $from, CarbonImmutable $until): array
    {
        if ($rows === []) {
            return [];
        }
        $sites = [];
        foreach (Site::withTrashed()->whereIn('id', array_values(array_unique(array_column($rows, 'site'))))->get(['id', 'name']) as $site) {
            $sites[Cast::int($site->getKey())] = Cast::string($site->getAttribute('name'));
        }
        $models = [];
        $channels = array_values(array_diff(array_unique(array_column($rows, 'channel')), [AiQuotaBook::ENV_CHANNEL]));
        if ($channels !== []) {
            foreach (AiModelChannel::query()->with('model:id,display_name')->whereIn('id', $channels)->get(['id', 'model_id']) as $channel) {
                $models[Cast::int($channel->getKey())] = Cast::string($channel->model?->display_name, '—');
            }
        }
        $costs = $this->access->maySeeCost($user) ? $this->costs($user, array_column($rows, 'ulid'), $from, $until) : null;

        return array_map(fn (array $row): AiCall => new AiCall(
            $row['ulid'], CarbonImmutable::parse($row['at']), $sites[$row['site']] ?? '—', $row['task'], $models[$row['channel']] ?? '—',
            AiCallFilter::resultOf($row['status']), $row['book'], $row['units'], $costs === null ? null : ($costs[$row['ulid']] ?? 0),
        ), $rows);
    }

    /**
     * @param  list<string>  $ulids
     * @return array<string, int> ulid → micro-USD
     */
    private function costs(User $user, array $ulids, CarbonImmutable $from, CarbonImmutable $until): array
    {
        abort_unless($this->access->maySeeCost($user), 403);
        $costs = [];
        foreach (self::read('select * from public.ai_usage_log_costs(?::timestamptz, ?::timestamptz, ?::text[])', [self::at($from), self::at($until), '{'.implode(',', $ulids).'}']) as $row) {
            $costs[Cast::string($row['ulid'])] = Cast::int($row['cost_micro_usd']);
        }

        return $costs;
    }

    /**
     * The websites searched for, as the functions take them: every one, or those whose name holds the words,
     * whatever the case and the accents.
     *
     * @return array{0: literal-string, 1: list<string>} the SQL and its bindings
     */
    private static function sites(AiCallFilter $filter): array
    {
        $words = VietnameseFold::text(trim($filter->q));

        return $words === ''
            ? ['null::bigint[]', []]
            : ['coalesce((select array_agg(s.id) from sites s where '.VietnameseFold::sql('s.name::text')." like ?), '{}'::bigint[])", [VietnameseFold::like($words)]];
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $read
     * @return T|null
     */
    private function unlessTooSlow(\Closure $read): mixed
    {
        try {
            return $this->bounded->run($read);
        } catch (QueryException $e) {
            if (BoundedRead::timedOut($e)) {
                return null;
            }

            throw $e;
        }
    }

    /**
     * @param  list<string|int|null>  $bindings
     * @return list<array<string, mixed>>
     */
    private static function read(string $sql, array $bindings): array
    {
        $rows = [];
        foreach (DB::select($sql, $bindings) as $row) {
            $rows[] = Cast::arr((array) $row);
        }

        return $rows;
    }

    private static function at(CarbonImmutable $time): string
    {
        return $time->utc()->format('Y-m-d H:i:s.uP');
    }
}
