<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Admin\Models\Ai\AiUsageEvent;
use App\Modules\Admin\Support\Plans\PlanFeatureText;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteTime;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * What the CURRENT website spent AI words on, for its own members: the last 30 days by kind of work, the
 * latest charges, and the whole log page by page. The website is the tenant context (row-level security and
 * an explicit site_id), so a sibling website of the same customer is never counted or named.
 *
 * Reads the time, the kind and the words charged, nothing else of an event: no cost, tokens, channel, key,
 * error or member. A run that charged nothing (failed, skipped, refused) is no charge and is left out.
 *
 * A kind of work is one of KINDS or `other`: a job this screen has no name for reads as one neutral word.
 *
 * @phpstan-type Charge array{ulid: string, kind: string, units: int, at: CarbonImmutable}
 */
final readonly class AiUsageLog
{
    public const int DAYS = 30;

    public const int PAGE = 20;

    /** The kinds of work with a name (lang `admin.pu.kind.*`), in the order the filter lists them. */
    public const array KINDS = [AiTask::Translate->value, AiTask::SeoPair->value, AiTask::WritePost->value, AiTask::Rewrite->value];

    public const string OTHER = 'other';

    public function __construct(private CurrentSite $site) {}

    /**
     * The words charged in the last 30 days by kind, the largest first, and how many runs charged them.
     *
     * @return array{units: int, kinds: list<array{kind: string, units: int, runs: int}>}
     */
    public function spent(): array
    {
        $rows = $this->charges()->where('created_at', '>=', now()->subDays(self::DAYS))
            ->groupBy('task')
            ->selectRaw('task, sum(units_charged) as units, count(*) as runs')
            ->toBase()->get();

        $kinds = [];
        foreach ($rows as $row) {
            $r = (array) $row;
            $kind = self::kind(Cast::string($r['task']));
            $kinds[$kind] = [
                'kind' => $kind,
                'units' => ($kinds[$kind]['units'] ?? 0) + Cast::int($r['units']),
                'runs' => ($kinds[$kind]['runs'] ?? 0) + Cast::int($r['runs']),
            ];
        }
        $kinds = array_values($kinds);
        usort($kinds, static fn (array $a, array $b): int => [$b['units'], $a['kind']] <=> [$a['units'], $b['kind']]);

        return ['units' => array_sum(array_column($kinds, 'units')), 'kinds' => $kinds];
    }

    /**
     * The newest charges of the last 30 days.
     *
     * @return list<Charge>
     */
    public function latest(int $count): array
    {
        return self::rows($this->newestFirst($this->charges()->where('created_at', '>=', now()->subDays(self::DAYS)))->limit($count));
    }

    /**
     * One page of the log, newest first, by keyset on (created_at, id), so charges of the same instant are
     * neither repeated nor skipped. The cursor is a charge's ulid: $older reads what came before it, $newer
     * what came after. One that is not a charge of this website, or that has nothing on its side (an address
     * kept from another filter), reads the first page: an empty page always means there is no charge.
     *
     * @param  string|null  $kind  one of KINDS; null: every kind
     * @return array{rows: list<Charge>, older: string|null, newer: string|null}
     */
    public function page(?string $kind = null, ?string $older = null, ?string $newer = null): array
    {
        $list = fn (): Builder => $kind === null ? $this->charges() : $this->charges()->where('task', $kind);
        $from = $this->position($older ?? $newer);

        if ($from !== null && $older === null) {
            $rows = self::rows($list()->whereRaw('(created_at, id) > (?::timestamptz, ?)', $from)->orderBy('created_at')->orderBy('id')->limit(self::PAGE + 1));
            if (count($rows) > self::PAGE) {
                $rows = array_reverse(array_slice($rows, 0, self::PAGE));

                return ['rows' => $rows, 'older' => $rows[self::PAGE - 1]['ulid'], 'newer' => $rows[0]['ulid']];
            }
            // the newest charges are within reach: the first page itself, full again
            $from = null;
        }

        $rows = $from === null ? [] : self::rows($this->newestFirst($list())->whereRaw('(created_at, id) < (?::timestamptz, ?)', $from)->limit(self::PAGE + 1));
        if ($rows === []) {
            $from = null;
            $rows = self::rows($this->newestFirst($list())->limit(self::PAGE + 1));
        }
        $more = count($rows) > self::PAGE;
        $rows = array_slice($rows, 0, self::PAGE);

        return [
            'rows' => $rows,
            'older' => $more ? $rows[self::PAGE - 1]['ulid'] : null,
            'newer' => $from !== null ? $rows[0]['ulid'] : null,
        ];
    }

    /**
     * The charges as the screens print them: the day and time in the website's time zone, the work, the words.
     *
     * @param  list<Charge>  $rows
     * @return list<array{key: string, at: string, what: string, amount: string}>
     */
    public static function lines(array $rows): array
    {
        $time = app(SiteTime::class);
        $now = $time->now();
        $lines = [];
        foreach ($rows as $row) {
            $day = match (true) {
                $row['at']->isSameDay($now) => Cast::string(__('admin.bell.today')),
                $row['at']->isSameDay($now->subDay()) => Cast::string(__('admin.bell.yesterday')),
                default => $time->day($row['at'], app()->getLocale()),
            };
            $lines[] = [
                'key' => $row['ulid'],
                'at' => $day.' '.$row['at']->format('H:i'),
                'what' => Cast::string(__('admin.pu.kind.'.$row['kind'])),
                'amount' => Cast::string(__('admin.pu.charge', ['n' => PlanFeatureText::number($row['units'])])),
            ];
        }

        return $lines;
    }

    /** @return Builder<AiUsageEvent> the current website's charges of AI words */
    private function charges(): Builder
    {
        return AiUsageEvent::query()->where('site_id', $this->site->id())->where('book', 'words')->where('units_charged', '>', 0);
    }

    /**
     * @param  Builder<AiUsageEvent>  $query
     * @return Builder<AiUsageEvent>
     */
    private function newestFirst(Builder $query): Builder
    {
        return $query->orderByDesc('created_at')->orderByDesc('id');
    }

    /** @return array{string, int}|null where the charge $ulid stands in the log, to the microsecond */
    private function position(?string $ulid): ?array
    {
        if ($ulid === null || preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D', $ulid) !== 1) {
            return null;
        }
        $row = $this->charges()->where('ulid', $ulid)->toBase()->selectRaw('created_at::text as at, id')->first();

        return $row === null ? null : [Cast::string(((array) $row)['at']), Cast::int(((array) $row)['id'])];
    }

    /**
     * @param  Builder<AiUsageEvent>  $query
     * @return list<Charge>
     */
    private static function rows(Builder $query): array
    {
        $time = app(SiteTime::class);
        $rows = [];
        foreach ($query->toBase()->get(['ulid', 'task', 'units_charged', 'created_at']) as $row) {
            $r = (array) $row;
            $at = CarbonImmutable::parse(Cast::string($r['created_at']));
            $rows[] = [
                'ulid' => Cast::string($r['ulid']),
                'kind' => self::kind(Cast::string($r['task'])),
                'units' => Cast::int($r['units_charged']),
                'at' => $time->forDisplay($at) ?? $at,
            ];
        }

        return $rows;
    }

    private static function kind(string $task): string
    {
        return in_array($task, self::KINDS, true) ? $task : self::OTHER;
    }
}
