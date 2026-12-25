<?php

declare(strict_types=1);

namespace App\Modules\Shared\Support\BotCheck;

use App\Modules\Shared\Support\Cast;
use Carbon\CarbonImmutable;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Support\Facades\Redis;
use Redis as PhpRedis;
use RuntimeException;

/**
 * How the background bot check goes, counted per day in Valkey: two hashes a day, `botcheck:{Ymd}` with a
 * field `{website id|platform}:{page}:{counter}`, and `botcheck:{Ymd}:all` with the same added up over every
 * website. Numbers only: no address, no account, no browser string, nothing a visitor typed. The sums are kept
 * KEEP_DAYS; the hash with a field per website, which grows with their number, KEEP_DAYS_PER_WEBSITE.
 *
 * Pages: `contact` (a form post whose honeypot was empty), `login`, `reset`. Counters: `issued` and `limited` (a
 * challenge refused as too many were asked for; both per scope, so the reset page's are under `login`), each
 * BotCheckOutcome, `waiting` and `failed` (parts of `missing`: the browser was still solving; it got no answer,
 * through our address or itself), `turnstile_passed` (a post Turnstile passed, whatever this check said of it, a
 * fault of the store apart), `turnstile_only` (the part of those not verified), `turnstile_refused` (a post
 * Turnstile refused, in no other counter), `passed` (the sign-in's password was right), `passed_unverified`,
 * `passed_waiting` and `passed_failed` (parts of it), and the solving times `time_{phone|desktop}_{0..3}` (BANDS).
 */
final readonly class BotCheckCounts
{
    public const int KEEP_DAYS = 35;

    public const int KEEP_DAYS_PER_WEBSITE = 14;

    /** Upper ends of the solving-time bands, in milliseconds; the last band has none. */
    public const array BANDS = [1000, 3000, 10000];

    /**
     * Adds one to each counter, in one round trip. Throws when the store does not answer.
     *
     * @param  list<string>  $counters
     */
    public function add(?int $website, string $page, array $counters): void
    {
        $day = 'botcheck:'.$this->day();
        $connection = Redis::connection();
        if (! $connection instanceof PhpRedisConnection) { // @phpstan-ignore instanceof.alwaysTrue (REDIS_CLIENT can change it at runtime)
            throw new RuntimeException('The bot check counters need the phpredis client.');
        }
        $commands = static function (PhpRedis $pipe) use ($day, $website, $page, $counters): void {
            foreach ($counters as $counter) {
                $pipe->hIncrBy($day, ($website ?? 'platform').':'.$page.':'.$counter, 1);
                $pipe->hIncrBy($day.':all', $page.':'.$counter, 1);
            }
            $pipe->expire($day, self::KEEP_DAYS_PER_WEBSITE * 86400);
            $pipe->expire($day.':all', self::KEEP_DAYS * 86400);
        };
        $connection->pipeline($commands);
    }

    /**
     * One day over every website: page → counter → number.
     *
     * @return array<string, array<string, int>>
     */
    public function totals(string $day): array
    {
        $pages = [];
        foreach (Cast::arr(Redis::hgetall('botcheck:'.$day.':all')) as $field => $count) {
            [$page, $counter] = [...explode(':', (string) $field, 2), ''];
            $pages[$page][$counter] = Cast::int($count);
        }

        return $pages;
    }

    /**
     * One day per website: website id or `platform` → page → counter → number.
     *
     * @return array<array-key, array<string, array<string, int>>>
     */
    public function perWebsite(string $day): array
    {
        $websites = [];
        foreach (Cast::arr(Redis::hgetall('botcheck:'.$day)) as $field => $count) {
            [$website, $page, $counter] = [...explode(':', (string) $field, 3), '', ''];
            $websites[$website][$page][$counter] = Cast::int($count);
        }

        return $websites;
    }

    /** The calendar day $daysAgo days back, in the operator's time zone. */
    public function day(int $daysAgo = 0): string
    {
        return CarbonImmutable::now(Cast::string(config('monitoring.timezone')) ?: 'UTC')->subDays($daysAgo)->format('Ymd');
    }

    /**
     * What the numbers of one page say: how many were checked, how many of them a check that refuses would have
     * turned away, and the solving time 95 in 100 stay under. On the sign-in page only the tries with
     * a right password are looked at (the others are mostly guesses, which say nothing about real people).
     * `waiting` is the part of `refused` a page that waits for its browser would not turn away, `failed` the
     * part whose browser got no answer; a store that failed is nobody's fault and is left out, and so is a post
     * Turnstile refused (`turnstile_refused`).
     *
     * @param  array<string, int>  $counts
     * @return array{checked: int, refused: int, waiting: int, failed: int, turnstile_passed: int, turnstile_only: int, turnstile_refused: int, p95: array{phone: int|null, desktop: int|null}}
     */
    public static function rates(string $page, array $counts): array
    {
        if ($page === BotCheckScope::Login->value) {
            $checked = $counts['passed'] ?? 0;
            $refused = $counts['passed_unverified'] ?? 0;
            $waiting = $counts['passed_waiting'] ?? 0;
            $failed = $counts['passed_failed'] ?? 0;
        } else {
            $checked = 0;
            foreach (BotCheckOutcome::cases() as $outcome) {
                $checked += $outcome === BotCheckOutcome::StoreError ? 0 : $counts[$outcome->value] ?? 0;
            }
            $refused = $checked - ($counts[BotCheckOutcome::Verified->value] ?? 0);
            $waiting = $counts['waiting'] ?? 0;
            $failed = $counts['failed'] ?? 0;
        }

        return [
            'checked' => $checked,
            'refused' => $refused,
            'waiting' => $waiting,
            'failed' => $failed,
            'turnstile_passed' => $counts['turnstile_passed'] ?? 0,
            'turnstile_only' => $counts['turnstile_only'] ?? 0,
            'turnstile_refused' => $counts['turnstile_refused'] ?? 0,
            'p95' => ['phone' => self::p95($counts, 'phone'), 'desktop' => self::p95($counts, 'desktop')],
        ];
    }

    /** The solving-time band (its place in BANDS, or the one after) of $ms. */
    public static function band(float $ms): int
    {
        foreach (self::BANDS as $band => $end) {
            if ($ms < $end) {
                return $band;
            }
        }

        return count(self::BANDS);
    }

    /**
     * The band the 95th of every 100 solving times falls in; null without any.
     *
     * @param  array<string, int>  $counts
     */
    private static function p95(array $counts, string $device): ?int
    {
        $bands = array_map(static fn (int $band): int => $counts["time_{$device}_{$band}"] ?? 0, range(0, count(self::BANDS)));
        $left = (int) ceil(array_sum($bands) * 0.95);
        if ($left === 0) {
            return null;
        }
        foreach ($bands as $band => $count) {
            $left -= $count;
            if ($left <= 0) {
                return $band;
            }
        }

        return count(self::BANDS);
    }
}
